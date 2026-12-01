<?php

namespace App\Http\Resources;

use App\Models\AlertRule;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin AlertRule
 */
class AlertRuleResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'kind' => $this->kind,
            'system' => $this->isSystem(),
            'name' => $this->name,
            'host_id' => $this->host_id,
            'metric' => $this->metric,
            'operator' => $this->operator,
            'threshold' => $this->threshold,
            'for_sec' => $this->for_sec,
            'severity' => $this->severity,
            'enabled' => $this->enabled,
        ];
    }
}
