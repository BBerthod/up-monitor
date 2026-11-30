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

/**
 * A clicks or users decline that repeats last year's week-over-week move is filed INFO
 * (monitoring.seasonality). Last-year data is fabricated: the history is not that old yet.
 */
class WhatChangedSeasonalTest extends TestCase
{
    use RefreshDatabase;

    private const SITE = 'example.com';

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        $this->team = Team::factory()->create();
        Monitor::factory()->create(['url' => 'https://'.self::SITE, 'team_id' => $this->team->id]);
        $this->team->load('monitors');
    }

    private function snapshot(KpiSource $source, string $metric, float $value, int $daysAgo): void
    {
        KpiSnapshot::create([
            'site' => self::SITE,
            'source' => $source->value,
            'metric' => $metric,
            'value' => $value,
            'period_days' => 28,
            'captured_at' => now()->subDays($daysAgo),
        ]);
    }

    /**
     * This year: week at $current, previous week at $previous. Last year, 364 days back:
     * the same two weeks (offset by 2 days inside each window, like this year).
     */
    private function seedMetric(KpiSource $source, string $metric, float $current, float $previous, ?float $lastYearCurrent, ?float $lastYearPrevious): void
    {
        $this->snapshot($source, $metric, $current, 2);
        $this->snapshot($source, $metric, $previous, 10);

        if ($lastYearCurrent !== null) {
            $this->snapshot($source, $metric, $lastYearCurrent, 364 + 2);
        }

        if ($lastYearPrevious !== null) {
            $this->snapshot($source, $metric, $lastYearPrevious, 364 + 10);
        }

        // Keeps the broken-GA4 detector silent when only clicks are seeded.
        if ($source === KpiSource::GSC) {
            $this->snapshot(KpiSource::GA4, 'users_28d', 500, 2);
        }
    }

    private function trafficInsight(string $metric): Insight
    {
        return Insight::withoutGlobalScopes()
            ->where('type', InsightType::TRAFFIC_CHANGE->value)
            ->get()
            ->sole(fn (Insight $insight): bool => ($insight->payload['metric'] ?? null) === $metric);
    }

    public function test_clicks_decline_repeating_last_years_is_informational(): void
    {
        // -45 % this year, -40 % the same weeks last year.
        $this->seedMetric(KpiSource::GSC, 'clicks_28d', 550, 1000, 600, 1000);

        app(WhatChangedService::class)->forTeam($this->team);

        $insight = $this->trafficInsight('clicks_28d');

        $this->assertEquals(InsightSeverity::INFO, $insight->severity);
        $this->assertEquals(0.0, (float) $insight->impact_score);
        $this->assertSame(364, $insight->payload['seasonal']['offset_days']);
        $this->assertEqualsWithDelta(-40.0, $insight->payload['seasonal']['delta_pct'], 0.01);
        $this->assertEquals(1000.0, $insight->payload['seasonal']['previous']);
        $this->assertEquals(600.0, $insight->payload['seasonal']['current']);
        $this->assertStringContainsString('same seasonal decline as last year (−40%)', $insight->title);
    }

    public function test_clicks_decline_much_worse_than_last_year_stays_a_warning(): void
    {
        // -45 % this year against -5 % last year: far outside the tolerance.
        $this->seedMetric(KpiSource::GSC, 'clicks_28d', 550, 1000, 950, 1000);

        app(WhatChangedService::class)->forTeam($this->team);

        $insight = $this->trafficInsight('clicks_28d');

        $this->assertEquals(InsightSeverity::WARNING, $insight->severity);
        $this->assertArrayNotHasKey('seasonal', $insight->payload);
        $this->assertGreaterThan(0.0, (float) $insight->impact_score);
    }

    public function test_clicks_decline_without_last_year_data_is_unchanged(): void
    {
        $this->seedMetric(KpiSource::GSC, 'clicks_28d', 550, 1000, null, null);

        app(WhatChangedService::class)->forTeam($this->team);

        $insight = $this->trafficInsight('clicks_28d');

        $this->assertEquals(InsightSeverity::WARNING, $insight->severity);
        $this->assertArrayNotHasKey('seasonal', $insight->payload);
    }

    public function test_last_year_below_the_volume_floor_is_not_used(): void
    {
        // Last year reference week of 8 clicks: under the clicks floor of 10.
        $this->seedMetric(KpiSource::GSC, 'clicks_28d', 550, 1000, 5, 8);

        app(WhatChangedService::class)->forTeam($this->team);

        $this->assertEquals(InsightSeverity::WARNING, $this->trafficInsight('clicks_28d')->severity);
    }

    public function test_users_decline_repeating_last_years_is_informational(): void
    {
        $this->seedMetric(KpiSource::GA4, 'users_28d', 550, 1000, 600, 1000);

        app(WhatChangedService::class)->forTeam($this->team);

        $insight = $this->trafficInsight('users_28d');

        $this->assertEquals(InsightSeverity::INFO, $insight->severity);
        $this->assertEquals(0.0, (float) $insight->impact_score);
        $this->assertEqualsWithDelta(-40.0, $insight->payload['seasonal']['delta_pct'], 0.01);
    }
}
