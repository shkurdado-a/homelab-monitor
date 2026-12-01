<?php

namespace App\Outbox;

use App\Models\OutboxEvent;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Connection\AbstractConnection;
use PhpAmqpLib\Connection\AMQPConnectionConfig;
use PhpAmqpLib\Connection\AMQPConnectionFactory;
use PhpAmqpLib\Message\AMQPMessage;
use Throwable;

class AmqpPublisher implements Publisher
{
    private ?AbstractConnection $connection = null;

    private ?AMQPChannel $channel = null;

    /** @var array<string, true> ids confirmed by the broker in the current batch */
    private array $acked = [];

    /** @var array<string, string> id => reason, for the current batch */
    private array $failed = [];

    public function publish(array $events): array
    {
        $ids = array_map(fn (OutboxEvent $event): string => $event->id, $events);
        $this->acked = [];
        $this->failed = [];

        try {
            $channel = $this->channel();

            foreach ($events as $event) {
                $channel->basic_publish(
                    $this->message($event),
                    config()->string('amqp.exchange'),
                    routing_key: $event->event_type,
                    // Without "mandatory" the broker confirms a message that
                    // matched no queue and then silently drops it. With it,
                    // such a message comes back through the return listener.
                    mandatory: true,
                );
            }

            // One wait for the whole batch: confirms are asynchronous, so the
            // broker can acknowledge a hundred messages in a single frame.
            $channel->wait_for_pending_acks_returns(config()->float('amqp.confirm_timeout_sec'));
        } catch (Throwable $e) {
            // The connection state is unknown now; start clean next time.
            $this->disconnect();

            // Events confirmed before the failure are published; keep them so.
            return $this->outcome($ids, $e::class.': '.$e->getMessage());
        }

        return $this->outcome($ids, 'not confirmed by the broker');
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, string|null>
     */
    private function outcome(array $ids, string $unconfirmedReason): array
    {
        $result = [];
        foreach ($ids as $id) {
            $result[$id] = match (true) {
                // A returned message is also acked, so check failures first.
                array_key_exists($id, $this->failed) => $this->failed[$id],
                array_key_exists($id, $this->acked) => null,
                default => $unconfirmedReason,
            };
        }

        return $result;
    }

    public function disconnect(): void
    {
        try {
            $this->channel?->close();
            $this->connection?->close();
        } catch (Throwable) {
            // Already broken; nothing left to close.
        }

        $this->channel = null;
        $this->connection = null;
    }

    private function message(OutboxEvent $event): AMQPMessage
    {
        return new AMQPMessage(
            json_encode($event->payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            [
                'content_type' => 'application/json',
                // Persistent: written to disk, survives a broker restart
                // (together with a durable queue).
                'delivery_mode' => AMQPMessage::DELIVERY_MODE_PERSISTENT,
                // The same id on every redelivery of this event. This is what
                // consumers deduplicate on.
                'message_id' => $event->id,
                'type' => $event->event_type,
                'timestamp' => $event->created_at->getTimestamp(),
                'app_id' => 'homelab-monitor-api',
            ],
        );
    }

    private function channel(): AMQPChannel
    {
        if ($this->channel !== null && $this->connection?->isConnected()) {
            return $this->channel;
        }

        $config = new AMQPConnectionConfig;
        $config->setHost(config()->string('amqp.host'));
        $config->setPort(config()->integer('amqp.port'));
        $config->setUser(config()->string('amqp.user'));
        $config->setPassword(config()->string('amqp.password'));
        $config->setVhost(config()->string('amqp.vhost'));
        $config->setConnectionTimeout(5);
        // The relay sits idle for long stretches. TCP keepalive notices a dead
        // peer without a heartbeat thread, which PHP does not have.
        $config->setKeepalive(true);
        $config->setHeartbeat(0);

        $this->connection = AMQPConnectionFactory::create($config);
        $channel = $this->connection->channel();

        // Publisher confirms: the broker acknowledges each message once it is
        // safely stored. Without them basic_publish is fire-and-forget.
        $channel->confirm_select();
        $channel->set_ack_handler(function (AMQPMessage $message): void {
            $this->acked[(string) $message->get('message_id')] = true;
        });
        $channel->set_nack_handler(function (AMQPMessage $message): void {
            $this->failed[(string) $message->get('message_id')] = 'rejected by the broker (nack)';
        });
        $channel->set_return_listener(function (int $code, string $text, string $exchange, string $routingKey, AMQPMessage $message): void {
            $this->failed[(string) $message->get('message_id')] = "unroutable: {$text} (exchange \"{$exchange}\", key \"{$routingKey}\")";
        });

        return $this->channel = $channel;
    }
}
