<?php

namespace Database\Factories;

use App\Models\BingPageStat;
use App\Models\Site;
use App\Support\PageUrlKey;
use Database\Factories\Concerns\PicksFreeDates;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<BingPageStat> */
class BingPageStatFactory extends Factory
{
    use PicksFreeDates;

    public function definition(): array
    {
        $page = 'https://example.com/'.fake()->unique()->slug(3);

        return [
            'site_id' => Site::factory(),
            'page' => $page,
            'page_hash' => PageUrlKey::hash($page),
            'week' => fn (array $attributes): string => self::freeDate($attributes['site_id'].'|'.$attributes['page_hash'], now()->subWeek(), 7),
            'clicks' => fake()->numberBetween(0, 20),
            'impressions' => fake()->numberBetween(20, 500),
            'avg_click_position' => null,
            'avg_impression_position' => fake()->randomFloat(2, 1, 40),
        ];
    }

    public function forPage(string $page): static
    {
        return $this->state(fn () => ['page' => $page, 'page_hash' => PageUrlKey::hash($page)]);
    }
}
