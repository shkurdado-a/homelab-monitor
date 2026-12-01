<?php

namespace App\Actions;

use App\Models\Container;
use App\Models\Host;
use App\Models\HostState;
use App\Support\MetricBuffer;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Applies one agent report: current state goes to PostgreSQL, metric samples
 * go to the Redis buffer on their way to ClickHouse.
 */
class IngestReport
{
    public function __construct(private readonly MetricBuffer $buffer) {}

    /**
     * @param  array<string, mixed>  $report  validated by IngestRequest
     */
    public function handle(Host $host, array $report): void
    {
        $now = CarbonImmutable::now();
        $collectedAt = CarbonImmutable::parse($report['collected_at'])->utc();
        /** @var list<array{name: string, value: int|float, labels?: array<string, string>}> $metrics */
        $metrics = $report['metrics'];
        /** @var array<string, mixed> $state */
        $state = $report['state'];

        // State is a set of upserts, so applying the same report twice leaves
        // the same rows behind. One transaction: a reader never sees the host
        // updated but its containers stale.
        DB::transaction(function () use ($host, $state, $metrics, $now, $collectedAt): void {
            // Serialises concurrent reports from one host; without the lock two
            // of them could interleave their "mark missing as removed" steps.
            Host::query()->whereKey($host->id)->lockForUpdate()->first();

            $host->update([
                'os' => $state['os'] ?? $host->os,
                // Server time: liveness must not depend on the agent's clock.
                'last_seen_at' => $now,
            ]);

            $this->upsertHostState($host, $state, $metrics, $now, $collectedAt);

            if (array_key_exists('containers', $state)) {
                $this->syncContainers($host, $state['containers'], $metrics, $now);
            }
        });

        // After the commit, and deliberately not part of it: Redis cannot join
        // a PostgreSQL transaction. If this push fails the agent gets a 5xx
        // and resends the report; the state upserts above are idempotent.
        $this->buffer->push($this->metricRows($host, $metrics, $collectedAt));
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  list<array{name: string, value: int|float, labels?: array<string, string>}>  $metrics
     */
    private function upsertHostState(Host $host, array $state, array $metrics, CarbonImmutable $now, CarbonImmutable $collectedAt): void
    {
        $hostMetrics = [];
        $disks = [];
        foreach ($metrics as $metric) {
            if ($metric['name'] === 'disk.used_pct' && isset($metric['labels']['mount'])) {
                $disks[] = ['mount' => $metric['labels']['mount'], 'used_pct' => (float) $metric['value']];
            } elseif (($metric['labels'] ?? []) === []) {
                $hostMetrics[$metric['name']] = (float) $metric['value'];
            }
        }

        HostState::query()->upsert(
            [[
                'host_id' => $host->id,
                'uptime_sec' => $state['uptime_sec'],
                'load' => json_encode(array_map(floatval(...), $state['load']), JSON_THROW_ON_ERROR),
                'cpu_pct' => $hostMetrics['cpu.usage_pct'] ?? null,
                'mem_pct' => $hostMetrics['mem.used_pct'] ?? null,
                'cpu_temp_c' => $hostMetrics['cpu.temp_c'] ?? null,
                'disks' => json_encode($disks, JSON_THROW_ON_ERROR),
                'pending_updates' => $state['pending_updates'] ?? null,
                'reboot_required' => $state['reboot_required'],
                'collected_at' => $collectedAt,
                'updated_at' => $now,
            ]],
            uniqueBy: ['host_id'],
        );
    }

    /**
     * @param  list<array<string, mixed>>  $containers  the complete list on the host
     * @param  list<array{name: string, value: int|float, labels?: array<string, string>}>  $metrics
     */
    private function syncContainers(Host $host, array $containers, array $metrics, CarbonImmutable $now): void
    {
        $usage = [];
        foreach ($metrics as $metric) {
            $name = $metric['labels']['container'] ?? null;
            if ($name !== null) {
                $usage[$name][$metric['name']] = (float) $metric['value'];
            }
        }

        $rows = array_map(fn (array $c): array => [
            'host_id' => $host->id,
            'docker_id' => $c['id'],
            'name' => $c['name'],
            'project' => $c['project'] ?? null,
            'service' => $c['service'] ?? null,
            'image' => $c['image'],
            'image_digest' => $c['image_digest'] ?? null,
            'status' => $c['status'],
            'restarts' => $c['restarts'],
            'started_at' => isset($c['started_at']) ? CarbonImmutable::parse($c['started_at'])->utc() : null,
            'finished_at' => isset($c['finished_at']) ? CarbonImmutable::parse($c['finished_at'])->utc() : null,
            'cpu_pct' => $usage[$c['name']]['container.cpu_pct'] ?? null,
            'mem_mb' => $usage[$c['name']]['container.mem_mb'] ?? null,
            'last_seen_at' => $now,
            // A container that was removed and reported again is back.
            'removed_at' => null,
        ], $containers);

        if ($rows !== []) {
            Container::query()->upsert(
                $rows,
                uniqueBy: ['host_id', 'docker_id'],
                update: [
                    'name', 'project', 'service', 'image', 'image_digest', 'status', 'restarts',
                    'started_at', 'finished_at', 'cpu_pct', 'mem_mb', 'last_seen_at', 'removed_at', 'updated_at',
                ],
            );
        }

        // Everything the host did not mention is gone. Rows are kept, not
        // deleted, so alerts that reference a container keep their context.
        Container::query()
            ->where('host_id', $host->id)
            ->present()
            ->whereNotIn('docker_id', array_column($containers, 'id'))
            ->update([
                'status' => Container::STATUS_REMOVED,
                'removed_at' => $now,
                'cpu_pct' => null,
                'mem_mb' => null,
                'updated_at' => $now,
            ]);
    }

    /**
     * @param  list<array{name: string, value: int|float, labels?: array<string, string>}>  $metrics
     * @return list<array{ts: string, host: string, metric: string, target: string, value: float, labels: array<string, string>}>
     */
    private function metricRows(Host $host, array $metrics, CarbonImmutable $collectedAt): array
    {
        // The agent's clock, because that is when the sample was taken: a
        // report replayed an hour later must land at the right place on a chart.
        $ts = $collectedAt->format('Y-m-d H:i:s.v');

        return array_map(function (array $metric) use ($host, $ts): array {
            $labels = $metric['labels'] ?? [];

            return [
                'ts' => $ts,
                'host' => $host->name,
                'metric' => $metric['name'],
                // The one label that tells series of the same metric apart on
                // a host. A real column, because aggregates group by it.
                'target' => $labels['mount'] ?? $labels['container'] ?? '',
                'value' => (float) $metric['value'],
                'labels' => $labels,
            ];
        }, $metrics);
    }
}
