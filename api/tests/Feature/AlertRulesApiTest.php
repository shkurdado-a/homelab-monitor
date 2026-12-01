<?php

use App\Alerts\AlertManager;
use App\Models\Alert;
use App\Models\AlertRule;
use App\Models\Host;
use App\Models\OutboxEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(fn () => signIn());

it('lists built-in rules first', function () {
    AlertRule::factory()->create(['name' => 'CPU is high']);

    $this->getJson('/api/v1/alert-rules')
        ->assertOk()
        ->assertJsonCount(3, 'data')
        ->assertJsonPath('data.0.kind', 'host_down')
        ->assertJsonPath('data.0.system', true)
        ->assertJsonPath('data.2.name', 'CPU is high')
        ->assertJsonPath('data.2.system', false);
});

it('creates a metric rule', function () {
    $host = Host::factory()->create();

    $this->postJson('/api/v1/alert-rules', [
        'name' => 'Disk is filling up', 'host_id' => $host->id, 'metric' => 'disk.used_pct',
        'operator' => '>', 'threshold' => 90, 'for_sec' => 300, 'severity' => 'critical',
    ])
        ->assertCreated()
        ->assertJsonPath('data.kind', 'metric')
        ->assertJsonPath('data.threshold', 90)
        ->assertJsonPath('data.enabled', true);

    expect(AlertRule::query()->where('kind', 'metric')->sole()->host_id)->toBe($host->id);
});

it('validates a rule', function (array $override, string $field) {
    $this->postJson('/api/v1/alert-rules', [
        'name' => 'CPU', 'metric' => 'cpu.usage_pct', 'operator' => '>', 'threshold' => 90, ...$override,
    ])->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([
    'unknown operator' => [['operator' => '!='], 'operator'],
    'threshold is not a number' => [['threshold' => 'high'], 'threshold'],
    'unknown host' => [['host_id' => 999999], 'host_id'],
    'unknown severity' => [['severity' => 'fatal'], 'severity'],
    'metric with spaces' => [['metric' => 'cpu usage'], 'metric'],
]);

it('cannot create a second built-in rule through the API', function () {
    $this->postJson('/api/v1/alert-rules', [
        'kind' => 'host_down', 'name' => 'x', 'metric' => 'cpu.usage_pct', 'operator' => '>', 'threshold' => 1,
    ])->assertCreated()->assertJsonPath('data.kind', 'metric');
});

it('updates a metric rule partially', function () {
    $rule = AlertRule::factory()->create(['threshold' => 90]);

    $this->patchJson("/api/v1/alert-rules/{$rule->id}", ['threshold' => 80, 'enabled' => false])
        ->assertOk()
        ->assertJsonPath('data.threshold', 80)
        ->assertJsonPath('data.enabled', false)
        ->assertJsonPath('data.metric', 'cpu.usage_pct');
});

it('lets a built-in rule be disabled but not rewritten', function () {
    $rule = AlertRule::system('host_down');

    $this->patchJson("/api/v1/alert-rules/{$rule->id}", ['enabled' => false, 'metric' => 'cpu.usage_pct', 'name' => 'hacked'])
        ->assertOk();

    $rule->refresh();
    expect($rule->enabled)->toBeFalse()
        ->and($rule->metric)->toBeNull()
        ->and($rule->name)->toBe('Host is down');
});

it('refuses to delete a built-in rule', function () {
    $rule = AlertRule::system('host_down');

    $this->deleteJson("/api/v1/alert-rules/{$rule->id}")->assertConflict();

    expect($rule->fresh())->not->toBeNull();
});

it('announces the end of firing alerts when their rule is deleted', function () {
    $rule = AlertRule::factory()->create();
    app(AlertManager::class)->fire($rule, Host::factory()->create(), '', 95.0);

    $this->deleteJson("/api/v1/alert-rules/{$rule->id}")->assertNoContent();

    expect(AlertRule::query()->whereKey($rule->id)->exists())->toBeFalse()
        ->and(Alert::query()->count())->toBe(0)
        ->and(OutboxEvent::query()->orderBy('id')->pluck('event_type')->all())->toBe(['alert.fired', 'alert.resolved']);
});

it('lists alerts, newest first, with a status filter', function () {
    $manager = app(AlertManager::class);
    $host = Host::factory()->create(['name' => 'pi']);
    $old = $manager->fire(AlertRule::system('host_down'), $host)->load(['rule', 'host']);
    $this->travel(1)->minutes();
    $manager->resolve($old);
    $manager->fire(AlertRule::factory()->create(['severity' => 'warning']), $host, '/', 93.0);

    $this->getJson('/api/v1/alerts')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.status', 'firing')
        ->assertJsonPath('data.0.severity', 'warning')
        ->assertJsonPath('data.0.target', '/')
        ->assertJsonPath('data.0.host.name', 'pi')
        ->assertJsonPath('data.1.kind', 'host_down');

    $this->getJson('/api/v1/alerts?status=firing')->assertOk()->assertJsonCount(1, 'data');
});
