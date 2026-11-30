<?php

namespace Database\Factories;

use App\Models\Site;
use App\Models\UrlBacklinkSnapshot;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<UrlBacklinkSnapshot> */
class UrlBacklinkSnapshotFactory extends Factory
{
    protected $model = UrlBacklinkSnapshot::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'site_id' => Site::factory(),
            'url' => 'https://example.com/page',
            'url_hash' => fn (array $attributes): string => hash('sha256', $attributes['url']),
            'link_count' => 0, 'sample' => [], 'captured_at' => now(),
        ];
    }
}
