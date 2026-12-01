<?php

namespace App\Outbox;

use App\Models\OutboxEvent;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Moves events from the outbox table to the broker.
 *
 * Guarantee: at-least-once. A row is marked published only after the broker
 * confirmed it. If the process dies between the confirmation and the commit,
 * the row is still unpublished and goes out again, with the same event id.
 * Consumers are expected to deduplicate.
 */
class OutboxRelay
{
    private const int MAX_RETRY_DELAY_SEC = 300;

    public function __construct(private readonly Publisher $publisher) {}

    /**
     * Publishes one batch. Returns how many rows were picked up and how many
     * of them failed.
     *
     * @return array{picked: int, failed: int}
     */
    public function runOnce(int $batchSize = 100): array
    {
        return DB::transaction(function () use ($batchSize): array {
            $now = CarbonImmutable::now();

            // FOR UPDATE locks the rows for this transaction; SKIP LOCKED makes
            // a second relay step over them instead of waiting, so several
            // relays share the work without publishing a row twice. The locks
            // are released by the commit below, i.e. after the outcome of the
            // batch is recorded.
            /** @var list<OutboxEvent> $events */
            $events = OutboxEvent::query()
                ->unpublished()
                ->where('available_at', '<=', $now)
                ->orderBy('created_at')
                ->orderBy('id')
                ->limit($batchSize)
                ->lock('for update skip locked')
                ->get()
                ->all();

            if ($events === []) {
                return ['picked' => 0, 'failed' => 0];
            }

            $outcome = $this->publisher->publish($events);
            $failed = 0;

            foreach ($events as $event) {
                // array_key_exists, not ??: null is the "published" answer.
                $error = array_key_exists($event->id, $outcome) ? $outcome[$event->id] : 'no outcome reported';

                if ($error === null) {
                    $event->update(['published_at' => $now, 'last_error' => null]);

                    continue;
                }

                // A failure is recorded and committed like a success: nothing
                // here is rolled back, so the attempt counter survives. The
                // row becomes eligible again after a growing delay and does
                // not hold up the events queued behind it.
                $failed++;
                $attempts = $event->attempts + 1;
                $event->update([
                    'attempts' => $attempts,
                    'last_error' => mb_substr($error, 0, 1000),
                    'available_at' => $now->addSeconds(min(2 ** $attempts, self::MAX_RETRY_DELAY_SEC)),
                ]);

                Log::warning('Outbox event was not published', [
                    'event_id' => $event->id,
                    'event_type' => $event->event_type,
                    'attempts' => $attempts,
                    'error' => $error,
                ]);
            }

            return ['picked' => count($events), 'failed' => $failed];
        });
    }
}
