<?php

namespace App\Models;

use Database\Factories\ContainerFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $host_id
 * @property string $docker_id
 * @property string $name
 * @property string|null $project
 * @property string|null $service
 * @property string $image
 * @property string|null $image_digest
 * @property string $status
 * @property int $restarts
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property float|null $cpu_pct
 * @property float|null $mem_mb
 * @property Carbon $last_seen_at
 * @property Carbon|null $removed_at
 */
class Container extends Model
{
    /** @use HasFactory<ContainerFactory> */
    use HasFactory;

    public const string STATUS_REMOVED = 'removed';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'started_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
            'last_seen_at' => 'immutable_datetime',
            'removed_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Host, $this> */
    public function host(): BelongsTo
    {
        return $this->belongsTo(Host::class);
    }

    /**
     * Containers that still exist on their host.
     *
     * @param  Builder<$this>  $query
     */
    public function scopePresent(Builder $query): void
    {
        $query->where('status', '!=', self::STATUS_REMOVED);
    }
}
