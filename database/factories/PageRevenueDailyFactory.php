<?php

namespace Database\Factories;

use App\Models\Site;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<\App\Models\PageRevenueDaily> */
class PageRevenueDailyFactory extends Factory
{
    public function definition(): array
    {
        return [
            'site_id' => Site::factory(),
            'day' => now()->subDay()->toDateString(),
            'page_path' => '/',
            'path_hash' => fn (array $attributes): string => hash('sha256', $attributes['page_path']),
            'sessions' => 10,
            'key_events' => 2,
            'total_revenue' => '10.0000',
            'ad_revenue' => '1.0000',
            'currency' => 'EUR',
        ];
    }
}
