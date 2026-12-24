<?php

namespace Tests\Feature\Services\Seo;

use App\Enums\InsightDomain;
use App\Enums\InsightSeverity;
use App\Enums\InsightType;
use App\Models\Insight;
use App\Models\SerpSnapshot;
use App\Models\Site;
use App\Models\TrackedKeyword;
use App\Models\UrlIndexState;
use App\Services\KpiCollector;
use App\Services\Seo\UrlInspectionCollector;
use App\Support\CircuitBreaker;
use App\Support\InsightReportText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Mockery;
use Tests\TestCase;

class UrlInspectionCollectorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        Cache::flush();
        $kpi = Mockery::mock(KpiCollector::class);
        $kpi->shouldReceive('googleAccessTokenFor')->with(['https://www.googleapis.com/auth/webmasters.readonly'])->andReturn('test-token');
        $this->app->instance(KpiCollector::class, $kpi);
    }

    private function target(Site $site, string $path): string
    {
        $url = 'https://example.com/'.$path;
        TrackedKeyword::factory()->for($site)->create(['target_url' => $url]);

        return $url;
    }

    private function state(Site $site, string $url, int $days, string $verdict = 'PASS'): UrlIndexState
    {
        return UrlIndexState::factory()->for($site)->create(['url' => $url, 'inspected_at' => now()->subDays($days), 'verdict' => $verdict]);
    }

    private function response(string $verdict = 'PASS'): array
    {
        return ['inspectionResult' => ['indexStatusResult' => [
            'verdict' => $verdict, 'coverageState' => 'Submitted and indexed',
            'indexingState' => 'INDEXING_ALLOWED', 'robotsTxtState' => 'ALLOWED',
            'pageFetchState' => 'SUCCESSFUL', 'lastCrawlTime' => '2026-11-01T12:34:56Z',
            'googleCanonical' => 'https://example.com/canonical', 'userCanonical' => 'https://example.com/user',
            'crawledAs' => 'MOBILE',
        ]]];
    }

    public function test_never_inspected_pages_come_first_then_oldest_with_a_budget_and_exact_property(): void
    {
        $site = Site::factory()->create(['gsc_property' => 'sc-domain:example.com']);
        $never = $this->target($site, 'z-never');
        $oldest = $this->target($site, 'a-oldest');
        $newer = $this->target($site, 'b-newer');
        $this->state($site, $oldest, 20);
        $this->state($site, $newer, 10);
        Http::fake(['searchconsole.googleapis.com/*' => Http::response($this->response())]);

        $this->assertSame(2, app(UrlInspectionCollector::class)->collect($site, 2));
        $this->assertSame([$never, $oldest], Http::recorded()->map(fn ($pair) => $pair[0]['inspectionUrl'])->all());
        Http::assertSent(fn ($request) => $request['siteUrl'] === 'sc-domain:example.com' && $request->hasHeader('Authorization', 'Bearer test-token'));
        $state = UrlIndexState::where('url', $never)->firstOrFail()->fresh();
        $this->assertTrue($state->inspected_at->equalTo(now()));
        $this->assertSame('2026-11-01T12:34:56+00:00', $state->last_crawl_at->toIso8601String());
        $this->assertSame('INDEXING_ALLOWED', $state->indexing_state);
        $this->assertSame('ALLOWED', $state->robots_txt_state);
        $this->assertSame('SUCCESSFUL', $state->page_fetch_state);
        $this->assertSame('Submitted and indexed', $state->coverage_state);
        $this->assertSame('https://example.com/canonical', $state->google_canonical);
        $this->assertSame('https://example.com/user', $state->user_canonical);
        $this->assertSame(hash('sha256', $never), $state->url_hash);
    }

    public function test_minimum_interval_includes_the_exact_seven_day_boundary(): void
    {
        $site = Site::factory()->create(['gsc_property' => 'https://example.com/']);
        $recent = $this->target($site, 'recent');
        $due = $this->target($site, 'due');
        $this->state($site, $recent, 20);
        $this->state($site, $recent, 6);
        $this->state($site, $due, 7);
        Http::fake(['searchconsole.googleapis.com/*' => Http::response($this->response())]);

        $this->assertSame(1, app(UrlInspectionCollector::class)->collect($site, 10));
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request['inspectionUrl'] === $due && $request['siteUrl'] === 'https://example.com/');
    }

    public function test_429_stops_the_site_without_recording_an_inspection(): void
    {
        $site = Site::factory()->create(['gsc_property' => 'sc-domain:example.com']);
        $this->target($site, 'a');
        $this->target($site, 'b');
        Http::fake(['searchconsole.googleapis.com/*' => Http::sequence()->push([], 429)->push($this->response())]);

        $this->assertSame(0, app(UrlInspectionCollector::class)->collect($site, 10));
        Http::assertSentCount(1);
        $this->assertDatabaseCount('url_index_states', 0);
    }

    public function test_daily_budget_is_shared_by_repeated_passes_and_zero_disables_inspections(): void
    {
        config(['monitoring.url_inspection.daily_budget_per_site' => 1]);
        $site = Site::factory()->create(['gsc_property' => 'sc-domain:example.com']);
        $this->target($site, 'a');
        $this->target($site, 'b');
        Http::fake(['searchconsole.googleapis.com/*' => Http::response($this->response())]);
        $collector = app(UrlInspectionCollector::class);
        $this->assertSame(1, $collector->collect($site, 10));
        $this->assertSame(0, $collector->collect($site, 10));
        Http::assertSentCount(1);
        Cache::flush();
        config(['monitoring.url_inspection.daily_budget_per_site' => 0]);
        $this->assertSame(0, $collector->collect($site, 10));
        Http::assertSentCount(1);
    }

    public function test_property_quotas_prevent_requests_across_sites_sharing_the_property(): void
    {
        $property = 'sc-domain:example.com';
        $site = Site::factory()->create(['gsc_property' => $property]);
        $this->target($site, 'a');
        $propertyKey = 'url-inspection:property:'.hash('sha256', $property);
        Http::fake();
        $collector = app(UrlInspectionCollector::class);
        RateLimiter::increment($propertyKey.':minute', 60, 600);
        $this->assertSame(0, $collector->collect($site, 200));
        Cache::flush();
        RateLimiter::increment($propertyKey.':'.now()->toDateString(), 86400, 2000);
        $other = Site::factory()->create(['gsc_property' => $property]);
        $this->target($other, 'b');
        $this->assertSame(0, $collector->collect($other, 200));
        Http::assertNothingSent();
    }

    public function test_no_request_without_an_explicit_gsc_property(): void
    {
        $site = Site::factory()->create(['gsc_property' => null, 'primary_domain' => 'example.com']);
        $this->target($site, 'a');
        Http::fake();

        $this->assertSame(0, app(UrlInspectionCollector::class)->collect($site, 10));
        Http::assertNothingSent();
    }

    public function test_no_request_without_google_credentials_or_when_the_circuit_is_open(): void
    {
        $site = Site::factory()->create(['gsc_property' => 'sc-domain:example.com']);
        $this->target($site, 'a');
        $kpi = Mockery::mock(KpiCollector::class);
        $kpi->shouldReceive('googleAccessTokenFor')->once()->andReturnNull();
        $this->app->instance(KpiCollector::class, $kpi);
        Http::fake();
        $collector = app(UrlInspectionCollector::class);
        $this->assertSame(0, $collector->collect($site, 10));
        CircuitBreaker::recordFailure('url-inspection:'.$site->id, 1);
        $this->assertSame(0, $collector->collect($site, 10));
        Http::assertNothingSent();
    }

    public function test_deindexing_insight_is_grouped_purged_and_only_uses_target_transitions(): void
    {
        $site = Site::factory()->create(['gsc_property' => 'sc-domain:example.com']);
        foreach (['a', 'b'] as $path) {
            $this->state($site, $this->target($site, $path), 8);
        }
        $keyword = TrackedKeyword::factory()->for($site)->create(['tier' => 'daily']);
        SerpSnapshot::factory()->for($keyword, 'trackedKeyword')->create(['our_url' => 'https://example.com/not-a-target']);
        $this->state($site, 'https://example.com/not-a-target', 8);
        $this->state($site, $this->target($site, 'already-failed'), 8, 'FAIL');
        $old = Insight::factory()->create(['team_id' => $site->team_id, 'site_id' => $site->id, 'type' => InsightType::TARGET_PAGE_DEINDEXED]);
        $acknowledged = Insight::factory()->create(['team_id' => $site->team_id, 'site_id' => $site->id, 'type' => InsightType::TARGET_PAGE_DEINDEXED, 'acknowledged_at' => now()]);
        Http::fake(fn ($request) => Http::response($this->response($request['inspectionUrl'] === 'https://example.com/b' ? 'PARTIAL' : 'FAIL')));
        $collector = app(UrlInspectionCollector::class);

        $this->assertSame(4, $collector->collect($site, 10));
        $this->assertDatabaseMissing('insights', ['id' => $old->id]);
        $open = Insight::where('type', InsightType::TARGET_PAGE_DEINDEXED)->whereNull('acknowledged_at')->get();
        $this->assertCount(1, $open);
        $this->assertCount(2, $open[0]->payload['findings']);
        $this->assertSame(InsightSeverity::WARNING, $open[0]->severity);
        $this->assertSame(InsightDomain::SEO_BUSINESS, $open[0]->type->domain());
        $this->assertStringContainsString('page cible', InsightReportText::for($open[0]));
        $this->assertTrue($open[0]->fresh()->detected_at->equalTo(now()));
        $this->assertSame(0, $collector->collect($site, 0));
        $this->assertSame(2, Insight::where('type', InsightType::TARGET_PAGE_DEINDEXED)->count());
        $this->assertNotNull($acknowledged->fresh());
        $this->travel(1)->seconds();
        foreach (['a', 'b'] as $path) {
            $this->state($site, 'https://example.com/'.$path, 0, 'PARTIAL');
        }
        $collector->collect($site, 0);
        $this->assertSame(0, Insight::where('type', InsightType::TARGET_PAGE_DEINDEXED)->whereNull('acknowledged_at')->count());
    }
}
