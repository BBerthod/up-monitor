<?php

namespace Database\Factories;

use App\Enums\ContainerEventType;
use App\Models\ContainerEvent;
use App\Models\ServerContainer;
use Illuminate\Database\Eloquent\Factories\Factory;

class ContainerEventFactory extends Factory
{
    protected $model = ContainerEvent::class;

    public function definition(): array
    {
        return [
            'server_container_id' => ServerContainer::factory(),
            'type' => ContainerEventType::OOM,
            'occurred_at' => now(),
            'exit_code' => 137,
            'message' => null,
            'source_ref' => substr(fake()->unique()->sha256(), 0, 12),
            'created_at' => now(),
        ];
    }
}
