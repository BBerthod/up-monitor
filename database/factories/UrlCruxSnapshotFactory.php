<?php

namespace Database\Factories;

use App\Models\Site;
use App\Models\UrlCruxSnapshot;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<UrlCruxSnapshot> */
class UrlCruxSnapshotFactory extends Factory
{
    protected $model = UrlCruxSnapshot::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'site_id' => Site::factory(),
            'url' => 'https://example.com/page',
            'url_hash' => fn (array $attributes): string => hash('sha256', $attributes['url']),
            'form_factor' => 'PHONE', 'has_data' => false, 'captured_at' => now(),
        ];
    }
}
