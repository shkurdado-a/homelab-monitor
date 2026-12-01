<?php

use App\ClickHouse\Client;
use App\Jobs\FlushMetrics;
use App\Models\User;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

// Feature tests boot the Laravel application; unit tests stay plain PHPUnit
// test cases and must not need the framework.
pest()->extend(TestCase::class)->in('Feature');

/** Logs in as a dashboard user for the rest of the test. */
function signIn(): User
{
    $user = User::factory()->create();
    test()->actingAs($user);

    return $user;
}

/**
 * A report as the agent sends it; nested keys can be replaced with dot notation.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function agentReport(array $overrides = []): array
{
    $report = [
        'collected_at' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
        'metrics' => [
            ['name' => 'cpu.usage_pct', 'value' => 31.0],
            ['name' => 'cpu.temp_c', 'value' => 61.0],
            ['name' => 'mem.used_pct', 'value' => 64.0],
            ['name' => 'disk.used_pct', 'value' => 72.0, 'labels' => ['mount' => '/']],
            ['name' => 'container.cpu_pct', 'value' => 6.8, 'labels' => ['container' => 'homeassistant', 'project' => 'smarthome']],
            ['name' => 'container.mem_mb', 'value' => 820, 'labels' => ['container' => 'homeassistant', 'project' => 'smarthome']],
        ],
        'state' => [
            'os' => 'Raspberry Pi OS (Debian 12) arm64',
            'uptime_sec' => 777600,
            'load' => [1.24, 0.98, 0.87],
            'pending_updates' => 12,
            'reboot_required' => true,
            'containers' => [
                agentContainer('aaa111', 'homeassistant', ['project' => 'smarthome', 'service' => 'homeassistant']),
                agentContainer('bbb222', 'backup', ['status' => 'exited', 'image_digest' => null]),
            ],
        ],
    ];

    foreach ($overrides as $key => $value) {
        data_set($report, $key, $value);
    }

    return $report;
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function agentContainer(string $id, string $name, array $overrides = []): array
{
    return [
        'id' => $id,
        'name' => $name,
        'project' => null,
        'service' => null,
        'image' => "example/{$name}:stable",
        'image_digest' => 'sha256:'.str_repeat('a', 64),
        'status' => 'running',
        'restarts' => 0,
        'started_at' => '2026-11-12T08:00:00Z',
        'finished_at' => null,
        'exit_code' => null,
        ...$overrides,
    ];
}

/** Empties the Redis database reserved for tests (see phpunit.xml). */
function flushTestRedis(): void
{
    if ((int) config('database.redis.default.database') !== 15) {
        throw new RuntimeException('Refusing to flush a Redis database that is not the test one.');
    }

    Redis::connection()->flushdb();
}

/** Creates the ClickHouse test schema once per run and empties it before each test. */
function resetTestClickHouse(): void
{
    static $migrated = false;

    if (config('clickhouse.database') !== 'monitor_test') {
        throw new RuntimeException('Refusing to truncate a ClickHouse database that is not the test one.');
    }

    restoreRealHttp();

    if (! $migrated) {
        Artisan::call('clickhouse:migrate');
        $migrated = true;
    }

    $clickhouse = app(Client::class);
    $clickhouse->statement('TRUNCATE TABLE metrics');
    $clickhouse->statement('TRUNCATE TABLE metrics_1m');
}

/** Undoes Http::fake() within a test. */
function restoreRealHttp(): void
{
    Http::swap(new Factory);
}

/** Runs the flush job in the test process and returns the number of rows written. */
function flushNow(): int
{
    return app()->call([new FlushMetrics, 'handle']);
}
