<?php

namespace App\Jobs;

use App\ClickHouse\MetricsRepository;
use App\Support\MetricBuffer;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Moves buffered metrics from Redis to ClickHouse, a few large inserts at a
 * time.
 *
 * ClickHouse writes every insert as a new "part" on disk and merges parts in
 * the background. Thousands of tiny inserts create parts faster than they
 * can be merged and end in "Too many parts". One insert of thousands of rows
 * every few seconds is what the engine is built for.
 */
class FlushMetrics implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public const int BATCH_SIZE = 10_000;

    /** Batches per run: enough to drain a backlog, bounded so one run cannot take minutes. */
    private const int MAX_BATCHES = 20;

    /**
     * Only one flush is queued or running at a time: two of them would
     * replay the same in-flight batch. The lock expires on its own, so a
     * worker killed mid-job cannot block every following flush forever.
     */
    public int $uniqueFor = 60;

    public int $tries = 1;

    public int $timeout = 50;

    public function handle(MetricBuffer $buffer, MetricsRepository $metrics): int
    {
        $written = 0;

        for ($i = 0; $i < self::MAX_BATCHES; $i++) {
            $rows = $buffer->take(self::BATCH_SIZE);
            if ($rows === []) {
                break;
            }

            // If this throws, the batch stays in the in-flight list and the
            // next run takes exactly the same rows. Should ClickHouse have
            // stored them after all (the answer was lost), the identical
            // block is recognised and ignored by the table's deduplication
            // window, so the retry cannot double the data.
            $metrics->insert($rows);
            $buffer->acknowledge();

            $written += count($rows);
        }

        return $written;
    }
}
