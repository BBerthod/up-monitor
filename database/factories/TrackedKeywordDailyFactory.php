<?php

namespace Database\Factories;

use App\Models\TrackedKeyword;
use App\Models\TrackedKeywordDaily;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<TrackedKeywordDaily> */
class TrackedKeywordDailyFactory extends Factory
{
    protected $model = TrackedKeywordDaily::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'tracked_keyword_id' => TrackedKeyword::factory(),
            'day' => fake()->dateTimeBetween('-28 days', '-2 days')->format('Y-m-d'),
            'clicks' => 10,
            'impressions' => 100,
            'ctr' => 0.1,
            'position' => 12.5,
            'page' => null,
        ];
    }
}
