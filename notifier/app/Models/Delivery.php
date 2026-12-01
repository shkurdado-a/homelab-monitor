<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $event_id
 * @property string $channel
 * @property string $status
 * @property int $attempt
 * @property string|null $error
 */
class Delivery extends Model
{
    public const string SENT = 'sent';

    public const string FAILED = 'failed';

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['created_at' => 'immutable_datetime'];
    }
}
