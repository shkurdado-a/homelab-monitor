<?php

namespace Database\Factories;

use App\Models\Container;
use App\Models\Host;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Container>
 */
class ContainerFactory extends Factory
{
    public function definition(): array
    {
        return [
            'host_id' => Host::factory(),
            'docker_id' => fake()->unique()->sha256(),
            'name' => fake()->unique()->domainWord(),
            'project' => null,
            'service' => null,
            'image' => 'nginx:1.29',
            'image_digest' => 'sha256:'.fake()->sha256(),
            'status' => 'running',
            'restarts' => 0,
            'started_at' => now()->subDay(),
            'last_seen_at' => now(),
        ];
    }
}
