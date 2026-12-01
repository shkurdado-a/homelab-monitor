<?php

use App\Alerts\AlertManager;
use App\Jobs\CheckHostsDown;
use App\Models\Alert;
use App\Models\AlertRule;
use App\Models\Host;
use App\Models\OutboxEvent;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

function checkHosts(): void
{
    dispatch_sync(new CheckHostsDown);
}

it('fires host.down together with an outbox event when a host goes silent', function () {
    $host = Host::factory()->create(['name' => 'pi', 'last_seen_at' => now()->subMinutes(3)]);
    Host::factory()->create(['last_seen_at' => now()->subSeconds(30)]);

    checkHosts();

    $alert = Alert::query()->sole();
    expect($alert->host_id)->toBe($host->id)
        ->and($alert->status)->toBe('firing')
        ->and($alert->target)->toBe('');

    $event = OutboxEvent::query()->sole();
    expect($event->event_type)->toBe('host.down')
        ->and($event->published_at)->toBeNull()
        ->and($event->attempts)->toBe(0)
        // Consumers deduplicate on this id, so it must equal the row id.
        ->and($event->payload['event_id'])->toBe($event->id)
        ->and($event->payload['host'])->toBe(['id' => $host->id, 'name' => 'pi'])
        ->and($event->payload['severity'])->toBe('critical')
        ->and($event->payload['alert']['id'])->toBe($alert->id);
});

it('does not fire again while the alert is still firing', function () {
    Host::factory()->create(['last_seen_at' => now()->subMinutes(3)]);

    checkHosts();
    checkHosts();
    checkHosts();

    expect(Alert::query()->count())->toBe(1)
        ->and(OutboxEvent::query()->count())->toBe(1);
});

it('resolves the alert and emits host.up when the host reports again', function () {
    $host = Host::factory()->create(['last_seen_at' => now()->subMinutes(3)]);
    checkHosts();

    $host->update(['last_seen_at' => now()]);
    checkHosts();
    checkHosts();

    $alert = Alert::query()->sole();
    expect($alert->status)->toBe('resolved')
        ->and($alert->resolved_at)->not->toBeNull()
        ->and(OutboxEvent::query()->orderBy('created_at')->orderBy('id')->pluck('event_type')->all())
        ->toBe(['host.down', 'host.up']);
});

it('fires a new alert when the host goes down a second time', function () {
    $host = Host::factory()->create(['last_seen_at' => now()->subMinutes(3)]);
    checkHosts();
    $host->update(['last_seen_at' => now()]);
    checkHosts();

    $host->update(['last_seen_at' => now()->subMinutes(5)]);
    checkHosts();

    expect(Alert::query()->count())->toBe(2)
        ->and(Alert::query()->firing()->count())->toBe(1)
        ->and(OutboxEvent::query()->count())->toBe(3);
});

it('ignores hosts that have never reported', function () {
    Host::factory()->neverSeen()->create();

    checkHosts();

    expect(Alert::query()->count())->toBe(0);
});

it('does not fire when the rule is disabled but still resolves old alerts', function () {
    $host = Host::factory()->create(['last_seen_at' => now()->subMinutes(3)]);
    checkHosts();
    AlertRule::system('host_down')->update(['enabled' => false]);

    $other = Host::factory()->create(['last_seen_at' => now()->subMinutes(3)]);
    $host->update(['last_seen_at' => now()]);
    checkHosts();

    expect(Alert::query()->where('host_id', $other->id)->exists())->toBeFalse()
        ->and(Alert::query()->where('host_id', $host->id)->sole()->status)->toBe('resolved');
});

it('creates no alert when the outbox insert fails', function () {
    Host::factory()->create(['last_seen_at' => now()->subMinutes(3)]);
    OutboxEvent::creating(fn () => throw new RuntimeException('disk full'));

    expect(fn () => checkHosts())->toThrow(RuntimeException::class, 'disk full');

    // The whole point of the outbox: either both rows exist or neither.
    expect(Alert::query()->count())->toBe(0)
        ->and(OutboxEvent::query()->count())->toBe(0);

    OutboxEvent::flushEventListeners();
});

it('lets only one of two racing evaluators create the alert', function () {
    $host = Host::factory()->create();
    $rule = AlertRule::system('host_down');
    $manager = app(AlertManager::class);

    // Both evaluators have already decided "no firing alert exists".
    $first = $manager->fire($rule, $host);
    $second = $manager->fire($rule, $host);

    expect($first)->not->toBeNull()
        ->and($second)->toBeNull()
        ->and(OutboxEvent::query()->count())->toBe(1);
});

it('emits a single event when an alert is resolved twice', function () {
    $host = Host::factory()->create();
    $manager = app(AlertManager::class);
    $alert = $manager->fire(AlertRule::system('host_down'), $host)->load(['rule', 'host']);

    expect($manager->resolve($alert))->toBeTrue()
        ->and($manager->resolve($alert))->toBeFalse()
        ->and(OutboxEvent::query()->where('event_type', 'host.up')->count())->toBe(1);
});

it('keeps separate firing alerts per target and rejects a duplicate at the database level', function () {
    $host = Host::factory()->create();
    $rule = AlertRule::factory()->create(['metric' => 'disk.used_pct']);
    $manager = app(AlertManager::class);

    expect($manager->fire($rule, $host, '/'))->not->toBeNull()
        ->and($manager->fire($rule, $host, '/boot'))->not->toBeNull()
        ->and($manager->fire($rule, $host, '/'))->toBeNull();

    // The index itself, bypassing ON CONFLICT.
    expect(fn () => DB::table('alerts')->insert([
        'rule_id' => $rule->id, 'host_id' => $host->id, 'target' => '/',
        'status' => 'firing', 'started_at' => now(),
    ]))->toThrow(UniqueConstraintViolationException::class);
});
