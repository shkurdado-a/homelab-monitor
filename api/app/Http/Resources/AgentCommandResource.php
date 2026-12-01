<?php

namespace App\Http\Resources;

use App\Models\AgentCommand;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin AgentCommand
 */
class AgentCommandResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'host_id' => $this->host_id,
            'type' => $this->type,
            'status' => $this->status,
            'container_name' => $this->container_name,
            'image' => $this->image,
            'from_version' => $this->from_version,
            'to_version' => $this->to_version,
            'output' => $this->output,
            'step' => $this->step,
            'progress_at' => $this->progress_at?->toIso8601ZuluString(),
            'created_at' => $this->created_at->toIso8601ZuluString(),
            'claimed_at' => $this->claimed_at?->toIso8601ZuluString(),
            'finished_at' => $this->finished_at?->toIso8601ZuluString(),
        ];
    }
}
