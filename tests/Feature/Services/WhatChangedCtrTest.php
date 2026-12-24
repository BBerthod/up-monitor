<?php

namespace Tests\Feature\Services;

use App\Enums\InsightSeverity;
use App\Enums\InsightType;
use App\Enums\KpiSource;
use App\Models\Insight;
use App\Models\KpiSnapshot;
use App\Models\Monitor;
use App\Models\Team;
use App\Services\WhatChangedService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WhatChangedCtrTest extends TestCase
{
    use RefreshDatabase;

    public function test_title_keeps_two_small_rates_distinguishable(): void
    {
        $insight = $this->ctrInsight(previousCtr: 0.14, currentCtr: 0.09, clicks: 100);

        $this->assertSame('CTR -35.7% on example.com (0.14% → 0.09%)', $insight->title);
    }

    public function test_decline_below_the_reference_click_volume_is_info(): void
    {
        $insight = $this->ctrInsight(previousCtr: 0.14, currentCtr: 0.09, clicks: 19);

        $this->assertSame(InsightSeverity::INFO, $insight->severity);
    }

    public function test_decline_at_the_reference_click_volume_stays_a_warning(): void
    {
        $insight = $this->ctrInsight(previousCtr: 0.14, currentCtr: 0.09, clicks: 20);

        $this->assertSame(InsightSeverity::WARNING, $insight->severity);
    }

    public function test_decline_with_unknown_reference_clicks_stays_a_warning(): void
    {
        $insight = $this->ctrInsight(previousCtr: 0.14, currentCtr: 0.09, clicks: 100, referenceClicks: false);

        $this->assertSame(InsightSeverity::WARNING, $insight->severity);
    }

    /** Production case of 2026-12-21: more impressions, clicks held. */
    public function test_decline_diluted_by_impressions_with_clicks_held_is_info(): void
    {
        $insight = $this->detect(ctr: [4.3, 3.6], clicks: [172, 178], impressions: [3992, 4945]);

        $this->assertSame(InsightSeverity::INFO, $insight->severity);
        $this->assertSame(0.0, (float) $insight->impact_score);
        $this->assertEquals([
            'clicks_previous' => 172,
            'clicks_current' => 178,
            'impressions_previous' => 3992,
            'impressions_current' => 4945,
        ], $insight->payload['impression_dilution']);
        $this->assertStringEndsWith(
            ' — diluted by more impressions (3,992 → 4,945), clicks held (172 → 178)',
            $insight->title,
        );
    }

    public function test_decline_with_stable_impressions_and_lost_clicks_stays_a_warning(): void
    {
        $insight = $this->detect(ctr: [4.0, 3.2], clicks: [200, 160], impressions: [5000, 5000]);

        $this->assertSame(InsightSeverity::WARNING, $insight->severity);
        $this->assertArrayNotHasKey('impression_dilution', $insight->payload);
        $this->assertEqualsWithDelta(20.0, (float) $insight->impact_score, 0.01);
    }

    /** Production case: impressions rose 14 %, but 7 % of the clicks are gone, past the 5 % tolerance. */
    public function test_decline_with_more_impressions_and_clicks_lost_beyond_tolerance_stays_a_warning(): void
    {
        $insight = $this->detect(ctr: [0.28, 0.23], clicks: [71, 66], impressions: [25238, 28842]);

        $this->assertSame(InsightSeverity::WARNING, $insight->severity);
        $this->assertArrayNotHasKey('impression_dilution', $insight->payload);
    }

    public function test_click_tolerance_is_inclusive_at_95_percent(): void
    {
        $held = $this->detect(ctr: [4.0, 3.04], clicks: [200, 190], impressions: [5000, 6250]);
        $lost = $this->detect(ctr: [4.0, 3.02], clicks: [200, 189], impressions: [5000, 6250]);

        $this->assertSame(InsightSeverity::INFO, $held->severity);
        $this->assertSame(InsightSeverity::WARNING, $lost->severity);
    }

    /** Runs the detector on one site whose CTR moved between last week and this week. */
    private function ctrInsight(float $previousCtr, float $currentCtr, float $clicks, bool $referenceClicks = true): Insight
    {
        return $this->detect(
            ctr: [$previousCtr, $currentCtr],
            clicks: [$referenceClicks ? $clicks : null, $clicks],
            impressions: [50000, 50000],
        );
    }

    /**
     * Runs the detector on a new team's site, each metric given as [reference week, this week].
     *
     * @param  array{float, float}  $ctr
     * @param  array{float|null, float}  $clicks
     * @param  array{float, float}  $impressions
     */
    private function detect(array $ctr, array $clicks, array $impressions): Insight
    {
        KpiSnapshot::query()->delete();

        $team = Team::factory()->create();
        Monitor::factory()->create(['url' => 'https://example.com', 'team_id' => $team->id]);
        $team->load('monitors');

        // 10 days ago = reference week, 2 days ago = this week.
        foreach ([10, 2] as $week => $daysAgo) {
            foreach (['ctr_28d' => $ctr, 'clicks_28d' => $clicks, 'impressions_28d' => $impressions] as $metric => $values) {
                if ($values[$week] === null) {
                    continue;
                }

                KpiSnapshot::create([
                    'site' => 'example.com',
                    'source' => KpiSource::GSC->value,
                    'metric' => $metric,
                    'value' => $values[$week],
                    'period_days' => 28,
                    'captured_at' => now()->subDays($daysAgo),
                ]);
            }
        }

        app(WhatChangedService::class)->forTeam($team);

        return Insight::withoutGlobalScopes()
            ->where('team_id', $team->id)
            ->where('type', InsightType::CTR_CHANGE->value)
            ->sole();
    }
}
