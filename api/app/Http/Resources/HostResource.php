<?php

namespace App\Http\Resources;

use App\Models\Host;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Host
 */
class HostResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $state = $this->state;

        return [
            'id' => $this->id,
            'name' => $this->name,
            'os' => $this->os,
            'status' => $this->status(),
            'last_seen_at' => $this->last_seen_at?->toIso8601ZuluString(),
            'state' => $state === null ? null : [
                'uptime_sec' => $state->uptime_sec,
                'load' => $state->load,
                'cpu_pct' => $state->cpu_pct,
                'mem_pct' => $state->mem_pct,
                'cpu_temp_c' => $state->cpu_temp_c,
                'disks' => $state->disks,
                'pending_updates' => $state->pending_updates,
                'reboot_required' => $state->reboot_required,
                'updates_enabled' => $state->updates_enabled,
                'collected_at' => $state->collected_at->toIso8601ZuluString(),
            ],
            'containers' => ContainerResource::collection($this->whenLoaded('containers')),
        ];
    }
}
