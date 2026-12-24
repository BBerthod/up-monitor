<?php

namespace Tests\Feature\Http\Controllers\Api;

use App\Models\PageRevenueDaily;
use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PageRevenueApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
    }

    private function userWithSite(): array
    {
        $site = Site::factory()->create();

        return [User::factory()->create(['team_id' => $site->team_id]), $site];
    }

    public function test_authentication_ability_and_team_are_required(): void
    {
        [$user, $site] = $this->userWithSite();
        $url = "/api/sites/{$site->id}/page-revenue";
        $this->getJson($url)->assertUnauthorized();
        Sanctum::actingAs($user, ['sites:read']);
        $this->getJson($url)->assertForbidden();
        Sanctum::actingAs($user, ['seo:read']);
        $foreign = Site::factory()->create();
        $this->getJson("/api/sites/{$foreign->id}/page-revenue")->assertNotFound();
    }

    public function test_it_aggregates_the_window_sorts_by_combined_revenue_and_limits_pages(): void
    {
        [$user, $site] = $this->userWithSite();
        Sanctum::actingAs($user, ['seo:read']);
        PageRevenueDaily::factory()->for($site)->create(['page_path' => '/winner', 'day' => now()->subDay(), 'total_revenue' => 1, 'ad_revenue' => 50]);
        PageRevenueDaily::factory()->for($site)->create(['page_path' => '/winner', 'day' => now()->subDays(2), 'sessions' => 3, 'key_events' => 1, 'total_revenue' => 2, 'ad_revenue' => 4]);
        PageRevenueDaily::factory()->for($site)->create(['page_path' => '/second', 'total_revenue' => 40, 'ad_revenue' => 0]);
        PageRevenueDaily::factory()->for($site)->create(['page_path' => '/old', 'day' => now()->subDays(30), 'total_revenue' => 1000]);
        PageRevenueDaily::factory()->create(['total_revenue' => 9999]);
        $url = "/api/sites/{$site->id}/page-revenue";
        $this->getJson($url.'?limit=1')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.page_path', '/winner')->assertJsonPath('data.0.sessions', 13)
            ->assertJsonPath('data.0.key_events', 3)->assertJsonPath('data.0.total_revenue', '3.0000')
            ->assertJsonPath('data.0.ad_revenue', '54.0000')->assertJsonPath('data.0.currency', 'EUR')->assertJsonPath('data.0.adsense_revenue', null);
        $this->getJson($url)->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.1.page_path', '/second');
        $from = now()->subDays(2)->toDateString();
        $this->getJson($url."?from={$from}&to={$from}")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.sessions', 3);
    }

    public function test_adsense_is_separate_and_includes_pages_without_ga4(): void
    {
        [$user, $site] = $this->userWithSite();
        Sanctum::actingAs($user, ['seo:read']);
        PageRevenueDaily::factory()->for($site)->create(['page_path' => '/ga4', 'total_revenue' => 3, 'ad_revenue' => 2]);
        foreach (['/ga4', '/only-adsense'] as $path) {
            \App\Models\AdSensePageRevenueDaily::create(['site_id' => $site->id, 'day' => now()->subDay(), 'page_path' => $path, 'path_hash' => hash('sha256', $path), 'estimated_earnings' => '5.0000', 'currency' => 'USD']);
        }
        $this->getJson("/api/sites/{$site->id}/page-revenue")->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.total_revenue', '3.0000')->assertJsonPath('data.0.ad_revenue', '2.0000')
            ->assertJsonPath('data.0.adsense_revenue', '5.0000')->assertJsonPath('data.0.adsense_currency', 'USD')
            ->assertJsonPath('data.1.page_path', '/only-adsense')->assertJsonPath('data.1.sessions', 0);
    }

    public function test_zero_ga4_revenue_uses_adsense_ranking_before_the_limit(): void
    {
        [$user, $site] = $this->userWithSite();
        Sanctum::actingAs($user, ['seo:read']);
        foreach (['/a' => 1, '/b' => 20, '/c' => 5] as $path => $earnings) {
            PageRevenueDaily::factory()->for($site)->create(['page_path' => $path, 'total_revenue' => 0, 'ad_revenue' => 0]);
            \App\Models\AdSensePageRevenueDaily::create(['site_id' => $site->id, 'day' => now()->subDay(), 'page_path' => $path, 'path_hash' => hash('sha256', $path), 'estimated_earnings' => $earnings]);
        }
        $this->getJson("/api/sites/{$site->id}/page-revenue?limit=1")->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.page_path', '/b')->assertJsonPath('data.0.adsense_revenue', '20.0000');
    }

    public function test_collected_trailing_slash_path_joins_the_raw_ga4_landing_page(): void
    {
        [$user, $site] = $this->userWithSite();
        $site->update(['primary_domain' => 'site.test', 'domains' => ['site.test'], 'ad_networks' => ['adsense']]);
        Sanctum::actingAs($user, ['seo:read']);
        PageRevenueDaily::factory()->for($site)->create(['page_path' => '/article/']);
        config(['services.adsense.account_id' => 'pub-test']);
        $this->mock(\App\Services\KpiCollector::class)->shouldReceive('googleAccessTokenFor')->andReturn('token');
        \Illuminate\Support\Facades\Http::fake(['adsense.googleapis.com/*' => \Illuminate\Support\Facades\Http::response([
            'headers' => [['name' => 'DATE'], ['name' => 'PAGE_URL'], ['name' => 'ESTIMATED_EARNINGS']],
            'rows' => [['cells' => [['value' => now()->subDay()->toDateString()], ['value' => 'https://www.site.test/article/?utm_source=x'], ['value' => '4.0000']]]],
        ])]);
        app(\App\Services\AdSenseCollector::class)->collectPageRevenue($site, now()->subDay(), now()->subDay());
        $this->getJson("/api/sites/{$site->id}/page-revenue")->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.page_path', '/article')->assertJsonPath('data.0.sessions', 10)->assertJsonPath('data.0.adsense_revenue', '4.0000');
    }

    public function test_stored_paths_are_normalized_on_both_sides_of_the_join(): void
    {
        [$user, $site] = $this->userWithSite();
        Sanctum::actingAs($user, ['seo:read']);
        // Rows stored before normalization keep their raw spelling.
        $ga4 = ['/charades' => 186, '/calendrier-de-l-avent' => 40, '/' => 500, '/article?utm_source=x' => 7, '/article/' => 3];
        foreach ($ga4 as $path => $sessions) {
            PageRevenueDaily::factory()->for($site)->create(['page_path' => $path, 'sessions' => $sessions, 'total_revenue' => 0, 'ad_revenue' => 0]);
        }
        $adsense = ['/charades/' => '1.2400', '/calendrier-de-l-avent/' => '0.8000', '/' => '3.0000', '/article/' => '0.5000'];
        foreach ($adsense as $path => $earnings) {
            \App\Models\AdSensePageRevenueDaily::create(['site_id' => $site->id, 'day' => now()->subDay(), 'page_path' => $path, 'path_hash' => hash('sha256', $path), 'estimated_earnings' => $earnings, 'currency' => 'EUR']);
        }
        $data = collect($this->getJson("/api/sites/{$site->id}/page-revenue")->assertOk()->assertJsonCount(4, 'data')->json('data'))->keyBy('page_path');
        $this->assertSame(['/', '/article', '/calendrier-de-l-avent', '/charades'], $data->keys()->sort()->values()->all());
        $this->assertSame(186, $data['/charades']['sessions']);
        $this->assertSame('1.2400', $data['/charades']['adsense_revenue']);
        $this->assertSame(40, $data['/calendrier-de-l-avent']['sessions']);
        $this->assertSame('0.8000', $data['/calendrier-de-l-avent']['adsense_revenue']);
        $this->assertSame(500, $data['/']['sessions']);
        $this->assertSame('3.0000', $data['/']['adsense_revenue']);
        $this->assertSame(10, $data['/article']['sessions']);
        $this->assertSame('0.5000', $data['/article']['adsense_revenue']);
        $this->assertSame('EUR', $data['/article']['currency']);
        $this->assertSame('EUR', $data['/article']['adsense_currency']);
    }

    public function test_default_limit_empty_results_and_validation(): void
    {
        [$user, $site] = $this->userWithSite();
        Sanctum::actingAs($user, ['seo:read']);
        $url = "/api/sites/{$site->id}/page-revenue";
        $this->getJson($url)->assertOk()->assertJsonPath('data', [])->assertJsonPath('meta.total', 0)->assertJsonPath('meta.current_page', 1);
        foreach (['limit=0', 'limit=501', 'limit=x', 'per_page=0', 'per_page=501', 'page=0', 'page=x', 'from=bad', 'to=bad', 'from=2099-01-01'] as $query) {
            $this->getJson($url.'?'.$query)->assertUnprocessable();
        }
        $this->getJson($url.'?from='.now()->subDays(399)->toDateString())->assertOk();
        $this->getJson($url.'?from='.now()->subDays(400)->toDateString())->assertUnprocessable();
        for ($i = 0; $i < 101; $i++) {
            PageRevenueDaily::factory()->for($site)->create(['page_path' => '/page-'.$i]);
        }
        $this->getJson($url)->assertOk()->assertJsonCount(100, 'data');
        $this->getJson($url.'?limit=500')->assertOk()->assertJsonCount(101, 'data');
    }

    private function adsenseOnly(Site $site, array $earningsByPath): void
    {
        \App\Models\AdSensePageRevenueDaily::insert(array_map(fn (string $path, string $earnings): array => [
            'site_id' => $site->id, 'day' => now()->subDay()->toDateString(), 'page_path' => $path, 'path_hash' => hash('sha256', $path),
            'estimated_earnings' => $earnings, 'currency' => 'EUR', 'created_at' => now(), 'updated_at' => now(),
        ], array_keys($earningsByPath), $earningsByPath));
    }

    public function test_adsense_only_page_ranks_among_paying_pages_before_the_first_page_ends(): void
    {
        [$user, $site] = $this->userWithSite();
        Sanctum::actingAs($user, ['seo:read']);
        // More than one page of GA4 pages that each earned a little.
        for ($i = 0; $i < 120; $i++) {
            PageRevenueDaily::factory()->for($site)->create(['page_path' => '/ga4-'.$i, 'total_revenue' => 0, 'ad_revenue' => '0.0100']);
        }
        $this->adsenseOnly($site, ['/charades/' => '1.2400']);
        $this->getJson("/api/sites/{$site->id}/page-revenue")->assertOk()->assertJsonCount(100, 'data')
            ->assertJsonPath('data.0.page_path', '/charades')->assertJsonPath('data.0.sessions', 0)
            ->assertJsonPath('data.0.key_events', 0)->assertJsonPath('data.0.total_revenue', '0.0000')
            ->assertJsonPath('data.0.currency', null)->assertJsonPath('data.0.adsense_revenue', '1.2400')
            ->assertJsonPath('meta.total', 121);
    }

    public function test_pages_with_revenue_beyond_the_first_page_are_reachable(): void
    {
        [$user, $site] = $this->userWithSite();
        Sanctum::actingAs($user, ['seo:read']);
        $earnings = [];
        for ($i = 1; $i <= 150; $i++) {
            $earnings[sprintf('/page-%03d/', $i)] = number_format($i / 100, 4, '.', '');
        }
        $this->adsenseOnly($site, $earnings);
        PageRevenueDaily::factory()->for($site)->create(['page_path' => '/no-revenue', 'total_revenue' => 0, 'ad_revenue' => 0]);
        $url = "/api/sites/{$site->id}/page-revenue";

        $first = $this->getJson($url)->assertOk()->assertJsonCount(100, 'data')
            ->assertJsonPath('data.0.page_path', '/page-150')->assertJsonPath('data.0.adsense_revenue', '1.5000')
            ->assertJsonPath('data.99.page_path', '/page-051');
        $second = $this->getJson($url.'?page=2')->assertOk()->assertJsonCount(51, 'data')
            ->assertJsonPath('data.0.page_path', '/page-050')->assertJsonPath('data.49.page_path', '/page-001')
            ->assertJsonPath('data.49.adsense_revenue', '0.0100')->assertJsonPath('data.50.page_path', '/no-revenue');
        $paths = array_merge(array_column($first->json('data'), 'page_path'), array_column($second->json('data'), 'page_path'));
        $this->assertCount(151, array_unique($paths));
        $this->getJson($url.'?page=3')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_response_carries_pagination_meta_and_links(): void
    {
        [$user, $site] = $this->userWithSite();
        Sanctum::actingAs($user, ['seo:read']);
        for ($i = 0; $i < 5; $i++) {
            PageRevenueDaily::factory()->for($site)->create(['page_path' => '/p-'.$i, 'total_revenue' => 5 - $i]);
        }
        $url = "/api/sites/{$site->id}/page-revenue";
        $from = now()->subDays(3)->toDateString();
        $response = $this->getJson($url."?from={$from}&per_page=2&page=2")->assertOk()
            ->assertJsonStructure(['data', 'links' => ['first', 'last', 'prev', 'next'], 'meta' => ['current_page', 'from', 'last_page', 'path', 'per_page', 'to', 'total']])
            ->assertJsonPath('meta.current_page', 2)->assertJsonPath('meta.per_page', 2)->assertJsonPath('meta.last_page', 3)
            ->assertJsonPath('meta.total', 5)->assertJsonPath('meta.from', 3)->assertJsonPath('meta.to', 4)
            ->assertJsonPath('data.0.page_path', '/p-2');
        $this->assertStringContainsString('page=3', $response->json('links.next'));
        $this->assertStringContainsString("from={$from}", $response->json('links.next'));
        // `limit` is the former name of `per_page`.
        $this->getJson($url.'?limit=3')->assertOk()->assertJsonCount(3, 'data')->assertJsonPath('meta.per_page', 3);
        $this->getJson($url.'?limit=3&per_page=1')->assertOk()->assertJsonCount(1, 'data');
    }
}
