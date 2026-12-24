<?php

namespace Database\Factories;

use App\Models\TrackedKeyword;
use App\Models\TrackedKeywordDaily;
use Database\Factories\Concerns\PicksFreeDates;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<TrackedKeywordDaily> */
class TrackedKeywordDailyFactory extends Factory
{
    use PicksFreeDates;

    protected $model = TrackedKeywordDaily::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'tracked_keyword_id' => TrackedKeyword::factory(),
            'day' => fn (array $attributes): string => self::freeDate((string) $attributes['tracked_keyword_id'], now()->subDays(2)),
            'clicks' => 10,
            'impressions' => 100,
            'ctr' => 0.1,
            'position' => 12.5,
            'page' => null,
        ];
    }
}
