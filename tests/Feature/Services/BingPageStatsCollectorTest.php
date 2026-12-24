<?php

namespace Tests\Feature\Services;

use App\Models\BingPageStat;
use App\Models\Site;
use App\Services\Seo\BingPageStatsCollector;
use App\Support\PageUrlKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class BingPageStatsCollectorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-18 05:00:00');
        config(['services.bing.api_key' => 'fake-bing-key']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Shape of a real GetPageStats row. */
    private function row(string $page, string $week, int $clicks, int $impressions, float $clickPos = -1, float $imprPos = 5): array
    {
        return [
            '__type' => 'QueryStats:#Microsoft.Bing.Webmaster.Api',
            'AvgClickPosition' => $clickPos,
            'AvgImpressionPosition' => $imprPos,
            'Clicks' => $clicks,
            'Date' => '/Date('.Carbon::parse($week, 'UTC')->valueOf().')/',
            'Impressions' => $impressions,
            'Query' => $page,
        ];
    }

    private function site(): Site
    {
        return Site::factory()->create(['bing_url' => 'https://example.com/']);
    }

    public function test_it_keeps_every_week_of_every_page(): void
    {
        Http::fake(['ssl.bing.com/*' => Http::response(['d' => [
            $this->row('https://example.com/a', '2026-06-12', 0, 5),
            $this->row('https://example.com/a', '2026-12-11', 3, 40, 4.5, 6),
            $this->row('https://example.com/b', '2026-12-11', 1, 10, 2, 3),
            ['Query' => '', 'Date' => '/Date(1781222400000)/', 'Clicks' => 9],
            ['Query' => 'https://example.com/c', 'Date' => 'garbage', 'Clicks' => 9],
        ]])]);
        $site = $this->site();

        $this->assertSame(3, app(BingPageStatsCollector::class)->collect($site));

        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/GetPageStats')
            && $r['siteUrl'] === 'https://example.com/');
        $this->assertSame(3, BingPageStat::where('site_id', $site->id)->count());

        $recent = BingPageStat::where('page', 'https://example.com/a')->where('week', '2026-12-11')->sole();
        $this->assertSame(3, $recent->clicks);
        $this->assertSame(40, $recent->impressions);
        $this->assertSame(4.5, $recent->avg_click_position);
        $this->assertSame(6.0, $recent->avg_impression_position);

        $old = BingPageStat::where('page', 'https://example.com/a')->where('week', '2026-06-12')->sole();
        $this->assertNull($old->avg_click_position, 'Bing reports -1 when there is no click to average.');
    }

    public function test_a_second_call_overwrites_instead_of_duplicating(): void
    {
        Http::fakeSequence('ssl.bing.com/*')
            ->push(['d' => [$this->row('https://example.com/a', '2026-12-04', 1, 10)]])
            ->push(['d' => [
                $this->row('https://example.com/a/', '2026-12-04', 2, 12),
                $this->row('https://example.com/a', '2026-12-11', 5, 30),
            ]]);
        $site = $this->site();
        $collector = app(BingPageStatsCollector::class);

        $collector->collect($site);
        $collector->collect($site);

        $this->assertSame(2, BingPageStat::count());
        $this->assertSame(2, BingPageStat::where('week', '2026-12-04')->sole()->clicks);
    }

    public function test_variants_of_one_page_are_merged_in_one_call(): void
    {
        Http::fake(['ssl.bing.com/*' => Http::response(['d' => [
            $this->row('https://example.com/a', '2026-12-11', 1, 10, 2, 4),
            $this->row('https://www.example.com/a/', '2026-12-11', 3, 30, 4, 8),
        ]])]);
        $site = $this->site();

        $this->assertSame(1, app(BingPageStatsCollector::class)->collect($site));

        $row = BingPageStat::sole();
        $this->assertSame(PageUrlKey::hash('https://example.com/a'), $row->page_hash);
        $this->assertSame(4, $row->clicks);
        $this->assertSame(40, $row->impressions);
        $this->assertSame(3.5, $row->avg_click_position);
        $this->assertSame(7.0, $row->avg_impression_position);
    }

    public function test_nothing_is_called_without_key_or_property(): void
    {
        Http::fake();

        $this->assertSame(0, app(BingPageStatsCollector::class)->collect(Site::factory()->create(['bing_url' => null])));
        config(['services.bing.api_key' => null]);
        $this->assertSame(0, app(BingPageStatsCollector::class)->collect($this->site()));

        Http::assertNothingSent();
    }

    public function test_a_bing_error_writes_nothing(): void
    {
        Http::fake(['ssl.bing.com/*' => Http::response('quota', 429)]);

        $this->assertSame(0, app(BingPageStatsCollector::class)->collect($this->site()));
        $this->assertSame(0, BingPageStat::count());
    }
}
