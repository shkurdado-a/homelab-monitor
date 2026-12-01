<?php

use Illuminate\Support\Str;
use Tests\TestCase;

pest()->extend(TestCase::class)->in('Feature');

/**
 * An event as the monitor's outbox publishes it.
 *
 * @param  array<string, mixed>  $overrides  dot notation
 * @return array<string, mixed>
 */
function monitorEvent(string $type = 'host.down', array $overrides = []): array
{
    $event = [
        'event_id' => (string) Str::uuid7(),
        'event_type' => $type,
        'occurred_at' => '2026-12-01T09:06:00Z',
        'severity' => 'critical',
        'host' => ['id' => 1, 'name' => 'pi'],
        'rule' => [
            'id' => 1, 'name' => 'Host is down', 'kind' => 'host_down',
            'metric' => null, 'operator' => null, 'threshold' => null, 'for_sec' => 0,
        ],
        'alert' => [
            'id' => 7, 'target' => '', 'value' => null,
            'started_at' => '2026-12-01T09:06:00Z', 'resolved_at' => null,
        ],
    ];

    foreach ($overrides as $key => $value) {
        data_set($event, $key, $value);
    }

    return $event;
}
