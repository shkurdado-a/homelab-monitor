<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $rule_id
 * @property int $host_id
 * @property string $target
 * @property string $status
 * @property float|null $value
 * @property Carbon $started_at
 * @property Carbon|null $resolved_at
 * @property-read AlertRule $rule
 * @property-read Host $host
 */
class Alert extends Model
{
    public const string STATUS_FIRING = 'firing';

    public const string STATUS_RESOLVED = 'resolved';

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'value' => 'float',
            'started_at' => 'immutable_datetime',
            'resolved_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<AlertRule, $this> */
    public function rule(): BelongsTo
    {
        return $this->belongsTo(AlertRule::class, 'rule_id');
    }

    /** @return BelongsTo<Host, $this> */
    public function host(): BelongsTo
    {
        return $this->belongsTo(Host::class);
    }

    /** @param  Builder<$this>  $query */
    public function scopeFiring(Builder $query): void
    {
        $query->where('status', self::STATUS_FIRING);
    }
}
