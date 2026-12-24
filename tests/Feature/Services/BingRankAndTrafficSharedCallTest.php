<?php

namespace Tests\Feature\Services;

use App\Models\Site;
use App\Services\KpiCollector;
use App\Services\SeoDailyCollector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The 28-day Bing aggregate and the per-day Bing series read the same
 * GetRankAndTrafficStats answer: one Bing call per site and per day.
 */
class BingRankAndTrafficSharedCallTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-18 03:00:00');
        config(['services.bing.api_key' => 'fake-bing-key']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function site(): Site
    {
        return Site::factory()->create([
            'primary_domain' => 'example.com',
            'domains' => ['example.com'],
            'bing_url' => 'https://example.com/',
            'gsc_property' => null,
            'ga4_property' => null,
        ]);
    }

    private function rankCalls(): int
    {
        return count(Http::recorded(fn (Request $r) => str_contains($r->url(), 'GetRankAndTrafficStats')));
    }

    public function test_both_collectors_share_one_call_and_keep_every_figure(): void
    {
        Http::fake([
            'ssl.bing.com/*' => Http::response(['d' => [
                ['Clicks' => 4, 'Impressions' => 100, 'Date' => '/Date('.now()->subDays(3)->startOfDay()->valueOf().')/'],
                ['Clicks' => 2, 'Impressions' => 50, 'Date' => '/Date('.now()->subDays(4)->startOfDay()->valueOf().')/'],
            ]]),
            '*' => Http::response('', 200),
        ]);
        $site = $this->site();

        app(KpiCollector::class)->collectForSite($site);
        $this->assertSame(2, app(SeoDailyCollector::class)->collectBing($site));

        $this->assertSame(1, $this->rankCalls());
        $this->assertDatabaseHas('kpi_snapshots', ['site_id' => $site->id, 'metric' => 'bing_clicks_28d', 'value' => 6]);
        $this->assertDatabaseHas('seo_daily', ['site_id' => $site->id, 'engine' => 'bing', 'day' => '2026-12-15', 'clicks' => 4]);
        $this->assertDatabaseHas('seo_daily', ['site_id' => $site->id, 'engine' => 'bing', 'day' => '2026-12-14', 'clicks' => 2]);
    }

    public function test_a_failed_call_is_not_cached_so_the_next_reader_retries(): void
    {
        Http::fakeSequence('ssl.bing.com/*')
            ->push('busy', 503)
            ->push(['d' => [['Clicks' => 1, 'Impressions' => 10, 'Date' => '/Date('.now()->subDays(3)->startOfDay()->valueOf().')/']]]);
        $site = $this->site();

        $this->assertSame(0, app(SeoDailyCollector::class)->collectBing($site));
        $this->assertSame(1, app(SeoDailyCollector::class)->collectBing($site));
        $this->assertSame(2, $this->rankCalls());
    }

    public function test_the_next_day_calls_bing_again(): void
    {
        Http::fake(['ssl.bing.com/*' => Http::response(['d' => []])]);
        $collector = app(KpiCollector::class);

        $collector->bingRankAndTrafficRows('https://example.com/');
        $collector->bingRankAndTrafficRows('https://example.com/');
        Carbon::setTestNow('2026-12-19 03:00:00');
        $collector->bingRankAndTrafficRows('https://example.com/');

        $this->assertSame(2, $this->rankCalls());
    }
}
