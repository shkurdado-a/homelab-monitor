<?php

use App\Models\Container;
use App\Models\Host;
use App\Support\MetricBuffer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Redis;

uses(RefreshDatabase::class);

beforeEach(function () {
    flushTestRedis();
    $this->token = Host::generateToken();
    $this->host = Host::factory()->withToken($this->token)->neverSeen()->create(['name' => 'pi', 'os' => null]);
});

function ingest(array $report, ?string $token = null)
{
    return test()->withToken($token ?? test()->token)->postJson('/api/v1/ingest', $report);
}

it('rejects a request without a token', function () {
    $this->postJson('/api/v1/ingest', agentReport())->assertUnauthorized();
});

it('rejects an unknown token', function () {
    ingest(agentReport(), 'hm_not-a-real-token')->assertUnauthorized();

    expect($this->host->refresh()->last_seen_at)->toBeNull();
});

it('rejects a body that is not valid JSON', function () {
    $this->call(
        'POST', '/api/v1/ingest',
        server: ['HTTP_AUTHORIZATION' => "Bearer {$this->token}", 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
        content: '{"collected_at": "2026-11-21T10:00:00Z", "metrics": [',
    )->assertUnprocessable();
});

it('rejects a report that does not match the schema', function (string $key, mixed $value) {
    ingest(agentReport([$key => $value]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors($key);

    expect($this->host->refresh()->last_seen_at)->toBeNull()
        ->and(app(MetricBuffer::class)->length())->toBe(0);
})->with([
    'metric value is not a number' => ['metrics.0.value', 'high'],
    'metric name has spaces' => ['metrics.0.name', 'cpu usage'],
    'load has two numbers' => ['state.load', [1.0, 2.0]],
    'unknown container status' => ['state.containers.0.status', 'vanished'],
    'duplicate container id' => ['state.containers.1.id', 'aaa111'],
    'clock is a month behind' => ['collected_at', '2020-01-01T00:00:00Z'],
]);

it('accepts a valid report and stores the current state', function () {
    $this->freezeSecond();

    ingest(agentReport())->assertAccepted();

    $host = $this->host->refresh();
    expect($host->os)->toBe('Raspberry Pi OS (Debian 12) arm64')
        ->and($host->last_seen_at->equalTo(now()))->toBeTrue();

    $state = $host->state;
    expect($state->uptime_sec)->toBe(777600)
        ->and($state->load)->toBe([1.24, 0.98, 0.87])
        ->and($state->cpu_pct)->toBe(31.0)
        ->and($state->mem_pct)->toBe(64.0)
        ->and($state->cpu_temp_c)->toBe(61.0)
        ->and($state->disks)->toBe([['mount' => '/', 'used_pct' => 72]])
        ->and($state->pending_updates)->toBe(12)
        ->and($state->reboot_required)->toBeTrue();

    $ha = $host->containers()->where('name', 'homeassistant')->sole();
    expect($ha->docker_id)->toBe('aaa111')
        ->and($ha->project)->toBe('smarthome')
        ->and($ha->status)->toBe('running')
        ->and($ha->cpu_pct)->toBe(6.8)
        ->and($ha->mem_mb)->toBe(820.0)
        ->and($ha->started_at->toIso8601ZuluString())->toBe('2026-11-12T08:00:00Z');

    $backup = $host->containers()->where('name', 'backup')->sole();
    expect($backup->status)->toBe('exited')
        ->and($backup->project)->toBeNull()
        ->and($backup->image_digest)->toBeNull()
        ->and($backup->cpu_pct)->toBeNull();
});

it('uses server time for last_seen_at, not the agent clock', function () {
    $this->freezeSecond();

    ingest(agentReport(['collected_at' => now()->subMinutes(40)->toIso8601ZuluString()]))->assertAccepted();

    expect($this->host->refresh()->last_seen_at->equalTo(now()))->toBeTrue()
        ->and($this->host->state->collected_at->equalTo(now()->subMinutes(40)))->toBeTrue();
});

it('queues every metric for ClickHouse with the agent timestamp', function () {
    $this->travelTo('2026-11-21 10:00:30 UTC');

    ingest(agentReport(['collected_at' => '2026-11-21T10:00:00Z']))->assertAccepted();

    $rows = array_map(
        fn (string $row) => json_decode($row, true),
        Redis::connection()->lrange('metrics:buffer', 0, -1),
    );

    expect($rows)->toHaveCount(6)
        ->and($rows[0])->toBe([
            'ts' => '2026-11-21 10:00:00.000',
            'host' => 'pi',
            'metric' => 'cpu.usage_pct',
            'target' => '',
            'value' => 31.0,
            'labels' => [],
        ])
        ->and($rows[3]['target'])->toBe('/')
        ->and($rows[4]['target'])->toBe('homeassistant')
        ->and($rows[4]['labels'])->toBe(['container' => 'homeassistant', 'project' => 'smarthome']);

    // An empty label set must reach ClickHouse as a JSON object.
    expect(Redis::connection()->lindex('metrics:buffer', 0))->toContain('"labels":{}');
});

it('leaves the same state behind when a report is delivered twice', function () {
    $report = agentReport();

    ingest($report)->assertAccepted();
    ingest($report)->assertAccepted();

    expect(Container::query()->count())->toBe(2)
        ->and($this->host->state()->count())->toBe(1);
});

it('marks a container missing from the next report as removed', function () {
    ingest(agentReport())->assertAccepted();

    ingest(agentReport(['state.containers' => [agentContainer('aaa111', 'homeassistant')]]))->assertAccepted();

    $backup = Container::query()->where('docker_id', 'bbb222')->sole();
    expect($backup->status)->toBe('removed')
        ->and($backup->removed_at)->not->toBeNull()
        ->and(Container::query()->where('docker_id', 'aaa111')->sole()->status)->toBe('running');
});

it('brings a removed container back when it is reported again', function () {
    ingest(agentReport())->assertAccepted();
    ingest(agentReport(['state.containers' => []]))->assertAccepted();
    expect(Container::query()->present()->count())->toBe(0);

    ingest(agentReport())->assertAccepted();

    expect(Container::query()->present()->count())->toBe(2)
        ->and(Container::query()->whereNotNull('removed_at')->count())->toBe(0);
});

it('keeps containers untouched when Docker was unreachable on the host', function () {
    ingest(agentReport())->assertAccepted();

    $withoutDocker = agentReport();
    unset($withoutDocker['state']['containers']);
    ingest($withoutDocker)->assertAccepted();

    expect(Container::query()->present()->count())->toBe(2);
});

it('does not touch containers of another host', function () {
    $other = Container::factory()->create();

    ingest(agentReport())->assertAccepted();

    expect($other->refresh()->status)->toBe('running');
});

it('accepts unknown pending updates', function () {
    ingest(agentReport(['state.pending_updates' => null]))->assertAccepted();

    expect($this->host->state->pending_updates)->toBeNull();
});

it('limits the number of reports per host, not per address', function () {
    config(['monitor.ingest.rate_limit_per_minute' => 2]);
    $otherToken = Host::generateToken();
    Host::factory()->withToken($otherToken)->create();

    ingest(agentReport())->assertAccepted();
    ingest(agentReport())->assertAccepted();
    ingest(agentReport())->assertTooManyRequests()->assertHeader('Retry-After');

    ingest(agentReport(), $otherToken)->assertAccepted();
});
