<?php

namespace App\Console\Commands;

use App\Consumer\Attempts;
use App\Consumer\EventHandler;
use App\Consumer\Outcome;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Connection\AbstractConnection;
use PhpAmqpLib\Connection\AMQPConnectionConfig;
use PhpAmqpLib\Connection\AMQPConnectionFactory;
use PhpAmqpLib\Exception\AMQPTimeoutException;
use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Wire\AMQPTable;
use Throwable;

class Consume extends Command
{
    protected $signature = 'notifier:consume';

    protected $description = 'Consume alert events from RabbitMQ and deliver notifications (long-running worker)';

    private bool $shouldStop = false;

    public function handle(EventHandler $handler): int
    {
        $this->trap([SIGTERM, SIGINT], function (): void {
            $this->shouldStop = true;
        });

        while (! $this->shouldStop) {
            $connection = null;

            try {
                $connection = $this->connect();
                $this->consume($connection->channel(), $handler);
            } catch (Throwable $e) {
                // Broker or database restarting: log, wait, reconnect. Messages
                // that were delivered but not acknowledged go back to the queue
                // when the connection closes.
                report($e);
                $this->error('Connection lost: '.$e->getMessage());
                DB::disconnect();
                Sleep::for(3)->seconds();
            } finally {
                try {
                    $connection?->close();
                } catch (Throwable) {
                    // Already closed.
                }
            }
        }

        $this->info('Consumer stopped.');

        return self::SUCCESS;
    }

    private function consume(AMQPChannel $channel, EventHandler $handler): void
    {
        $queue = config()->string('amqp.queue');

        // Publisher confirms for the one thing this service publishes: a
        // message moved to the dead-letter queue must be safely there before
        // the original is acknowledged.
        $channel->confirm_select();

        // Prefetch: the broker hands out at most this many unacknowledged
        // messages. Without it, it would push the whole queue to the first
        // consumer, and a second one would sit idle.
        $channel->basic_qos(prefetch_size: 0, prefetch_count: config()->integer('amqp.prefetch'), a_global: false);

        $channel->basic_consume(
            $queue,
            // Manual acknowledgement. With auto-ack the broker forgets a
            // message the moment it is sent; a crash mid-handling loses it.
            no_ack: false,
            callback: function (AMQPMessage $message) use ($channel, $handler, $queue): void {
                $outcome = $handler->handle($message->getBody(), Attempts::of($message, $queue));

                match ($outcome) {
                    Outcome::Done => $message->ack(),
                    // requeue=false: the queue's dead-letter exchange sends it
                    // to the retry queue, which returns it after its TTL.
                    // requeue=true would redeliver immediately, in a hot loop.
                    Outcome::Retry => $message->nack(requeue: false),
                    Outcome::Dead => $this->park($channel, $message, $handler->lastError),
                };
            },
        );

        $this->info("Consuming from \"{$queue}\".");

        while (! $this->shouldStop && $channel->is_consuming()) {
            try {
                // The timeout only gives the loop a chance to notice a stop
                // signal; it is not an error.
                $channel->wait(timeout: 1);
            } catch (AMQPTimeoutException) {
                continue;
            }
        }
    }

    /**
     * Moves a message to the dead-letter queue: publish a copy, wait for the
     * broker's confirmation, only then acknowledge the original.
     */
    private function park(AMQPChannel $channel, AMQPMessage $message, ?string $reason): void
    {
        $headers = $message->has('application_headers') ? $message->get('application_headers') : new AMQPTable;
        $headers->set('x-dead-reason', mb_substr($reason ?? 'unknown', 0, 500));

        $copy = new AMQPMessage($message->getBody(), [
            'content_type' => 'application/json',
            'delivery_mode' => AMQPMessage::DELIVERY_MODE_PERSISTENT,
            'application_headers' => $headers,
        ]);
        if ($message->has('message_id')) {
            $copy->set('message_id', $message->get('message_id'));
        }

        $channel->basic_publish($copy, config()->string('amqp.dead_exchange'));
        $channel->wait_for_pending_acks(5);

        $message->ack();
    }

    private function connect(): AbstractConnection
    {
        $config = new AMQPConnectionConfig;
        $config->setHost(config()->string('amqp.host'));
        $config->setPort(config()->integer('amqp.port'));
        $config->setUser(config()->string('amqp.user'));
        $config->setPassword(config()->string('amqp.password'));
        $config->setVhost(config()->string('amqp.vhost'));
        $config->setConnectionTimeout(5);
        $config->setKeepalive(true);
        // The wait() loop above wakes up every second, which is enough to
        // exchange heartbeats and notice a dead broker.
        $config->setHeartbeat(30);

        return AMQPConnectionFactory::create($config);
    }
}
