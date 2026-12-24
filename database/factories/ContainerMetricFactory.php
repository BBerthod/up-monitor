<?php

namespace Database\Factories;

use App\Models\ContainerMetric;
use App\Models\ServerContainer;
use Illuminate\Database\Eloquent\Factories\Factory;

class ContainerMetricFactory extends Factory
{
    protected $model = ContainerMetric::class;

    public function definition(): array
    {
        return [
            'server_container_id' => ServerContainer::factory(),
            'cpu_percent' => 0.4,
            'mem_used_mb' => 222,
            'mem_limit_mb' => 512,
            'captured_at' => now(),
        ];
    }
}
