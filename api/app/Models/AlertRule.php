<?php

namespace App\Models;

use Database\Factories\AlertRuleFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property string $kind
 * @property string $name
 * @property int|null $host_id
 * @property string|null $metric
 * @property string|null $operator
 * @property float|null $threshold
 * @property int $for_sec
 * @property string $severity
 * @property bool $enabled
 */
class AlertRule extends Model
{
    /** @use HasFactory<AlertRuleFactory> */
    use HasFactory;

    public const string KIND_METRIC = 'metric';

    public const string KIND_HOST_DOWN = 'host_down';

    public const string KIND_CONTAINER_RESTARTED = 'container_restarted';

    public const array OPERATORS = ['>', '>=', '<', '<='];

    public const array SEVERITIES = ['critical', 'warning', 'info'];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'threshold' => 'float',
            'enabled' => 'boolean',
        ];
    }

    /** The built-in rule of the given kind; created by a migration. */
    public static function system(string $kind): self
    {
        return self::query()->where('kind', $kind)->sole();
    }

    public function isSystem(): bool
    {
        return $this->kind !== self::KIND_METRIC;
    }

    /** @return BelongsTo<Host, $this> */
    public function host(): BelongsTo
    {
        return $this->belongsTo(Host::class);
    }
}
