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
 *
 * Why not ClickHouse's own async_insert? It would batch for us, but its
 * buffer lives inside ClickHouse: when ClickHouse is down, there is nowhere
 * to put the rows and ingestion would have to fail or block.
 */
class MetricBuffer
{
    /**
     * Moves up to ARGV[1] rows from the buffer (KEYS[1]) to the in-flight
     * list (KEYS[2]) and returns them.
     *
     * A script runs atomically on the Redis server: no ingest request can
     * push between LRANGE and LTRIM, so no row is read twice or trimmed
     * unread. The copy to a second list is what makes a crash survivable:
     * until the batch is acknowledged it still exists in Redis.
     */
    private const string TAKE = <<<'LUA'
        local rows = redis.call('LRANGE', KEYS[1], 0, tonumber(ARGV[1]) - 1)
        if #rows == 0 then
            return rows
        end
        redis.call('LTRIM', KEYS[1], #rows, -1)
        -- unpack() is limited by the Lua stack, so copy in chunks.
        for i = 1, #rows, 1000 do
            redis.call('RPUSH', KEYS[2], unpack(rows, i, math.min(i + 999, #rows)))
        end
        return rows
        LUA;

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

    /**
     * Returns the next batch to write and keeps it in the in-flight list
     * until acknowledge() is called.
     *
     * If the previous batch was never acknowledged (ClickHouse was down, or
     * the process died), that same batch is returned again, unchanged.
     *
     * @return list<string> JSON rows
     */
    public function take(int $max): array
    {
        $redis = Redis::connection();

        /** @var list<string> $inFlight */
        $inFlight = $redis->lrange($this->inFlightKey(), 0, -1);
        if ($inFlight !== []) {
            return $inFlight;
        }

        // Keys are passed as KEYS, not concatenated into the script: phpredis
        // applies the connection's key prefix only to declared keys.
        /** @var list<string> */
        return $redis->eval(self::TAKE, 2, $this->key(), $this->inFlightKey(), $max) ?: [];
    }

    /** The batch returned by take() is safely stored; forget it. */
    public function acknowledge(): void
    {
        Redis::connection()->del($this->inFlightKey());
    }

    public function length(): int
    {
        return (int) Redis::connection()->llen($this->key());
    }

    public function inFlight(): int
    {
        return (int) Redis::connection()->llen($this->inFlightKey());
    }

    public function key(): string
    {
        return config()->string('monitor.ingest.buffer_key');
    }

    private function inFlightKey(): string
    {
        return $this->key().':in-flight';
    }
}
