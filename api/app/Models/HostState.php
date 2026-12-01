<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $host_id
 * @property int $uptime_sec
 * @property list<float> $load
 * @property float|null $cpu_pct
 * @property float|null $mem_pct
 * @property float|null $cpu_temp_c
 * @property list<array{mount: string, used_pct: float}> $disks
 * @property int|null $pending_updates
 * @property bool $reboot_required
 * @property list<array{name: string, current: string|null, new: string|null}>|null $packages
 * @property bool $updates_enabled
 * @property Carbon $collected_at
 * @property Carbon $updated_at
 */
class HostState extends Model
{
    protected $primaryKey = 'host_id';

    public $incrementing = false;

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'load' => 'array',
            'disks' => 'array',
            'reboot_required' => 'boolean',
            'packages' => 'array',
            'updates_enabled' => 'boolean',
            'collected_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
