<?php

use App\Models\Alert;
use App\Models\AlertRule;
use App\Models\Host;
use App\Models\OutboxEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    flushTestRedis();
    $this->token = Host::generateToken();
    $this->host = Host::factory()->withToken($this->token)->create(['name' => 'pi']);
});

function reportRestarts(int $restarts): void
{
    test()->withToken(test()->token)
        ->postJson('/api/v1/ingest', agentReport(['state.containers.0.restarts' => $restarts]))
        ->assertAccepted();
}

it('fires when the restart counter grew since the previous report', function () {
    reportRestarts(0);
    reportRestarts(2);

    $alert = Alert::query()->sole();
    expect($alert->target)->toBe('homeassistant')
        ->and($alert->value)->toBe(2.0)
        ->and($alert->rule->kind)->toBe('container_restarted');

    $event = OutboxEvent::query()->sole();
    expect($event->event_type)->toBe('container.restarted')
        ->and($event->payload['severity'])->toBe('warning');
});

it('does not fire for a container seen for the first time, whatever its counter', function () {
    reportRestarts(7);

    expect(Alert::query()->count())->toBe(0);
});

it('does not fire when the counter is unchanged', function () {
    reportRestarts(3);
    reportRestarts(3);

    expect(Alert::query()->count())->toBe(0);
});

it('sends one notification for a container stuck in a restart loop', function () {
    reportRestarts(0);
    reportRestarts(1);
    reportRestarts(2);
    reportRestarts(3);

    expect(Alert::query()->count())->toBe(1)
        ->and(OutboxEvent::query()->count())->toBe(1);
});

it('does not fire when the rule is disabled', function () {
    AlertRule::system('container_restarted')->update(['enabled' => false]);

    reportRestarts(0);
    reportRestarts(1);

    expect(Alert::query()->count())->toBe(0);
});
