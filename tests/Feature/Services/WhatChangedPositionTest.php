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
 * Site position changes are weighted by, and gated on, the impressions behind the
 * position (kpi snapshot meta impressions_considered) and need the same position
 * source in both weeks.
 */
class WhatChangedPositionTest extends TestCase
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

        // Plenty of total site impressions in both weeks: the older floors all pass.
        foreach ([2, 10] as $daysAgo) {
            $this->snapshot('impressions_28d', 5000, $daysAgo);
        }
        // Keeps the broken-GA4 detector silent.
        $this->snapshot('users_28d', 500, 2, KpiSource::GA4);
    }

    /**
     * @param  array<string, mixed>|null  $meta
     */
    private function snapshot(string $metric, float $value, int $daysAgo, KpiSource $source = KpiSource::GSC, ?array $meta = null): void
    {
        KpiSnapshot::create([
            'site' => self::SITE,
            'source' => $source->value,
            'metric' => $metric,
            'value' => $value,
            'period_days' => 28,
            'captured_at' => now()->subDays($daysAgo),
            'meta' => $meta,
        ]);
    }

    private function position(float $value, int $daysAgo, ?float $considered, ?string $source = 'weighted_filtered'): void
    {
        $meta = array_filter([
            'impressions_considered' => $considered,
            'position_source' => $source,
        ], fn ($v) => $v !== null);

        $this->snapshot('position_28d', $value, $daysAgo, meta: $meta === [] ? null : $meta);
    }

    private function positionInsights(): \Illuminate\Database\Eloquent\Collection
    {
        return Insight::withoutGlobalScopes()->where('type', InsightType::POSITION_CHANGE->value)->get();
    }

    public function test_position_jump_on_a_handful_of_impressions_is_not_reported(): void
    {
        // A site with plenty of total impressions, but 1 to 5 behind the position itself.
        $this->position(4.5, 10, considered: 2);
        $this->position(38.5, 2, considered: 3);

        $result = app(WhatChangedService::class)->forTeam($this->team);

        $this->assertSame([], array_values(array_filter($result['changes'], fn ($c) => $c['metric'] === 'position_28d')));
        $this->assertCount(0, $this->positionInsights());
    }

    public function test_position_is_not_compared_across_different_position_sources(): void
    {
        $this->position(5.0, 10, considered: 5000, source: 'weighted_filtered');
        $this->position(15.0, 2, considered: 5000, source: 'weighted_all');

        app(WhatChangedService::class)->forTeam($this->team);

        $this->assertCount(0, $this->positionInsights());
    }

    public function test_gsc_site_position_is_not_compared_with_snapshots_older_than_the_source_field(): void
    {
        $this->position(5.0, 10, considered: null, source: null);
        $this->position(22.0, 2, considered: 5000, source: 'gsc_aggregate');

        app(WhatChangedService::class)->forTeam($this->team);

        $this->assertCount(0, $this->positionInsights());
    }

    public function test_gsc_site_position_is_compared_with_the_same_method(): void
    {
        $this->position(5.0, 10, considered: 5000, source: 'gsc_aggregate');
        $this->position(22.0, 2, considered: 5000, source: 'gsc_aggregate');

        app(WhatChangedService::class)->forTeam($this->team);

        $this->assertCount(1, $this->positionInsights());
    }

    public function test_a_week_straddling_the_switch_keeps_only_the_current_method(): void
    {
        $this->position(22.0, 10, considered: 5000, source: 'gsc_aggregate');
        // This week: older snapshots of the filtered pool, then the new method.
        $this->position(8.0, 5, considered: 5000, source: 'weighted_filtered');
        $this->position(8.0, 4, considered: 5000, source: 'weighted_filtered');
        $this->position(30.0, 2, considered: 5000, source: 'gsc_aggregate');

        app(WhatChangedService::class)->forTeam($this->team);

        $insight = $this->positionInsights()->sole();

        $this->assertEqualsWithDelta(30.0, $insight->payload['current'], 0.01);
    }

    public function test_position_is_weighted_by_the_impressions_behind_each_snapshot(): void
    {
        $this->position(8.0, 10, considered: 5000);
        // A heavy day at a good position and a light day at a bad one.
        $this->position(5.0, 2, considered: 5000);
        $this->position(40.0, 3, considered: 100);

        app(WhatChangedService::class)->forTeam($this->team);

        $insight = $this->positionInsights()->sole();

        // (5 x 5000 + 40 x 100) / 5100 = 5.69, not the plain mean of 22.5.
        $this->assertEqualsWithDelta(5.69, $insight->payload['current'], 0.01);
        $this->assertEqualsWithDelta(8.0, $insight->payload['previous'], 0.01);
    }

    public function test_real_position_decline_on_large_volume_is_still_reported(): void
    {
        $this->position(5.0, 10, considered: 5000);
        $this->position(15.0, 2, considered: 5000);

        app(WhatChangedService::class)->forTeam($this->team);

        $insight = $this->positionInsights()->sole();

        $this->assertEquals(InsightSeverity::WARNING, $insight->severity);
        $this->assertSame('decline', $insight->payload['direction']);
    }

    public function test_snapshots_without_the_new_meta_keep_the_previous_behaviour(): void
    {
        $this->position(5.0, 10, considered: null, source: null);
        $this->position(15.0, 2, considered: null, source: null);

        app(WhatChangedService::class)->forTeam($this->team);

        $this->assertCount(1, $this->positionInsights());
    }
}
