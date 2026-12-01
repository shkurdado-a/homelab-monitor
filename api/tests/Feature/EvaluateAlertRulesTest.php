<?php

use App\Alerts\AlertManager;
use App\Jobs\EvaluateAlertRules;
use App\Models\Alert;
use App\Models\AlertRule;
use App\Models\Host;
use App\Models\OutboxEvent;
use App\Support\MetricBuffer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    flushTestRedis();
    resetTestClickHouse();
    $this->travelTo('2026-12-01 12:00:20 UTC');
    $this->host = Host::factory()->create(['name' => 'pi']);
});

/**
 * Stores one sample per minute, ending with the last complete minute (11:59).
 *
 * @param  list<float|null>  $values  oldest first; null leaves the minute empty
 */
function minutes(string $metric, array $values, string $target = '', string $host = 'pi'): void
{
    $rows = [];
    $minute = now()->utc()->startOfMinute()->subMinutes(count($values));
    foreach ($values as $value) {
        if ($value !== null) {
            $rows[] = [
                'ts' => $minute->format('Y-m-d H:i:s.v'), 'host' => $host, 'metric' => $metric,
                'target' => $target, 'value' => (float) $value, 'labels' => [],
            ];
        }
        $minute = $minute->addMinute();
    }
    app(MetricBuffer::class)->push($rows);
    flushNow();
}

function evaluate(): void
{
    app()->call([new EvaluateAlertRules, 'handle']);
}

function cpuRule(array $attributes = []): AlertRule
{
    return AlertRule::factory()->create(['metric' => 'cpu.usage_pct', 'operator' => '>', 'threshold' => 90, 'for_sec' => 300, ...$attributes]);
}

it('fires when the condition held for the whole window', function () {
    $rule = cpuRule();
    minutes('cpu.usage_pct', [95, 96, 97, 98, 99.4]);

    evaluate();

    $alert = Alert::query()->sole();
    expect($alert->rule_id)->toBe($rule->id)
        ->and($alert->host_id)->toBe($this->host->id)
        ->and($alert->status)->toBe('firing')
        ->and($alert->value)->toBe(99.4);

    $event = OutboxEvent::query()->sole();
    expect($event->event_type)->toBe('alert.fired')
        ->and($event->payload['rule']['metric'])->toBe('cpu.usage_pct')
        ->and($event->payload['alert']['value'])->toBe(99.4);
});

it('does not fire when one minute in the window was below the threshold', function () {
    cpuRule();
    minutes('cpu.usage_pct', [95, 96, 40, 98, 99]);

    evaluate();

    expect(Alert::query()->count())->toBe(0);
});

it('does not treat missing data as a met condition', function () {
    cpuRule();
    minutes('cpu.usage_pct', [null, null, null, 98, 99]); // 2 of 5 minutes

    evaluate();

    expect(Alert::query()->count())->toBe(0);
});

it('tolerates a single empty minute in a long window', function () {
    cpuRule();
    minutes('cpu.usage_pct', [95, null, 97, 98, 99]); // 4 of 5 minutes

    evaluate();

    expect(Alert::query()->count())->toBe(1);
});

it('fires once while the condition keeps holding', function () {
    cpuRule();
    minutes('cpu.usage_pct', [95, 96, 97, 98, 99]);

    evaluate();
    evaluate();

    expect(Alert::query()->count())->toBe(1)
        ->and(OutboxEvent::query()->count())->toBe(1);
});

it('resolves when the latest minute is back to normal', function () {
    cpuRule();
    minutes('cpu.usage_pct', [95, 96, 97, 98, 99]);
    evaluate();

    $this->travel(1)->minutes();
    minutes('cpu.usage_pct', [12]);
    evaluate();

    expect(Alert::query()->sole()->status)->toBe('resolved')
        ->and(OutboxEvent::query()->orderBy('id')->pluck('event_type')->all())->toBe(['alert.fired', 'alert.resolved']);
});

it('keeps firing while the value is still bad even if the window is incomplete', function () {
    cpuRule();
    minutes('cpu.usage_pct', [95, 96, 97, 98, 99]);
    evaluate();

    // The host missed most of its reports, but the last one is still above the threshold.
    $this->travel(5)->minutes();
    minutes('cpu.usage_pct', [null, null, null, null, 97]);
    evaluate();

    expect(Alert::query()->sole()->status)->toBe('firing');
});

it('evaluates each mount point separately', function () {
    AlertRule::factory()->create(['metric' => 'disk.used_pct', 'operator' => '>=', 'threshold' => 90, 'for_sec' => 120]);
    minutes('disk.used_pct', [93, 93], '/');
    minutes('disk.used_pct', [15, 15], '/boot');
    minutes('disk.used_pct', [91, 92], '/data');

    evaluate();

    expect(Alert::query()->firing()->orderBy('target')->pluck('target')->all())->toBe(['/', '/data']);
});

it('supports "less than" rules', function () {
    AlertRule::factory()->create(['metric' => 'mem.free_mb', 'operator' => '<', 'threshold' => 200, 'for_sec' => 120]);
    minutes('mem.free_mb', [150, 180]);

    evaluate();

    expect(Alert::query()->count())->toBe(1);
});

it('limits a rule to its host', function () {
    $nas = Host::factory()->create(['name' => 'nas']);
    cpuRule(['host_id' => $nas->id, 'for_sec' => 60]);
    minutes('cpu.usage_pct', [99], host: 'pi');
    minutes('cpu.usage_pct', [99], host: 'nas');

    evaluate();

    expect(Alert::query()->sole()->host_id)->toBe($nas->id);
});

it('ignores metrics of hosts that are not registered', function () {
    cpuRule(['for_sec' => 60]);
    minutes('cpu.usage_pct', [99], host: 'ghost');

    evaluate();

    expect(Alert::query()->count())->toBe(0);
});

it('resolves the alerts of a disabled rule', function () {
    $rule = cpuRule(['for_sec' => 60]);
    minutes('cpu.usage_pct', [99]);
    evaluate();

    $rule->update(['enabled' => false]);
    evaluate();

    expect(Alert::query()->sole()->status)->toBe('resolved');
});

it('resolves an alert whose series disappeared while the host is still reporting', function () {
    AlertRule::factory()->create(['metric' => 'disk.used_pct', 'operator' => '>', 'threshold' => 90, 'for_sec' => 60]);
    minutes('disk.used_pct', [95], '/mnt/usb');
    evaluate();

    $this->travel(10)->minutes();
    $this->host->update(['last_seen_at' => now()]);
    evaluate();

    expect(Alert::query()->sole()->status)->toBe('resolved');
});

it('keeps an alert open when the host itself went silent', function () {
    cpuRule(['for_sec' => 60]);
    minutes('cpu.usage_pct', [99]);
    evaluate();

    $this->travel(10)->minutes(); // host.last_seen_at is now 10 minutes old
    evaluate();

    expect(Alert::query()->sole()->status)->toBe('firing');
});

it('changes nothing when ClickHouse is unavailable', function () {
    cpuRule(['for_sec' => 60]);
    minutes('cpu.usage_pct', [99]);
    evaluate();

    Http::fake(['*' => Http::response('down', 503)]);
    evaluate();

    expect(Alert::query()->sole()->status)->toBe('firing');
});

it('silently closes a container restart alert after the quiet period', function () {
    $alert = app(AlertManager::class)->fire(AlertRule::system('container_restarted'), $this->host, 'homeassistant', 3.0);

    $this->travel(9)->minutes();
    evaluate();
    expect($alert->refresh()->status)->toBe('firing');

    $this->travel(2)->minutes();
    evaluate();

    expect($alert->refresh()->status)->toBe('resolved')
        ->and(OutboxEvent::query()->pluck('event_type')->all())->toBe(['container.restarted']);
});
