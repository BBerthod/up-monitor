<?php

namespace Tests\Feature\Http\Controllers\Api;

use App\Models\BingPageStat;
use App\Models\Insight;
use App\Models\PageMetric;
use App\Models\SearchSeenPage;
use App\Models\SeoDaily;
use App\Models\Site;
use App\Models\User;
use App\Services\ZombiePageService;
use App\Support\UrlSafetyValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ZombiePageApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        UrlSafetyValidator::setResolver(fn (string $host, int $type): array => $type === DNS_A ? [['ip' => '8.8.8.8']] : []);
    }

    protected function tearDown(): void
    {
        UrlSafetyValidator::setResolver(null);
        parent::tearDown();
    }

    /** @return array{User, Site, string} */
    private function userWithSite(): array
    {
        $site = Site::factory()->create([
            'primary_domain' => 'example.com',
            'domains' => ['example.com'],
            'sitemap_path' => '/sitemap.xml',
        ]);

        return [User::factory()->create(['team_id' => $site->team_id]), $site, "/api/sites/{$site->id}/zombie-pages"];
    }

    private function seen(string $path, int $daysAgo): void
    {
        PageMetric::factory()->create([
            'site' => 'example.com',
            'page' => "https://example.com{$path}",
            'captured_at' => now()->subDays($daysAgo),
        ]);
    }

    /** @param  list<string>  $paths */
    private function fakeSitemap(array $paths): void
    {
        $body = implode('', array_map(fn (string $path): string => "<url><loc>https://example.com{$path}</loc></url>", $paths));

        Http::fake(['https://example.com/sitemap.xml' => Http::response(
            '<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'.$body.'</urlset>'
        )]);
    }

    /** @return list<string> */
    private function zombiePaths(int $count): array
    {
        return array_map(fn (int $i): string => sprintf('/z%02d', $i), range(1, $count));
    }

    public function test_authentication_ability_and_team_are_required(): void
    {
        [$user, , $url] = $this->userWithSite();
        $this->getJson($url)->assertUnauthorized();

        Sanctum::actingAs($user, ['sites:read']);
        $this->getJson($url)->assertForbidden();

        Sanctum::actingAs($user, ['seo:read']);
        $foreign = Site::factory()->create();
        $this->getJson("/api/sites/{$foreign->id}/zombie-pages")->assertNotFound();
    }

    public function test_it_lists_every_page_the_insight_counts(): void
    {
        [$user, $site, $url] = $this->userWithSite();
        $this->seen('/old', 45);
        $this->seen('/ranked', 5);
        SearchSeenPage::create([
            'site' => 'example.com',
            'page' => 'https://example.com/low',
            'page_hash' => hash('sha256', 'https://example.com/low'),
            'impressions' => 3,
            'clicks' => 0,
            'first_seen_at' => now()->subDays(2),
            'last_seen_at' => now()->subDays(2),
        ]);
        $zombies = $this->zombiePaths(24);
        $this->fakeSitemap(['/ranked', '/low', '/old', ...array_reverse($zombies)]);

        $this->assertSame(1, app(ZombiePageService::class)->detectForSite($site));
        $payload = Insight::withoutGlobalScopes()->sole()->payload;

        Sanctum::actingAs($user, ['seo:read']);
        $response = $this->getJson($url)->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('total', 25)
            ->assertJsonPath('zombie_count', $payload['zombie_count'])
            ->assertJsonPath('published_count', $payload['published_count'])
            ->assertJsonPath('window_days', $payload['window_days'])
            ->assertJsonPath('meets_insight_thresholds', true)
            ->assertJsonPath('engines_checked', ['google'])
            ->assertJsonPath('data.0', [
                'url' => 'https://example.com/old',
                'lastmod' => null,
                'impressions' => 0,
                'clicks' => 0,
                'bing_clicks' => 0,
                'bing_impressions' => 0,
                'from' => now()->subDays(30)->toDateString(),
                'to' => now()->toDateString(),
            ]);

        $urls = array_column($response->json('data'), 'url');
        $this->assertSame(
            array_map(fn (string $path): string => "https://example.com{$path}", ['/old', ...$zombies]),
            $urls,
        );
        $this->assertSame([], array_diff($payload['sample'], $urls));
    }

    public function test_duplicate_url_keeps_known_lastmod_when_later_child_omits_it(): void
    {
        [$user, , $url] = $this->userWithSite();
        $this->seen('/anchor', 45);
        Http::fake([
            'https://example.com/sitemap.xml' => Http::response('<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><sitemap><loc>https://example.com/a.xml</loc></sitemap><sitemap><loc>https://example.com/b.xml</loc></sitemap></sitemapindex>'),
            'https://example.com/a.xml' => Http::response('<urlset><url><loc>https://example.com/a</loc><lastmod>2020-01-01</lastmod></url></urlset>'),
            'https://example.com/b.xml' => Http::response('<urlset><url><loc>https://example.com/a</loc></url></urlset>'),
        ]);
        Sanctum::actingAs($user, ['seo:read']);
        $this->getJson($url)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.lastmod', '2020-01-01');
    }

    public function test_lastmod_survives_child_sitemaps_and_pagination_cache(): void
    {
        [$user, , $url] = $this->userWithSite();
        $this->seen('/anchor', 45);
        Http::fake([
            'https://example.com/sitemap.xml' => Http::response('<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><sitemap><loc>https://example.com/child.xml</loc></sitemap></sitemapindex>'),
            'https://example.com/child.xml' => Http::response('<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><url><loc>https://example.com/a</loc><lastmod>2026-10-13</lastmod></url><url><loc>https://example.com/b</loc></url></urlset>'),
        ]);
        Sanctum::actingAs($user, ['seo:read']);
        $this->getJson($url.'?per_page=1')->assertOk()->assertJsonPath('data.0.lastmod', '2026-10-13');
        $this->getJson($url.'?per_page=1&page=2')->assertOk()->assertJsonPath('data.0.lastmod', null);
        Http::assertSentCount(2);
    }

    public function test_recent_lastmod_is_excluded_from_list_and_alert_but_still_published(): void
    {
        [$user, $site, $url] = $this->userWithSite();
        $this->seen('/anchor', 45);
        config(['monitoring.zombie_pages.min_count' => 1, 'monitoring.zombie_pages.min_ratio' => 0]);
        $recent = now()->subDays(10)->toDateString();
        $old = now()->subDays(40)->toDateString();
        Http::fake(['https://example.com/sitemap.xml' => Http::response(
            '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'
            .'<url><loc>https://example.com/recent</loc><lastmod>'.$recent.'</lastmod></url>'
            .'<url><loc>https://example.com/old</loc><lastmod>'.$old.'</lastmod></url>'
            .'<url><loc>https://example.com/unknown</loc></url></urlset>'
        )]);
        Sanctum::actingAs($user, ['seo:read']);
        $this->getJson($url)->assertOk()->assertJsonPath('published_count', 3)
            ->assertJsonPath('zombie_count', 2)->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.url', 'https://example.com/old')
            ->assertJsonPath('data.1.url', 'https://example.com/unknown');
        $this->assertSame(1, app(ZombiePageService::class)->detectForSite($site));
        $payload = Insight::withoutGlobalScopes()->sole()->payload;
        $this->assertSame(3, $payload['published_count']);
        $this->assertSame(2, $payload['zombie_count']);
        $this->assertEqualsCanonicalizing(['https://example.com/old', 'https://example.com/unknown'], $payload['sample']);
    }

    public function test_pages_are_stable_and_the_sitemap_is_read_once(): void
    {
        [$user, , $url] = $this->userWithSite();
        $this->seen('/anchor', 45);
        $this->fakeSitemap(array_reverse($this->zombiePaths(12)));
        Sanctum::actingAs($user, ['seo:read']);

        $this->getJson($url.'?per_page=5')->assertOk()->assertJsonCount(5, 'data')
            ->assertJsonPath('total', 12)->assertJsonPath('last_page', 3)
            ->assertJsonPath('data.0.url', 'https://example.com/z01');
        $this->getJson($url.'?per_page=5&page=3')->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.url', 'https://example.com/z11');
        $this->getJson($url.'?per_page=5&page=4')->assertOk()->assertJsonCount(0, 'data');
        Http::assertSentCount(1);

        foreach (['per_page=0', 'per_page=501', 'page=0', 'page=x'] as $query) {
            $this->getJson($url.'?'.$query)->assertUnprocessable();
        }
    }

    public function test_a_site_that_cannot_be_judged_says_why_and_is_not_cached(): void
    {
        [$user, , $url] = $this->userWithSite();
        $this->fakeSitemap($this->zombiePaths(6));
        Sanctum::actingAs($user, ['seo:read']);

        $this->getJson($url)->assertOk()
            ->assertJsonPath('status', 'insufficient_history')
            ->assertJsonPath('total', 0)
            ->assertJsonPath('meets_insight_thresholds', false)
            ->assertJsonPath('engines_checked', []);

        $this->seen('/anchor', 45);
        $this->getJson($url)->assertOk()->assertJsonPath('status', 'ok')->assertJsonPath('total', 6);
    }

    public function test_without_bing_page_data_only_google_is_checked(): void
    {
        // Site-level Bing clicks (seo_daily) say nothing about a page: without
        // per-page weeks the page stays listed and only Google was read.
        [$user, $site, $url] = $this->userWithSite();
        $this->seen('/anchor', 45);
        SeoDaily::factory()->bing()->create([
            'site_id' => $site->id,
            'day' => now()->subDays(3)->toDateString(),
            'clicks' => 94,
            'impressions' => 1200,
        ]);
        $this->fakeSitemap(['/bing-only']);
        Sanctum::actingAs($user, ['seo:read']);

        $this->getJson($url)->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('engines_checked', ['google'])
            ->assertJsonPath('data.0.url', 'https://example.com/bing-only');
    }

    public function test_a_page_with_bing_clicks_and_no_google_is_not_a_zombie(): void
    {
        [$user, $site, $url] = $this->userWithSite();
        $this->seen('/anchor', 45);
        BingPageStat::factory()->for($site)->forPage('https://example.com/bing-only')->create([
            'week' => now()->subDays(6)->toDateString(),
            'clicks' => 4,
            'impressions' => 80,
        ]);
        $this->fakeSitemap(['/bing-only', '/nowhere']);
        Sanctum::actingAs($user, ['seo:read']);

        $this->getJson($url)->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('engines_checked', ['google', 'bing'])
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.url', 'https://example.com/nowhere')
            ->assertJsonPath('data.0.bing_clicks', 0)
            ->assertJsonPath('data.0.bing_impressions', 0);
    }
}
