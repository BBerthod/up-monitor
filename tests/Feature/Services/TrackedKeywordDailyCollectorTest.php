<?php

namespace Tests\Feature\Services;

use App\Models\Site;
use App\Models\TrackedKeyword;
use App\Models\TrackedKeywordDaily;
use App\Services\Keywords\TrackedKeywordDailyCollector;
use App\Services\KpiCollector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TrackedKeywordDailyCollectorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-14 10:00:00');
        $this->mock(KpiCollector::class, function ($mock): void {
            $mock->shouldReceive('googleAccessTokenFor')->with(['https://www.googleapis.com/auth/webmasters.readonly'])->andReturn('fake-token');
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array<string, mixed> */
    private function row(string $query = 'tracked', string $country = 'usa', int $impressions = 100): array
    {
        return ['keys' => ['2026-11-10', $query, $country], 'clicks' => 10, 'impressions' => $impressions, 'ctr' => 10 / $impressions, 'position' => 8.5];
    }

    public function test_pagination_reads_a_second_page_and_filters_by_query_country_and_active_state(): void
    {
        $site = Site::factory()->create(['gsc_property' => 'sc-domain:example.com']);
        $tracked = TrackedKeyword::factory()->for($site)->create(['keyword' => 'tracked']);
        TrackedKeyword::factory()->for($site)->create(['keyword' => 'inactive', 'active' => false]);
        $first = array_fill(0, 25000, $this->row('untracked'));
        $first[0] = $this->row(' TRACKED ', 'usa');
        Http::fake(['www.googleapis.com/*' => Http::sequence()
            ->push(['rows' => $first])
            ->push(['rows' => [$this->row('tracked', 'fra'), $this->row('inactive'), $this->row('tracked', 'usa', 200)]])]);

        $this->assertSame(1, app(TrackedKeywordDailyCollector::class)->collect($site));
        Http::assertSentCount(2);
        foreach ([0, 25000] as $start) {
            Http::assertSent(fn (Request $r) => $r['startRow'] === $start && $r['rowLimit'] === 25000
                && $r['dimensions'] === ['date', 'query', 'country']
                && $r['startDate'] === '2026-11-04' && $r['endDate'] === '2026-11-12'
                && str_contains($r->url(), urlencode('sc-domain:example.com')));
        }
        $this->assertDatabaseCount('tracked_keyword_daily', 1);
        $this->assertSame(300, $tracked->fresh()->gsc_impressions_28d);
        $this->assertSame('2026-11-10', $tracked->fresh()->last_seen_top20_at->toDateString());
    }

    public function test_revisions_replace_the_same_day_and_totals_use_28_calendar_days(): void
    {
        $site = Site::factory()->create(['gsc_property' => 'sc-domain:example.com']);
        $tracked = TrackedKeyword::factory()->for($site)->create(['keyword' => 'tracked']);
        TrackedKeywordDaily::factory()->for($tracked)->create(['day' => '2026-10-17', 'impressions' => 50]);
        TrackedKeywordDaily::factory()->for($tracked)->create(['day' => '2026-10-18', 'impressions' => 70]);
        Http::fake(['www.googleapis.com/*' => Http::sequence()
            ->push(['rows' => [$this->row()]])->push(['rows' => [$this->row(impressions: 200)]])]);
        $collector = app(TrackedKeywordDailyCollector::class);
        $this->assertSame(1, $collector->collect($site));
        $this->assertSame(1, $collector->collect($site));
        $this->assertDatabaseCount('tracked_keyword_daily', 3);
        $this->assertDatabaseHas('tracked_keyword_daily', ['tracked_keyword_id' => $tracked->id, 'day' => '2026-11-10', 'impressions' => 200, 'page' => null]);
        $this->assertSame(270, $tracked->fresh()->gsc_impressions_28d);
    }

    public function test_accent_variants_of_the_same_day_are_aggregated_with_a_weighted_position(): void
    {
        $site = Site::factory()->create(['gsc_property' => 'sc-domain:example.com']);
        $tracked = TrackedKeyword::factory()->for($site)->create(['keyword' => 'énigme difficile']);
        $plain = ['keys' => ['2026-11-10', 'enigme difficile', 'usa'], 'clicks' => 2, 'impressions' => 100, 'position' => 10.0];
        $accent = ['keys' => ['2026-11-10', 'énigme difficile', 'usa'], 'clicks' => 3, 'impressions' => 300, 'position' => 2.0];
        Http::fake(['www.googleapis.com/*' => Http::response(['rows' => [$plain, $accent]])]);

        $this->assertSame(1, app(TrackedKeywordDailyCollector::class)->collect($site));
        $this->assertDatabaseCount('tracked_keyword_daily', 1);
        $this->assertDatabaseHas('tracked_keyword_daily', ['tracked_keyword_id' => $tracked->id, 'day' => '2026-11-10', 'clicks' => 5, 'impressions' => 400, 'position' => 4.0]);
        $this->assertSame(400, $tracked->fresh()->gsc_impressions_28d);
    }

    public function test_no_active_keyword_sends_no_http_request(): void
    {
        Http::fake();
        $site = Site::factory()->create();
        $this->assertSame(0, app(TrackedKeywordDailyCollector::class)->collect($site));
        TrackedKeyword::factory()->for($site)->create(['active' => false]);
        $this->assertSame(0, app(TrackedKeywordDailyCollector::class)->collect($site));
        Http::assertNothingSent();
    }

    public function test_http_error_returns_zero_without_writing_or_throwing(): void
    {
        $site = Site::factory()->create(['gsc_property' => 'sc-domain:example.com']);
        TrackedKeyword::factory()->for($site)->create();
        Http::fake(['www.googleapis.com/*' => Http::response([], 503)]);
        $this->assertSame(0, app(TrackedKeywordDailyCollector::class)->collect($site));
        $this->assertDatabaseCount('tracked_keyword_daily', 0);
    }

    public function test_row_cap_stops_pagination_and_an_empty_result_resets_stale_impressions(): void
    {
        config(['monitoring.keyword_serp.gsc_daily_max_rows' => 25000]);
        $site = Site::factory()->create(['gsc_property' => 'sc-domain:example.com']);
        $tracked = TrackedKeyword::factory()->for($site)->create(['gsc_impressions_28d' => 99]);
        Http::fake(['www.googleapis.com/*' => Http::response(['rows' => array_fill(0, 25000, $this->row('unknown'))])]);
        $this->assertSame(0, app(TrackedKeywordDailyCollector::class)->collect($site));
        Http::assertSentCount(1);
        $this->assertSame(0, $tracked->fresh()->gsc_impressions_28d);
    }

    public function test_a_failure_on_the_second_page_does_not_store_the_first_page(): void
    {
        $site = Site::factory()->create(['gsc_property' => 'sc-domain:example.com']);
        TrackedKeyword::factory()->for($site)->create(['keyword' => 'tracked']);
        $first = array_fill(0, 25000, $this->row('untracked'));
        $first[0] = $this->row();
        Http::fake(['www.googleapis.com/*' => Http::sequence()
            ->push(['rows' => $first])->push([], 503)]);

        $this->assertSame(0, app(TrackedKeywordDailyCollector::class)->collect($site));
        Http::assertSentCount(2);
        $this->assertDatabaseCount('tracked_keyword_daily', 0);
    }
}
