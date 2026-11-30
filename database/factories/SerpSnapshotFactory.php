<?php

namespace Database\Factories;

use App\Models\SerpSnapshot;
use App\Models\TrackedKeyword;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<SerpSnapshot> */
class SerpSnapshotFactory extends Factory
{
    protected $model = SerpSnapshot::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'tracked_keyword_id' => TrackedKeyword::factory(),
            'serp_task_id' => null,
            'checked_at' => now(),
            'depth' => 20,
            'position' => null,
            'our_url' => null,
            'target_matched' => null,
            'features' => ['organic'],
            'has_ai_overview' => false,
            'ai_overview_cites_us' => null,
        ];
    }
}
