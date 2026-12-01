<?php

namespace App\ClickHouse;

use Carbon\CarbonImmutable;

/**
 * Everything the application asks ClickHouse, in one place.
 */
class MetricsRepository
{
    public function __construct(private readonly Client $client) {}

    /** @param  list<string>  $jsonRows  rows as MetricBuffer encodes them */
    public function insert(array $jsonRows): void
    {
        $this->client->insertJsonRows('metrics', $jsonRows);
    }

    /**
     * A time series for a chart, one list of points per target.
     *
     * Reads the per-minute aggregate and re-aggregates it into buckets of
     * $stepSec. GROUP BY with -Merge is mandatory even for one-minute steps:
     * the same minute can be stored in several not-yet-merged rows.
     *
     * @return array<string, list<array{0: int, 1: float, 2: float}>> target => [[unix time, avg, max], ...]
     */
    public function series(
        string $host,
        string $metric,
        CarbonImmutable $from,
        CarbonImmutable $to,
        int $stepSec,
        ?string $target = null,
    ): array {
        $rows = $this->client->select(
            'SELECT
                toUnixTimestamp(toStartOfInterval(minute, toIntervalSecond({step:UInt32}))) AS t,
                target,
                avgMerge(avg_state) AS avg,
                maxMerge(max_state) AS max
             FROM metrics_1m
             WHERE host = {host:String}
               AND metric = {metric:String}
               AND minute >= toDateTime({from:UInt32}, \'UTC\')
               AND minute < toDateTime({to:UInt32}, \'UTC\')'
            .($target === null ? '' : ' AND target = {target:String}').
            ' GROUP BY t, target
             ORDER BY target, t',
            array_filter([
                'step' => $stepSec,
                'host' => $host,
                'metric' => $metric,
                'from' => $from->getTimestamp(),
                'to' => $to->getTimestamp(),
                'target' => $target,
            ], fn ($value) => $value !== null),
        );

        $series = [];
        foreach ($rows as $row) {
            $series[(string) $row['target']][] = [(int) $row['t'], round((float) $row['avg'], 2), round((float) $row['max'], 2)];
        }

        return $series;
    }

    /**
     * Per-series statistics over whole minutes in [from, to), for alert
     * evaluation: how many minutes have data, the lowest and highest minute
     * average, and the latest one.
     *
     * @return list<array{host: string, target: string, minutes: int, min: float, max: float, last: float}>
     */
    public function windowStats(string $metric, CarbonImmutable $from, CarbonImmutable $to, ?string $host = null): array
    {
        $rows = $this->client->select(
            'SELECT host, target, count() AS minutes, min(v) AS min, max(v) AS max, argMax(v, minute) AS last
             FROM (
                SELECT host, target, minute, avgMerge(avg_state) AS v
                FROM metrics_1m
                WHERE metric = {metric:String}
                  AND minute >= toDateTime({from:UInt32}, \'UTC\')
                  AND minute < toDateTime({to:UInt32}, \'UTC\')'
            .($host === null ? '' : ' AND host = {host:String}').
            ' GROUP BY host, target, minute
             )
             GROUP BY host, target
             ORDER BY host, target',
            array_filter([
                'metric' => $metric,
                'from' => $from->getTimestamp(),
                'to' => $to->getTimestamp(),
                'host' => $host,
            ], fn ($value) => $value !== null),
        );

        return array_map(fn (array $row): array => [
            'host' => (string) $row['host'],
            'target' => (string) $row['target'],
            'minutes' => (int) $row['minutes'],
            'min' => (float) $row['min'],
            'max' => (float) $row['max'],
            'last' => (float) $row['last'],
        ], $rows);
    }
}
