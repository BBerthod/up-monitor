<?php

namespace Database\Factories;

use App\Models\SerpTask;
use App\Models\TrackedKeyword;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<SerpTask> */
class SerpTaskFactory extends Factory
{
    protected $model = SerpTask::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'tracked_keyword_id' => TrackedKeyword::factory(),
            'provider' => 'dataforseo',
            'provider_task_id' => fake()->unique()->uuid(),
            'depth' => 20,
            'cost_usd' => '0.001200',
            'status' => SerpTask::STATUS_POSTED,
            'posted_at' => now(),
            'completed_at' => null,
            'error' => null,
        ];
    }
}
