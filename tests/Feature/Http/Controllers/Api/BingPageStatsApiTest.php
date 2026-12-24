<?php

namespace Tests\Feature\Http\Controllers\Api;

use App\Models\BingPageStat;
use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BingPageStatsApiTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{User, Site, string} */
    private function userWithSite(): array
    {
        $site = Site::factory()->create(['bing_url' => 'https://example.com/']);

        return [User::factory()->create(['team_id' => $site->team_id]), $site, "/api/sites/{$site->id}/bing/page-stats"];
    }

    public function test_authentication_ability_and_team_are_required(): void
    {
        [$user, , $url] = $this->userWithSite();
        $this->getJson($url)->assertUnauthorized();

        Sanctum::actingAs($user, ['sites:read']);
        $this->getJson($url)->assertForbidden();

        Sanctum::actingAs($user, ['seo:read']);
        $foreign = Site::factory()->create();
        $this->getJson("/api/sites/{$foreign->id}/bing/page-stats")->assertNotFound();
    }

    public function test_rows_are_paginated_newest_week_first_and_filtered(): void
    {
        [$user, $site, $url] = $this->userWithSite();
        $factory = BingPageStat::factory()->for($site);
        $factory->forPage('https://example.com/a')->create(['week' => '2026-12-11', 'clicks' => 3, 'impressions' => 40, 'avg_click_position' => 4.5, 'avg_impression_position' => 6]);
        $factory->forPage('https://example.com/a')->create(['week' => '2026-06-12', 'clicks' => 0, 'impressions' => 5]);
        $factory->forPage('https://example.com/b')->create(['week' => '2026-12-04']);
        BingPageStat::factory()->forPage('https://example.com/a')->create(['week' => '2026-12-11']);

        Sanctum::actingAs($user, ['seo:read']);

        $this->getJson($url.'?per_page=2')->assertOk()
            ->assertJsonPath('total', 3)
            ->assertJsonPath('last_page', 2)
            ->assertJsonPath('data.0', [
                'page' => 'https://example.com/a',
                'week' => '2026-12-11',
                'clicks' => 3,
                'impressions' => 40,
                'avg_click_position' => 4.5,
                'avg_impression_position' => 6,
            ])
            ->assertJsonPath('data.1.page', 'https://example.com/b');

        // The page filter matches the normalised URL.
        $this->getJson($url.'?page_url='.urlencode('https://www.example.com/a/'))->assertOk()
            ->assertJsonPath('total', 2);

        $this->getJson($url.'?from=2026-12-01&to=2026-12-31')->assertOk()
            ->assertJsonPath('total', 2);

        foreach (['from=2026-13-01', 'to=2026-01-01&from=2026-02-01', 'per_page=501'] as $query) {
            $this->getJson($url.'?'.$query)->assertUnprocessable();
        }
    }
}
