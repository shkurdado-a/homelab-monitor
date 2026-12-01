<?php

use App\Models\Host;
use App\Support\MetricBuffer;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(fn () => signIn());

beforeEach(function () {
    flushTestRedis();
    resetTestClickHouse();
    $this->travelTo('2026-12-01 12:00:30 UTC');
    $this->host = Host::factory()->create(['name' => 'pi']);
});

function sample(string $time, string $metric, float $value, string $target = '', string $host = 'pi'): array
{
    return ['ts' => "2026-12-01 {$time}.000", 'host' => $host, 'metric' => $metric, 'target' => $target, 'value' => $value, 'labels' => []];
}

function store(array ...$rows): void
{
    app(MetricBuffer::class)->push($rows);
    flushNow();
}

it('returns a per-minute series for the last hour by default', function () {
    store(
        sample('11:58:00', 'cpu.usage_pct', 10),
        sample('11:58:30', 'cpu.usage_pct', 30),
        sample('11:59:00', 'cpu.usage_pct', 50),
        sample('10:30:00', 'cpu.usage_pct', 99),            // older than an hour
        sample('11:59:00', 'mem.used_pct', 64),             // another metric
        sample('11:59:00', 'cpu.usage_pct', 77, host: 'nas'), // another host
    );

    $this->getJson("/api/v1/hosts/{$this->host->id}/metrics?metric=cpu.usage_pct")
        ->assertOk()
        ->assertJsonPath('data.step_sec', 60)
        ->assertJsonPath('data.from', '2026-12-01T11:00:30Z')
        ->assertJsonCount(1, 'data.series')
        ->assertJsonPath('data.series.0.target', '')
        ->assertJsonPath('data.series.0.points', [
            [strtotime('2026-12-01 11:58:00 UTC'), 20, 30],
            [strtotime('2026-12-01 11:59:00 UTC'), 50, 50],
        ]);
});

it('returns one series per target', function () {
    store(
        sample('11:59:00', 'disk.used_pct', 72, '/'),
        sample('11:59:00', 'disk.used_pct', 15, '/boot'),
    );

    $this->getJson("/api/v1/hosts/{$this->host->id}/metrics?metric=disk.used_pct")
        ->assertOk()
        ->assertJsonCount(2, 'data.series')
        ->assertJsonPath('data.series.0.target', '/')
        ->assertJsonPath('data.series.0.points.0.1', 72)
        ->assertJsonPath('data.series.1.target', '/boot');

    $this->getJson("/api/v1/hosts/{$this->host->id}/metrics?metric=disk.used_pct&target=/boot")
        ->assertOk()
        ->assertJsonCount(1, 'data.series')
        ->assertJsonPath('data.series.0.points.0.1', 15);
});

it('widens the step so that a long range stays within a chart', function (string $range, int $step) {
    $this->getJson("/api/v1/hosts/{$this->host->id}/metrics?metric=cpu.usage_pct&from=".urlencode(now()->sub($range)->toIso8601String()))
        ->assertOk()
        ->assertJsonPath('data.step_sec', $step);
})->with([
    ['1 hour', 60],
    ['24 hours', 120],
    ['7 days', 900],
]);

it('merges minutes into wider buckets correctly', function () {
    store(
        sample('09:00:00', 'cpu.usage_pct', 10),
        sample('09:01:00', 'cpu.usage_pct', 20),
        sample('09:01:30', 'cpu.usage_pct', 60),
    );

    // 24 hours => 2-minute buckets: avg of all three samples, not of minute averages.
    $this->getJson("/api/v1/hosts/{$this->host->id}/metrics?metric=cpu.usage_pct&from=".urlencode(now()->subDay()->toIso8601String()))
        ->assertOk()
        ->assertJsonPath('data.series.0.points', [[strtotime('2026-12-01 09:00:00 UTC'), 30, 60]]);
});

it('validates the query', function () {
    $this->getJson("/api/v1/hosts/{$this->host->id}/metrics")->assertUnprocessable();
    $this->getJson("/api/v1/hosts/{$this->host->id}/metrics?metric=cpu';DROP TABLE metrics")->assertUnprocessable();
    $this->getJson('/api/v1/hosts/999999/metrics?metric=cpu.usage_pct')->assertNotFound();
});
