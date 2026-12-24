<?php

namespace Tests\Feature\Services;

use App\Models\Monitor;
use App\Models\PageMetric;
use App\Models\SearchSeenPage;
use App\Models\Site;
use App\Services\KpiCollector;
use App\Services\PageMetricsCollector;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Tests for PageMetricsCollector::collectForMonitor().
 *
 * KpiCollector is mocked in every test because collectGscQueries() requires
 * valid Google service-account credentials (absent in CI/test environment).
 * We inject controlled GSC rows and verify aggregation, filtering, and
 * persistence logic.
 */
class PageMetricsCollectorTest extends TestCase
{
    use RefreshDatabase;

    // ──────────────────────────────────────────────────────────────────────
    // Aggregation by page
    // ──────────────────────────────────────────────────────────────────────

    public function test_aggregates_rows_by_page(): void
    {
        $monitor = Monitor::factory()->create(['url' => 'https://example.com']);

        // Two rows for '/a' (different queries) + one row for '/b'.
        $rows = [
            $this->gscRow('query-1', '/a', 60, 1000, 6.0, 5.0),
            $this->gscRow('query-2', '/a', 40, 800, 5.0, 7.0),
            $this->gscRow('query-3', '/b', 30, 500, 6.0, 4.0),
        ];

        $service = $this->makeService($monitor, $rows);
        $count = $service->collectForMonitor($monitor);

        $this->assertSame(2, $count);

        // '/a' — clicks = 60 + 40 = 100, impressions = 1000 + 800 = 1800.
        $metricA = PageMetric::where('site', 'example.com')
            ->where('page', '/a')
            ->first();

        $this->assertNotNull($metricA);
        $this->assertEquals('100.00', $metricA->clicks);
        $this->assertEquals('1800.00', $metricA->impressions);

        // '/b' — single row, directly persisted.
        $metricB = PageMetric::where('site', 'example.com')
            ->where('page', '/b')
            ->first();

        $this->assertNotNull($metricB);
        $this->assertEquals('30.00', $metricB->clicks);
        $this->assertEquals('500.00', $metricB->impressions);
    }

    // ──────────────────────────────────────────────────────────────────────
    // Noise filter: impressions below threshold
    // ──────────────────────────────────────────────────────────────────────

    public function test_filters_low_impression_pages(): void
    {
        $monitor = Monitor::factory()->create(['url' => 'https://example.com']);

        // '/low' has only 30 impressions — below default min_impressions of 50.
        // '/ok' has 200 impressions — above threshold.
        $rows = [
            $this->gscRow('q-low', '/low', 3, 30, 10.0, 15.0),
            $this->gscRow('q-ok', '/ok', 20, 200, 10.0, 8.0),
        ];

        $service = $this->makeService($monitor, $rows);
        $count = $service->collectForMonitor($monitor);

        $this->assertSame(1, $count);
        $this->assertDatabaseMissing('page_metrics', ['page' => '/low']);
        $this->assertDatabaseHas('page_metrics', ['page' => '/ok']);
    }

    // ──────────────────────────────────────────────────────────────────────
    // Empty GSC response
    // ──────────────────────────────────────────────────────────────────────

    public function test_returns_zero_when_no_rows(): void
    {
        $monitor = Monitor::factory()->create(['url' => 'https://example.com']);

        $service = $this->makeService($monitor, []);
        $count = $service->collectForMonitor($monitor);

        $this->assertSame(0, $count);
        $this->assertDatabaseCount('page_metrics', 0);
    }

    // ──────────────────────────────────────────────────────────────────────
    // Site name is derived from monitor URL (www. stripped)
    // ──────────────────────────────────────────────────────────────────────

    public function test_persists_site_from_monitor_url(): void
    {
        // 'https://www.example.com' → site should be 'example.com' (www stripped).
        $monitor = Monitor::factory()->create(['url' => 'https://www.example.com']);

        $rows = [
            $this->gscRow('q', '/page', 10, 100, 10.0, 5.0),
        ];

        $service = $this->makeService($monitor, $rows);
        $service->collectForMonitor($monitor);

        $metric = PageMetric::first();
        $this->assertNotNull($metric);
        $this->assertEquals('example.com', $metric->site);
    }

    // ──────────────────────────────────────────────────────────────────────
    // Defensive truncation: pathological URLs must not abort the whole run
    // (regression test for SQLSTATE[22001] "value too long" — B2)
    // ──────────────────────────────────────────────────────────────────────

    public function test_overlong_page_url_is_truncated_instead_of_throwing(): void
    {
        $monitor = Monitor::factory()->create(['url' => 'https://example.com']);

        $overlongPage = '/'.str_repeat('a', 2000);

        $rows = [
            $this->gscRow('q', $overlongPage, 60, 1000, 6.0, 5.0),
        ];

        $service = $this->makeService($monitor, $rows);
        $count = $service->collectForMonitor($monitor);

        $this->assertSame(1, $count);

        $metric = PageMetric::first();
        $this->assertNotNull($metric);
        $this->assertSame(1024, mb_strlen($metric->page));
        $this->assertSame(mb_substr($overlongPage, 0, 1024), $metric->page);
    }

    public function test_overlong_page_url_in_keyword_metrics_is_truncated(): void
    {
        $monitor = Monitor::factory()->create(['url' => 'https://example.com']);

        $overlongPage = '/'.str_repeat('b', 2000);

        $rows = [
            $this->gscRow('q', $overlongPage, 60, 1000, 6.0, 5.0),
        ];

        $service = $this->makeService($monitor, $rows);
        $service->collectForMonitor($monitor);

        $keywordMetric = \App\Models\KeywordMetric::first();
        $this->assertNotNull($keywordMetric);
        $this->assertSame(1024, mb_strlen($keywordMetric->page));
    }

    // ──────────────────────────────────────────────────────────────────────
    // search_seen_pages: every page Google returned, no impressions floor
    // ──────────────────────────────────────────────────────────────────────

    public function test_seen_pages_are_upserted_without_an_impressions_floor_and_keep_first_seen_at(): void
    {
        $monitor = $this->monitorWithGsc();
        $this->fakeGoogle(
            queryRows: [],
            pageRows: [
                ['keys' => ['https://example.com/one-impression'], 'clicks' => 0, 'impressions' => 1],
                ['keys' => ['https://example.com/zero'], 'clicks' => 0, 'impressions' => 0],
            ],
        );

        $collector = app(PageMetricsCollector::class);

        Carbon::setTestNow('2026-11-01 08:00:00');
        $collector->collectForMonitor($monitor);

        $row = SearchSeenPage::where('page', 'https://example.com/one-impression')->first();
        $this->assertNotNull($row);
        $this->assertSame('example.com', $row->site);
        $this->assertSame(hash('sha256', 'https://example.com/one-impression'), $row->page_hash);
        $this->assertEquals('1.00', $row->impressions);
        $this->assertSame('2026-11-01 08:00:00', $row->first_seen_at->format('Y-m-d H:i:s'));
        // A page with no impression was not "seen".
        $this->assertDatabaseMissing('search_seen_pages', ['page' => 'https://example.com/zero']);

        $this->fakeGoogle(
            queryRows: [],
            pageRows: [
                ['keys' => ['https://example.com/one-impression'], 'clicks' => 1, 'impressions' => 9],
            ],
        );

        Carbon::setTestNow('2026-11-08 08:00:00');
        $collector->collectForMonitor($monitor);

        $this->assertDatabaseCount('search_seen_pages', 1);
        $row->refresh();
        $this->assertSame('2026-11-01 08:00:00', $row->first_seen_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-11-08 08:00:00', $row->last_seen_at->format('Y-m-d H:i:s'));
        $this->assertEquals('9.00', $row->impressions);
        $this->assertEquals('1.00', $row->clicks);

        Carbon::setTestNow();
    }

    public function test_failed_page_request_does_not_block_page_metrics(): void
    {
        $monitor = $this->monitorWithGsc();
        $this->fakeGoogle(
            queryRows: [
                ['keys' => ['q', 'https://example.com/ok'], 'clicks' => 20, 'impressions' => 200, 'ctr' => 0.1, 'position' => 8],
            ],
            pageRows: null,
        );

        $count = app(PageMetricsCollector::class)->collectForMonitor($monitor);

        $this->assertSame(1, $count);
        $this->assertDatabaseHas('page_metrics', ['page' => 'https://example.com/ok']);
        $this->assertDatabaseCount('search_seen_pages', 0);
        // The page request was attempted (and failed), not silently skipped.
        Http::assertSent(fn ($request) => ($request['dimensions'] ?? null) === ['page']);
    }

    // ──────────────────────────────────────────────────────────────────────
    // Helpers
    // ──────────────────────────────────────────────────────────────────────

    private function monitorWithGsc(): Monitor
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $pem);

        config([
            'services.google.client_email' => 'bot@example.test',
            'services.google.private_key' => $pem,
        ]);

        $site = Site::factory()->create([
            'primary_domain' => 'example.com',
            'gsc_property' => 'sc-domain:example.com',
        ]);

        return Monitor::factory()->create([
            'url' => 'https://example.com',
            'site_id' => $site->id,
        ]);
    }

    /**
     * Fake Google: token exchange plus the Search Analytics endpoint, answering
     * differently per requested dimensions. $pageRows = null makes the
     * page-only request fail with a 500.
     *
     * @param  array<int, array<string, mixed>>  $queryRows
     * @param  array<int, array<string, mixed>>|null  $pageRows
     */
    private function fakeGoogle(array $queryRows, ?array $pageRows): void
    {
        // Fresh factory: stubs registered earlier would otherwise win on a second call.
        Http::swap(new HttpFactory);

        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'tok'], 200),
            'www.googleapis.com/*' => function ($request) use ($queryRows, $pageRows) {
                if ($request['dimensions'] === ['page']) {
                    return $pageRows === null
                        ? Http::response('boom', 500)
                        : Http::response(['rows' => $pageRows], 200);
                }

                return Http::response(['rows' => $queryRows], 200);
            },
        ]);
    }

    /**
     * Build a GSC row in the format returned by KpiCollector::collectGscQueries().
     */
    private function gscRow(
        string $query,
        string $page,
        float $clicks,
        float $impressions,
        float $ctr,
        float $position
    ): array {
        return compact('query', 'page', 'clicks', 'impressions', 'ctr', 'position');
    }

    /**
     * Build a PageMetricsCollector backed by a mocked KpiCollector that returns
     * the given rows from collectGscQueries() and applies real siteNameFromUrl logic.
     */
    private function makeService(Monitor $monitor, array $rows): PageMetricsCollector
    {
        $collector = $this->mock(KpiCollector::class, function ($mock) use ($monitor, $rows) {
            $mock->shouldReceive('collectGscQueries')
                ->with($monitor)
                ->andReturn($rows);

            $mock->shouldReceive('collectGscPages')->andReturn([]);

            $mock->shouldReceive('siteNameFromUrl')
                ->andReturnUsing(function (string $url): string {
                    $host = parse_url($url, PHP_URL_HOST) ?? $url;

                    return ltrim($host, 'www.');
                });
        });

        return new PageMetricsCollector($collector);
    }
}
