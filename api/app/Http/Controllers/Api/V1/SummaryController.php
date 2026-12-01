<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Alert;
use App\Models\AlertRule;
use App\Models\Container;
use App\Models\Host;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Everything the dashboard's top rows show, in one request: the numbers for
 * the KPI tiles and the "Needs attention" list.
 */
class SummaryController extends Controller
{
    private const array SEVERITY_ORDER = ['critical' => 0, 'warning' => 1, 'info' => 2];

    public function __invoke(): JsonResponse
    {
        $hosts = Host::query()
            ->with(['state', 'containers' => fn ($query) => $query->select('containers.*')->withRemoteDigest()->present()->orderBy('name')])
            ->orderBy('name')
            ->get();
        $alerts = Alert::query()->firing()->with(['rule', 'host'])->orderBy('started_at')->get();

        // What a silent host last said about itself is history, not state:
        // only hosts that report are counted.
        $up = $hosts->filter(fn (Host $host) => $host->status() === 'up')->values();
        /** @var Collection<int, Container> $containers */
        $containers = $up->flatMap(fn (Host $host) => $host->containers)->values();
        $outdated = $containers->filter(fn (Container $c) => $c->updateAvailable() === true)->values();
        $problems = $containers->filter(fn (Container $c) => $c->hasProblem())->values();
        $withUpdates = $up->filter(fn (Host $host) => ($host->state->pending_updates ?? 0) > 0)->values();
        $needReboot = $up->filter(fn (Host $host) => $host->state->reboot_required ?? false)->values();

        return response()->json(['data' => [
            'hosts' => [
                'total' => $hosts->count(),
                'up' => $up->count(),
                'down' => $hosts->filter(fn (Host $host) => $host->status() === 'down')->pluck('name')->values(),
            ],
            'containers' => [
                'total' => $containers->count(),
                'running' => $containers->where('status', 'running')->count(),
                'problems' => $problems->count(),
                'by_status' => $containers->countBy('status'),
            ],
            'package_updates' => [
                'total' => (int) $withUpdates->sum(fn (Host $host) => $host->state->pending_updates ?? 0),
                'hosts' => $withUpdates->pluck('name'),
            ],
            'reboot_required' => $needReboot->pluck('name'),
            'image_updates' => [
                'total' => $outdated->count(),
                'containers' => $outdated->pluck('name')->unique()->values(),
            ],
            'alerts' => [
                'firing' => $alerts->count(),
                'by_severity' => $alerts->countBy(fn (Alert $alert) => $alert->rule->severity),
            ],
            'attention' => $this->attention($hosts, $alerts, $problems, $needReboot, $outdated),
        ]]);
    }

    /**
     * @param  Collection<int, Host>  $hosts
     * @param  Collection<int, Alert>  $alerts
     * @param  Collection<int, Container>  $problems
     * @param  Collection<int, Host>  $needReboot
     * @param  Collection<int, Container>  $outdated
     * @return list<array{severity: string, kind: string, title: string, detail: string, host: string, since: string|null}>
     */
    private function attention(Collection $hosts, Collection $alerts, Collection $problems, Collection $needReboot, Collection $outdated): array
    {
        $names = $hosts->pluck('name', 'id');
        $items = [];

        foreach ($alerts as $alert) {
            $items[] = [
                'severity' => $alert->rule->severity,
                'kind' => 'alert',
                ...$this->describe($alert),
                'host' => $alert->host->name,
                'since' => $alert->started_at->toIso8601ZuluString(),
            ];
        }

        foreach ($problems as $container) {
            $items[] = [
                'severity' => 'warning',
                'kind' => 'container',
                'title' => $container->status === 'exited' ? "{$container->name} has stopped" : "{$container->name} is {$container->status}",
                'detail' => $container->status === 'exited'
                    ? "Exited with code {$container->exit_code} and did not restart"
                    : "Restart count {$container->restarts}",
                'host' => (string) $names->get($container->host_id),
                'since' => ($container->finished_at ?? $container->started_at)?->toIso8601ZuluString(),
            ];
        }

        foreach ($needReboot as $host) {
            $updates = $host->state->pending_updates ?? 0;
            $items[] = [
                'severity' => 'warning',
                'kind' => 'reboot',
                'title' => 'Reboot required',
                'detail' => $updates > 0 ? "{$updates} package updates pending" : 'Installed updates need a restart',
                'host' => $host->name,
                'since' => null,
            ];
        }

        if ($outdated->isNotEmpty()) {
            $count = $outdated->count();
            $items[] = [
                'severity' => 'info',
                'kind' => 'image_updates',
                'title' => $count === 1 ? '1 image update available' : "{$count} image updates available",
                'detail' => $outdated->pluck('name')->unique()->implode(', '),
                'host' => $outdated->map(fn (Container $c) => $names->get($c->host_id))->unique()->implode(', '),
                'since' => null,
            ];
        }

        // Stable: within one severity the order above is kept.
        usort($items, fn (array $a, array $b) => self::SEVERITY_ORDER[$a['severity']] <=> self::SEVERITY_ORDER[$b['severity']]);

        return $items;
    }

    /** @return array{title: string, detail: string} */
    private function describe(Alert $alert): array
    {
        $rule = $alert->rule;

        return match ($rule->kind) {
            AlertRule::KIND_HOST_DOWN => [
                'title' => 'Host offline',
                'detail' => $alert->host->last_seen_at === null
                    ? 'No reports from the agent'
                    : 'No reports from the agent for '.Carbon::instance($alert->host->last_seen_at)->diffForHumans(syntax: Carbon::DIFF_ABSOLUTE),
            ],
            AlertRule::KIND_CONTAINER_RESTARTED => [
                'title' => "{$alert->target} restarted",
                'detail' => 'Restart count '.(int) $alert->value,
            ],
            default => [
                'title' => $rule->name.($alert->target === '' ? '' : " · {$alert->target}"),
                'detail' => "{$rule->metric} {$rule->operator} {$rule->threshold}".($alert->value === null ? '' : ", now {$alert->value}"),
            ],
        };
    }
}
