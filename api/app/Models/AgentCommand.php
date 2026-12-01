<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property int $host_id
 * @property int|null $container_id
 * @property string $docker_id
 * @property string $container_name
 * @property string|null $project
 * @property string|null $service
 * @property string $image
 * @property string|null $from_version
 * @property string|null $to_version
 * @property string $type
 * @property string $status
 * @property string|null $output
 * @property string|null $step
 * @property Carbon|null $progress_at
 * @property int|null $requested_by
 * @property Carbon $created_at
 * @property Carbon|null $claimed_at
 * @property Carbon|null $finished_at
 */
class AgentCommand extends Model
{
    use HasUuids;

    public const string TYPE_UPDATE = 'update';

    public const string TYPE_ROLLBACK = 'rollback';

    public const string STATUS_PENDING = 'pending';

    public const string STATUS_RUNNING = 'running';

    public const string STATUS_SUCCEEDED = 'succeeded';

    public const string STATUS_FAILED = 'failed';

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'created_at' => 'immutable_datetime',
            'claimed_at' => 'immutable_datetime',
            'progress_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Host, $this> */
    public function host(): BelongsTo
    {
        return $this->belongsTo(Host::class);
    }

    /**
     * Not finished yet: waiting for the agent or being executed by it.
     *
     * @param  Builder<$this>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->whereIn('status', [self::STATUS_PENDING, self::STATUS_RUNNING]);
    }

    public function isActive(): bool
    {
        return in_array($this->status, [self::STATUS_PENDING, self::STATUS_RUNNING], true);
    }

    public function finish(string $status, string $output): void
    {
        $this->update(['status' => $status, 'output' => $output, 'finished_at' => now()]);
    }
}
