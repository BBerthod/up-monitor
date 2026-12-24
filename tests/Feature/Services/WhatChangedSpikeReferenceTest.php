<?php

namespace Tests\Feature\Services;

use App\Enums\InsightSeverity;
use App\Enums\InsightType;
use App\Enums\KpiSource;
use App\Models\Insight;
use App\Models\KpiSnapshot;
use App\Models\Monitor;
use App\Models\Site;
use App\Models\Team;
use App\Services\KpiCollector;
use App\Services\WhatChangedService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * SPIKE REFERENCE NOTE of WhatChangedService: a clicks or position decline is
 * re-judged against the median day of the site's daily GSC series. The daily series
 * is the KpiCollector call, mocked here.
 *
 * Fixtures follow production (fermvia.com, December 2026): a new site with about ten
 * days of clicks in November, then none; its 28-day clicks read 30.7 -> 3.3 once the
 * burst left the window.
 */
class WhatChangedSpikeReferenceTest extends TestCase
{
    use RefreshDatabase;

    private const HOST = 'burst.example.com';

    private Team $team;

    private Site $site;

    protected function setUp(): void
    {
        parent::setUp();

        $this->team = Team::factory()->create();
        $this->site = Site::factory()->create([
            'team_id' => $this->team->id,
            'primary_domain' => self::HOST,
            'domains' => [self::HOST],
            'gsc_property' => 'sc-domain:'.self::HOST,
        ]);
        Monitor::factory()->create([
            'url' => 'https://'.self::HOST,
            'team_id' => $this->team->id,
            'site_id' => $this->site->id,
        ]);
        $this->team->load('monitors');

        foreach ([2, 10] as $daysAgo) {
            $this->snapshot(KpiSource::GSC, 'impressions_28d', 5000, $daysAgo);
        }
        // Keeps the broken-GA4 detector silent.
        $this->snapshot(KpiSource::GA4, 'users_28d', 500, 2);
    }

    /**
     * @param  array<string, mixed>|null  $meta
     */
    private function snapshot(KpiSource $source, string $metric, float $value, int $daysAgo, ?array $meta = null): void
    {
        KpiSnapshot::create([
            'site' => self::HOST,
            'site_id' => $this->site->id,
            'source' => $source->value,
            'metric' => $metric,
            'value' => $value,
            'period_days' => 28,
            'captured_at' => now()->subDays($daysAgo),
            'meta' => $meta,
        ]);
    }

    private function clicks(float $current, float $previous): void
    {
        $this->snapshot(KpiSource::GSC, 'clicks_28d', $current, 2);
        $this->snapshot(KpiSource::GSC, 'clicks_28d', $previous, 10);
    }

    private function position(float $current, float $previous): void
    {
        $meta = ['impressions_considered' => 5000, 'position_source' => 'gsc_aggregate'];
        $this->snapshot(KpiSource::GSC, 'position_28d', $current, 2, $meta);
        $this->snapshot(KpiSource::GSC, 'position_28d', $previous, 10, $meta);
    }

    /**
     * Daily GSC rows from $daysAgo down to yesterday, built by $row(int $daysAgo).
     *
     * @param  callable(int): ?array{clicks: float, impressions: float, position: ?float}  $row  null = no row that day
     * @return array<string, array{clicks: float, impressions: float, position: ?float}>
     */
    private function daily(int $fromDaysAgo, callable $row): array
    {
        $days = [];

        for ($ago = $fromDaysAgo; $ago >= 1; $ago--) {
            $values = $row($ago);

            if ($values !== null) {
                $days[now()->subDays($ago)->format('Y-m-d')] = $values;
            }
        }

        return $days;
    }

    /** New site: ten days of clicks at better positions, then a trickle of far impressions. */
    private function burstThenFlat(): array
    {
        return $this->daily(42, fn (int $ago) => $ago > 30
            ? ['clicks' => 6.0, 'impressions' => 500.0, 'position' => 12.0]
            : ['clicks' => 0.0, 'impressions' => 12.0, 'position' => 65.0]);
    }

    /** Long-standing site at 10 clicks a day that fell to 2 a day four weeks ago. */
    private function steadyThenFall(): array
    {
        return $this->daily(90, fn (int $ago) => $ago > 28
            ? ['clicks' => 10.0, 'impressions' => 400.0, 'position' => 8.0]
            : ['clicks' => 2.0, 'impressions' => 300.0, 'position' => 16.0]);
    }

    private function fakeDaily(?array $days): void
    {
        $this->partialMock(KpiCollector::class, function ($mock) use ($days) {
            $mock->shouldReceive('collectGscDaily')->andReturn($days);
        });
    }

    private function insight(InsightType $type, string $metric): ?Insight
    {
        return Insight::withoutGlobalScopes()
            ->where('team_id', $this->team->id)
            ->where('type', $type->value)
            ->whereJsonContains('payload->metric', $metric)
            ->first();
    }

    public function test_clicks_decline_after_a_burst_is_info(): void
    {
        $this->clicks(current: 3.3, previous: 30.7);
        $this->fakeDaily($this->burstThenFlat());

        app(WhatChangedService::class)->forTeam($this->team);

        $insight = $this->insight(InsightType::TRAFFIC_CHANGE, 'clicks_28d');
        $this->assertNotNull($insight);
        $this->assertSame(InsightSeverity::INFO, $insight->severity);
        $this->assertEquals(0.0, (float) $insight->impact_score);
        $this->assertEquals(0.0, $insight->payload['spike_reference']['median_daily']);
        $this->assertEquals(0.0, $insight->payload['spike_reference']['robust_previous']);
        $this->assertSame(35, $insight->payload['spike_reference']['baseline_days']);
        $this->assertStringContainsString('reference inflated by a short spike, typical day 0 clicks', $insight->title);
    }

    public function test_a_real_fall_of_steady_clicks_stays_a_warning(): void
    {
        $this->clicks(current: 100.0, previous: 200.0);
        $this->fakeDaily($this->steadyThenFall());

        app(WhatChangedService::class)->forTeam($this->team);

        $insight = $this->insight(InsightType::TRAFFIC_CHANGE, 'clicks_28d');
        $this->assertNotNull($insight);
        $this->assertSame(InsightSeverity::WARNING, $insight->severity);
        $this->assertArrayNotHasKey('spike_reference', $insight->payload);
        $this->assertEquals(50.0, (float) $insight->impact_score);
    }

    public function test_days_missing_from_the_gsc_series_count_as_days_without_clicks(): void
    {
        $this->clicks(current: 3.3, previous: 30.7);
        // GSC returns rows for the burst days only.
        $this->fakeDaily($this->daily(42, fn (int $ago) => $ago > 30
            ? ['clicks' => 6.0, 'impressions' => 500.0, 'position' => 12.0]
            : null));

        app(WhatChangedService::class)->forTeam($this->team);

        $insight = $this->insight(InsightType::TRAFFIC_CHANGE, 'clicks_28d');
        $this->assertSame(InsightSeverity::INFO, $insight->severity);
        $this->assertSame(35, $insight->payload['spike_reference']['baseline_days']);
    }

    public function test_position_decline_after_a_burst_is_info(): void
    {
        $this->position(current: 34.4, previous: 17.8);
        $this->fakeDaily($this->burstThenFlat());

        app(WhatChangedService::class)->forTeam($this->team);

        $insight = $this->insight(InsightType::POSITION_CHANGE, 'position_28d');
        $this->assertNotNull($insight);
        $this->assertSame(InsightSeverity::INFO, $insight->severity);
        $this->assertEquals(65.0, $insight->payload['spike_reference']['median_daily']);
        $this->assertStringContainsString('typical day at position 65.0', $insight->title);
    }

    public function test_a_real_position_fall_stays_a_warning(): void
    {
        $this->position(current: 16.0, previous: 8.0);
        $this->fakeDaily($this->steadyThenFall());

        app(WhatChangedService::class)->forTeam($this->team);

        $insight = $this->insight(InsightType::POSITION_CHANGE, 'position_28d');
        $this->assertSame(InsightSeverity::WARNING, $insight->severity);
        $this->assertArrayNotHasKey('spike_reference', $insight->payload);
    }

    public function test_without_a_daily_series_the_decline_keeps_its_severity(): void
    {
        $this->clicks(current: 3.3, previous: 30.7);
        $this->fakeDaily(null);

        app(WhatChangedService::class)->forTeam($this->team);

        $insight = $this->insight(InsightType::TRAFFIC_CHANGE, 'clicks_28d');
        $this->assertSame(InsightSeverity::WARNING, $insight->severity);
        $this->assertArrayNotHasKey('spike_reference', $insight->payload);
    }

    public function test_a_short_history_keeps_the_decline_severity(): void
    {
        $this->clicks(current: 3.3, previous: 30.7);
        // First data 15 days ago: 7 days of baseline, below min_baseline_days.
        $this->fakeDaily($this->daily(15, fn (int $ago) => $ago > 10
            ? ['clicks' => 6.0, 'impressions' => 500.0, 'position' => 12.0]
            : ['clicks' => 0.0, 'impressions' => 12.0, 'position' => 65.0]));

        app(WhatChangedService::class)->forTeam($this->team);

        $this->assertSame(InsightSeverity::WARNING, $this->insight(InsightType::TRAFFIC_CHANGE, 'clicks_28d')->severity);
    }
}
