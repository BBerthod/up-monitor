<?php

namespace Tests\Feature\Services\Seo;

use App\Models\Site;
use App\Models\TrackedKeyword;
use App\Models\UrlCruxSnapshot;
use App\Services\Seo\UrlCruxCollector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class UrlCruxCollectorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        Cache::flush();
        config(['services.google.pagespeed_api_key' => 'test-crux', 'services.google.pagespeed_api_keys' => null]);
    }

    public function test_daily_pages_are_parsed_with_all_five_percentiles_and_the_collection_date(): void
    {
        $site = Site::factory()->create();
        TrackedKeyword::factory()->for($site)->create(['tier' => 'daily', 'target_url' => 'http://EXAMPLE.com/daily#target']);
        TrackedKeyword::factory()->for($site)->create(['tier' => 'weekly', 'target_url' => 'https://example.com/weekly']);
        $metrics = [];
        foreach (['largest_contentful_paint' => 2400, 'interaction_to_next_paint' => 170, 'cumulative_layout_shift' => '0.125', 'first_contentful_paint' => 1600, 'experimental_time_to_first_byte' => 600] as $name => $value) {
            $metrics[$name] = ['percentiles' => ['p75' => $value]];
        }
        Http::fake(['chromeuxreport.googleapis.com/*' => Http::response(['record' => [
            'metrics' => $metrics, 'collectionPeriod' => ['lastDate' => ['year' => 2026, 'month' => 11, 'day' => 12]],
        ]])]);

        $this->assertSame(1, app(UrlCruxCollector::class)->collect($site));
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request['url'] === 'https://example.com/daily' && $request['formFactor'] === 'PHONE' && str_contains($request->url(), 'key=test-crux'));
        $snapshot = UrlCruxSnapshot::firstOrFail()->fresh();
        $this->assertTrue($snapshot->has_data);
        $this->assertSame(2400, $snapshot->lcp_ms);
        $this->assertSame(170, $snapshot->inp_ms);
        $this->assertSame('0.125', $snapshot->cls);
        $this->assertSame(1600, $snapshot->fcp_ms);
        $this->assertSame(600, $snapshot->ttfb_ms);
        $this->assertSame('2026-11-12', $snapshot->collection_period_end->toDateString());
        $this->assertTrue($snapshot->captured_at->equalTo(now()));
    }

    public function test_404_records_absence_of_data_and_is_not_retried_until_a_week_later(): void
    {
        $site = Site::factory()->create();
        TrackedKeyword::factory()->for($site)->create(['tier' => 'daily', 'target_url' => 'https://example.com/page']);
        Http::fake(['chromeuxreport.googleapis.com/*' => Http::response([], 404)]);
        $collector = app(UrlCruxCollector::class);
        $this->assertSame(1, $collector->collect($site));
        $snapshot = UrlCruxSnapshot::firstOrFail()->fresh();
        $this->assertFalse($snapshot->has_data);
        foreach (['lcp_ms', 'inp_ms', 'cls', 'fcp_ms', 'ttfb_ms', 'collection_period_end'] as $attribute) {
            $this->assertNull($snapshot->$attribute);
        }
        $this->travel(6)->days();
        $this->assertSame(0, $collector->collect($site));
        $this->travel(1)->days();
        $this->assertSame(1, $collector->collect($site));
        Http::assertSentCount(2);
        $this->assertDatabaseCount('url_crux_snapshots', 2);
    }

    public function test_no_key_means_no_call_and_the_existing_key_list_is_supported(): void
    {
        $site = Site::factory()->create();
        TrackedKeyword::factory()->for($site)->create(['tier' => 'daily', 'target_url' => 'https://example.com/page']);
        config(['services.google.pagespeed_api_key' => null]);
        Http::fake(['chromeuxreport.googleapis.com/*' => Http::response([], 404)]);
        $collector = app(UrlCruxCollector::class);
        $this->assertSame(0, $collector->collect($site));
        Http::assertNothingSent();
        config(['services.google.pagespeed_api_keys' => ' first-key,second-key']);
        $this->assertSame(1, $collector->collect($site));
        Http::assertSent(fn ($request) => str_contains($request->url(), 'key=first-key'));
    }
}
