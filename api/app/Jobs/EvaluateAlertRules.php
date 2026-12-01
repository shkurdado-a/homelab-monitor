<?php

namespace App\Jobs;

use App\Alerts\AlertManager;
use App\ClickHouse\ClickHouseException;
use App\ClickHouse\MetricsRepository;
use App\Models\Alert;
use App\Models\AlertRule;
use App\Models\Host;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Evaluates metric rules ("disk.used_pct > 90 for 5 minutes") against the
 * per-minute aggregates in ClickHouse.
 */
class EvaluateAlertRules implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 120;

    public int $tries = 1;

    public function handle(AlertManager $alerts, MetricsRepository $metrics): void
    {
        $this->closeQuietContainerRestarts($alerts);

        // Whole minutes only: the current minute is still being filled and
        // its average would jump around.
        $to = CarbonImmutable::now()->startOfMinute();

        AlertRule::query()->where('kind', AlertRule::KIND_METRIC)->orderBy('id')->each(
            function (AlertRule $rule) use ($alerts, $metrics, $to): void {
                try {
                    $this->evaluate($rule, $alerts, $metrics, $to);
                } catch (ClickHouseException $e) {
                    // No data is not a verdict. Without ClickHouse nothing
                    // fires and nothing resolves; alerts keep their state.
                    Log::warning('Alert rule skipped: ClickHouse is unavailable', ['rule_id' => $rule->id, 'error' => $e->getMessage()]);
                }
            }
        );
    }

    private function evaluate(AlertRule $rule, AlertManager $alerts, MetricsRepository $metrics, CarbonImmutable $to): void
    {
        $firing = Alert::query()->firing()->where('rule_id', $rule->id)->with(['rule', 'host'])->get();

        if (! $rule->enabled) {
            // A disabled rule must not leave alerts firing forever.
            $firing->each(fn (Alert $alert) => $alerts->resolve($alert));

            return;
        }

        $windowMinutes = max(1, (int) ceil($rule->for_sec / 60));
        // One lost report (the agent sends two a minute) may leave a minute
        // empty; it must not prevent an alert that is otherwise obvious.
        $requiredMinutes = max(1, (int) ceil($windowMinutes * 0.8));

        $hosts = Host::query()
            ->when($rule->host_id !== null, fn ($query) => $query->whereKey($rule->host_id))
            ->get()
            ->keyBy('name');

        $stats = [];
        foreach ($metrics->windowStats((string) $rule->metric, $to->subMinutes($windowMinutes), $to, $rule->host?->name) as $row) {
            $host = $hosts->get($row['host']);
            if ($host !== null) {
                $stats["{$host->id}|{$row['target']}"] = [$host, $row];
            }
        }

        $holding = [];
        foreach ($stats as $key => [$host, $row]) {
            // "Held for the whole window": for ">" even the lowest minute is
            // above the threshold; for "<" even the highest is below it.
            // Missing minutes never count as "condition met".
            $extreme = in_array($rule->operator, ['>', '>='], true) ? $row['min'] : $row['max'];

            if ($row['minutes'] >= $requiredMinutes && $this->compare($extreme, $rule)) {
                $holding[$key] = true;
                $alerts->fire($rule, $host, $row['target'], round($row['last'], 2));
            }
        }

        foreach ($firing as $alert) {
            $key = "{$alert->host_id}|{$alert->target}";
            if (isset($holding[$key])) {
                continue;
            }

            if (! isset($stats[$key])) {
                // The series went silent. If the host itself is down, we do
                // not know, so the alert stays. If the host reports but this
                // mount or container is gone, the alert has lost its subject.
                if ($alert->host->status() === 'up') {
                    $alerts->resolve($alert);
                }

                continue;
            }

            // Resolve only when the latest minute is back to normal. A value
            // that is still bad, in a window that is merely incomplete, keeps
            // the alert open instead of flapping.
            if (! $this->compare($stats[$key][1]['last'], $rule)) {
                $alerts->resolve($alert);
            }
        }
    }

    private function compare(float $value, AlertRule $rule): bool
    {
        $threshold = (float) $rule->threshold;

        return match ($rule->operator) {
            '>' => $value > $threshold,
            '>=' => $value >= $threshold,
            '<' => $value < $threshold,
            '<=' => $value <= $threshold,
            default => false,
        };
    }

    /**
     * "Container restarted" is an event, not a condition: there is no moment
     * when it becomes false. It is closed after a quiet period, silently,
     * which also re-arms it for the next restart.
     */
    private function closeQuietContainerRestarts(AlertManager $alerts): void
    {
        $rule = AlertRule::system(AlertRule::KIND_CONTAINER_RESTARTED);

        Alert::query()
            ->firing()
            ->where('rule_id', $rule->id)
            ->where('started_at', '<', now()->subSeconds(config()->integer('monitor.container_restart_quiet_sec')))
            ->with(['rule', 'host'])
            ->each(fn (Alert $alert) => $alerts->resolve($alert, announce: false));
    }
}
