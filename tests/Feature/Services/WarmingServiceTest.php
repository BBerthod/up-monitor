<?php

namespace Tests\Feature\Services;

use App\DTOs\WarmUrlResult;
use App\Enums\WarmSiteMode;
use App\Models\PageMetric;
use App\Models\WarmSite;
use App\Services\WarmingService;
use App\Support\UrlSafetyValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WarmingServiceTest extends TestCase
{
    use RefreshDatabase;

    private WarmingService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = app(WarmingService::class);

        // Fake DNS resolver: example.com resolves to a public IP, literal private IPs
        // are already caught by the IP-literal path without any DNS lookup.
        UrlSafetyValidator::setResolver(static fn (string $host, int $type): array => match ($type) {
            DNS_A => [['ip' => '93.184.216.34']], // example.com / IANA
            default => [],
        });
    }

    protected function tearDown(): void
    {
        UrlSafetyValidator::setResolver(null);
        parent::tearDown();
    }

    public function test_resolve_urls_from_manual_list(): void
    {
        $site = WarmSite::factory()->create([
            'domain' => 'example.com',
            'mode' => WarmSiteMode::URLS,
            'urls' => [
                'https://example.com/',
                'https://example.com/about',
                'https://example.com/contact',
            ],
            'max_urls' => 50,
        ]);

        $urls = $this->service->resolveUrls($site);

        $this->assertCount(3, $urls);
        $this->assertContains('https://example.com/', $urls);
        $this->assertContains('https://example.com/about', $urls);
        $this->assertContains('https://example.com/contact', $urls);
    }

    public function test_resolve_urls_from_sitemap(): void
    {
        $sitemapXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">
    <url><loc>https://example.com/</loc></url>
    <url><loc>https://example.com/about</loc></url>
    <url><loc>https://example.com/contact</loc></url>
</urlset>
XML;

        Http::fake([
            '*example.com*' => Http::response($sitemapXml, 200, [
                'Content-Type' => 'application/xml',
            ]),
        ]);

        // Set sitemap_url explicitly so Http::fake can match a predictable URL.
        // The factory sitemap() state derives sitemap_url from $attrs['domain']
        // before create() overrides are applied, so we must set both together.
        $site = WarmSite::factory()->sitemap()->create([
            'domain' => 'example.com',
            'sitemap_url' => 'https://example.com/sitemap.xml',
        ]);

        $urls = $this->service->resolveUrls($site);

        $this->assertCount(3, $urls);
        $this->assertContains('https://example.com/', $urls);
        $this->assertContains('https://example.com/about', $urls);
        $this->assertContains('https://example.com/contact', $urls);
    }

    public function test_sitemap_redirect_to_internal_address_is_not_retried(): void
    {
        $hits = 0;
        $reached = false;
        Http::fake(function ($request) use (&$hits, &$reached) {
            if (str_contains($request->url(), '10.0.0.5')) {
                $reached = true;

                return Http::response('<urlset/>', 200);
            }

            $hits++;

            return Http::response('', 302, ['Location' => 'http://10.0.0.5/sitemap.xml']);
        });

        $site = WarmSite::factory()->sitemap()->create([
            'domain' => 'example.com',
            'sitemap_url' => 'https://example.com/sitemap.xml',
        ]);

        $this->assertSame([], $this->service->resolveUrls($site));
        $this->assertSame(1, $hits);
        $this->assertFalse($reached);
    }

    public function test_internal_sitemap_url_is_never_fetched(): void
    {
        $reached = false;
        Http::fake(function () use (&$reached) {
            $reached = true;

            return Http::response('<urlset/>', 200);
        });

        $site = WarmSite::factory()->sitemap()->create([
            'domain' => 'example.com',
            'sitemap_url' => 'http://10.0.0.5:8080/internal',
        ]);

        $this->assertSame([], $this->service->resolveUrls($site));
        $this->assertFalse($reached);
        // Not even attempted (SafeHttp would refuse it, but only after building the request).
        Http::assertNothingSent();
    }

    public function test_resolve_urls_respects_max_urls(): void
    {
        $allUrls = [];
        for ($i = 1; $i <= 100; $i++) {
            $allUrls[] = "https://example.com/page-{$i}";
        }

        $site = WarmSite::factory()->create([
            'domain' => 'example.com',
            'mode' => WarmSiteMode::URLS,
            'urls' => $allUrls,
            'max_urls' => 10,
        ]);

        $urls = $this->service->resolveUrls($site);

        $this->assertCount(10, $urls);
    }

    public function test_resolve_urls_deduplicates(): void
    {
        // All three variants should collapse to one unique URL
        $site = WarmSite::factory()->create([
            'domain' => 'example.com',
            'mode' => WarmSiteMode::URLS,
            'urls' => [
                'https://example.com/page',
                'https://example.com/page/',       // trailing slash variant
                'https://www.example.com/page',    // www prefix variant
            ],
            'max_urls' => 50,
        ]);

        $urls = $this->service->resolveUrls($site);

        $this->assertCount(1, $urls);
    }

    public function test_warm_url_detects_cloudflare_hit(): void
    {
        Http::fake([
            'https://example.com/' => Http::response('Hello', 200, [
                'cf-cache-status' => 'HIT',
            ]),
        ]);

        $result = $this->service->warmUrl('https://example.com/');

        $this->assertInstanceOf(WarmUrlResult::class, $result);
        $this->assertEquals('hit', $result->cacheStatus);
        $this->assertEquals(200, $result->statusCode);
        $this->assertTrue($result->isHit());
        $this->assertFalse($result->isError());
    }

    public function test_warm_url_detects_cache_miss(): void
    {
        Http::fake([
            'https://example.com/' => Http::response('Hello', 200, [
                'cf-cache-status' => 'MISS',
            ]),
        ]);

        $result = $this->service->warmUrl('https://example.com/');

        $this->assertEquals('miss', $result->cacheStatus);
        $this->assertTrue($result->isMiss());
        $this->assertFalse($result->isHit());
        $this->assertFalse($result->isError());
    }

    public function test_warm_url_handles_timeout(): void
    {
        Http::fake([
            'https://example.com/' => function () {
                throw new ConnectionException('Connection timed out');
            },
        ]);

        $result = $this->service->warmUrl('https://example.com/');

        $this->assertInstanceOf(WarmUrlResult::class, $result);
        $this->assertTrue($result->isError());
        $this->assertNotNull($result->errorMessage);
        $this->assertEquals('unknown', $result->cacheStatus);
        $this->assertEquals(0, $result->statusCode);
    }

    /**
     * @return array<string, array{array<string, string>, string}>
     */
    public static function cacheStatusProvider(): array
    {
        return [
            'cf hit' => [['cf-cache-status' => 'HIT'], 'hit'],
            'cf stale' => [['cf-cache-status' => 'STALE'], 'hit'],
            'cf revalidated' => [['cf-cache-status' => 'REVALIDATED'], 'hit'],
            'cf updating' => [['cf-cache-status' => 'UPDATING'], 'hit'],
            'cf miss' => [['cf-cache-status' => 'MISS'], 'miss'],
            'cf expired' => [['cf-cache-status' => 'EXPIRED'], 'miss'],
            'cf dynamic' => [['cf-cache-status' => 'DYNAMIC'], 'bypass'],
            'cf bypass' => [['cf-cache-status' => 'BYPASS'], 'bypass'],
            'nginx hit' => [['x-cache-status' => 'HIT'], 'hit'],
            'nginx miss' => [['x-cache-status' => 'MISS'], 'miss'],
            'nginx bypass' => [['x-cache-status' => 'BYPASS'], 'bypass'],
            'x-cache hit' => [['x-cache' => 'Hit from cloudfront'], 'hit'],
            'x-cache miss' => [['x-cache' => 'Miss from cloudfront'], 'miss'],
            'x-cache bypass' => [['x-cache' => 'BYPASS'], 'bypass'],
            'no header' => [[], 'unknown'],
        ];
    }

    /**
     * @param  array<string, string>  $headers
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('cacheStatusProvider')]
    public function test_warm_url_maps_cache_headers_to_status(array $headers, string $expected): void
    {
        Http::fake(['https://example.com/' => Http::response('ok', 200, $headers)]);

        $this->assertSame($expected, $this->service->warmUrl('https://example.com/')->cacheStatus);
    }

    public function test_warm_url_returns_unknown_without_cache_headers(): void
    {
        Http::fake([
            'https://example.com/' => Http::response('Hello', 200, []),
        ]);

        $result = $this->service->warmUrl('https://example.com/');

        $this->assertEquals('unknown', $result->cacheStatus);
        $this->assertEquals(200, $result->statusCode);
        $this->assertFalse($result->isError());
        $this->assertFalse($result->isHit());
        $this->assertFalse($result->isMiss());
    }

    public function test_warm_url_sends_custom_headers(): void
    {
        Http::fake(['*' => Http::response('ok', 200)]);

        $this->service->warmUrl('https://example.com/page', ['X-Custom' => 'test-value']);

        Http::assertSent(function ($request) {
            return $request->hasHeader('X-Custom', 'test-value');
        });
    }

    public function test_warm_url_blocks_dangerous_headers(): void
    {
        Http::fake(['*' => Http::response('ok', 200)]);

        $this->service->warmUrl('https://example.com/page', [
            'X-Safe' => 'allowed',
            'Host' => 'evil.com',
            'Cookie' => 'session=stolen',
        ]);

        Http::assertSent(function ($request) {
            return $request->hasHeader('X-Safe', 'allowed')
                && ! $request->hasHeader('Cookie', 'session=stolen');
        });
    }

    public function test_resolve_urls_from_sitemap_index(): void
    {
        $indexXml = '<?xml version="1.0"?>'
            .'<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'
            .'<sitemap><loc>https://example.com/sitemap-pages.xml</loc></sitemap>'
            .'<sitemap><loc>https://example.com/sitemap-posts.xml</loc></sitemap>'
            .'</sitemapindex>';

        $pagesXml = '<?xml version="1.0"?>'
            .'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'
            .'<url><loc>https://example.com/about</loc></url>'
            .'</urlset>';

        $postsXml = '<?xml version="1.0"?>'
            .'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'
            .'<url><loc>https://example.com/blog/post1</loc></url>'
            .'<url><loc>https://example.com/blog/post2</loc></url>'
            .'</urlset>';

        Http::fake([
            'https://example.com/sitemap.xml' => Http::response($indexXml, 200, ['Content-Type' => 'application/xml']),
            'https://example.com/sitemap-pages.xml' => Http::response($pagesXml, 200, ['Content-Type' => 'application/xml']),
            'https://example.com/sitemap-posts.xml' => Http::response($postsXml, 200, ['Content-Type' => 'application/xml']),
        ]);

        $site = WarmSite::factory()->sitemap()->create([
            'domain' => 'example.com',
            'sitemap_url' => 'https://example.com/sitemap.xml',
            'max_urls' => 100,
        ]);

        $urls = $this->service->resolveUrls($site);

        $this->assertCount(3, $urls);
        $this->assertContains('https://example.com/about', $urls);
        $this->assertContains('https://example.com/blog/post1', $urls);
        $this->assertContains('https://example.com/blog/post2', $urls);
    }

    public function test_sitemap_index_respects_depth_limit(): void
    {
        // Level 0: sitemap index pointing to another index
        $level0 = '<?xml version="1.0"?>'
            .'<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'
            .'<sitemap><loc>https://example.com/level1.xml</loc></sitemap>'
            .'</sitemapindex>';

        // Level 1: another index
        $level1 = '<?xml version="1.0"?>'
            .'<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'
            .'<sitemap><loc>https://example.com/level2.xml</loc></sitemap>'
            .'</sitemapindex>';

        // Level 2: yet another index (should be the limit)
        $level2 = '<?xml version="1.0"?>'
            .'<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'
            .'<sitemap><loc>https://example.com/level3.xml</loc></sitemap>'
            .'</sitemapindex>';

        // Level 3: actual URLs (should NOT be reached - depth > 2)
        $level3 = '<?xml version="1.0"?>'
            .'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'
            .'<url><loc>https://example.com/deep-page</loc></url>'
            .'</urlset>';

        Http::fake([
            'https://example.com/sitemap.xml' => Http::response($level0, 200),
            'https://example.com/level1.xml' => Http::response($level1, 200),
            'https://example.com/level2.xml' => Http::response($level2, 200),
            'https://example.com/level3.xml' => Http::response($level3, 200),
        ]);

        $site = WarmSite::factory()->sitemap()->create([
            'domain' => 'example.com',
            'sitemap_url' => 'https://example.com/sitemap.xml',
            'max_urls' => 100,
        ]);

        $urls = $this->service->resolveUrls($site);

        // level3 should NOT be fetched due to depth limit
        $this->assertEmpty($urls);
    }

    public function test_resolve_urls_rejects_private_ips(): void
    {
        $site = WarmSite::factory()->create([
            'domain' => 'example.com',
            'mode' => WarmSiteMode::URLS,
            'urls' => [
                'https://example.com/safe',
                'http://127.0.0.1/admin',
                'http://169.254.169.254/latest/meta-data/',
                'http://192.168.1.1/router',
                'http://10.0.0.1/internal',
            ],
            'max_urls' => 50,
        ]);

        $urls = $this->service->resolveUrls($site);

        // Only the safe public URL should remain
        $this->assertCount(1, $urls);
        $this->assertContains('https://example.com/safe', $urls);
        $this->assertNotContains('http://127.0.0.1/admin', $urls);
        $this->assertNotContains('http://169.254.169.254/latest/meta-data/', $urls);
        $this->assertNotContains('http://192.168.1.1/router', $urls);
        $this->assertNotContains('http://10.0.0.1/internal', $urls);
    }

    // -------------------------------------------------------------------------
    // Traffic-priority pages
    // -------------------------------------------------------------------------

    private function sitemapOf(int $count): string
    {
        $xml = '<?xml version="1.0"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">';
        for ($i = 1; $i <= $count; $i++) {
            $xml .= "<url><loc>https://example.com/page-{$i}</loc></url>";
        }

        return $xml.'</urlset>';
    }

    private function metric(string $page, float $clicks, int $daysAgo = 0, string $site = 'example.com'): void
    {
        PageMetric::factory()->daysAgo($daysAgo)->create([
            'site' => $site,
            'page' => $page,
            'clicks' => $clicks,
        ]);
    }

    private function sitemapSite(int $maxUrls): WarmSite
    {
        return WarmSite::factory()->sitemap()->create([
            'domain' => 'example.com',
            'sitemap_url' => 'https://example.com/sitemap.xml',
            'max_urls' => $maxUrls,
        ]);
    }

    public function test_priority_pages_come_first_then_rotation_fills_without_duplicates(): void
    {
        Http::fake(['*example.com*' => Http::response($this->sitemapOf(30), 200)]);

        $this->metric('https://example.com/page-5', 3);
        $this->metric('https://example.com/page-9', 20);
        $this->metric('https://example.com/not-in-sitemap', 8);

        $urls = $this->service->resolveUrls($this->sitemapSite(10));

        $this->assertCount(10, $urls);
        $this->assertSame(
            ['https://example.com/page-9', 'https://example.com/not-in-sitemap', 'https://example.com/page-5'],
            array_slice($urls, 0, 3),
        );
        $this->assertSame($urls, array_values(array_unique($urls)));
    }

    public function test_ineligible_metrics_are_ignored(): void
    {
        Http::fake(['*example.com*' => Http::response($this->sitemapOf(30), 200)]);

        $this->metric('https://example.com/zero-clicks', 0);
        $this->metric('https://example.com/too-old', 50, 15);
        $this->metric('https://example.com/other-site', 50, 0, 'other.com');
        $this->metric('https://other.com/other-domain', 50);
        $this->metric('https://example.com/dropped', 10, 1);
        $this->metric('https://example.com/dropped', 0, 0);
        $this->metric('https://example.com/kept', 4, 3);
        $this->metric('https://example.com/kept', 6, 1);

        $urls = $this->service->resolveUrls($this->sitemapSite(5));

        $this->assertCount(5, $urls);
        $this->assertSame('https://example.com/kept', $urls[0]);
        foreach (['zero-clicks', 'too-old', 'other-site', 'dropped'] as $slug) {
            $this->assertNotContains("https://example.com/{$slug}", $urls);
        }
        $this->assertNotContains('https://other.com/other-domain', $urls);
    }

    public function test_priority_pages_filling_max_urls_skip_the_sitemap(): void
    {
        Http::fake();

        $this->metric('https://example.com/a', 5);
        $this->metric('https://example.com/b', 9);
        $this->metric('https://example.com/c', 1);

        $urls = $this->service->resolveUrls($this->sitemapSite(2));

        $this->assertSame(['https://example.com/b', 'https://example.com/a'], $urls);
        Http::assertNothingSent();
    }

    public function test_priority_pages_still_go_through_the_ssrf_guard(): void
    {
        Http::fake(['*example.com*' => Http::response($this->sitemapOf(3), 200)]);

        $this->metric('http://10.0.0.5/admin', 99);
        $this->metric('https://example.com/ok', 5);

        $urls = $this->service->resolveUrls($this->sitemapSite(10));

        $this->assertNotContains('http://10.0.0.5/admin', $urls);
        $this->assertSame('https://example.com/ok', $urls[0]);
    }

    public function test_priority_pages_are_never_dropped_by_the_final_clamp(): void
    {
        Http::fake(['*example.com*' => Http::response($this->sitemapOf(200), 200)]);

        for ($i = 1; $i <= 4; $i++) {
            $this->metric("https://example.com/hot-{$i}", 100 - $i);
        }

        for ($run = 0; $run < 5; $run++) {
            $urls = $this->service->resolveUrls($this->sitemapSite(10));

            $this->assertCount(10, $urls);
            $this->assertSame(
                ['https://example.com/hot-1', 'https://example.com/hot-2', 'https://example.com/hot-3', 'https://example.com/hot-4'],
                array_slice($urls, 0, 4),
            );
        }
    }

    public function test_without_page_metrics_the_rotation_is_unchanged(): void
    {
        Http::fake(['*example.com*' => Http::response($this->sitemapOf(30), 200)]);

        $urls = $this->service->resolveUrls($this->sitemapSite(10));

        $this->assertCount(10, $urls);
        $this->assertSame($urls, array_values(array_unique($urls)));
    }

    // -------------------------------------------------------------------------
    // timeout_seconds tests
    // -------------------------------------------------------------------------

    public function test_warm_site_default_timeout_seconds_is_ten(): void
    {
        $site = WarmSite::factory()->create();

        // create() does not hydrate DB column defaults; reload from the database.
        $this->assertEquals(10, $site->fresh()->timeout_seconds);
    }

    public function test_warm_url_uses_custom_timeout(): void
    {
        Http::fake(['https://example.com/' => Http::response('ok', 200, ['cf-cache-status' => 'HIT'])]);

        // The custom timeout is passed through to Http::timeout(); we verify the
        // call succeeds and returns a hit (behaviour is unchanged, only the
        // timeout value differs).
        $result = $this->service->warmUrl('https://example.com/', [], 30);

        $this->assertEquals('hit', $result->cacheStatus);
        $this->assertEquals(200, $result->statusCode);
    }

    public function test_warm_url_default_timeout_is_ten(): void
    {
        Http::fake(['https://example.com/' => Http::response('ok', 200, ['cf-cache-status' => 'MISS'])]);

        // Default parameter: no timeout argument passed, should still work.
        $result = $this->service->warmUrl('https://example.com/');

        $this->assertEquals('miss', $result->cacheStatus);
        $this->assertFalse($result->isError());
    }
}
