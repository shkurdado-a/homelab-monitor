<?php

namespace Database\Factories;

use App\Models\Host;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Host>
 */
class HostFactory extends Factory
{
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->domainWord(),
            'token_hash' => Host::hashToken(Host::generateToken()),
            'os' => 'Debian GNU/Linux 12 (bookworm) arm64',
            'last_seen_at' => now(),
        ];
    }

    public function withToken(string $token): static
    {
        return $this->state(['token_hash' => Host::hashToken($token)]);
    }

    public function neverSeen(): static
    {
        return $this->state(['last_seen_at' => null]);
    }
}
