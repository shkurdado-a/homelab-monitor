<?php

namespace App\Jobs;

use App\Alerts\AlertManager;
use App\Models\Alert;
use App\Models\AlertRule;
use App\Models\Host;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * "Is the host itself alive?" Fires host.down for hosts that stopped
 * reporting and host.up when they come back.
 *
 * It reads only hosts.last_seen_at in PostgreSQL, so it keeps working when
 * ClickHouse is down.
 */
class CheckHostsDown implements ShouldQueue
{
    use Queueable;

    public function handle(AlertManager $alerts): void
    {
        $rule = AlertRule::system(AlertRule::KIND_HOST_DOWN);
        $deadline = now()->subSeconds(config()->integer('monitor.host_down_after_sec'));

        if ($rule->enabled) {
            // Hosts that never reported are "pending", not "down".
            Host::query()
                ->where('last_seen_at', '<', $deadline)
                ->whereNotIn('id', Alert::query()->firing()->where('rule_id', $rule->id)->select('host_id'))
                ->each(fn (Host $host) => $alerts->fire($rule, $host));
        }

        // Recovery is checked even when the rule is disabled, otherwise
        // disabling it would leave its alerts firing forever.
        Alert::query()
            ->firing()
            ->where('rule_id', $rule->id)
            ->whereHas('host', fn ($query) => $query->where('last_seen_at', '>=', $deadline))
            ->with(['rule', 'host'])
            ->each(fn (Alert $alert) => $alerts->resolve($alert));
    }
}
