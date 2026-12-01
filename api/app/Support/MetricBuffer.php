<?php

namespace App\Support;

use Illuminate\Support\Facades\Redis;

/**
 * The Redis list between ingestion and ClickHouse.
 *
 * Ingestion only appends here and answers the agent immediately; a scheduled
 * job moves the rows to ClickHouse in large batches. ClickHouse wants few big
 * inserts, agents produce many small ones, and the list also absorbs a
 * ClickHouse restart without losing data.
 */
class MetricBuffer
{
    /**
     * @param  list<array{ts: string, host: string, metric: string, target: string, value: float, labels: array<string, string>}>  $rows
     */
    public function push(array $rows): void
    {
        if ($rows === []) {
            return;
        }

        $encoded = array_map(
            // (object): an empty label set must be "{}" for ClickHouse's Map, not "[]".
            fn (array $row): string => json_encode(
                [...$row, 'labels' => (object) $row['labels']],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION,
            ),
            $rows,
        );

        Redis::connection()->rpush($this->key(), ...$encoded);
    }

    public function length(): int
    {
        return (int) Redis::connection()->llen($this->key());
    }

    public function key(): string
    {
        return config()->string('monitor.ingest.buffer_key');
    }
}
