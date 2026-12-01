<?php

use App\Consumer\MessageFormatter;

function fmt(array $event): string
{
    return (new MessageFormatter)->format($event);
}

function ruleEvent(string $type, array $alert = []): array
{
    return [
        'event_type' => $type,
        'occurred_at' => '2026-12-01T09:20:00Z',
        'severity' => 'warning',
        'host' => ['id' => 1, 'name' => 'pi'],
        'rule' => ['name' => 'Disk is filling up', 'metric' => 'disk.used_pct', 'operator' => '>', 'threshold' => 90.0, 'for_sec' => 300],
        'alert' => ['target' => '/', 'value' => 93.456, 'started_at' => '2026-12-01T09:20:00Z', 'resolved_at' => null, ...$alert],
    ];
}

it('describes a host going down', function () {
    expect(fmt([
        'event_type' => 'host.down', 'occurred_at' => '2026-12-01T09:06:00Z',
        'host' => ['name' => 'pi'], 'alert' => ['started_at' => '2026-12-01T09:06:00Z'],
    ]))->toBe("🔴 <b>Host down: pi</b>\nNo reports since Dec 1, 09:06 UTC, detected Dec 1, 09:06 UTC.");
});

it('says how long a host was down when it returns', function () {
    expect(fmt([
        'event_type' => 'host.up', 'occurred_at' => '2026-12-01T09:20:30Z', 'host' => ['name' => 'pi'],
        'alert' => ['started_at' => '2026-12-01T09:06:00Z', 'resolved_at' => '2026-12-01T09:20:30Z'],
    ]))->toBe("🟢 <b>Host is back: pi</b>\nReporting again since Dec 1, 09:20 UTC, was down for 14m 30s.");
});

it('describes a fired metric alert with its condition, target and value', function () {
    expect(fmt(ruleEvent('alert.fired')))
        ->toBe("🟠 <b>Disk is filling up</b>\nHost pi · /\ndisk.used_pct &gt; 90 for 5m, now 93.46. Dec 1, 09:20 UTC.");
});

it('describes a resolved alert with its duration', function () {
    $event = ruleEvent('alert.resolved', ['resolved_at' => '2026-12-01T11:25:00Z']);
    $event['occurred_at'] = '2026-12-01T11:25:00Z';

    expect(fmt($event))
        ->toBe("✅ <b>Resolved: Disk is filling up</b>\nHost pi · /\nBack to normal at Dec 1, 11:25 UTC, lasted 2h 5m.");
});

it('describes a container restart', function () {
    expect(fmt([
        'event_type' => 'container.restarted', 'occurred_at' => '2026-12-01T09:20:00Z',
        'host' => ['name' => 'pi'], 'alert' => ['target' => 'homeassistant', 'value' => 4],
    ]))->toBe("🔁 <b>Container restarted: homeassistant</b>\nHost pi, 4 restarts in total. Dec 1, 09:20 UTC.");
});

it('escapes names that come from other machines', function () {
    $text = fmt([
        'event_type' => 'host.down', 'occurred_at' => '2026-12-01T09:06:00Z',
        'host' => ['name' => '<script>pi</script>'], 'alert' => ['started_at' => '2026-12-01T09:06:00Z'],
    ]);

    expect($text)->toContain('&lt;script&gt;pi&lt;/script&gt;')->not->toContain('<script>');
});

it('still produces a message for an event type it does not know', function () {
    expect(fmt(['event_type' => 'disk.smart_failed', 'occurred_at' => '2026-12-01T09:06:00Z', 'host' => ['name' => 'pi']]))
        ->toBe("ℹ️ <b>disk.smart_failed</b>\nHost pi. Dec 1, 09:06 UTC.");
});
