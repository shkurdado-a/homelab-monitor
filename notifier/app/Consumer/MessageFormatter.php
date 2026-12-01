<?php

namespace App\Consumer;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterval;

/**
 * Turns an event into the text a human reads on a phone: what happened,
 * where, how bad, since when.
 */
class MessageFormatter
{
    /** @param  array<string, mixed>  $event */
    public function format(array $event): string
    {
        $type = (string) ($event['event_type'] ?? '');
        $host = $this->e((string) data_get($event, 'host.name', 'unknown host'));
        $target = (string) data_get($event, 'alert.target', '');
        $at = $this->time(data_get($event, 'occurred_at'));

        return match ($type) {
            'host.down' => "🔴 <b>Host down: {$host}</b>\nNo reports since {$this->time(data_get($event, 'alert.started_at'))}, detected {$at}.",

            'host.up' => "🟢 <b>Host is back: {$host}</b>\nReporting again since {$at}{$this->duration($event, ', was down for ')}.",

            'container.restarted' => "🔁 <b>Container restarted: {$this->e($target)}</b>\nHost {$host}, {$this->number(data_get($event, 'alert.value'))} restarts in total. {$at}.",

            'alert.fired' => sprintf(
                "%s <b>%s</b>\nHost %s%s\n%s, now %s. %s.",
                $this->icon((string) ($event['severity'] ?? '')),
                $this->e((string) data_get($event, 'rule.name', 'Alert')),
                $host,
                $target === '' ? '' : ' · '.$this->e($target),
                $this->condition($event),
                $this->number(data_get($event, 'alert.value')),
                $at,
            ),

            'alert.resolved' => sprintf(
                "✅ <b>Resolved: %s</b>\nHost %s%s\nBack to normal at %s%s.",
                $this->e((string) data_get($event, 'rule.name', 'Alert')),
                $host,
                $target === '' ? '' : ' · '.$this->e($target),
                $at,
                $this->duration($event, ', lasted '),
            ),

            // An event type added to the monitor before this service learnt
            // about it must still reach a human.
            default => "ℹ️ <b>{$this->e($type)}</b>\nHost {$host}. {$at}.",
        };
    }

    /** @param  array<string, mixed>  $event */
    private function condition(array $event): string
    {
        $forSec = (int) data_get($event, 'rule.for_sec', 0);

        return $this->e(sprintf(
            '%s %s %s%s',
            data_get($event, 'rule.metric'),
            data_get($event, 'rule.operator'),
            $this->number(data_get($event, 'rule.threshold')),
            $forSec > 0 ? ' for '.CarbonInterval::seconds($forSec)->cascade()->forHumans(short: true) : '',
        ));
    }

    /** @param  array<string, mixed>  $event */
    private function duration(array $event, string $prefix): string
    {
        $started = data_get($event, 'alert.started_at');
        $resolved = data_get($event, 'alert.resolved_at');
        if (! is_string($started) || ! is_string($resolved)) {
            return '';
        }

        $seconds = (int) CarbonImmutable::parse($started)->diffInSeconds(CarbonImmutable::parse($resolved));

        return $prefix.CarbonInterval::seconds(max($seconds, 1))->cascade()->forHumans(short: true, parts: 2);
    }

    private function icon(string $severity): string
    {
        return match ($severity) {
            'critical' => '🔴',
            'warning' => '🟠',
            default => '🔵',
        };
    }

    private function time(mixed $value): string
    {
        return is_string($value) ? CarbonImmutable::parse($value)->utc()->format('M j, H:i').' UTC' : 'unknown time';
    }

    private function number(mixed $value): string
    {
        return is_numeric($value) ? rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.') : '?';
    }

    /** Host and container names come from other machines; never trust them as markup. */
    private function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
