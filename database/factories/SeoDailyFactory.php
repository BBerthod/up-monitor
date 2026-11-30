<?php

namespace Database\Factories;

use App\Enums\SearchEngine;
use App\Models\SeoDaily;
use App\Models\Site;
use Illuminate\Database\Eloquent\Factories\Factory;

class SeoDailyFactory extends Factory
{
    protected $model = SeoDaily::class;

    public function definition(): array
    {
        $impressions = fake()->numberBetween(100, 5000);
        $clicks = fake()->numberBetween(0, (int) ($impressions / 10));

        return [
            'site_id' => Site::factory(),
            'engine' => SearchEngine::GOOGLE->value,
            'day' => fake()->dateTimeBetween('-90 days', '-2 days')->format('Y-m-d'),
            'clicks' => $clicks,
            'impressions' => $impressions,
            'ctr' => round($clicks / $impressions, 4),
            'position' => fake()->randomFloat(2, 1, 40),
        ];
    }

    public function bing(): static
    {
        return $this->state(fn () => ['engine' => SearchEngine::BING->value, 'position' => null]);
    }
}
