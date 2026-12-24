<?php

namespace Tests\Feature\Services;

use App\Enums\ChannelType;
use App\Enums\InsightSeverity;
use App\Enums\InsightType;
use App\Jobs\Notifications\SendInsightAlert;
use App\Models\BusinessKpiIncident;
use App\Models\Insight;
use App\Models\Monitor;
use App\Models\NotificationChannel;
use App\Models\Site;
use App\Models\Team;
use App\Services\SeoAlertService;
use App\Services\TrendAlertDeduplicator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Tests for SeoAlertService::dispatchForTeam().
 *
 * QUEUE_CONNECTION=sync (phpunit.xml) — Queue::fake() still intercepts dispatches
 * and prevents actual execution, which is what we want here.
 */
class SeoAlertServiceTest extends TestCase
{
    use RefreshDatabase;

    private SeoAlertService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = app(SeoAlertService::class);
    }

    // -------------------------------------------------------------------------
    // 1. Basic dispatch
    // -------------------------------------------------------------------------

    public function test_dispatches_warning_insight_to_active_channel(): void
    {
        Queue::fake();

        $team = Team::factory()->create();
        $monitor = Monitor::factory()->create(['team_id' => $team->id]);

        NotificationChannel::factory()->slack()->create([
            'team_id' => $team->id,
            'is_active' => true,
        ]);

        $insight = Insight::factory()->create([
            'team_id' => $team->id,
            'monitor_id' => $monitor->id,
            'severity' => InsightSeverity::WARNING->value,
            'notified_at' => null,
            'acknowledged_at' => null,
            'title' => 'Traffic drop on example.com',
        ]);

        $result = $this->service->dispatchForTeam($team);

        $this->assertSame(1, $result);
        Queue::assertPushed(SendInsightAlert::class, 1);

        // The insight must be stamped with notified_at after dispatch.
        $this->assertNotNull(
            Insight::withoutGlobalScopes()->find($insight->id)->notified_at
        );
    }

    // -------------------------------------------------------------------------
    // 2. INFO / OPPORTUNITY severities are ignored
    // -------------------------------------------------------------------------

    public function test_does_not_dispatch_info_or_opportunity_insights(): void
    {
        Queue::fake();

        $team = Team::factory()->create();

        NotificationChannel::factory()->create([
            'team_id' => $team->id,
            'is_active' => true,
        ]);

        // INFO insight
        Insight::factory()->create([
            'team_id' => $team->id,
            'severity' => InsightSeverity::INFO->value,
            'notified_at' => null,
            'acknowledged_at' => null,
        ]);

        // OPPORTUNITY insight
        Insight::factory()->create([
            'team_id' => $team->id,
            'severity' => InsightSeverity::OPPORTUNITY->value,
            'notified_at' => null,
            'acknowledged_at' => null,
        ]);

        $result = $this->service->dispatchForTeam($team);

        $this->assertSame(0, $result);
        Queue::assertNothingPushed();
    }

    // -------------------------------------------------------------------------
    // 3. Idempotency: already-notified insights are skipped
    // -------------------------------------------------------------------------

    public function test_does_not_redispatch_already_notified(): void
    {
        Queue::fake();

        $team = Team::factory()->create();

        NotificationChannel::factory()->create([
            'team_id' => $team->id,
            'is_active' => true,
        ]);

        Insight::factory()->create([
            'team_id' => $team->id,
            'severity' => InsightSeverity::WARNING->value,
            'notified_at' => now()->subHour(),  // already notified
            'acknowledged_at' => null,
        ]);

        $result = $this->service->dispatchForTeam($team);

        $this->assertSame(0, $result);
        Queue::assertNothingPushed();
    }

    // -------------------------------------------------------------------------
    // 4. Acknowledged insights are skipped
    // -------------------------------------------------------------------------

    public function test_skips_acknowledged_insights(): void
    {
        Queue::fake();

        $team = Team::factory()->create();

        NotificationChannel::factory()->create([
            'team_id' => $team->id,
            'is_active' => true,
        ]);

        Insight::factory()->create([
            'team_id' => $team->id,
            'severity' => InsightSeverity::WARNING->value,
            'notified_at' => null,
            'acknowledged_at' => now()->subMinutes(5),
        ]);

        $result = $this->service->dispatchForTeam($team);

        $this->assertSame(0, $result);
        Queue::assertNothingPushed();
    }

    // -------------------------------------------------------------------------
    // 5. No active channel → returns 0, nothing dispatched
    // -------------------------------------------------------------------------

    public function test_returns_zero_when_no_active_channel(): void
    {
        Queue::fake();

        $team = Team::factory()->create();

        // Channel exists but is inactive.
        NotificationChannel::factory()->create([
            'team_id' => $team->id,
            'is_active' => false,
        ]);

        Insight::factory()->create([
            'team_id' => $team->id,
            'severity' => InsightSeverity::WARNING->value,
            'notified_at' => null,
            'acknowledged_at' => null,
        ]);

        $result = $this->service->dispatchForTeam($team);

        $this->assertSame(0, $result);
        Queue::assertNothingPushed();
    }

    // -------------------------------------------------------------------------
    // 6. Fan-out: one insight × N channels = N jobs, return value is insight count
    // -------------------------------------------------------------------------

    public function test_fans_out_to_all_active_channels(): void
    {
        Queue::fake();

        $team = Team::factory()->create();

        NotificationChannel::factory()->slack()->create([
            'team_id' => $team->id,
            'is_active' => true,
        ]);

        NotificationChannel::factory()->webhook()->create([
            'team_id' => $team->id,
            'is_active' => true,
        ]);

        Insight::factory()->create([
            'team_id' => $team->id,
            'severity' => InsightSeverity::WARNING->value,
            'notified_at' => null,
            'acknowledged_at' => null,
        ]);

        $result = $this->service->dispatchForTeam($team);

        // Return value = number of insights dispatched (not number of jobs).
        $this->assertSame(1, $result);

        // Two jobs — one per channel.
        Queue::assertPushed(SendInsightAlert::class, 2);
    }

    // -------------------------------------------------------------------------
    // 7. Priority monitor prefixes the title in titleOverride
    // -------------------------------------------------------------------------

    public function test_priority_monitor_prefixes_title(): void
    {
        Queue::fake();

        $team = Team::factory()->create();

        $monitor = Monitor::factory()->create([
            'team_id' => $team->id,
            'is_priority' => true,
        ]);

        NotificationChannel::factory()->slack()->create([
            'team_id' => $team->id,
            'is_active' => true,
        ]);

        Insight::factory()->create([
            'team_id' => $team->id,
            'monitor_id' => $monitor->id,
            'severity' => InsightSeverity::WARNING->value,
            'notified_at' => null,
            'acknowledged_at' => null,
            'title' => 'Ranking drop',
        ]);

        $this->service->dispatchForTeam($team);

        Queue::assertPushed(
            SendInsightAlert::class,
            fn (SendInsightAlert $job) => str_starts_with($job->titleOverride ?? '', '[Priority] ')
        );
    }

    // -------------------------------------------------------------------------
    // 8. Non-priority monitor → titleOverride is null
    // -------------------------------------------------------------------------

    public function test_non_priority_monitor_has_null_title_override(): void
    {
        Queue::fake();

        $team = Team::factory()->create();

        $monitor = Monitor::factory()->create([
            'team_id' => $team->id,
            'is_priority' => false,
        ]);

        NotificationChannel::factory()->slack()->create([
            'team_id' => $team->id,
            'is_active' => true,
        ]);

        Insight::factory()->create([
            'team_id' => $team->id,
            'monitor_id' => $monitor->id,
            'severity' => InsightSeverity::WARNING->value,
            'notified_at' => null,
            'acknowledged_at' => null,
        ]);

        $this->service->dispatchForTeam($team);

        Queue::assertPushed(
            SendInsightAlert::class,
            fn (SendInsightAlert $job) => $job->titleOverride === null
        );
    }

    // -------------------------------------------------------------------------
    // 9. Anti-spam cap limits WARNINGs
    // -------------------------------------------------------------------------

    public function test_anti_spam_cap_limits_warnings(): void
    {
        Queue::fake();

        config(['monitoring.seo_alerts.max_per_run' => 3]);

        $team = Team::factory()->create();

        NotificationChannel::factory()->slack()->create([
            'team_id' => $team->id,
            'is_active' => true,
        ]);

        // Create 5 WARNING insights.
        Insight::factory()->count(5)->create([
            'team_id' => $team->id,
            'severity' => InsightSeverity::WARNING->value,
            'notified_at' => null,
            'acknowledged_at' => null,
        ]);

        $result = $this->service->dispatchForTeam($team);

        // Only 3 should be dispatched (cap = 3).
        $this->assertSame(3, $result);
        Queue::assertPushed(SendInsightAlert::class, 3);
    }

    // -------------------------------------------------------------------------
    // 10. CRITICAL insights bypass the cap entirely
    // -------------------------------------------------------------------------

    public function test_criticals_bypass_cap(): void
    {
        Queue::fake();

        config(['monitoring.seo_alerts.max_per_run' => 2]);

        $team = Team::factory()->create();

        NotificationChannel::factory()->slack()->create([
            'team_id' => $team->id,
            'is_active' => true,
        ]);

        // Create 4 CRITICAL insights.
        Insight::factory()->count(4)->create([
            'team_id' => $team->id,
            'severity' => InsightSeverity::CRITICAL->value,
            'notified_at' => null,
            'acknowledged_at' => null,
        ]);

        $result = $this->service->dispatchForTeam($team);

        // All 4 must be dispatched — CRITICAL bypasses the cap.
        $this->assertSame(4, $result);
        Queue::assertPushed(SendInsightAlert::class, 4);
    }

    // -------------------------------------------------------------------------
    // 11. Business weight tiebreaker: at equal severity+impact, REVENUE_AT_RISK
    //     is dispatched before CTR_CHANGE
    // -------------------------------------------------------------------------

    public function test_revenue_at_risk_dispatched_before_ctr_change_at_equal_severity_and_impact(): void
    {
        Queue::fake();

        $team = Team::factory()->create();
        $monitor = Monitor::factory()->create(['team_id' => $team->id, 'is_priority' => false]);

        NotificationChannel::factory()->slack()->create([
            'team_id' => $team->id,
            'is_active' => true,
        ]);

        // Both WARNING, same impact_score=50, no priority monitor.
        // After businessWeight sort: REVENUE_AT_RISK (weight=10) must come first.
        $ctr = Insight::factory()->create([
            'team_id' => $team->id,
            'monitor_id' => $monitor->id,
            'type' => \App\Enums\InsightType::CTR_CHANGE->value,
            'severity' => InsightSeverity::WARNING->value,
            'impact_score' => 50,
            'notified_at' => null,
            'acknowledged_at' => null,
        ]);

        $revenue = Insight::factory()->create([
            'team_id' => $team->id,
            'monitor_id' => $monitor->id,
            'type' => \App\Enums\InsightType::REVENUE_AT_RISK->value,
            'severity' => InsightSeverity::WARNING->value,
            'impact_score' => 50,
            'notified_at' => null,
            'acknowledged_at' => null,
        ]);

        // Cap to 1 so only the top-ranked insight is dispatched.
        config(['monitoring.seo_alerts.max_per_run' => 1]);

        $result = $this->service->dispatchForTeam($team);

        $this->assertSame(1, $result);

        // The dispatched job must be for the REVENUE_AT_RISK insight.
        Queue::assertPushed(
            SendInsightAlert::class,
            fn (SendInsightAlert $job) => $job->insight->id === $revenue->id
        );

        // The CTR_CHANGE insight must still have notified_at=null (not dispatched).
        $this->assertNull(
            Insight::withoutGlobalScopes()->find($ctr->id)->notified_at
        );
    }

    // -------------------------------------------------------------------------
    // 12. EMAIL scoping — a non-allowlisted type (e.g. revenue/SEO) is not
    //     emailed, but is still marked notified_at so it is not retried forever.
    // -------------------------------------------------------------------------

    public function test_non_allowlisted_type_does_not_email_but_is_marked_notified(): void
    {
        Queue::fake();

        $team = Team::factory()->create();

        NotificationChannel::factory()->create([
            'team_id' => $team->id,
            'is_active' => true, // default factory type = EMAIL
        ]);

        $insight = Insight::factory()->create([
            'team_id' => $team->id,
            'type' => InsightType::REVENUE_AT_RISK->value,
            'severity' => InsightSeverity::CRITICAL->value, // bypasses the anti-spam cap
            'notified_at' => null,
            'acknowledged_at' => null,
        ]);

        $result = $this->service->dispatchForTeam($team);

        // The insight still counts as "dispatched" for the return value/notified_at
        // bookkeeping, even though no EMAIL job was actually queued.
        $this->assertSame(1, $result);
        Queue::assertNothingPushed();

        $this->assertNotNull(
            Insight::withoutGlobalScopes()->find($insight->id)->notified_at
        );
    }

    // -------------------------------------------------------------------------
    // 13. EMAIL scoping — SERVER_HEALTH and UPTIME_INCIDENT stay allowlisted
    // -------------------------------------------------------------------------

    public function test_allowlisted_types_still_dispatch_to_email(): void
    {
        Queue::fake();

        $team = Team::factory()->create();

        NotificationChannel::factory()->create([
            'team_id' => $team->id,
            'is_active' => true, // default factory type = EMAIL
        ]);

        Insight::factory()->create([
            'team_id' => $team->id,
            'type' => InsightType::SERVER_HEALTH->value,
            'severity' => InsightSeverity::CRITICAL->value,
            'notified_at' => null,
            'acknowledged_at' => null,
        ]);

        Insight::factory()->create([
            'team_id' => $team->id,
            'type' => InsightType::UPTIME_INCIDENT->value,
            'severity' => InsightSeverity::CRITICAL->value,
            'notified_at' => null,
            'acknowledged_at' => null,
        ]);

        $result = $this->service->dispatchForTeam($team);

        $this->assertSame(2, $result);
        Queue::assertPushed(SendInsightAlert::class, 2);
    }

    // -------------------------------------------------------------------------
    // 14. EMAIL scoping — a functional-check-sourced UPTIME_INCIDENT is skipped
    //     even though its type is allowlisted, to avoid double-emailing (it
    //     already fired an immediate MonitorAlertMail when the incident opened).
    // -------------------------------------------------------------------------

    public function test_functional_check_uptime_incident_is_not_double_emailed(): void
    {
        Queue::fake();

        $team = Team::factory()->create();

        NotificationChannel::factory()->create([
            'team_id' => $team->id,
            'is_active' => true, // default factory type = EMAIL
        ]);

        $insight = Insight::factory()->create([
            'team_id' => $team->id,
            'type' => InsightType::UPTIME_INCIDENT->value,
            'severity' => InsightSeverity::CRITICAL->value,
            'payload' => ['already_notified_directly' => true],
            'notified_at' => null,
            'acknowledged_at' => null,
        ]);

        $result = $this->service->dispatchForTeam($team);

        $this->assertSame(1, $result);
        Queue::assertNothingPushed();

        $this->assertNotNull(
            Insight::withoutGlobalScopes()->find($insight->id)->notified_at
        );
    }

    // -------------------------------------------------------------------------
    // 15. EMAIL scoping — non-email channels are unaffected by the allowlist
    // -------------------------------------------------------------------------

    public function test_non_email_channel_ignores_the_allowlist(): void
    {
        Queue::fake();

        $team = Team::factory()->create();

        NotificationChannel::factory()->slack()->create([
            'team_id' => $team->id,
            'is_active' => true,
        ]);

        Insight::factory()->create([
            'team_id' => $team->id,
            'type' => InsightType::REVENUE_AT_RISK->value,
            'severity' => InsightSeverity::CRITICAL->value,
            'notified_at' => null,
            'acknowledged_at' => null,
        ]);

        $result = $this->service->dispatchForTeam($team);

        $this->assertSame(1, $result);
        Queue::assertPushed(SendInsightAlert::class, 1);
    }

    // -------------------------------------------------------------------------
    // 16. EMAIL scoping — WARMING_DISABLED and DEPLOY_ROLLBACK_FAILED insights
    //     already went out through a direct notification (WarmSiteDisabledNotification /
    //     a Dokploy rollback-failed notification), so the email channel must not double-send.
    // -------------------------------------------------------------------------

    public function test_warming_disabled_insight_is_not_double_emailed(): void
    {
        Queue::fake();

        $team = Team::factory()->create();

        NotificationChannel::factory()->create([
            'team_id' => $team->id,
            'is_active' => true,
        ]);

        Insight::factory()->create([
            'team_id' => $team->id,
            'type' => InsightType::WARMING_DISABLED->value,
            'severity' => InsightSeverity::CRITICAL->value,
            'payload' => ['already_notified_directly' => true],
            'notified_at' => null,
            'acknowledged_at' => null,
        ]);

        $result = $this->service->dispatchForTeam($team);

        $this->assertSame(1, $result);
        Queue::assertNothingPushed();
    }

    public function test_deploy_rollback_failed_insight_is_not_double_emailed(): void
    {
        Queue::fake();

        $team = Team::factory()->create();

        NotificationChannel::factory()->create([
            'team_id' => $team->id,
            'is_active' => true,
        ]);

        Insight::factory()->create([
            'team_id' => $team->id,
            'type' => InsightType::DEPLOY_ROLLBACK_FAILED->value,
            'severity' => InsightSeverity::CRITICAL->value,
            'payload' => ['already_notified_directly' => true],
            'notified_at' => null,
            'acknowledged_at' => null,
        ]);

        $result = $this->service->dispatchForTeam($team);

        $this->assertSame(1, $result);
        Queue::assertNothingPushed();
    }

    // -------------------------------------------------------------------------
    // One event, one alert: declines of the same family on the same site
    // -------------------------------------------------------------------------

    private function teamWithWebhook(): Team
    {
        $team = Team::factory()->create();
        NotificationChannel::factory()->webhook()->create(['team_id' => $team->id, 'is_active' => true]);

        return $team;
    }

    /** @param  array<string, mixed>  $attributes */
    private function decline(Team $team, ?Site $site, string $metric, array $attributes = []): Insight
    {
        return Insight::factory()->create([
            'team_id' => $team->id,
            'site' => $site->primary_domain ?? 'nosite.example.com',
            'site_id' => $site?->id,
            'type' => match ($metric) {
                'position_28d' => InsightType::POSITION_CHANGE->value,
                'ctr_28d' => InsightType::CTR_CHANGE->value,
                default => InsightType::TRAFFIC_CHANGE->value,
            },
            'severity' => InsightSeverity::WARNING->value,
            'payload' => [
                'metric' => $metric,
                'source' => $metric === 'users_28d' ? 'ga4' : 'gsc',
                'direction' => 'decline',
            ],
            'impact_score' => 40,
            ...$attributes,
        ]);
    }

    /** @param  array<string, mixed>  $attributes */
    private function kpiIncident(Team $team, Site $site, string $metric, array $attributes = []): BusinessKpiIncident
    {
        return BusinessKpiIncident::create([
            'site' => $site->primary_domain,
            'site_id' => $site->id,
            'team_id' => $team->id,
            'source' => 'gsc',
            'metric' => $metric,
            'severity' => 'major',
            'baseline_value' => 100,
            'current_value' => 50,
            'delta_pct' => -50,
            'detected_at' => now()->subDays(2),
            'notification_sent_at' => now()->subDays(2),
            ...$attributes,
        ]);
    }

    /** @return list<int> */
    private function sentInsightIds(): array
    {
        return Queue::pushed(SendInsightAlert::class)->map(fn (SendInsightAlert $job): int => $job->insight->id)->all();
    }

    public function test_clicks_position_and_ctr_of_the_same_drop_send_one_alert(): void
    {
        Queue::fake();
        $this->freezeSecond();
        $team = $this->teamWithWebhook();
        $site = Site::factory()->create(['team_id' => $team->id]);
        $ctr = $this->decline($team, $site, 'ctr_28d');
        $position = $this->decline($team, $site, 'position_28d');
        $clicks = $this->decline($team, $site, 'clicks_28d');

        $this->assertSame(1, $this->service->dispatchForTeam($team));

        // The strongest of the existing order: a traffic change outweighs position and CTR.
        $this->assertSame([$clicks->id], $this->sentInsightIds());
        foreach ([$position, $ctr] as $repeat) {
            $this->assertEquals(now(), $repeat->fresh()->notified_at);
            $this->assertNull($repeat->fresh()->acknowledged_at);
            $this->assertSame('insight:'.$clicks->id, $repeat->fresh()->payload[TrendAlertDeduplicator::DUPLICATE_KEY]);
        }

        $this->travel(1)->days();
        $this->assertSame(0, $this->service->dispatchForTeam($team));
    }

    public function test_a_decline_already_sent_a_week_ago_is_not_sent_again(): void
    {
        Queue::fake();
        $this->freezeSecond();
        $team = $this->teamWithWebhook();
        $site = Site::factory()->create(['team_id' => $team->id]);
        // Muted since: it was sent all the same.
        $this->decline($team, $site, 'position_28d', ['notified_at' => now()->subWeek(), 'snoozed_until' => now()->addWeek()]);
        $clicks = $this->decline($team, $site, 'clicks_28d');

        $this->assertSame(0, $this->service->dispatchForTeam($team));

        Queue::assertNothingPushed();
        // The date of the original, or the 28-day window would extend itself.
        $this->assertEquals(now()->subWeek(), $clicks->fresh()->notified_at);
    }

    public function test_a_decline_is_sent_once_the_previous_alert_is_older_than_the_window(): void
    {
        Queue::fake();
        $team = $this->teamWithWebhook();
        $site = Site::factory()->create(['team_id' => $team->id]);
        $this->decline($team, $site, 'position_28d', ['notified_at' => now()->subDays(29)]);
        $clicks = $this->decline($team, $site, 'clicks_28d');

        $this->assertSame(1, $this->service->dispatchForTeam($team));
        $this->assertSame([$clicks->id], $this->sentInsightIds());
    }

    public function test_a_new_decline_is_sent_once_the_original_is_closed_even_if_a_duplicate_stays_open(): void
    {
        Queue::fake();
        $team = $this->teamWithWebhook();
        $site = Site::factory()->create(['team_id' => $team->id]);
        $original = $this->decline($team, $site, 'clicks_28d', ['notified_at' => now()->subWeek()]);
        $duplicate = $this->decline($team, $site, 'position_28d');
        $this->assertSame(0, $this->service->dispatchForTeam($team));

        $original->acknowledge();
        $this->assertSame(0, $this->service->dispatchForTeam($team), 'The open duplicate is the same event.');

        $new = $this->decline($team, $site, 'ctr_28d');
        $this->assertSame(1, $this->service->dispatchForTeam($team));
        $this->assertSame([$new->id], $this->sentInsightIds());
        $this->assertNull($duplicate->fresh()->acknowledged_at);
    }

    public function test_a_critical_decline_is_never_a_duplicate(): void
    {
        Queue::fake();
        $team = $this->teamWithWebhook();
        $site = Site::factory()->create(['team_id' => $team->id]);
        $this->decline($team, $site, 'position_28d', ['notified_at' => now()->subDay()]);
        $criticals = [
            $this->decline($team, $site, 'clicks_28d', ['severity' => InsightSeverity::CRITICAL->value]),
            $this->decline($team, $site, 'ctr_28d', ['severity' => InsightSeverity::CRITICAL->value]),
        ];

        $this->assertSame(2, $this->service->dispatchForTeam($team));
        $this->assertEqualsCanonicalizing(array_column($criticals, 'id'), $this->sentInsightIds());
    }

    public function test_users_and_search_clicks_are_two_events(): void
    {
        Queue::fake();
        $team = $this->teamWithWebhook();
        $site = Site::factory()->create(['team_id' => $team->id]);
        $this->decline($team, $site, 'clicks_28d');
        $this->decline($team, $site, 'users_28d');

        $this->assertSame(2, $this->service->dispatchForTeam($team));
    }

    public function test_a_broken_ga4_tag_is_not_silenced_by_a_users_decline(): void
    {
        Queue::fake();
        $team = $this->teamWithWebhook();
        $site = Site::factory()->create(['team_id' => $team->id]);
        $this->decline($team, $site, 'users_28d', ['notified_at' => now()->subDay()]);
        $this->decline($team, $site, 'users_28d', ['payload' => ['gsc_clicks' => 40, 'ga4_users' => 0]]);

        $this->assertSame(1, $this->service->dispatchForTeam($team));
    }

    public function test_another_site_of_the_team_is_sent(): void
    {
        Queue::fake();
        $team = $this->teamWithWebhook();
        $sites = Site::factory()->count(2)->create(['team_id' => $team->id]);
        $this->decline($team, $sites[0], 'clicks_28d', ['notified_at' => now()->subDay()]);
        $other = $this->decline($team, $sites[1], 'clicks_28d');
        // Same hostname as the first site, but written without a site.
        $unlinked = $this->decline($team, null, 'clicks_28d', ['site' => $sites[0]->primary_domain]);

        $this->assertSame(2, $this->service->dispatchForTeam($team));
        $this->assertEqualsCanonicalizing([$other->id, $unlinked->id], $this->sentInsightIds());
    }

    public function test_the_alert_of_another_team_on_the_same_hostname_silences_nothing(): void
    {
        Queue::fake();
        $team = $this->teamWithWebhook();
        $otherTeam = $this->teamWithWebhook();
        $otherSite = Site::factory()->create(['team_id' => $otherTeam->id, 'primary_domain' => 'nosite.example.com', 'domains' => ['nosite.example.com']]);
        $this->decline($otherTeam, null, 'clicks_28d', ['notified_at' => now()->subDay()]);
        $this->kpiIncident($otherTeam, $otherSite, 'clicks_28d');
        $this->kpiIncident($otherTeam, $otherSite, 'clicks_28d', ['site_id' => null]);
        $mine = $this->decline($team, null, 'position_28d');

        $this->assertSame(1, $this->service->dispatchForTeam($team));
        $this->assertSame([$mine->id], $this->sentInsightIds());

        // Without a site, hostname and team identify the event.
        $this->decline($team, null, 'clicks_28d');
        $this->assertSame(0, $this->service->dispatchForTeam($team));
    }

    public function test_a_major_kpi_incident_already_sent_silences_the_insight(): void
    {
        Queue::fake();
        $this->freezeSecond();
        $team = $this->teamWithWebhook();
        $site = Site::factory()->create(['team_id' => $team->id]);
        $incident = $this->kpiIncident($team, $site, 'position_28d');
        $clicks = $this->decline($team, $site, 'clicks_28d');

        $this->assertSame(0, $this->service->dispatchForTeam($team));
        $this->assertEquals($incident->notification_sent_at, $clicks->fresh()->notified_at);
    }

    /** @param  array<string, mixed>  $incident */
    #[DataProvider('incidentsThatSilenceNothing')]
    public function test_a_minor_closed_or_unsent_kpi_incident_does_not_silence_the_insight(array $incident): void
    {
        Queue::fake();
        $team = $this->teamWithWebhook();
        $site = Site::factory()->create(['team_id' => $team->id]);
        $this->kpiIncident($team, $site, 'clicks_28d', $incident);
        $this->decline($team, $site, 'clicks_28d');

        $this->assertSame(1, $this->service->dispatchForTeam($team));
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function incidentsThatSilenceNothing(): array
    {
        return [
            'minor' => [['severity' => 'minor']],
            'resolved' => [['resolved_at' => '2026-12-01 00:00:00']],
            'never sent' => [['notification_sent_at' => null]],
            'other family' => [['source' => 'bing', 'metric' => 'bing_clicks_28d']],
        ];
    }

    public function test_a_kpi_incident_no_channel_could_deliver_does_not_silence_the_insight(): void
    {
        Queue::fake();
        $team = Team::factory()->create();
        // KPI alerts are only logged for Telegram, insight alerts are delivered there.
        NotificationChannel::factory()->create(['team_id' => $team->id, 'is_active' => true, 'type' => ChannelType::TELEGRAM]);
        $site = Site::factory()->create(['team_id' => $team->id]);
        $this->kpiIncident($team, $site, 'clicks_28d');
        $this->decline($team, $site, 'clicks_28d');

        $this->assertSame(1, $this->service->dispatchForTeam($team));
    }

    public function test_duplicates_no_longer_take_the_place_of_a_new_finding_under_the_cap(): void
    {
        Queue::fake();
        config(['monitoring.seo_alerts.max_per_run' => 10]);
        $team = $this->teamWithWebhook();
        foreach (Site::factory()->count(10)->create(['team_id' => $team->id]) as $site) {
            $this->decline($team, $site, 'position_28d', ['notified_at' => now()->subWeek()]);
            $this->decline($team, $site, 'clicks_28d', ['impact_score' => 90]);
        }
        $new = $this->decline($team, Site::factory()->create(['team_id' => $team->id]), 'ctr_28d', ['impact_score' => 1]);

        $this->assertSame(1, $this->service->dispatchForTeam($team));
        $this->assertSame([$new->id], $this->sentInsightIds());
    }

    public function test_the_repeats_of_an_insight_cut_by_the_cap_stay_pending(): void
    {
        Queue::fake();
        config(['monitoring.seo_alerts.max_per_run' => 1]);
        $team = $this->teamWithWebhook();
        [$first, $second] = Site::factory()->count(2)->create(['team_id' => $team->id])->all();
        $this->decline($team, $first, 'clicks_28d', ['impact_score' => 90]);
        $cut = $this->decline($team, $second, 'clicks_28d');
        $repeat = $this->decline($team, $second, 'position_28d');

        $this->assertSame(1, $this->service->dispatchForTeam($team));
        $this->assertNull($cut->fresh()->notified_at);
        $this->assertNull($repeat->fresh()->notified_at);

        $this->assertSame(1, $this->service->dispatchForTeam($team));
        $this->assertNotNull($cut->fresh()->notified_at);
        $this->assertNotNull($repeat->fresh()->notified_at);
    }

    // -------------------------------------------------------------------------
    // /monitor findings
    // -------------------------------------------------------------------------

    /** @param  array<string, mixed>  $attributes */
    private function finding(Team $team, Site $site, string $code, array $attributes = []): Insight
    {
        return Insight::factory()->create([
            'team_id' => $team->id,
            'site' => $site->primary_domain,
            'site_id' => $site->id,
            'type' => InsightType::MONITOR_FINDING->value,
            'source' => 'monitor',
            'severity' => InsightSeverity::WARNING->value,
            'payload' => ['code' => $code],
            'impact_score' => 0,
            ...$attributes,
        ]);
    }

    public function test_gsc_drops_found_by_monitor_belong_to_the_google_event(): void
    {
        Queue::fake();
        $team = $this->teamWithWebhook();
        $site = Site::factory()->create(['team_id' => $team->id]);
        $clicks = $this->finding($team, $site, 'gsc_clicks_drop', ['impact_score' => 20]);
        $impressions = $this->finding($team, $site, 'gsc_impressions_drop');

        $this->assertSame(1, $this->service->dispatchForTeam($team));
        $this->assertSame([$clicks->id], $this->sentInsightIds());
        $this->assertNotNull($impressions->fresh()->notified_at);

        // Sent by Up: it silences the position decline found the next week.
        $this->travel(7)->days();
        $this->decline($team, $site, 'position_28d');
        $this->assertSame(0, $this->service->dispatchForTeam($team));
    }

    public function test_a_synced_monitor_finding_up_never_sent_silences_nothing(): void
    {
        Queue::fake();
        $team = $this->teamWithWebhook();
        $site = Site::factory()->create(['team_id' => $team->id]);
        $this->finding($team, $site, 'gsc_clicks_drop', ['fingerprint' => 'example|gsc_clicks_drop', 'notified_at' => now()->subDay()]);
        $this->decline($team, $site, 'clicks_28d');

        $this->assertSame(1, $this->service->dispatchForTeam($team));
    }

    // ── Zombie pages ─────────────────────────────────────────────────────

    public function test_zombie_pages_of_several_sites_go_out_in_one_message(): void
    {
        Queue::fake();
        config(['monitoring.seo_alerts.max_per_run' => 2]);
        $team = $this->teamWithWebhook();
        $zombies = array_map(fn (int $impact): Insight => $this->zombie($team, $impact), [98, 90, 77]);
        $this->finding($team, Site::factory()->create(['team_id' => $team->id]), 'other');

        // Three sites take one place under the cap.
        $this->assertSame(2, $this->service->dispatchForTeam($team));

        $hosts = implode(', ', array_column($zombies, 'site'));
        Queue::assertPushed(SendInsightAlert::class, fn (SendInsightAlert $job): bool => $job->insight->id === $zombies[0]->id
            && $job->titleOverride === mb_strimwidth("3 sites with pages without search visibility: {$hosts}", 0, 150, '…'));
        foreach ($zombies as $zombie) {
            $this->assertNotNull($zombie->fresh()->notified_at);
        }
        $this->assertSame(0, $this->service->dispatchForTeam($team));

        // A site found later is announced under its own title.
        $late = $this->zombie($team, 50);
        $this->assertSame(1, $this->service->dispatchForTeam($team));
        Queue::assertPushed(SendInsightAlert::class, fn (SendInsightAlert $job): bool => $job->insight->id === $late->id && $job->titleOverride === null);
    }

    public function test_zombie_pages_cut_by_the_cap_all_stay_pending(): void
    {
        Queue::fake();
        config(['monitoring.seo_alerts.max_per_run' => 0]);
        $team = $this->teamWithWebhook();
        $zombies = [$this->zombie($team, 98), $this->zombie($team, 90)];

        $this->assertSame(0, $this->service->dispatchForTeam($team));

        foreach ($zombies as $zombie) {
            $this->assertNull($zombie->fresh()->notified_at);
        }
    }

    private function zombie(Team $team, int $impact): Insight
    {
        $site = Site::factory()->create(['team_id' => $team->id]);

        return $this->finding($team, $site, '', ['type' => InsightType::ZOMBIE_PAGE->value, 'source' => 'internal', 'payload' => [], 'impact_score' => $impact]);
    }
}
