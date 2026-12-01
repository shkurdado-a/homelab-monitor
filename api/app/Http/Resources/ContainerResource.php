<?php

namespace App\Http\Resources;

use App\Models\Container;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Container
 */
class ContainerResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'host_id' => $this->host_id,
            'docker_id' => $this->docker_id,
            'name' => $this->name,
            'project' => $this->project,
            'service' => $this->service,
            'image' => $this->image,
            'image_digest' => $this->image_digest,
            'update_available' => $this->updateAvailable(),
            'status' => $this->status,
            'restarts' => $this->restarts,
            'started_at' => $this->started_at?->toIso8601ZuluString(),
            'finished_at' => $this->finished_at?->toIso8601ZuluString(),
            'exit_code' => $this->exit_code,
            'problem' => $this->hasProblem(),
            'cpu_pct' => $this->cpu_pct,
            'mem_mb' => $this->mem_mb,
        ];
    }
}
