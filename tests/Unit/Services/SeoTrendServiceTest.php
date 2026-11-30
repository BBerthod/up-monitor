<?php

namespace Tests\Unit\Services;

use App\Enums\KpiSource;
use App\Models\KpiSnapshot;
use App\Services\SeoTrendService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SeoTrendServiceTest extends TestCase
{
    use RefreshDatabase;

    private const SITE = 'example.com';

    private SeoTrendService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = new SeoTrendService;
    }

    private function snapshot(string $metric, float $value, int $daysAgo): KpiSnapshot
    {
        return KpiSnapshot::create([
            'site' => self::SITE,
            'source' => KpiSource::GSC->value,
            'metric' => $metric,
            'value' => $value,
            'period_days' => 28,
            'captured_at' => now()->subDays($daysAgo),
        ]);
    }

    private function pair(string $metric, float $current, float $previous, int $previousDaysAgo = 28): void
    {
        $this->snapshot($metric, $current, 0);
        $this->snapshot($metric, $previous, $previousDaysAgo);
    }

    public function test_clicks_are_used_when_above_threshold(): void
    {
        $this->pair('clicks_28d', 100, 80);

        $result = $this->service->forSite(self::SITE);

        $this->assertSame('clicks', $result['metric']);
        $this->assertSame(25.0, $result['change_pct']);
        $this->assertSame('strong_up', $result['level']);
        $this->assertSame(100.0, $result['current']);
        $this->assertSame(80.0, $result['previous']);
    }

    public function test_impressions_are_used_below_click_threshold(): void
    {
        $this->pair('clicks_28d', 5, 4);
        $this->pair('impressions_28d', 500, 400);

        $result = $this->service->forSite(self::SITE);

        $this->assertSame('impressions', $result['metric']);
        $this->assertSame('strong_up', $result['level']);
    }

    public function test_insufficient_when_both_below_thresholds(): void
    {
        $this->pair('clicks_28d', 5, 4);
        $this->pair('impressions_28d', 50, 40);

        $result = $this->service->forSite(self::SITE);

        $this->assertSame('insufficient_data', $result['level']);
        $this->assertNull($result['metric']);
        $this->assertNull($result['change_pct']);
    }

    public function test_insufficient_when_no_previous_snapshot(): void
    {
        $this->snapshot('clicks_28d', 500, 0);

        $result = $this->service->forSite(self::SITE);

        $this->assertSame('insufficient_data', $result['level']);
        $this->assertNull($result['metric']);
    }

    public function test_max_of_both_periods_selects_metric(): void
    {
        $this->pair('clicks_28d', 20, 40);

        $result = $this->service->forSite(self::SITE);

        $this->assertSame('clicks', $result['metric']);
        $this->assertSame(-50.0, $result['change_pct']);
    }

    public function test_clicks_collapsed_to_zero_is_strong_down(): void
    {
        $this->pair('clicks_28d', 0, 200);

        $result = $this->service->forSite(self::SITE);

        $this->assertSame('strong_down', $result['level']);
        $this->assertSame(-100.0, $result['change_pct']);
    }

    public function test_previous_zero_is_strong_up_above_threshold(): void
    {
        $this->pair('clicks_28d', 50, 0);

        $result = $this->service->forSite(self::SITE);

        $this->assertSame('strong_up', $result['level']);
        $this->assertSame('clicks', $result['metric']);
        $this->assertNull($result['change_pct']);
        $this->assertNull($result['adjusted_pct']);
    }

    public function test_previous_zero_below_threshold_is_insufficient(): void
    {
        $this->pair('clicks_28d', 5, 0);
        $this->pair('impressions_28d', 50, 0);

        $result = $this->service->forSite(self::SITE);

        $this->assertSame('insufficient_data', $result['level']);
    }

    /**
     * @return array<string, array{float, string}>
     */
    public static function levelBoundaries(): array
    {
        return [
            '125' => [125, 'strong_up'],
            '124' => [124, 'up'],
            '110' => [110, 'up'],
            '109' => [109, 'stable'],
            '91' => [91, 'stable'],
            '90' => [90, 'down'],
            '76' => [76, 'down'],
            '75' => [75, 'strong_down'],
        ];
    }

    #[DataProvider('levelBoundaries')]
    public function test_level_boundaries(float $current, string $expected): void
    {
        $this->pair('clicks_28d', $current, 100);

        $this->assertSame($expected, $this->service->forSite(self::SITE)['level']);
    }

    public function test_snapshot_within_tolerance_is_used(): void
    {
        $this->pair('clicks_28d', 100, 80, 31);

        $this->assertSame('strong_up', $this->service->forSite(self::SITE)['level']);
    }

    public function test_snapshot_outside_tolerance_is_ignored(): void
    {
        $this->pair('clicks_28d', 100, 80, 32);

        $this->assertSame('insufficient_data', $this->service->forSite(self::SITE)['level']);
    }

    public function test_seasonal_adjustment_applies(): void
    {
        $this->pair('clicks_28d', 80, 100);
        $this->snapshot('clicks_28d', 80, 364);
        $this->snapshot('clicks_28d', 100, 392);

        $result = $this->service->forSite(self::SITE);

        $this->assertSame(-20.0, $result['change_pct']);
        $this->assertSame(0.0, $result['adjusted_pct']);
        $this->assertTrue($result['seasonally_adjusted']);
        $this->assertSame('stable', $result['level']);
    }

    public function test_seasonal_ignored_when_last_year_below_threshold(): void
    {
        $this->pair('clicks_28d', 80, 100);
        $this->snapshot('clicks_28d', 10, 364);
        $this->snapshot('clicks_28d', 20, 392);

        $result = $this->service->forSite(self::SITE);

        $this->assertFalse($result['seasonally_adjusted']);
        $this->assertSame(-20.0, $result['adjusted_pct']);
        $this->assertSame('down', $result['level']);
    }

    public function test_seasonal_ignored_when_last_year_has_zero(): void
    {
        // Last year's current period at zero.
        $this->pair('clicks_28d', 80, 100);
        $this->snapshot('clicks_28d', 0, 364);
        $this->snapshot('clicks_28d', 100, 392);

        $result = $this->service->forSite(self::SITE);
        $this->assertFalse($result['seasonally_adjusted']);
        $this->assertSame(-20.0, $result['adjusted_pct']);

        // Last year's previous period at zero.
        KpiSnapshot::query()->delete();
        $this->pair('clicks_28d', 80, 100);
        $this->snapshot('clicks_28d', 80, 364);
        $this->snapshot('clicks_28d', 0, 392);

        $result = $this->service->forSite(self::SITE);
        $this->assertFalse($result['seasonally_adjusted']);
        $this->assertSame(-20.0, $result['adjusted_pct']);
    }

    public function test_current_snapshot_five_days_old_is_accepted(): void
    {
        $this->snapshot('clicks_28d', 100, 5);
        $this->snapshot('clicks_28d', 80, 28);

        $this->assertSame('strong_up', $this->service->forSite(self::SITE)['level']);
    }

    public function test_current_snapshot_at_the_seven_day_limit_is_accepted(): void
    {
        $this->snapshot('clicks_28d', 100, 7);
        $this->snapshot('clicks_28d', 80, 28);

        $this->assertSame('strong_up', $this->service->forSite(self::SITE)['level']);
    }

    public function test_stale_current_snapshot_is_insufficient_data(): void
    {
        $this->snapshot('clicks_28d', 100, 8);
        $this->snapshot('clicks_28d', 80, 28);

        $result = $this->service->forSite(self::SITE);

        $this->assertSame('insufficient_data', $result['level']);
        $this->assertNull($result['metric']);
    }

    public function test_stale_clicks_fall_back_to_fresh_impressions(): void
    {
        $this->snapshot('clicks_28d', 100, 8);
        $this->snapshot('clicks_28d', 80, 28);
        $this->pair('impressions_28d', 500, 400);

        $this->assertSame('impressions', $this->service->forSite(self::SITE)['metric']);
    }

    // ── Google + Bing clicks ──────────────────────────────────────────────

    private function bing(float $value, int $daysAgo): void
    {
        KpiSnapshot::create([
            'site' => self::SITE,
            'source' => KpiSource::BING->value,
            'metric' => 'bing_clicks_28d',
            'value' => $value,
            'period_days' => 28,
            'captured_at' => now()->subDays($daysAgo),
        ]);
    }

    public function test_site_without_bing_reports_google_only(): void
    {
        $this->pair('clicks_28d', 100, 80);

        $result = $this->service->forSite(self::SITE);

        $this->assertSame(['google'], $result['engines']);
        $this->assertSame(100.0, $result['current']);
        $this->assertSame(25.0, $result['change_pct']);
    }

    public function test_total_clears_the_click_floor_when_google_alone_does_not(): void
    {
        // min_clicks 30: Google peaks at 15, the total at 35.
        $this->pair('clicks_28d', 15, 10);
        $this->bing(20, 0);
        $this->bing(15, 28);
        $this->pair('impressions_28d', 500, 500);

        $result = $this->service->forSite(self::SITE);

        $this->assertSame('clicks', $result['metric']);
        $this->assertSame(['google', 'bing'], $result['engines']);
        $this->assertSame(35.0, $result['current']);
        $this->assertSame(25.0, $result['previous']);
        $this->assertSame(40.0, $result['change_pct']);
        $this->assertSame('strong_up', $result['level']);
    }

    public function test_bing_without_previous_point_is_ignored(): void
    {
        $this->pair('clicks_28d', 100, 80);
        $this->bing(500, 0);

        $result = $this->service->forSite(self::SITE);

        $this->assertSame(['google'], $result['engines']);
        $this->assertSame(100.0, $result['current']);
        $this->assertSame(80.0, $result['previous']);
        $this->assertSame(25.0, $result['change_pct']);
    }

    public function test_stale_bing_current_is_ignored(): void
    {
        $this->pair('clicks_28d', 100, 80);
        $this->bing(500, 8);
        $this->bing(20, 28);

        $result = $this->service->forSite(self::SITE);

        $this->assertSame(['google'], $result['engines']);
        $this->assertSame(80.0, $result['previous']);
    }

    public function test_bing_alone_when_google_has_no_click_data(): void
    {
        $this->bing(60, 0);
        $this->bing(40, 28);

        $result = $this->service->forSite(self::SITE);

        $this->assertSame('clicks', $result['metric']);
        $this->assertSame(['bing'], $result['engines']);
        $this->assertSame(50.0, $result['change_pct']);
    }

    public function test_seasonal_factor_from_google_alone_applies_to_the_total(): void
    {
        // Total 150 → 120 (-20 %); Google last year 100 → 80, Bing has no year.
        $this->pair('clicks_28d', 80, 100);
        $this->bing(40, 0);
        $this->bing(50, 28);
        $this->snapshot('clicks_28d', 80, 364);
        $this->snapshot('clicks_28d', 100, 392);

        $result = $this->service->forSite(self::SITE);

        $this->assertSame(['google', 'bing'], $result['engines']);
        $this->assertSame(-20.0, $result['change_pct']);
        $this->assertTrue($result['seasonally_adjusted']);
        $this->assertSame(0.0, $result['adjusted_pct']);
        $this->assertSame('stable', $result['level']);
    }

    public function test_seasonal_factor_uses_both_engines_when_bing_has_last_year(): void
    {
        // Total 150 → 120 (-20 %); last year Google 100 → 100, Bing 100 → 50:
        // total 200 → 150 (-25 %), so the total did better than the season.
        $this->pair('clicks_28d', 80, 100);
        $this->bing(40, 0);
        $this->bing(50, 28);
        $this->snapshot('clicks_28d', 100, 364);
        $this->snapshot('clicks_28d', 100, 392);
        $this->bing(50, 364);
        $this->bing(100, 392);

        $result = $this->service->forSite(self::SITE);

        $this->assertTrue($result['seasonally_adjusted']);
        // 120 / 150 ÷ 150 / 200 - 1 = +6.7 %
        $this->assertSame(6.7, $result['adjusted_pct']);
    }

    public function test_no_seasonal_correction_when_no_engine_has_last_year(): void
    {
        $this->pair('clicks_28d', 80, 100);
        $this->bing(40, 0);
        $this->bing(50, 28);

        $result = $this->service->forSite(self::SITE);

        $this->assertFalse($result['seasonally_adjusted']);
        $this->assertSame(-20.0, $result['adjusted_pct']);
    }

    public function test_impressions_fallback_stays_google_only(): void
    {
        $this->pair('clicks_28d', 5, 4);
        $this->bing(5, 0);
        $this->bing(4, 28);
        $this->pair('impressions_28d', 500, 400);

        $result = $this->service->forSite(self::SITE);

        $this->assertSame('impressions', $result['metric']);
        $this->assertSame(['google'], $result['engines']);
    }

    public function test_insufficient_data_has_no_engines(): void
    {
        $this->assertSame([], $this->service->forSite(self::SITE)['engines']);
    }

    public function test_position_is_reported_as_information(): void
    {
        $this->snapshot('position_28d', 63.3, 0);

        $result = $this->service->forSite(self::SITE);

        $this->assertSame(63.3, $result['position']);
        $this->assertSame('insufficient_data', $result['level']);
        $this->assertNull($result['current']);
    }
}
