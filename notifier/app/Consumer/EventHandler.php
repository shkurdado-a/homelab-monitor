<?php

namespace App\Consumer;

use App\Channels\Channel;
use App\Channels\DeliveryFailed;
use App\Models\Delivery;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use JsonException;

/**
 * Handles one message from the queue. Knows nothing about AMQP: it gets the
 * body and the attempt number and answers with an Outcome.
 *
 * Delivery from the broker is at-least-once, so the same event can arrive
 * twice: the relay may publish a row again after a crash, and the broker
 * redelivers anything that was not acknowledged. "Exactly once" does not
 * exist across a network; what exists is at-least-once plus a handler that
 * is idempotent. processed_events is that idempotency.
 */
class EventHandler
{
    /** Why the last message was not delivered; null after a success. */
    public ?string $lastError = null;

    public function __construct(
        private readonly Channel $channel,
        private readonly MessageFormatter $formatter,
    ) {}

    /**
     * @param  int  $attempt  1 for the first delivery of a message
     */
    public function handle(string $body, int $attempt): Outcome
    {
        $this->lastError = null;

        try {
            $event = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            return $this->unprocessable('body is not valid JSON: '.$e->getMessage());
        }

        $eventId = is_array($event) ? ($event['event_id'] ?? null) : null;
        if (! is_string($eventId) || ! Str::isUuid($eventId)) {
            // Retrying cannot fix a malformed message.
            return $this->unprocessable('message has no valid event_id');
        }

        try {
            $sent = DB::transaction(function () use ($event, $eventId): bool {
                // Claim the event first. Not "SELECT, then INSERT": two
                // consumers could both see "not processed" and both send.
                // With INSERT ... ON CONFLICT DO NOTHING the primary key
                // arbitrates. A concurrent consumer holding the same id in an
                // open transaction makes this statement wait: if it commits,
                // we get 0 rows and skip; if it rolls back, we proceed.
                $claimed = DB::table('processed_events')->insertOrIgnore([
                    'event_id' => $eventId,
                    'event_type' => (string) ($event['event_type'] ?? 'unknown'),
                    'processed_at' => CarbonImmutable::now(),
                ]);

                if ($claimed === 0) {
                    return false;
                }

                // Send inside the transaction: if it throws, the claim is
                // rolled back and the event stays unprocessed for the retry.
                $this->channel->send($this->formatter->format($event));

                return true;
            });
        } catch (DeliveryFailed $e) {
            return $this->failed($eventId, $attempt, $e);
        }

        if (! $sent) {
            Log::info('Duplicate event skipped', ['event_id' => $eventId]);

            return Outcome::Done;
        }

        // The remaining window: the process dies after send() returned but
        // before the commit above. The claim is lost, the message is
        // redelivered, and the notification goes out a second time. That is
        // the price of at-least-once; the opposite order (commit, then send)
        // would instead lose the notification, which is worse for an alert.
        $this->record($eventId, Delivery::SENT, $attempt);

        return Outcome::Done;
    }

    private function failed(string $eventId, int $attempt, DeliveryFailed $e): Outcome
    {
        $this->lastError = $e->getMessage();
        // Written after the rollback, in its own statement, so the history of
        // failed attempts survives.
        $this->record($eventId, Delivery::FAILED, $attempt, $e->getMessage());

        $exhausted = $attempt >= config()->integer('notifier.max_attempts');

        Log::warning('Delivery failed', [
            'event_id' => $eventId,
            'attempt' => $attempt,
            'error' => $e->getMessage(),
            'retry_after_sec' => $e->retryAfterSec,
            'giving_up' => $exhausted,
        ]);

        return $exhausted ? Outcome::Dead : Outcome::Retry;
    }

    private function unprocessable(string $reason): Outcome
    {
        $this->lastError = $reason;
        Log::error('Unprocessable message moved to the dead-letter queue', ['reason' => $reason]);

        return Outcome::Dead;
    }

    private function record(string $eventId, string $status, int $attempt, ?string $error = null): void
    {
        Delivery::query()->create([
            'event_id' => $eventId,
            'channel' => $this->channel->name(),
            'status' => $status,
            'attempt' => $attempt,
            'error' => $error === null ? null : mb_substr($error, 0, 1000),
            'created_at' => CarbonImmutable::now(),
        ]);
    }
}
