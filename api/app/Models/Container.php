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
 * @property int|null $exit_code
 * @property float|null $cpu_pct
 * @property float|null $mem_mb
 * @property Carbon $last_seen_at
 * @property Carbon|null $removed_at
 * @property string|null $image_version
 * @property string|null $image_source
 * @property bool $updatable
 * @property bool $rollback_available
 * @property string|null $remote_digest only when loaded with withRemoteDigest()
 * @property string|null $remote_version only when loaded with withRemoteDigest()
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
            'exit_code' => 'integer',
            'last_seen_at' => 'immutable_datetime',
            'removed_at' => 'immutable_datetime',
            'updatable' => 'boolean',
            'rollback_available' => 'boolean',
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

    /**
     * Adds the digest the registry currently serves for the container's image.
     *
     * @param  Builder<$this>  $query
     */
    public function scopeWithRemoteDigest(Builder $query): void
    {
        $query->addSelect([
            'remote_digest' => ImageCheck::query()
                ->select('remote_digest')
                ->whereColumn('image_checks.image', 'containers.image'),
            // Only when it describes the digest above: a failed label lookup
            // must not pair a new digest with the previous version.
            'remote_version' => ImageCheck::query()
                ->select('remote_version')
                ->whereColumn('image_checks.image', 'containers.image')
                ->whereColumn('image_checks.labels_digest', 'image_checks.remote_digest'),
        ]);
    }

    /**
     * Needs a look: stuck in a restart loop, dead, or stopped with an error.
     * A container that exited with code 0 is a finished job, not a problem.
     */
    public function hasProblem(): bool
    {
        return in_array($this->status, ['restarting', 'dead'], true)
            || ($this->status === 'exited' && $this->exit_code !== null && $this->exit_code !== 0);
    }

    /** null: unknown (never checked, check failed, or the image has no digest). */
    public function updateAvailable(): ?bool
    {
        $remote = $this->getAttribute('remote_digest');

        return $remote === null || $this->image_digest === null ? null : $remote !== $this->image_digest;
    }
}
