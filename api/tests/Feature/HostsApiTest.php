<?php

use App\Models\Container;
use App\Models\Host;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(fn () => signIn());

it('lists hosts with their state and present containers', function () {
    flushTestRedis();
    $token = Host::generateToken();
    $host = Host::factory()->withToken($token)->create(['name' => 'pi']);
    $this->withToken($token)->postJson('/api/v1/ingest', agentReport())->assertAccepted();
    Container::factory()->for($host)->create(['name' => 'old', 'status' => 'removed', 'removed_at' => now()]);

    $this->getJson('/api/v1/hosts')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.name', 'pi')
        ->assertJsonPath('data.0.status', 'up')
        ->assertJsonPath('data.0.state.cpu_pct', 31)
        ->assertJsonPath('data.0.state.disks.0.mount', '/')
        ->assertJsonPath('data.0.state.reboot_required', true)
        ->assertJsonCount(2, 'data.0.containers')
        ->assertJsonPath('data.0.containers.0.name', 'backup')
        ->assertJsonPath('data.0.containers.1.name', 'homeassistant')
        ->assertJsonPath('data.0.containers.1.project', 'smarthome')
        ->assertJsonMissingPath('data.0.token_hash');
});

it('reports host status from the time of the last report', function () {
    Host::factory()->create(['name' => 'a-fresh', 'last_seen_at' => now()->subSeconds(90)]);
    Host::factory()->create(['name' => 'b-silent', 'last_seen_at' => now()->subSeconds(150)]);
    Host::factory()->neverSeen()->create(['name' => 'c-new']);

    $this->getJson('/api/v1/hosts')
        ->assertOk()
        ->assertJsonPath('data.0.status', 'up')
        ->assertJsonPath('data.1.status', 'down')
        ->assertJsonPath('data.2.status', 'pending')
        ->assertJsonPath('data.2.state', null);
});

it('shows a single host', function () {
    $host = Host::factory()->create(['name' => 'pi']);

    $this->getJson("/api/v1/hosts/{$host->id}")->assertOk()->assertJsonPath('data.name', 'pi');
    $this->getJson('/api/v1/hosts/999999')->assertNotFound();
});
