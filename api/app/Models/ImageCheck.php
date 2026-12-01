<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $image
 * @property string|null $remote_digest
 * @property string|null $remote_version
 * @property string|null $remote_source
 * @property string|null $labels_digest
 * @property Carbon $checked_at
 * @property string|null $error
 */
class ImageCheck extends Model
{
    protected $primaryKey = 'image';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['checked_at' => 'immutable_datetime'];
    }
}
