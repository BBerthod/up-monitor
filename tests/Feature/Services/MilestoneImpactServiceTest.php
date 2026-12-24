<?php

namespace Tests\Feature\Services;

use App\Enums\MilestoneMetric;
use App\Enums\MilestoneVerdict;
use App\Models\SeoDaily;
use App\Models\Site;
use App\Models\SiteMilestone;
use App\Services\MilestoneImpactService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Today is frozen at 2026-11-11 and the milestone sits on 2026-09-01, so:
 *   before window = 2026-08-04 .. 2026-08-31 (28 days)
 *   skipped days  = 2026-09-01 .. 2026-09-07
 *   after window  = 2026-09-08 .. 2026-10-05 (28 days)
 */
class MilestoneImpactServiceTest extends TestCase
{
    use RefreshDatabase;

    private const OCCURRED = '2026-09-01';

    private MilestoneImpactService $service;

    private Site $site;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-11-11 10:00:00');

        $this->service = new MilestoneImpactService;
        $this->site = Site::factory()->create();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /** One row per day of [$from, $to]; $clicks may be a callable of the day index. */
    private function series(string $from, string $to, int|callable $clicks, int|callable $impressions = 100, float|callable|null $position = 10.0, string $engine = 'google'): void
    {
        $rows = [];
        $day = Carbon::parse($from);
        $i = 0;

        while ($day->lte(Carbon::parse($to))) {
            $c = is_callable($clicks) ? $clicks($i) : $clicks;
            $imp = is_callable($impressions) ? $impressions($i) : $impressions;

            $rows[] = [
                'site_id' => $this->site->id,
                'engine' => $engine,
                'day' => $day->toDateString(),
                'clicks' => $c,
                'impressions' => $imp,
                'ctr' => $imp > 0 ? round($c / $imp, 4) : null,
                'position' => is_callable($position) ? $position($i) : $position,
                'created_at' => now(),
                'updated_at' => now(),
            ];
            $day->addDay();
            $i++;
        }

        SeoDaily::insert($rows);
    }

    private function bothWindows(int|callable $before, int|callable $after, int|callable $impressions = 100): void
    {
        $this->series('2026-08-04', '2026-08-31', $before, $impressions);
        $this->series('2026-09-08', '2026-10-05', $after, $impressions);
    }

    private function milestone(array $attributes = []): SiteMilestone
    {
        return SiteMilestone::factory()->forSite($this->site)->create($attributes + ['occurred_on' => self::OCCURRED]);
    }

    public function test_bing_weeks_use_calendar_days_across_march_dst(): void
    {
        $timezone = date_default_timezone_get();
        date_default_timezone_set('Europe/Paris');
        try {
            $this->series('2026-03-25', '2026-04-21',
                fn ($i) => in_array($i, [0, 7]) ? 10 : 0,
                fn ($i) => $i === 0 ? 1000 : ($i === 7 ? 100 : 0), null, 'bing');
            $impact = $this->service->measure($this->milestone(['occurred_on' => '2026-04-22', 'expected_metric' => 'ctr']), \App\Enums\SearchEngine::BING);
            $this->assertSame(0.055, $impact['before']);
        } finally {
            date_default_timezone_set($timezone);
        }
    }

    public function test_bing_ctr_rises_despite_falling_impressions(): void
    {
        // Simpson's paradox: high-CTR weeks dominate before, low-CTR weeks after.
        $this->series('2026-08-04', '2026-08-31',
            fn ($i) => $i < 14 ? 10 : 800,
            fn ($i) => $i < 14 ? 1000 : 20000, null, 'bing');
        $this->series('2026-09-08', '2026-10-05',
            fn ($i) => $i < 14 ? 100 : 62,
            fn ($i) => $i < 14 ? 5000 : 1000, null, 'bing');
        $impact = $this->service->measure($this->milestone(['expected_metric' => 'ctr']), \App\Enums\SearchEngine::BING);
        $this->assertSame(0.025, $impact['before']);
        $this->assertSame(0.041, $impact['after']);
        $this->assertGreaterThan(0, $impact['delta_pct']);
        // Impressions fall by more than half.
        $this->assertTrue($impact['impression_swing']);
    }

    public function test_a_clear_effect(): void
    {
        $this->bothWindows(10, 15);

        $result = $this->service->measure($this->milestone());

        $this->assertSame(MilestoneMetric::CLICKS, $result['metric']);
        $this->assertSame(280.0, $result['before']);
        $this->assertSame(420.0, $result['after']);
        $this->assertSame(50.0, $result['delta_pct']);
        $this->assertSame(MilestoneVerdict::CLEAR, $result['verdict']);
    }

    public function test_a_clear_drop_is_signed_and_still_clear(): void
    {
        $this->bothWindows(20, 10);

        $result = $this->service->measure($this->milestone());

        $this->assertSame(-50.0, $result['delta_pct']);
        $this->assertSame(MilestoneVerdict::CLEAR, $result['verdict']);
    }

    public function test_a_weak_effect(): void
    {
        $this->bothWindows(10, fn (int $i) => $i < 3 ? 21 : 10);

        $result = $this->service->measure($this->milestone());

        // 3 * 21 + 25 * 10 = 313 against 280: +11.79 %.
        $this->assertSame(11.79, $result['delta_pct']);
        $this->assertSame(MilestoneVerdict::WEAK, $result['verdict']);
    }

    public function test_no_visible_effect(): void
    {
        $this->bothWindows(10, fn (int $i) => $i === 0 ? 11 : 10);

        $result = $this->service->measure($this->milestone());

        $this->assertSame(0.36, $result['delta_pct']);
        $this->assertSame(MilestoneVerdict::NONE, $result['verdict']);
    }

    public function test_thresholds_are_inclusive(): void
    {
        $this->bothWindows(10, 12); // 280 -> 336 = exactly +20 %

        $this->assertSame(MilestoneVerdict::CLEAR, $this->service->measure($this->milestone())['verdict']);
    }

    public function test_too_few_clicks_before_is_unreadable_but_keeps_the_sums(): void
    {
        $this->bothWindows(fn (int $i) => $i < 5 ? 1 : 0, 2);

        $result = $this->service->measure($this->milestone());

        $this->assertSame(MilestoneVerdict::UNREADABLE, $result['verdict']);
        $this->assertNull($result['delta_pct']);
        $this->assertSame(5.0, $result['before']);
        $this->assertSame(56.0, $result['after']);
    }

    public function test_a_window_under_21_days_is_unreadable(): void
    {
        $this->series('2026-08-12', '2026-08-31', 10); // 20 days
        $this->series('2026-09-08', '2026-10-05', 15);

        $result = $this->service->measure($this->milestone());

        $this->assertSame(MilestoneVerdict::UNREADABLE, $result['verdict']);
        $this->assertNull($result['delta_pct']);

        SeoDaily::query()->delete();
        $this->series('2026-08-11', '2026-08-31', 10); // 21 days: readable
        $this->series('2026-09-08', '2026-10-05', 15);

        $this->assertSame(MilestoneVerdict::CLEAR, $this->service->measure($this->milestone())['verdict']);
    }

    public function test_without_any_data_it_is_unreadable_with_null_values(): void
    {
        $result = $this->service->measure($this->milestone());

        $this->assertSame(MilestoneVerdict::UNREADABLE, $result['verdict']);
        $this->assertNull($result['before']);
        $this->assertNull($result['after']);
        $this->assertNull($result['delta_pct']);
    }

    public function test_a_zero_before_is_unreadable(): void
    {
        $this->bothWindows(0, 5, 1000);

        $result = $this->service->measure($this->milestone(['expected_metric' => 'ctr']));

        // ctr: 0 clicks over 28000 impressions before.
        $this->assertSame(0.0, $result['before']);
        $this->assertSame(MilestoneVerdict::UNREADABLE, $result['verdict']);
        $this->assertNull($result['delta_pct']);
    }

    public function test_too_recent_a_milestone_is_not_measured(): void
    {
        $this->assertNull($this->service->measure($this->milestone(['occurred_on' => now()->subDays(34)->toDateString()])));
        $this->assertNotNull($this->service->measure($this->milestone(['occurred_on' => now()->subDays(35)->toDateString()])));
    }

    public function test_shared_and_proposed_milestones_are_not_measured(): void
    {
        $this->bothWindows(10, 15);

        $shared = SiteMilestone::factory()->create(['team_id' => $this->site->team_id, 'site_id' => null, 'occurred_on' => self::OCCURRED]);
        $proposed = SiteMilestone::factory()->forSite($this->site)->proposed()->create(['occurred_on' => self::OCCURRED]);

        $this->assertNull($this->service->measure($shared));
        $this->assertNull($this->service->measure($proposed));
    }

    public function test_the_position_is_weighted_by_impressions(): void
    {
        // Even days: position 10 over 300 impressions; odd days: position 20 over 100.
        $this->series('2026-08-04', '2026-08-31', 10, fn (int $i) => $i % 2 === 0 ? 300 : 100, fn (int $i) => $i % 2 === 0 ? 10.0 : 20.0);
        $this->series('2026-09-08', '2026-10-05', 10, 100, 10.0);

        $result = $this->service->measure($this->milestone(['expected_metric' => 'position']));

        $this->assertSame(MilestoneMetric::POSITION, $result['metric']);
        $this->assertSame(12.5, $result['before']);
        $this->assertSame(10.0, $result['after']);
        $this->assertSame(-20.0, $result['delta_pct']);
        $this->assertSame(MilestoneVerdict::CLEAR, $result['verdict']);
    }

    public function test_the_ctr_is_total_clicks_over_total_impressions(): void
    {
        $this->bothWindows(10, 15, 1000);

        $result = $this->service->measure($this->milestone(['expected_metric' => 'ctr']));

        $this->assertSame(0.01, $result['before']);
        $this->assertSame(0.015, $result['after']);
        $this->assertSame(50.0, $result['delta_pct']);
    }

    public function test_the_ctr_needs_100_impressions_in_both_windows(): void
    {
        $this->series('2026-08-04', '2026-08-31', 10, 100);
        $this->series('2026-09-08', '2026-10-05', 0, 3); // 84 impressions

        $result = $this->service->measure($this->milestone(['expected_metric' => 'ctr']));

        $this->assertSame(MilestoneVerdict::UNREADABLE, $result['verdict']);
    }

    public function test_impressions_need_100_before(): void
    {
        $this->bothWindows(0, 0, 3); // 84 impressions before

        $this->assertSame(MilestoneVerdict::UNREADABLE, $this->service->measure($this->milestone(['expected_metric' => 'impressions']))['verdict']);

        SeoDaily::query()->delete();
        $this->bothWindows(0, 0, fn (int $i) => 4); // 112 impressions, flat

        $this->assertSame(MilestoneVerdict::NONE, $this->service->measure($this->milestone(['expected_metric' => 'impressions']))['verdict']);
    }

    public function test_metrics_the_series_cannot_answer_fall_back_to_clicks(): void
    {
        $this->bothWindows(10, 15);

        foreach (['revenue', 'indexing', null] as $expected) {
            $result = $this->service->measure($this->milestone(['expected_metric' => $expected]));

            $this->assertSame(MilestoneMetric::CLICKS, $result['metric']);
            $this->assertSame(50.0, $result['delta_pct']);
        }
    }

    public function test_only_the_two_windows_count(): void
    {
        $this->bothWindows(10, 15);
        // The milestone day, the week after it, and the days just outside each window.
        $this->series('2026-09-01', '2026-09-07', 1000);
        $this->series('2026-08-03', '2026-08-03', 1000);
        $this->series('2026-10-06', '2026-10-06', 1000);
        // Another engine never counts.
        $this->series('2026-08-04', '2026-10-05', 1000, 100, null, 'bing');

        $result = $this->service->measure($this->milestone());

        $this->assertSame(280.0, $result['before']);
        $this->assertSame(420.0, $result['after']);
    }

    public function test_refresh_writes_the_columns_and_clears_them_when_not_measurable(): void
    {
        $this->bothWindows(10, 15);
        $milestone = $this->milestone();

        $this->service->refresh($milestone);

        $fresh = SiteMilestone::find($milestone->id);
        $this->assertSame('clicks', $fresh->impact_metric);
        $this->assertSame(280.0, $fresh->impact_before);
        $this->assertSame(420.0, $fresh->impact_after);
        $this->assertSame(50.0, $fresh->impact_delta_pct);
        $this->assertSame(MilestoneVerdict::CLEAR, $fresh->impact_verdict);
        $this->assertNotNull($fresh->impact_computed_at);

        $fresh->update(['status' => 'proposed']);
        $this->service->refresh($fresh);

        $cleared = SiteMilestone::find($milestone->id);
        $this->assertNull($cleared->impact_metric);
        $this->assertNull($cleared->impact_verdict);
        $this->assertNull($cleared->impact_computed_at);
    }

    public function test_refresh_does_not_touch_updated_at(): void
    {
        $this->bothWindows(10, 15);
        $milestone = $this->milestone();
        $before = $milestone->fresh()->updated_at;

        Carbon::setTestNow('2026-11-12 10:00:00');
        $this->service->refresh($milestone);

        $this->assertTrue($before->equalTo($milestone->fresh()->updated_at));
    }

    public function test_refresh_all_counts_the_measured_ones_and_can_target_a_site(): void
    {
        $this->bothWindows(10, 15);
        $measurable = $this->milestone();
        $this->milestone(['occurred_on' => now()->subDays(5)->toDateString()]);
        SiteMilestone::factory()->forSite($this->site)->proposed()->create(['occurred_on' => self::OCCURRED]);
        SiteMilestone::factory()->create(['team_id' => $this->site->team_id, 'site_id' => null, 'occurred_on' => self::OCCURRED]);

        $otherSite = Site::factory()->create();

        $this->assertSame(0, $this->service->refreshAll($otherSite->id));
        $this->assertNull($measurable->fresh()->impact_computed_at);

        $this->assertSame(1, $this->service->refreshAll());
        $this->assertSame(MilestoneVerdict::CLEAR, $measurable->fresh()->impact_verdict);
        $this->assertSame(1, $this->service->refreshAll($this->site->id));
    }
}
