<?php

namespace Database\Factories;

use App\Enums\SearchEngine;
use App\Models\SeoDaily;
use App\Models\Site;
use Database\Factories\Concerns\PicksFreeDates;
use Illuminate\Database\Eloquent\Factories\Factory;

class SeoDailyFactory extends Factory
{
    use PicksFreeDates;

    protected $model = SeoDaily::class;

    public function definition(): array
    {
        $impressions = fake()->numberBetween(100, 5000);
        $clicks = fake()->numberBetween(0, (int) ($impressions / 10));

        return [
            'site_id' => Site::factory(),
            'engine' => SearchEngine::GOOGLE->value,
            'day' => fn (array $attributes): string => self::freeDate($attributes['site_id'].'|'.$attributes['engine'], now()->subDays(2)),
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
