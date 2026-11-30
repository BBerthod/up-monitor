<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

class SearchEngineUpdateFactory extends Factory
{
    public function definition(): array
    {
        return [
            'engine' => 'google',
            'external_id' => fake()->unique()->uuid(),
            'name' => 'November 2026 core update',
            'kind' => 'core',
            'service' => 'Ranking',
            'started_at' => now()->subDays(4),
            'ended_at' => null,
            'source_url' => 'https://status.search.google.com/incidents/example',
        ];
    }
}
