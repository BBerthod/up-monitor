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
 * A rise in GA4 users on a site whose engagement rate is bot-like (below
 * monitoring.what_changed.low_engagement_rate, a percentage from 0 to 100) is
 * not growth: the insight is kept but requalified as likely non-human traffic.
 * A users drop on such a site is requalified too (robots leaving the rolling
 * 28-day window), as INFO.
 *
 * The users fixtures stay under the implausible-surge threshold (+30 %) and carry
 * no GSC data, so only the engagement rule can act on them.
 */
class WhatChangedEngagementTest extends TestCase
{
    use RefreshDatabase;

    private WhatChangedService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = app(WhatChangedService::class);
    }

    private function makeTeamWithMonitor(string $host): Team
    {
        $team = Team::factory()->create();
        Monitor::factory()->create(['url' => 'https://'.$host, 'team_id' => $team->id]);
        $team->load('monitors');

        return $team;
    }

    private function seedUsers(string $site, float $current, float $previous): void
    {
        foreach ([[$current, 2], [$previous, 10]] as [$value, $daysAgo]) {
            KpiSnapshot::create([
                'site' => $site,
                'source' => KpiSource::GA4->value,
                'metric' => 'users_28d',
                'value' => $value,
                'period_days' => 28,
                'captured_at' => now()->subDays($daysAgo),
            ]);
        }
    }

    private function seedEngagement(string $site, float $rate, int $daysAgo = 1): void
    {
        KpiSnapshot::create([
            'site' => $site,
            'source' => KpiSource::GA4->value,
            'metric' => 'engagement_rate_28d',
            'value' => $rate,
            'period_days' => 28,
            'captured_at' => now()->subDays($daysAgo),
        ]);
    }

    private function usersInsight(Team $team, string $site): Insight
    {
        return Insight::withoutGlobalScopes()
            ->where('team_id', $team->id)
            ->where('site', $site)
            ->where('type', InsightType::TRAFFIC_CHANGE->value)
            ->whereJsonContains('payload->metric', 'users_28d')
            ->firstOrFail();
    }

    public function test_users_rise_with_low_engagement_is_requalified(): void
    {
        $team = $this->makeTeamWithMonitor('bots.example.com');
        $this->seedUsers('bots.example.com', 1300.0, 1000.0);
        $this->seedEngagement('bots.example.com', 0.84);

        $result = $this->service->forTeam($team);

        $insight = $this->usersInsight($team, 'bots.example.com');
        $this->assertTrue($insight->payload['likely_non_human']);
        $this->assertEquals(0.84, $insight->payload['engagement_rate']);
        $this->assertStringContainsString('likely non-human traffic', $insight->title);
        $this->assertStringContainsString('engagement 0.8%', $insight->title);
        $this->assertNotSame(InsightSeverity::OPPORTUNITY, $insight->severity);
        $this->assertEquals(0.0, (float) $insight->impact_score);
        // The factual delta is kept.
        $this->assertEquals(30.0, $insight->payload['delta_pct']);

        $change = collect($result['changes'])->firstWhere('metric', 'users_28d');
        $this->assertTrue($change['likely_non_human']);
    }

    public function test_users_rise_with_normal_engagement_is_unchanged(): void
    {
        $team = $this->makeTeamWithMonitor('human.example.com');
        $this->seedUsers('human.example.com', 1300.0, 1000.0);
        $this->seedEngagement('human.example.com', 54.2);

        $result = $this->service->forTeam($team);

        $insight = $this->usersInsight($team, 'human.example.com');
        $this->assertFalse($insight->payload['likely_non_human']);
        $this->assertArrayNotHasKey('engagement_rate', $insight->payload);
        $this->assertStringNotContainsString('non-human', $insight->title);
        $this->assertEquals(InsightSeverity::INFO, $insight->severity);
        $this->assertEquals(30.0, (float) $insight->impact_score);

        $change = collect($result['changes'])->firstWhere('metric', 'users_28d');
        $this->assertFalse($change['likely_non_human']);
    }

    public function test_users_rise_without_engagement_data_is_unchanged(): void
    {
        $team = $this->makeTeamWithMonitor('unknown.example.com');
        $this->seedUsers('unknown.example.com', 1300.0, 1000.0);

        $this->service->forTeam($team);

        $insight = $this->usersInsight($team, 'unknown.example.com');
        $this->assertFalse($insight->payload['likely_non_human']);
        $this->assertStringNotContainsString('non-human', $insight->title);
        $this->assertEquals(InsightSeverity::INFO, $insight->severity);
        $this->assertEquals(30.0, (float) $insight->impact_score);
    }

    /**
     * users_28d is a rolling 28-day value: a drop on a bot-like site is robots leaving
     * the window, not visitors lost.
     */
    public function test_users_drop_with_low_latest_engagement_is_a_window_echo(): void
    {
        $team = $this->makeTeamWithMonitor('drop.example.com');
        $this->seedUsers('drop.example.com', 500.0, 1000.0);
        $this->seedEngagement('drop.example.com', 4.2);

        $result = $this->service->forTeam($team);

        $insight = $this->usersInsight($team, 'drop.example.com');
        $this->assertTrue($insight->payload['likely_non_human']);
        $this->assertEquals(4.2, $insight->payload['engagement_rate']);
        $this->assertSame('decline', $insight->payload['direction']);
        $this->assertStringContainsString(' — likely non-human traffic leaving the 28-day window (engagement 4.2%)', $insight->title);
        $this->assertEquals(InsightSeverity::INFO, $insight->severity);
        $this->assertEquals(0.0, (float) $insight->impact_score);
        // The factual delta is kept.
        $this->assertEquals(-50.0, $insight->payload['delta_pct']);

        $change = collect($result['changes'])->firstWhere('metric', 'users_28d');
        $this->assertTrue($change['likely_non_human']);
    }

    public function test_users_drop_with_normal_latest_but_low_reference_engagement_is_a_window_echo(): void
    {
        $team = $this->makeTeamWithMonitor('recovering.example.com');
        $this->seedUsers('recovering.example.com', 500.0, 1000.0);
        // The rate climbs back as robots leave the window; the reference week was bot-like.
        $this->seedEngagement('recovering.example.com', 54.2, daysAgo: 1);
        $this->seedEngagement('recovering.example.com', 2.0, daysAgo: 10);

        $this->service->forTeam($team);

        $insight = $this->usersInsight($team, 'recovering.example.com');
        $this->assertTrue($insight->payload['likely_non_human']);
        $this->assertEquals(2.0, $insight->payload['engagement_rate']);
        $this->assertStringContainsString('leaving the 28-day window (engagement 2.0%)', $insight->title);
        $this->assertEquals(InsightSeverity::INFO, $insight->severity);
        $this->assertEquals(0.0, (float) $insight->impact_score);
    }

    /**
     * Run of 16 Nov on a real site: the engagement snapshots only began 9 days earlier,
     * the rate was bot-like (7.33) at the start and 16 at the end, the reference week
     * has no snapshot at all. The robots left the window, the drop is an echo.
     */
    public function test_users_drop_after_a_bot_like_rate_earlier_in_the_fortnight_is_a_window_echo(): void
    {
        $team = $this->makeTeamWithMonitor('echo.example.com');
        $this->seedUsers('echo.example.com', 4926.0, 7106.0);
        $this->seedEngagement('echo.example.com', 7.33, daysAgo: 6);
        $this->seedEngagement('echo.example.com', 10.25, daysAgo: 5);
        $this->seedEngagement('echo.example.com', 13.19, daysAgo: 3);
        $this->seedEngagement('echo.example.com', 16.0, daysAgo: 1);

        $this->service->forTeam($team);

        $insight = $this->usersInsight($team, 'echo.example.com');
        $this->assertTrue($insight->payload['likely_non_human']);
        $this->assertEquals(7.33, $insight->payload['engagement_rate']);
        $this->assertSame(InsightSeverity::INFO, $insight->severity);
        $this->assertEquals(0.0, (float) $insight->impact_score);
    }

    /**
     * The reference week averages above the threshold (7.4 then 15 gives about 11),
     * yet its lowest reading was bot-like: the users series was contaminated.
     */
    public function test_users_drop_after_a_transition_week_with_a_high_average_is_a_window_echo(): void
    {
        $team = $this->makeTeamWithMonitor('transition.example.com');
        $this->seedUsers('transition.example.com', 500.0, 1000.0);
        $this->seedEngagement('transition.example.com', 7.4, daysAgo: 13);
        $this->seedEngagement('transition.example.com', 15.0, daysAgo: 12);
        $this->seedEngagement('transition.example.com', 15.0, daysAgo: 11);
        $this->seedEngagement('transition.example.com', 15.0, daysAgo: 10);
        $this->seedEngagement('transition.example.com', 16.0, daysAgo: 1);

        $this->service->forTeam($team);

        $insight = $this->usersInsight($team, 'transition.example.com');
        $this->assertTrue($insight->payload['likely_non_human']);
        $this->assertEquals(7.4, $insight->payload['engagement_rate']);
        $this->assertSame(InsightSeverity::INFO, $insight->severity);
        $this->assertEquals(0.0, (float) $insight->impact_score);
    }

    public function test_users_drop_with_every_rate_of_the_fortnight_above_the_threshold_stays_a_warning(): void
    {
        $team = $this->makeTeamWithMonitor('steady.example.com');
        $this->seedUsers('steady.example.com', 500.0, 1000.0);
        foreach ([13, 9, 5, 1] as $daysAgo) {
            $this->seedEngagement('steady.example.com', 10.0 + $daysAgo, daysAgo: $daysAgo);
        }

        $this->service->forTeam($team);

        $insight = $this->usersInsight($team, 'steady.example.com');
        $this->assertFalse($insight->payload['likely_non_human']);
        $this->assertArrayNotHasKey('engagement_rate', $insight->payload);
        $this->assertSame(InsightSeverity::WARNING, $insight->severity);
        $this->assertEquals(50.0, (float) $insight->impact_score);
    }

    public function test_users_drop_with_normal_engagement_everywhere_stays_a_warning(): void
    {
        $team = $this->makeTeamWithMonitor('real-drop.example.com');
        $this->seedUsers('real-drop.example.com', 500.0, 1000.0);
        $this->seedEngagement('real-drop.example.com', 54.2, daysAgo: 1);
        $this->seedEngagement('real-drop.example.com', 51.0, daysAgo: 10);

        $this->service->forTeam($team);

        $insight = $this->usersInsight($team, 'real-drop.example.com');
        $this->assertFalse($insight->payload['likely_non_human']);
        $this->assertArrayNotHasKey('engagement_rate', $insight->payload);
        $this->assertStringNotContainsString('non-human', $insight->title);
        $this->assertEquals(InsightSeverity::WARNING, $insight->severity);
        $this->assertEquals(50.0, (float) $insight->impact_score);
    }

    public function test_users_drop_without_engagement_data_stays_a_warning(): void
    {
        $team = $this->makeTeamWithMonitor('blind-drop.example.com');
        $this->seedUsers('blind-drop.example.com', 500.0, 1000.0);

        $this->service->forTeam($team);

        $insight = $this->usersInsight($team, 'blind-drop.example.com');
        $this->assertFalse($insight->payload['likely_non_human']);
        $this->assertStringNotContainsString('non-human', $insight->title);
        $this->assertEquals(InsightSeverity::WARNING, $insight->severity);
        $this->assertEquals(50.0, (float) $insight->impact_score);
    }

    public function test_users_drop_with_the_guard_disabled_stays_a_warning(): void
    {
        config(['monitoring.what_changed.low_engagement_rate' => 0]);

        $team = $this->makeTeamWithMonitor('off.example.com');
        $this->seedUsers('off.example.com', 500.0, 1000.0);
        $this->seedEngagement('off.example.com', 0.84);

        $this->service->forTeam($team);

        $insight = $this->usersInsight($team, 'off.example.com');
        $this->assertFalse($insight->payload['likely_non_human']);
        $this->assertStringNotContainsString('non-human', $insight->title);
        $this->assertEquals(InsightSeverity::WARNING, $insight->severity);
        $this->assertEquals(50.0, (float) $insight->impact_score);
    }

    private function seedSessions(string $site, float $current, float $previous): void
    {
        foreach ([[$current, 2], [$previous, 10]] as [$value, $daysAgo]) {
            KpiSnapshot::create([
                'site' => $site,
                'source' => KpiSource::GA4->value,
                'metric' => 'sessions_28d',
                'value' => $value,
                'period_days' => 28,
                'captured_at' => now()->subDays($daysAgo),
            ]);
        }
    }

    /**
     * Robots diluted the reference window: 12.5 % engagement is above the 10 % echo
     * threshold, yet the engaged sessions fell by 49 %, far less than the 92 % users.
     */
    public function test_diluted_users_drop_is_judged_on_engaged_sessions(): void
    {
        $team = $this->makeTeamWithMonitor('diluted.example.com');
        $this->seedUsers('diluted.example.com', 341.0, 4511.0);
        $this->seedSessions('diluted.example.com', 370.5128205, 4528.0);
        $this->seedEngagement('diluted.example.com', 78.0, daysAgo: 1);
        $this->seedEngagement('diluted.example.com', 12.5, daysAgo: 10);

        $result = $this->service->forTeam($team);

        $insight = $this->usersInsight($team, 'diluted.example.com');
        // The engaged sessions fell by 49 %: human visitors are lost too, so the WARNING
        // does not call the decline non-human.
        $this->assertFalse($insight->payload['likely_non_human']);
        $this->assertEqualsWithDelta(566.0, $insight->payload['engaged_sessions_previous'], 0.01);
        $this->assertEqualsWithDelta(289.0, $insight->payload['engaged_sessions_current'], 0.01);
        $this->assertEqualsWithDelta(-48.94, $insight->payload['engaged_delta_pct'], 0.01);
        $this->assertArrayNotHasKey('engagement_rate', $insight->payload);
        $this->assertSame(InsightSeverity::WARNING, $insight->severity);
        $this->assertEqualsWithDelta(48.94, (float) $insight->impact_score, 0.01);
        $this->assertStringContainsString('Users -92% on diluted.example.com (4,511 → 341)', $insight->title);
        $this->assertStringContainsString('engaged sessions -49% (566 → 289), the rest is non-human traffic leaving the 28-day window', $insight->title);

        $change = collect($result['changes'])->firstWhere('metric', 'users_28d');
        $this->assertFalse($change['likely_non_human']);
    }

    /**
     * Production, jokes.example (21/12/2026): users 7 327 -> 4 924 (-33 %) while the
     * engaged sessions ROSE from 1 416 to 1 898 (+34 %). The rise was read through abs()
     * and filed WARNING.
     */
    public function test_diluted_users_drop_with_rising_engaged_sessions_is_info(): void
    {
        $team = $this->makeTeamWithMonitor('rising.example.com');
        $this->seedUsers('rising.example.com', 4924.0, 7327.0);
        // Engaged sessions 1416 -> 1898 (+34 %).
        $this->seedSessions('rising.example.com', 3796.0, 7080.0);
        $this->seedEngagement('rising.example.com', 50.0, daysAgo: 1);
        $this->seedEngagement('rising.example.com', 20.0, daysAgo: 10);

        $result = $this->service->forTeam($team);

        $insight = $this->usersInsight($team, 'rising.example.com');
        $this->assertTrue($insight->payload['likely_non_human']);
        $this->assertEqualsWithDelta(34.04, $insight->payload['engaged_delta_pct'], 0.01);
        $this->assertSame(InsightSeverity::INFO, $insight->severity);
        $this->assertEquals(0.0, (float) $insight->impact_score);
        $this->assertTrue(collect($result['changes'])->firstWhere('metric', 'users_28d')['likely_non_human']);
    }

    private function seedPageviews(string $site, float $current, float $previous): void
    {
        foreach ([[$current, 2], [$previous, 10]] as [$value, $daysAgo]) {
            KpiSnapshot::create([
                'site' => $site,
                'source' => KpiSource::GA4->value,
                'metric' => 'pageviews_28d',
                'value' => $value,
                'period_days' => 28,
                'captured_at' => now()->subDays($daysAgo),
            ]);
        }
    }

    /**
     * Production, webcompare.com (21/12/2026), weekly averages of the snapshots: users
     * 1 412 -> 463 (-67 %), engaged sessions 451 -> 171 (-62 %, robots counted as
     * engaged), so neither the echo nor the diluted rule fires. The sessions lost viewed
     * 0.6 page each against 2.3 for those kept.
     */
    public function test_users_drop_whose_lost_sessions_viewed_few_pages_is_info(): void
    {
        $team = $this->makeTeamWithMonitor('shallow.example.com');
        $this->seedUsers('shallow.example.com', 463.29, 1412.0);
        $this->seedSessions('shallow.example.com', 474.4, 1426.4);
        $this->seedEngagement('shallow.example.com', 36.1, daysAgo: 1);
        $this->seedEngagement('shallow.example.com', 31.6, daysAgo: 10);
        $this->seedPageviews('shallow.example.com', 1091.9, 1669.4);

        $result = $this->service->forTeam($team);

        $insight = $this->usersInsight($team, 'shallow.example.com');
        $this->assertSame(InsightSeverity::INFO, $insight->severity);
        $this->assertTrue($insight->payload['likely_non_human']);
        $this->assertArrayNotHasKey('engaged_delta_pct', $insight->payload);
        $this->assertEqualsWithDelta(0.61, $insight->payload['lost_pages_per_session'], 0.01);
        $this->assertEqualsWithDelta(2.30, $insight->payload['pages_per_session'], 0.01);
        $this->assertEquals(0.0, (float) $insight->impact_score);
        $this->assertStringContainsString('the sessions lost viewed 0.6 pages each against 2.3 for those kept', $insight->title);
        $this->assertTrue(collect($result['changes'])->firstWhere('metric', 'users_28d')['likely_non_human']);
    }

    public function test_users_drop_whose_lost_sessions_viewed_as_many_pages_stays_a_warning(): void
    {
        $team = $this->makeTeamWithMonitor('deep.example.com');
        $this->seedUsers('deep.example.com', 463.29, 1412.0);
        $this->seedSessions('deep.example.com', 474.4, 1426.4);
        $this->seedEngagement('deep.example.com', 36.1, daysAgo: 1);
        $this->seedEngagement('deep.example.com', 31.6, daysAgo: 10);
        // 2.3 pages per session in both weeks.
        $this->seedPageviews('deep.example.com', 1091.9, 3280.7);

        $this->service->forTeam($team);

        $insight = $this->usersInsight($team, 'deep.example.com');
        $this->assertSame(InsightSeverity::WARNING, $insight->severity);
        $this->assertFalse($insight->payload['likely_non_human']);
        $this->assertArrayNotHasKey('lost_pages_per_session', $insight->payload);
    }

    public function test_diluted_users_drop_with_a_small_engaged_decline_is_info(): void
    {
        $team = $this->makeTeamWithMonitor('mild.example.com');
        $this->seedUsers('mild.example.com', 341.0, 4511.0);
        // Engaged sessions 566 -> 509.4 (-10 %).
        $this->seedSessions('mild.example.com', 636.75, 4528.0);
        $this->seedEngagement('mild.example.com', 80.0, daysAgo: 1);
        $this->seedEngagement('mild.example.com', 12.5, daysAgo: 10);

        $this->service->forTeam($team);

        $insight = $this->usersInsight($team, 'mild.example.com');
        $this->assertTrue($insight->payload['likely_non_human']);
        $this->assertEqualsWithDelta(-10.0, $insight->payload['engaged_delta_pct'], 0.01);
        $this->assertSame(InsightSeverity::INFO, $insight->severity);
        $this->assertEquals(0.0, (float) $insight->impact_score);
    }

    public function test_proportional_users_and_engaged_sessions_drop_is_unchanged(): void
    {
        $team = $this->makeTeamWithMonitor('real-loss.example.com');
        $this->seedUsers('real-loss.example.com', 500.0, 1000.0);
        // Engaged sessions 600 -> 300 (-50 %), same as the users: gap 0 point.
        $this->seedSessions('real-loss.example.com', 600.0, 1200.0);
        $this->seedEngagement('real-loss.example.com', 50.0, daysAgo: 1);
        $this->seedEngagement('real-loss.example.com', 50.0, daysAgo: 10);

        $this->service->forTeam($team);

        $insight = $this->usersInsight($team, 'real-loss.example.com');
        $this->assertFalse($insight->payload['likely_non_human']);
        $this->assertArrayNotHasKey('engaged_delta_pct', $insight->payload);
        $this->assertStringNotContainsString('non-human', $insight->title);
        $this->assertSame(InsightSeverity::WARNING, $insight->severity);
        $this->assertEquals(50.0, (float) $insight->impact_score);
    }

    public function test_users_drop_without_sessions_snapshots_is_unchanged(): void
    {
        $team = $this->makeTeamWithMonitor('no-sessions.example.com');
        $this->seedUsers('no-sessions.example.com', 341.0, 4511.0);
        $this->seedEngagement('no-sessions.example.com', 78.0, daysAgo: 1);
        $this->seedEngagement('no-sessions.example.com', 12.5, daysAgo: 10);

        $this->service->forTeam($team);

        $insight = $this->usersInsight($team, 'no-sessions.example.com');
        $this->assertFalse($insight->payload['likely_non_human']);
        $this->assertArrayNotHasKey('engaged_delta_pct', $insight->payload);
        $this->assertSame(InsightSeverity::WARNING, $insight->severity);
    }

    public function test_the_latest_engagement_reading_decides(): void
    {
        $team = $this->makeTeamWithMonitor('latest.example.com');
        $this->seedUsers('latest.example.com', 1300.0, 1000.0);
        $this->seedEngagement('latest.example.com', 54.2, daysAgo: 20);
        $this->seedEngagement('latest.example.com', 0.84, daysAgo: 1);

        $this->service->forTeam($team);

        $this->assertTrue($this->usersInsight($team, 'latest.example.com')->payload['likely_non_human']);
    }

    /**
     * Same rule as the UI (isLowEngagement): the value rounded to one decimal,
     * strictly below the threshold. 9.94 is shown "9.9%" (low), 9.95 "10%" (normal).
     */
    public function test_boundary_follows_the_value_rounded_to_one_decimal(): void
    {
        $low = $this->makeTeamWithMonitor('edge-low.example.com');
        $this->seedUsers('edge-low.example.com', 1300.0, 1000.0);
        $this->seedEngagement('edge-low.example.com', 9.94);
        $this->service->forTeam($low);

        $normal = $this->makeTeamWithMonitor('edge-normal.example.com');
        $this->seedUsers('edge-normal.example.com', 1300.0, 1000.0);
        $this->seedEngagement('edge-normal.example.com', 9.95);
        $this->service->forTeam($normal);

        $this->assertTrue($this->usersInsight($low, 'edge-low.example.com')->payload['likely_non_human']);
        $this->assertFalse($this->usersInsight($normal, 'edge-normal.example.com')->payload['likely_non_human']);
    }

    public function test_threshold_is_configurable(): void
    {
        config(['monitoring.what_changed.low_engagement_rate' => 30]);

        $team = $this->makeTeamWithMonitor('tuned.example.com');
        $this->seedUsers('tuned.example.com', 1300.0, 1000.0);
        $this->seedEngagement('tuned.example.com', 25.0);

        $this->service->forTeam($team);

        $this->assertTrue($this->usersInsight($team, 'tuned.example.com')->payload['likely_non_human']);
    }

    public function test_other_metrics_are_never_requalified(): void
    {
        $team = $this->makeTeamWithMonitor('clicks.example.com');
        KpiSnapshot::create([
            'site' => 'clicks.example.com', 'source' => KpiSource::GSC->value, 'metric' => 'clicks_28d',
            'value' => 300.0, 'period_days' => 28, 'captured_at' => now()->subDays(2),
        ]);
        KpiSnapshot::create([
            'site' => 'clicks.example.com', 'source' => KpiSource::GSC->value, 'metric' => 'clicks_28d',
            'value' => 200.0, 'period_days' => 28, 'captured_at' => now()->subDays(10),
        ]);
        $this->seedEngagement('clicks.example.com', 0.84);

        $this->service->forTeam($team);

        $insight = Insight::withoutGlobalScopes()
            ->where('team_id', $team->id)
            ->whereJsonContains('payload->metric', 'clicks_28d')
            ->firstOrFail();
        $this->assertFalse($insight->payload['likely_non_human']);
        $this->assertStringNotContainsString('non-human', $insight->title);
    }
}
