<?php

namespace Tests\Feature\Services;

use App\Models\PageRevenueDaily;
use App\Models\Site;
use App\Services\KpiCollector;
use App\Services\Seo\PageRevenueCollector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Mockery\MockInterface;
use Tests\TestCase;

class PageRevenueCollectorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        $this->mock(KpiCollector::class, function (MockInterface $mock): void {
            $mock->shouldReceive('googleAccessTokenFor')->with(['https://www.googleapis.com/auth/analytics.readonly'])->andReturn('token');
        });
    }

    private function row(string $path, array $metrics): array
    {
        return [
            'dimensionValues' => [['value' => now()->subDay()->format('Ymd')], ['value' => $path]],
            'metricValues' => array_map(fn ($value): array => ['value' => (string) $value], $metrics),
        ];
    }

    public function test_parsing_pagination_currency_and_upsert_of_revised_reports(): void
    {
        $site = Site::factory()->create(['ga4_property' => 'p123']);
        $day = now()->subDay();
        $stale = PageRevenueDaily::factory()->for($site)->create(['page_path' => '/removed']);
        Http::fake(['analyticsdata.googleapis.com/*' => Http::sequence()
            ->push(['rowCount' => 3, 'metadata' => ['currencyCode' => 'USD'], 'rows' => [$this->row('/a', [12, 3, '4.1234', '1.2345'])]])
            ->push(['rowCount' => 3, 'rows' => [$this->row('/b', [2, 1, 0, 0]), $this->row('/zero', [0, 0, 1, 0])]])
            ->push(['rows' => [$this->row('/a', [15, 4, '6.5000', 0])]]),
        ]);
        $collector = app(PageRevenueCollector::class);
        $this->assertSame(2, $collector->collect($site, $day, $day));
        $a = PageRevenueDaily::where('page_path', '/a')->sole();
        $this->assertSame($day->toDateString(), $a->fresh()->day->toDateString());
        $this->assertSame(12, $a->sessions);
        $this->assertSame(3, $a->key_events);
        $this->assertSame('4.1234', $a->total_revenue);
        $this->assertSame('1.2345', $a->ad_revenue);
        $this->assertSame('USD', $a->currency);
        $this->assertSame(hash('sha256', '/a'), $a->path_hash);
        $this->assertNull($stale->fresh());
        $this->assertSame(1, $collector->collect($site, $day, $day));
        $this->assertSame(1, PageRevenueDaily::count());
        $this->assertSame(15, $a->fresh()->sessions);
        $this->assertSame('6.5000', $a->fresh()->total_revenue);
        $this->assertNull($a->fresh()->currency);
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'properties/123:runReport')
            && $request['dimensions'] === [['name' => 'date'], ['name' => 'landingPage']]
            && $request['metrics'] === [['name' => 'sessions'], ['name' => 'keyEvents'], ['name' => 'totalRevenue'], ['name' => 'totalAdRevenue']]
            && $request['orderBys'][0] === ['metric' => ['metricName' => 'sessions'], 'desc' => true]
            && $request['limit'] === 5000);
        Http::assertSent(fn (Request $request): bool => $request['offset'] === 1 && $request['limit'] === 4999);
    }

    public function test_an_unavailable_ad_metric_retries_without_it(): void
    {
        $site = Site::factory()->create(['ga4_property' => '123']);
        Http::fake(['analyticsdata.googleapis.com/*' => Http::sequence()
            ->push(['error' => ['message' => 'totalAdRevenue unavailable: no AdSense linked']], 400)
            ->push(['metadata' => ['currencyCode' => 'EUR'], 'rows' => [$this->row('/', [5, 2, '8.2500'])]]),
        ]);
        $this->assertSame(1, app(PageRevenueCollector::class)->collect($site, now()->subDay(), now()->subDay()));
        $row = PageRevenueDaily::sole();
        $this->assertSame('0.0000', $row->ad_revenue);
        $this->assertSame('8.2500', $row->total_revenue);
        $this->assertSame('EUR', $row->currency);
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request): bool => $request['metrics'] === [['name' => 'sessions'], ['name' => 'keyEvents'], ['name' => 'totalRevenue']]);
    }

    public function test_unrelated_errors_do_not_trigger_the_fallback_or_overwrite_data(): void
    {
        $site = Site::factory()->create(['ga4_property' => '123']);
        $old = PageRevenueDaily::factory()->for($site)->create();
        Http::fake(['analyticsdata.googleapis.com/*' => Http::response(['error' => ['message' => 'Permission denied']], 403)]);
        try {
            app(PageRevenueCollector::class)->collect($site, now()->subDay(), now()->subDay());
            $this->fail('Expected the report to fail.');
        } catch (RequestException) {
            Http::assertSentCount(1);
            $this->assertSame('10.0000', $old->fresh()->total_revenue);
        }
    }

    public function test_landing_pages_that_normalize_to_one_path_are_stored_as_one_row(): void
    {
        $site = Site::factory()->create(['ga4_property' => '123']);
        Http::fake(['analyticsdata.googleapis.com/*' => Http::response(['metadata' => ['currencyCode' => 'EUR'], 'rows' => [
            $this->row('/charades', [186, 2, '1.0000', '0.5000']),
            $this->row('/charades/', [4, 1, '0.2500', '0.1000']),
            $this->row('/%C3%A9t%C3%A9', [3, 0, 0, 0]),
            $this->row('/', [9, 0, 0, 0]),
        ]])]);
        $this->assertSame(3, app(PageRevenueCollector::class)->collect($site, now()->subDay(), now()->subDay()));
        $charades = PageRevenueDaily::where('page_path', '/charades')->sole();
        $this->assertSame(190, $charades->sessions);
        $this->assertSame(3, $charades->key_events);
        $this->assertSame('1.2500', $charades->total_revenue);
        $this->assertSame('0.6000', $charades->ad_revenue);
        $this->assertSame(hash('sha256', '/charades'), $charades->path_hash);
        $this->assertSame(3, PageRevenueDaily::where('page_path', '/été')->sole()->sessions);
        $this->assertSame(9, PageRevenueDaily::where('page_path', '/')->sole()->sessions);
    }

    public function test_no_property_makes_no_call(): void
    {
        Http::fake();
        config(['services.google.ga4_property_id' => '999']);
        $site = Site::factory()->create(['ga4_property' => null]);
        $this->assertSame(0, app(PageRevenueCollector::class)->collect($site, now()->subDays(3), now()->subDay()));
        Http::assertNothingSent();
    }

    public function test_daily_cap_stops_pagination_at_five_thousand(): void
    {
        $site = Site::factory()->create(['ga4_property' => '123']);
        $rows = [];
        for ($i = 0; $i < 5000; $i++) {
            $rows[] = $this->row('/page-'.$i, [5001 - $i, 0, 0, 0]);
        }
        Http::fake(['analyticsdata.googleapis.com/*' => Http::response(['rowCount' => 6000, 'rows' => $rows])]);
        $this->assertSame(5000, app(PageRevenueCollector::class)->collect($site, now()->subDay(), now()->subDay()));
        Http::assertSentCount(1);
        $this->assertSame(5000, PageRevenueDaily::count());
    }
}
