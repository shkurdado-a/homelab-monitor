<?php

namespace App\Models;

use Database\Factories\HostFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property string $name
 * @property string $token_hash
 * @property string|null $os
 * @property Carbon|null $last_seen_at
 * @property-read HostState|null $state
 */
class Host extends Model
{
    /** @use HasFactory<HostFactory> */
    use HasFactory;

    protected $guarded = [];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return ['last_seen_at' => 'immutable_datetime'];
    }

    /**
     * Tokens are long and random, so a plain sha256 is enough: there is nothing
     * to brute-force, and unlike bcrypt it allows an indexed lookup by hash.
     */
    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    public static function generateToken(): string
    {
        // The prefix makes a leaked token recognisable to secret scanners.
        return 'hm_'.Str::random(48);
    }

    /** @return HasOne<HostState, $this> */
    public function state(): HasOne
    {
        return $this->hasOne(HostState::class);
    }

    /** @return HasMany<Container, $this> */
    public function containers(): HasMany
    {
        return $this->hasMany(Container::class);
    }

    public function status(): string
    {
        if ($this->last_seen_at === null) {
            return 'pending';
        }

        $deadline = now()->subSeconds(config()->integer('monitor.host_down_after_sec'));

        return $this->last_seen_at->lt($deadline) ? 'down' : 'up';
    }
}
