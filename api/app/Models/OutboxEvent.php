<?php

namespace App\Models;

use Database\Factories\OutboxEventFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One row of the transactional outbox.
 *
 * @property string $id
 * @property string $event_type
 * @property array<string, mixed> $payload
 * @property Carbon $created_at
 * @property Carbon|null $published_at
 * @property Carbon $available_at
 * @property int $attempts
 * @property string|null $last_error
 */
class OutboxEvent extends Model
{
    /** @use HasFactory<OutboxEventFactory> */
    use HasFactory;

    // UUIDv7: time-ordered, so the primary key index stays append-only.
    use HasUuids;

    protected $table = 'outbox';

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'created_at' => 'immutable_datetime',
            'published_at' => 'immutable_datetime',
            'available_at' => 'immutable_datetime',
        ];
    }

    /** @param  Builder<$this>  $query */
    public function scopeUnpublished(Builder $query): void
    {
        $query->whereNull('published_at');
    }
}
