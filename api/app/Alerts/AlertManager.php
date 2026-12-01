<?php

namespace App\Alerts;

use App\Models\Alert;
use App\Models\AlertRule;
use App\Models\Host;
use App\Models\OutboxEvent;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Opens and closes alerts. Every state change is written together with the
 * event that announces it, in one database transaction.
 *
 * This is the transactional outbox. The naive alternative, "save the alert,
 * then publish to RabbitMQ", is a dual write: if the process dies between the
 * two steps, the alert exists and nobody is ever told; publish first and a
 * rolled-back transaction announces an alert that does not exist. A broker
 * cannot take part in a PostgreSQL transaction, but a second table can. A
 * separate relay then moves outbox rows to the broker.
 */
class AlertManager
{
    /**
     * Fires an alert unless one is already firing for the same rule, host and
     * target. Returns null when nothing was created.
     */
    public function fire(AlertRule $rule, Host $host, string $target = '', ?float $value = null): ?Alert
    {
        return DB::transaction(function () use ($rule, $host, $target, $value): ?Alert {
            $now = CarbonImmutable::now();

            // The partial unique index decides, not a preceding SELECT: two
            // evaluators can both see "no firing alert" and both insert.
            // ON CONFLICT DO NOTHING lets the loser continue quietly instead
            // of aborting its transaction with a constraint violation.
            $row = DB::selectOne(
                'INSERT INTO alerts (rule_id, host_id, target, status, value, started_at)
                 VALUES (?, ?, ?, ?, ?, ?)
                 ON CONFLICT DO NOTHING
                 RETURNING id',
                [$rule->id, $host->id, $target, Alert::STATUS_FIRING, $value, $now],
            );

            if ($row === null) {
                return null;
            }

            $alert = Alert::query()->findOrFail($row->id);
            $this->record($this->eventType($rule, fired: true), $rule, $host, $alert, $now);

            return $alert;
        });
    }

    /**
     * Resolves a firing alert. Returns false when it was already resolved,
     * e.g. by a concurrent evaluator; no second event is written in that case.
     *
     * @param  bool  $announce  false for alerts whose end is not news (a
     *                          container that stopped restarting)
     */
    public function resolve(Alert $alert, bool $announce = true): bool
    {
        return DB::transaction(function () use ($alert, $announce): bool {
            $now = CarbonImmutable::now();

            // The status check lives in the UPDATE itself, so of two concurrent
            // resolvers exactly one gets "1 row affected".
            $updated = Alert::query()
                ->whereKey($alert->id)
                ->firing()
                ->update(['status' => Alert::STATUS_RESOLVED, 'resolved_at' => $now]);

            if ($updated === 0) {
                return false;
            }

            if ($announce) {
                $alert->refresh();
                $this->record($this->eventType($alert->rule, fired: false), $alert->rule, $alert->host, $alert, $now);
            }

            return true;
        });
    }

    private function eventType(AlertRule $rule, bool $fired): string
    {
        return match ($rule->kind) {
            AlertRule::KIND_HOST_DOWN => $fired ? 'host.down' : 'host.up',
            AlertRule::KIND_CONTAINER_RESTARTED => 'container.restarted',
            default => $fired ? 'alert.fired' : 'alert.resolved',
        };
    }

    private function record(string $type, AlertRule $rule, Host $host, Alert $alert, CarbonImmutable $now): void
    {
        $id = (string) Str::uuid7();

        // The payload is self-contained: the notifier has its own database
        // and never calls back, so everything a message needs travels with
        // the event, as it was at the moment it happened.
        OutboxEvent::query()->create([
            'id' => $id,
            'event_type' => $type,
            'created_at' => $now,
            'available_at' => $now,
            'payload' => [
                'event_id' => $id,
                'event_type' => $type,
                'occurred_at' => $now->toIso8601ZuluString(),
                'severity' => $rule->severity,
                'host' => ['id' => $host->id, 'name' => $host->name],
                'rule' => [
                    'id' => $rule->id,
                    'name' => $rule->name,
                    'kind' => $rule->kind,
                    'metric' => $rule->metric,
                    'operator' => $rule->operator,
                    'threshold' => $rule->threshold,
                    'for_sec' => $rule->for_sec,
                ],
                'alert' => [
                    'id' => $alert->id,
                    'target' => $alert->target,
                    'value' => $alert->value,
                    'started_at' => $alert->started_at->toIso8601ZuluString(),
                    'resolved_at' => $alert->resolved_at?->toIso8601ZuluString(),
                ],
            ],
        ]);
    }
}
