<?php

namespace Database\Factories;

use App\Models\SerpResult;
use App\Models\SerpSnapshot;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<SerpResult> */
class SerpResultFactory extends Factory
{
    protected $model = SerpResult::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'serp_snapshot_id' => SerpSnapshot::factory(),
            'rank_absolute' => 1,
            'rank_group' => 1,
            'type' => 'organic',
            'domain' => 'example.com',
            'url' => 'https://example.com/page',
            'title' => fake()->sentence(),
            'is_ours' => false,
        ];
    }
}
