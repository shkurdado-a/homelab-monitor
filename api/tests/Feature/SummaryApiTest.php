<?php

use App\Alerts\AlertManager;
use App\Models\AlertRule;
use App\Models\Container;
use App\Models\Host;
use App\Models\HostState;
use App\Models\ImageCheck;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    signIn();
    $this->travelTo('2026-12-01 12:00:00 UTC');
});

function hostWithState(string $name, array $state = [], array $host = []): Host
{
    $model = Host::factory()->create(['name' => $name, 'last_seen_at' => now(), ...$host]);
    HostState::query()->create([
        'host_id' => $model->id, 'uptime_sec' => 1000, 'load' => [0.1, 0.1, 0.1], 'disks' => [],
        'pending_updates' => 0, 'reboot_required' => false, 'collected_at' => now(), 'updated_at' => now(), ...$state,
    ]);

    return $model;
}

it('is all zeros for an empty installation', function () {
    $this->getJson('/api/v1/summary')
        ->assertOk()
        ->assertJsonPath('data.hosts.total', 0)
        ->assertJsonPath('data.containers.total', 0)
        ->assertJsonPath('data.alerts.firing', 0)
        ->assertJsonPath('data.attention', []);
});

it('counts hosts, containers, updates and alerts', function () {
    $pi = hostWithState('pi', ['pending_updates' => 12, 'reboot_required' => true]);
    $nas = hostWithState('nas', ['pending_updates' => 3], ['last_seen_at' => now()->subHour()]);
    Container::factory()->for($pi)->create(['name' => 'ha', 'image' => 'ha:stable', 'image_digest' => 'sha256:old']);
    Container::factory()->for($pi)->create(['name' => 'db']);
    Container::factory()->for($pi)->create(['name' => 'backup', 'status' => 'exited', 'exit_code' => 0]);
    Container::factory()->for($pi)->create(['name' => 'z2m', 'status' => 'exited', 'exit_code' => 137, 'finished_at' => now()->subMinutes(5)]);
    Container::factory()->for($pi)->create(['name' => 'gone', 'status' => 'removed']);
    Container::factory()->for($nas)->create(['name' => 'stale']);
    ImageCheck::query()->create(['image' => 'ha:stable', 'remote_digest' => 'sha256:new', 'checked_at' => now()]);
    app(AlertManager::class)->fire(AlertRule::system('host_down'), $nas);
    app(AlertManager::class)->fire(AlertRule::factory()->create(['name' => 'Disk is full', 'metric' => 'disk.used_pct', 'threshold' => 90, 'severity' => 'warning']), $pi, '/', 93.5);

    $this->getJson('/api/v1/summary')
        ->assertOk()
        ->assertJsonPath('data.hosts', ['total' => 2, 'up' => 1, 'down' => ['nas']])
        // A silent host's containers are unknown, not running.
        ->assertJsonPath('data.containers.total', 4)
        ->assertJsonPath('data.containers.running', 2)
        ->assertJsonPath('data.containers.problems', 1)
        ->assertJsonPath('data.containers.by_status.exited', 2)
        ->assertJsonPath('data.package_updates', ['total' => 12, 'hosts' => ['pi']])
        ->assertJsonPath('data.reboot_required', ['pi'])
        ->assertJsonPath('data.image_updates', ['total' => 1, 'containers' => ['ha']])
        ->assertJsonPath('data.alerts.firing', 2)
        ->assertJsonPath('data.alerts.by_severity', ['critical' => 1, 'warning' => 1]);
});

it('lists what needs attention, most severe first', function () {
    $pi = hostWithState('pi', ['pending_updates' => 12, 'reboot_required' => true]);
    $nas = hostWithState('nas', [], ['last_seen_at' => now()->subHours(2)]);
    Container::factory()->for($pi)->create(['name' => 'ha', 'image' => 'ha:stable', 'image_digest' => 'sha256:old']);
    Container::factory()->for($pi)->create(['name' => 'z2m', 'status' => 'exited', 'exit_code' => 137, 'finished_at' => now()->subMinutes(5)]);
    ImageCheck::query()->create(['image' => 'ha:stable', 'remote_digest' => 'sha256:new', 'checked_at' => now()]);
    app(AlertManager::class)->fire(AlertRule::factory()->create(['name' => 'Disk is full', 'metric' => 'disk.used_pct', 'threshold' => 90, 'severity' => 'warning']), $pi, '/', 93.5);
    app(AlertManager::class)->fire(AlertRule::system('host_down'), $nas);

    $attention = $this->getJson('/api/v1/summary')->assertOk()->json('data.attention');

    expect(array_column($attention, 'title'))->toBe([
        'Host offline', 'Disk is full · /', 'z2m has stopped', 'Reboot required', '1 image update available',
    ])
        ->and($attention[0])->toMatchArray(['severity' => 'critical', 'host' => 'nas', 'detail' => 'No reports from the agent for 2 hours'])
        ->and($attention[1])->toMatchArray(['severity' => 'warning', 'detail' => 'disk.used_pct > 90, now 93.5', 'since' => '2026-12-01T12:00:00Z'])
        ->and($attention[2])->toMatchArray(['detail' => 'Exited with code 137 and did not restart', 'since' => '2026-12-01T11:55:00Z'])
        ->and($attention[3])->toMatchArray(['detail' => '12 package updates pending', 'since' => null])
        ->and($attention[4])->toMatchArray(['severity' => 'info', 'detail' => 'ha', 'host' => 'pi']);
});
