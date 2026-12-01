<?php

namespace Database\Factories;

use App\Models\AlertRule;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AlertRule>
 */
class AlertRuleFactory extends Factory
{
    public function definition(): array
    {
        return [
            'kind' => AlertRule::KIND_METRIC,
            'name' => 'CPU is high',
            'host_id' => null,
            'metric' => 'cpu.usage_pct',
            'operator' => '>',
            'threshold' => 90,
            'for_sec' => 300,
            'severity' => 'warning',
            'enabled' => true,
        ];
    }
}
