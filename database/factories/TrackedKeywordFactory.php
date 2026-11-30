<?php

namespace Database\Factories;

use App\Models\Site;
use App\Models\TrackedKeyword;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<TrackedKeyword> */
class TrackedKeywordFactory extends Factory
{
    protected $model = TrackedKeyword::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'site_id' => Site::factory(),
            'market' => 'en',
            'keyword' => TrackedKeyword::normalize(fake()->unique()->words(3, true)),
            'location_code' => 2840,
            'language_code' => 'en',
            'gsc_country' => 'usa',
            'source' => 'manual',
            'is_target' => false,
            'tier' => 'weekly',
            'active' => true,
        ];
    }
}
