<?php

namespace Database\Factories;

use App\Models\Site;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<\App\Models\SiteSeoBrief> */
class SiteSeoBriefFactory extends Factory
{
    public function definition(): array
    {
        return [
            'site_id' => Site::factory(),
            'audience' => 'Site owners',
            'money_pages' => [['url' => 'https://example.com/pricing', 'note' => 'Pricing']],
            'focus_topics' => ['Monitoring'],
            'known_competitors' => [['domain' => 'example.org', 'note' => null]],
            'notes_markdown' => '# SEO brief',
        ];
    }
}
