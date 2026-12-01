<?php

namespace App\Http\Resources;

use App\Models\Alert;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Alert
 */
class AlertResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status,
            'severity' => $this->rule->severity,
            'kind' => $this->rule->kind,
            'rule' => [
                'id' => $this->rule->id,
                'name' => $this->rule->name,
                'metric' => $this->rule->metric,
                'operator' => $this->rule->operator,
                'threshold' => $this->rule->threshold,
            ],
            'host' => ['id' => $this->host->id, 'name' => $this->host->name],
            'target' => $this->target,
            'value' => $this->value,
            'started_at' => $this->started_at->toIso8601ZuluString(),
            'resolved_at' => $this->resolved_at?->toIso8601ZuluString(),
        ];
    }
}
