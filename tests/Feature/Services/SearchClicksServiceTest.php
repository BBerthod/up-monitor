<?php

namespace Tests\Feature\Services;

use App\Models\SeoDaily;
use App\Models\Site;
use App\Models\Team;
use App\Services\SearchClicksService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class SearchClicksServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-11-14 12:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function site(): Site
    {
        return Site::factory()->create(['team_id' => Team::factory()->create()->id]);
    }

    /**
     * One row per day from $from to $to (inclusive), $clicks each.
     */
    private function fill(Site $site, string $engine, string $from, string $to, int $clicks): void
    {
        for ($day = Carbon::parse($from); $day->lte(Carbon::parse($to)); $day->addDay()) {
            SeoDaily::factory()->create([
                'site_id' => $site->id,
                'engine' => $engine,
                'day' => $day->toDateString(),
                'clicks' => $clicks,
            ]);
        }
    }

    private function service(): SearchClicksService
    {
        return app(SearchClicksService::class);
    }

    public function test_sums_both_engines_and_compares_with_the_previous_window(): void
    {
        $site = $this->site();
        // 60 days of history ending 2 days ago (Google) and 3 days ago (Bing).
        $this->fill($site, 'google', '2026-09-15', '2026-11-12', 10);
        $this->fill($site, 'bing', '2026-09-15', '2026-11-11', 1);

        $result = $this->service()->forSite($site);

        $this->assertSame(280, $result['google']['clicks']);
        $this->assertSame(280, $result['google']['previous']);
        $this->assertSame('2026-11-12', $result['google']['to']);
        $this->assertSame(28, $result['bing']['clicks']);
        $this->assertSame(28, $result['bing']['previous']);
        $this->assertSame('2026-11-11', $result['bing']['to']);
        $this->assertSame(308, $result['total']);
        $this->assertSame(308, $result['previous']);
        $this->assertSame(0.0, $result['change_pct']);
    }

    public function test_change_pct_is_rounded_to_one_decimal(): void
    {
        $site = $this->site();
        // Previous window (28 days) at 3 a day = 84, current at 4 a day = 112.
        $this->fill($site, 'google', '2026-09-17', '2026-10-15', 3);
        $this->fill($site, 'google', '2026-10-16', '2026-11-12', 4);
        // Rows before the previous window must not count: 29 days before 2026-10-16 is out.
        $this->fill($site, 'google', '2026-09-10', '2026-09-16', 100);

        $result = $this->service()->forSite($site);

        $this->assertSame(112, $result['total']);
        $this->assertSame(84, $result['previous']);
        $this->assertSame(33.3, $result['change_pct']);
    }

    public function test_single_engine_gives_a_null_other_engine(): void
    {
        $site = $this->site();
        $this->fill($site, 'bing', '2026-09-15', '2026-11-12', 2);

        $result = $this->service()->forSite($site);

        $this->assertNull($result['google']);
        $this->assertSame(56, $result['total']);
        $this->assertSame(56, $result['previous']);
        $this->assertSame(56, $result['bing']['clicks']);
    }

    public function test_previous_is_absent_when_one_engine_has_too_little_history(): void
    {
        $site = $this->site();
        $this->fill($site, 'google', '2026-09-15', '2026-11-12', 10);
        // Bing only started 40 days ago: no full previous window.
        $this->fill($site, 'bing', '2026-10-03', '2026-11-12', 1);

        $result = $this->service()->forSite($site);

        $this->assertSame(308, $result['total']);
        $this->assertSame(280, $result['google']['previous']);
        $this->assertNull($result['bing']['previous']);
        $this->assertNull($result['previous']);
        $this->assertNull($result['change_pct']);
    }

    public function test_previous_needs_a_row_on_the_first_day_of_the_previous_window(): void
    {
        $site = $this->site();
        // Last day 2026-11-12: previous window starts 2026-09-18. History from 2026-09-19 is one day short.
        $this->fill($site, 'google', '2026-09-19', '2026-11-12', 10);

        $this->assertNull($this->service()->forSite($site)['previous']);

        $this->fill($site, 'google', '2026-09-18', '2026-09-18', 10);

        $this->assertNotNull($this->service()->forSite($site)['previous']);
    }

    public function test_change_pct_is_null_when_previous_is_zero(): void
    {
        $site = $this->site();
        $this->fill($site, 'google', '2026-09-17', '2026-10-15', 0);
        $this->fill($site, 'google', '2026-10-16', '2026-11-12', 5);

        $result = $this->service()->forSite($site);

        $this->assertSame(0, $result['previous']);
        $this->assertNull($result['change_pct']);
    }

    public function test_an_engine_stale_for_more_than_ten_days_is_ignored(): void
    {
        $site = $this->site();
        $this->fill($site, 'google', '2026-09-15', '2026-11-12', 10);
        // Last Bing row 2026-11-03: 11 days before today (2026-11-14).
        $this->fill($site, 'bing', '2026-09-15', '2026-11-03', 1);

        $result = $this->service()->forSite($site);

        $this->assertNull($result['bing']);
        $this->assertSame(280, $result['total']);
        $this->assertSame(280, $result['previous']);

        // 10 days old is still counted.
        $this->fill($site, 'bing', '2026-11-04', '2026-11-04', 1);

        $this->assertNotNull($this->service()->forSite($site)['bing']);
    }

    public function test_no_engine_gives_a_null_total(): void
    {
        $site = $this->site();

        $this->assertSame(
            ['total' => null, 'previous' => null, 'change_pct' => null, 'google' => null, 'bing' => null],
            $this->service()->forSite($site),
        );

        $this->fill($site, 'google', '2026-08-01', '2026-09-01', 10);

        $this->assertNull($this->service()->forSite($site)['total']);
    }

    public function test_windows_are_independent_per_engine_and_sites_do_not_mix(): void
    {
        $site = $this->site();
        $other = $this->site();
        $this->fill($site, 'google', '2026-09-15', '2026-11-12', 10);
        $this->fill($site, 'bing', '2026-09-15', '2026-11-08', 1);
        $this->fill($other, 'google', '2026-09-15', '2026-11-12', 99);

        $results = $this->service()->forSites([$site->id, $other->id, $site->id]);

        $this->assertCount(2, $results);
        // Bing ends 4 days earlier: its own 28 days, not Google's.
        $this->assertSame(28, $results[$site->id]['bing']['clicks']);
        $this->assertSame('2026-11-08', $results[$site->id]['bing']['to']);
        $this->assertSame(308, $results[$site->id]['total']);
        $this->assertSame(99 * 28, $results[$other->id]['total']);
        $this->assertNull($results[$other->id]['bing']);
    }

    public function test_as_of_reads_the_figures_of_a_past_date(): void
    {
        $site = $this->site();
        $this->fill($site, 'google', '2026-08-01', '2026-11-12', 10);

        $result = $this->service()->forSite($site, Carbon::parse('2026-10-10'));

        $this->assertSame('2026-10-10', $result['google']['to']);
        $this->assertSame(280, $result['total']);
    }

    public function test_daily_series_adds_the_engines_and_stops_on_the_last_common_day(): void
    {
        $site = $this->site();
        $this->fill($site, 'google', '2026-11-01', '2026-11-12', 10);
        $this->fill($site, 'bing', '2026-11-01', '2026-11-10', 1);

        $series = $this->service()->dailySeries($site);

        $this->assertSame('2026-11-01', $series[0]['day']);
        $this->assertSame(['day' => '2026-11-10', 'clicks' => 11, 'google' => 10, 'bing' => 1], end($series));
        $this->assertCount(10, $series);
    }

    public function test_daily_series_respects_the_number_of_days_and_ignores_a_stale_engine(): void
    {
        $site = $this->site();
        $this->fill($site, 'google', '2026-10-01', '2026-11-12', 10);
        // Stale Bing must not cut the curve short.
        $this->fill($site, 'bing', '2026-10-01', '2026-10-20', 1);

        $series = $this->service()->dailySeries($site, 7);

        $this->assertCount(7, $series);
        $this->assertSame('2026-11-06', $series[0]['day']);
        $this->assertSame(['day' => '2026-11-12', 'clicks' => 10, 'google' => 10, 'bing' => 0], end($series));
        $this->assertSame([], $this->service()->dailySeries($this->site()));
    }
}
