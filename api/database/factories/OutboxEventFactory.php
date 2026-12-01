<?php

namespace Database\Factories;

use App\Models\OutboxEvent;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<OutboxEvent>
 */
class OutboxEventFactory extends Factory
{
    public function definition(): array
    {
        $id = (string) Str::uuid7();

        return [
            'id' => $id,
            'event_type' => 'host.down',
            'payload' => ['event_id' => $id, 'event_type' => 'host.down', 'host' => ['id' => 1, 'name' => 'pi']],
            'created_at' => now(),
            'available_at' => now(),
        ];
    }
}
