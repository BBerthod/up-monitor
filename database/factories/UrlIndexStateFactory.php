<?php

namespace Database\Factories;

use App\Models\Site;
use App\Models\UrlIndexState;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<UrlIndexState> */
class UrlIndexStateFactory extends Factory
{
    protected $model = UrlIndexState::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'site_id' => Site::factory(),
            'url' => 'https://example.com/page',
            'url_hash' => fn (array $attributes): string => hash('sha256', $attributes['url']),
            'verdict' => 'PASS', 'inspected_at' => now(),
        ];
    }
}
