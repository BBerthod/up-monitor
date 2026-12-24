<?php

namespace Tests\Feature\Services;

use App\Enums\InsightSeverity;
use App\Enums\InsightType;
use App\Jobs\Notifications\SendInsightAlert;
use App\Models\Insight;
use App\Models\NotificationChannel;
use App\Models\Site;
use App\Models\Team;
use App\Services\MonitorFindingSyncService;
use App\Services\SeoAlertService;
use App\Services\TriageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class MonitorFindingSyncServiceTest extends TestCase
{
    use RefreshDatabase;

    private MonitorFindingSyncService $service;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = app(MonitorFindingSyncService::class);
        $this->team = Team::factory()->create();
    }

    // ──────────────────────────────────────────────────
    // Helpers
    // ──────────────────────────────────────────────────

    /**
     * @param  array<string, string|null>  $sites  alias => domain
     * @param  list<array<string, mixed>>  $findings
     */
    private function sync(array $sites, array $findings, ?Team $team = null): array
    {
        return $this->service->sync(($team ?? $this->team)->id, [
            'run_id' => '2026-11-17T06:40Z',
            'sites' => collect($sites)
                ->map(fn (?string $domain, string $alias) => ['alias' => $alias, 'domain' => $domain])
                ->values()
                ->all(),
            'findings' => $findings,
        ]);
    }

    private function finding(string $alias, string $code, string $severity, ?string $target = null): array
    {
        return [
            'site_alias' => $alias,
            'key' => $target === null ? $code : $code.':'.$target,
            'code' => $code,
            'severity' => $severity,
            'message' => "{$code} on {$alias}",
            'target' => $target,
        ];
    }

    private function insight(string $fingerprint, ?Team $team = null): ?Insight
    {
        return Insight::withoutGlobalScopes()
            ->where('team_id', ($team ?? $this->team)->id)
            ->where('fingerprint', $fingerprint)
            ->first();
    }

    // ──────────────────────────────────────────────────
    // Creation and deduplication
    // ──────────────────────────────────────────────────

    public function test_creates_insights_with_fingerprint_and_marks_them_notified(): void
    {
        $result = $this->sync(
            ['adequanto' => 'adequanto.com'],
            [$this->finding('adequanto', 'gsc_key_page_not_indexed', 'WARN', 'https://example.com/top')],
        );

        $insight = $this->insight('adequanto|gsc_key_page_not_indexed:https://example.com/top');

        $this->assertNotNull($insight);
        $this->assertSame(1, $result['created']);
        $this->assertSame(0, $result['updated']);
        $this->assertSame('monitor', $insight->source);
        $this->assertSame(InsightType::MONITOR_FINDING, $insight->type);
        $this->assertSame(InsightSeverity::WARNING, $insight->severity);
        $this->assertSame('gsc_key_page_not_indexed on adequanto', $insight->title);
        $this->assertSame('adequanto.com', $insight->site);
        $this->assertNotNull($insight->notified_at);
        $this->assertNotNull($insight->detected_at);
        $this->assertSame([
            'code' => 'gsc_key_page_not_indexed',
            'key' => 'gsc_key_page_not_indexed:https://example.com/top',
            'site_alias' => 'adequanto',
            'monitor_severity' => 'WARN',
            'message' => 'gsc_key_page_not_indexed on adequanto',
            'target' => 'https://example.com/top',
            'run_id' => '2026-11-17T06:40Z',
        ], $insight->payload);
        $this->assertSame(
            ['state' => 'open', 'until' => null, 'insight_id' => $insight->id],
            $result['states']['adequanto|gsc_key_page_not_indexed:https://example.com/top'],
        );
    }

    public function test_second_identical_run_updates_without_duplicates(): void
    {
        $findings = [$this->finding('adequanto', 'hsts_missing', 'HIGH')];

        $first = $this->sync(['adequanto' => 'adequanto.com'], $findings);
        $second = $this->sync(['adequanto' => 'adequanto.com'], $findings);

        $this->assertSame(1, $first['created']);
        $this->assertSame(0, $second['created']);
        $this->assertSame(1, $second['updated']);
        $this->assertSame(0, $second['resolved']);
        $this->assertSame(1, Insight::withoutGlobalScopes()->where('team_id', $this->team->id)->count());
        $this->assertSame(
            $first['states']['adequanto|hsts_missing']['insight_id'],
            $second['states']['adequanto|hsts_missing']['insight_id'],
        );
    }

    // ──────────────────────────────────────────────────
    // Acknowledgement, snooze and reopening
    // ──────────────────────────────────────────────────

    public function test_acknowledged_finding_stays_acknowledged_at_same_or_lower_severity(): void
    {
        $this->sync(['adequanto' => 'adequanto.com'], [$this->finding('adequanto', 'hsts_missing', 'HIGH')]);
        $this->insight('adequanto|hsts_missing')->acknowledge();

        $same = $this->sync(['adequanto' => 'adequanto.com'], [$this->finding('adequanto', 'hsts_missing', 'HIGH')]);
        $this->assertSame('acknowledged', $same['states']['adequanto|hsts_missing']['state']);

        $lower = $this->sync(['adequanto' => 'adequanto.com'], [$this->finding('adequanto', 'hsts_missing', 'WARN')]);

        $insight = $this->insight('adequanto|hsts_missing');
        $this->assertSame('acknowledged', $lower['states']['adequanto|hsts_missing']['state']);
        $this->assertSame(0, $lower['reopened']);
        $this->assertNotNull($insight->acknowledged_at);
        $this->assertSame(InsightSeverity::WARNING, $insight->severity);
        $this->assertSame('WARN', $insight->payload['monitor_severity']);
    }

    public function test_severity_increase_clears_acknowledgement_and_snooze(): void
    {
        $this->sync(['adequanto' => 'adequanto.com'], [$this->finding('adequanto', 'hsts_missing', 'WARN')]);
        $this->insight('adequanto|hsts_missing')->update([
            'acknowledged_at' => now(),
            'snoozed_until' => now()->addWeek(),
        ]);

        $result = $this->sync(['adequanto' => 'adequanto.com'], [$this->finding('adequanto', 'hsts_missing', 'HIGH')]);

        $insight = $this->insight('adequanto|hsts_missing');
        $this->assertSame(1, $result['reopened']);
        $this->assertNull($insight->acknowledged_at);
        $this->assertNull($insight->snoozed_until);
        $this->assertNotNull($insight->notified_at);
        $this->assertSame(InsightSeverity::CRITICAL, $insight->severity);
        $this->assertSame('open', $result['states']['adequanto|hsts_missing']['state']);
    }

    public function test_lower_then_back_to_original_severity_reopens(): void
    {
        $this->sync(['adequanto' => 'adequanto.com'], [$this->finding('adequanto', 'hsts_missing', 'HIGH')]);
        $this->insight('adequanto|hsts_missing')->acknowledge();

        $lower = $this->sync(['adequanto' => 'adequanto.com'], [$this->finding('adequanto', 'hsts_missing', 'WARN')]);
        $back = $this->sync(['adequanto' => 'adequanto.com'], [$this->finding('adequanto', 'hsts_missing', 'HIGH')]);

        $this->assertSame('acknowledged', $lower['states']['adequanto|hsts_missing']['state']);
        $this->assertSame(1, $back['reopened']);
        $this->assertSame('open', $back['states']['adequanto|hsts_missing']['state']);
        $this->assertNull($this->insight('adequanto|hsts_missing')->acknowledged_at);
    }

    public function test_finding_absent_from_run_is_deleted_and_returns_open(): void
    {
        $this->sync(['adequanto' => 'adequanto.com'], [$this->finding('adequanto', 'hsts_missing', 'HIGH')]);
        $snoozed = $this->insight('adequanto|hsts_missing');
        $snoozed->snooze(now()->addWeek());

        $absent = $this->sync(['adequanto' => 'adequanto.com'], []);

        $this->assertSame(1, $absent['resolved']);
        $this->assertNull(Insight::withoutGlobalScopes()->find($snoozed->id));

        $back = $this->sync(['adequanto' => 'adequanto.com'], [$this->finding('adequanto', 'hsts_missing', 'HIGH')]);

        $this->assertSame(1, $back['created']);
        $this->assertNotSame($snoozed->id, $back['states']['adequanto|hsts_missing']['insight_id']);
        $this->assertSame('open', $back['states']['adequanto|hsts_missing']['state']);
    }

    public function test_snoozed_finding_reports_its_end_date(): void
    {
        $this->sync(['adequanto' => 'adequanto.com'], [$this->finding('adequanto', 'hsts_missing', 'HIGH')]);
        $this->insight('adequanto|hsts_missing')->snooze(now()->addWeek()->startOfDay());

        $result = $this->sync(['adequanto' => 'adequanto.com'], [$this->finding('adequanto', 'hsts_missing', 'HIGH')]);

        $this->assertSame('snoozed', $result['states']['adequanto|hsts_missing']['state']);
        $this->assertSame(
            now()->addWeek()->startOfDay()->toIso8601ZuluString(),
            $result['states']['adequanto|hsts_missing']['until'],
        );
    }

    public function test_expired_snooze_reports_open(): void
    {
        $this->sync(['adequanto' => 'adequanto.com'], [$this->finding('adequanto', 'hsts_missing', 'HIGH')]);
        $this->insight('adequanto|hsts_missing')->snooze(now()->subHour());

        $result = $this->sync(['adequanto' => 'adequanto.com'], [$this->finding('adequanto', 'hsts_missing', 'HIGH')]);

        $this->assertSame(
            ['state' => 'open', 'until' => null],
            array_intersect_key($result['states']['adequanto|hsts_missing'], ['state' => 0, 'until' => 0]),
        );
    }

    // ──────────────────────────────────────────────────
    // Resolution scope
    // ──────────────────────────────────────────────────

    public function test_sites_outside_the_run_are_untouched(): void
    {
        $this->sync(
            ['adequanto' => 'adequanto.com', 'examplestore' => 'examplestore.com'],
            [
                $this->finding('adequanto', 'hsts_missing', 'HIGH'),
                $this->finding('examplestore', 'gsc_clicks_drop', 'WARN'),
            ],
        );

        $result = $this->sync(['adequanto' => 'adequanto.com'], [$this->finding('adequanto', 'hsts_missing', 'HIGH')]);

        $this->assertSame(0, $result['resolved']);
        $this->assertNotNull($this->insight('examplestore|gsc_clicks_drop'));
        $this->assertArrayNotHasKey('examplestore|gsc_clicks_drop', $result['states']);
    }

    public function test_site_in_run_without_findings_deletes_its_insights(): void
    {
        $this->sync(
            ['adequanto' => 'adequanto.com'],
            [
                $this->finding('adequanto', 'hsts_missing', 'HIGH'),
                $this->finding('adequanto', 'gsc_clicks_drop', 'WARN'),
            ],
        );
        Cache::put(TriageService::cacheKey($this->team->id), ['stale' => true], 600);

        $result = $this->sync(['adequanto' => 'adequanto.com'], []);

        $this->assertSame(2, $result['resolved']);
        $this->assertSame([], $result['states']);
        $this->assertSame(0, Insight::withoutGlobalScopes()->where('team_id', $this->team->id)->count());
        $this->assertFalse(Cache::has(TriageService::cacheKey($this->team->id)));
    }

    public function test_duplicate_fingerprint_in_one_run_keeps_highest_severity(): void
    {
        $result = $this->sync(['adequanto' => 'adequanto.com'], [
            $this->finding('adequanto', 'hsts_missing', 'WARN'),
            $this->finding('adequanto', 'hsts_missing', 'CRIT'),
            $this->finding('adequanto', 'hsts_missing', 'HIGH'),
        ]);

        $insight = $this->insight('adequanto|hsts_missing');
        $this->assertSame(1, $result['created']);
        $this->assertSame(1, Insight::withoutGlobalScopes()->where('team_id', $this->team->id)->count());
        $this->assertSame(InsightSeverity::CRITICAL, $insight->severity);
        $this->assertSame('CRIT', $insight->payload['monitor_severity']);
    }

    public function test_long_key_is_stored_under_a_bounded_fingerprint(): void
    {
        // Within the contract bounds (alias ≤ 100, key ≤ 150) but over the column width.
        $alias = str_repeat('s', 60);
        $finding = $this->finding($alias, 'gsc_key_page_not_indexed', 'WARN', 'https://example.com/'.str_repeat('a', 105));
        $fingerprint = $alias.'|'.$finding['key'];

        $first = $this->sync([$alias => 'adequanto.com'], [$finding]);
        $second = $this->sync([$alias => 'adequanto.com'], [$finding]);

        $insight = Insight::withoutGlobalScopes()->findOrFail($first['states'][$fingerprint]['insight_id']);
        $this->assertSame(150, mb_strlen($finding['key']));
        $this->assertGreaterThan(191, mb_strlen($fingerprint));
        $this->assertLessThanOrEqual(191, mb_strlen($insight->fingerprint));
        $this->assertSame(1, $second['updated']);
        $this->assertSame($insight->id, $second['states'][$fingerprint]['insight_id']);
    }

    // ──────────────────────────────────────────────────
    // Multi-team isolation
    // ──────────────────────────────────────────────────

    public function test_other_team_insights_are_never_touched(): void
    {
        $otherTeam = Team::factory()->create();
        $this->sync(['adequanto' => 'adequanto.com'], [$this->finding('adequanto', 'hsts_missing', 'HIGH')], $otherTeam);
        $foreign = $this->insight('adequanto|hsts_missing', $otherTeam);
        $foreign->acknowledge();

        $empty = $this->sync(['adequanto' => 'adequanto.com'], []);
        $own = $this->sync(['adequanto' => 'adequanto.com'], [$this->finding('adequanto', 'hsts_missing', 'CRIT')]);

        $foreign->refresh();
        $this->assertSame(0, $empty['resolved']);
        $this->assertSame(1, $own['created']);
        $this->assertNotSame($foreign->id, $own['states']['adequanto|hsts_missing']['insight_id']);
        $this->assertNotNull($foreign->acknowledged_at);
        $this->assertSame('HIGH', $foreign->payload['monitor_severity']);
    }

    public function test_site_id_resolved_by_domain_within_team_only(): void
    {
        $ownSite = Site::factory()->create(['team_id' => $this->team->id, 'primary_domain' => 'adequanto.com']);
        Site::factory()->create(['team_id' => Team::factory()->create()->id, 'primary_domain' => 'examplestore.com']);

        $this->sync(
            ['adequanto' => 'adequanto.com', 'examplestore' => 'examplestore.com', 'nodomain' => null],
            [
                $this->finding('adequanto', 'hsts_missing', 'HIGH'),
                $this->finding('examplestore', 'hsts_missing', 'HIGH'),
                $this->finding('nodomain', 'hsts_missing', 'HIGH'),
            ],
        );

        $this->assertSame($ownSite->id, $this->insight('adequanto|hsts_missing')->site_id);
        $this->assertNull($this->insight('examplestore|hsts_missing')->site_id);
        $this->assertSame('examplestore.com', $this->insight('examplestore|hsts_missing')->site);
        $this->assertNull($this->insight('nodomain|hsts_missing')->site_id);
        $this->assertSame('nodomain', $this->insight('nodomain|hsts_missing')->site);
    }

    // ──────────────────────────────────────────────────
    // Findings that relay an Up insight
    // ──────────────────────────────────────────────────

    public function test_finding_relaying_an_up_insight_creates_nothing(): void
    {
        $result = $this->sync(
            ['adequanto' => 'adequanto.com'],
            [$this->finding('adequanto', 'up_insight_critical', 'WARN', '42')],
        );

        $this->assertSame(0, $result['created']);
        $this->assertSame([], $result['states']);
        $this->assertSame(0, Insight::withoutGlobalScopes()->where('team_id', $this->team->id)->count());
    }

    public function test_relayed_insight_left_open_is_resolved_by_next_sync(): void
    {
        $relayed = Insight::create([
            'team_id' => $this->team->id,
            'type' => InsightType::MONITOR_FINDING->value,
            'source' => MonitorFindingSyncService::SOURCE,
            'fingerprint' => 'adequanto|up_insight_critical:42',
            'site' => 'adequanto.com',
            'severity' => InsightSeverity::WARNING->value,
            'title' => 'insight Up critique',
            'impact_score' => 0,
            'detected_at' => now(),
            'payload' => ['code' => 'up_insight_critical', 'site_alias' => 'adequanto', 'monitor_severity' => 'WARN'],
        ]);

        $result = $this->sync(
            ['adequanto' => 'adequanto.com'],
            [$this->finding('adequanto', 'up_insight_critical', 'WARN', '42')],
        );

        $this->assertSame(1, $result['resolved']);
        $this->assertNull(Insight::withoutGlobalScopes()->find($relayed->id));
    }

    public function test_other_findings_of_a_run_with_a_relayed_insight_are_imported(): void
    {
        $result = $this->sync(['adequanto' => 'adequanto.com'], [
            $this->finding('adequanto', 'up_insight_critical', 'WARN', '42'),
            $this->finding('adequanto', 'hsts_missing', 'HIGH'),
            $this->finding('adequanto', 'up_lighthouse_perf', 'WARN', 'https://example.com'),
        ]);

        $this->assertSame(2, $result['created']);
        $this->assertNotNull($this->insight('adequanto|hsts_missing'));
        $this->assertNotNull($this->insight('adequanto|up_lighthouse_perf:https://example.com'));
        $this->assertNull($this->insight('adequanto|up_insight_critical:42'));
    }

    // ──────────────────────────────────────────────────
    // Notifications
    // ──────────────────────────────────────────────────

    public function test_dispatch_for_team_sends_nothing_for_monitor_findings(): void
    {
        Queue::fake();
        NotificationChannel::factory()->slack()->create([
            'team_id' => $this->team->id,
            'is_active' => true,
        ]);

        $this->sync(['adequanto' => 'adequanto.com'], [
            $this->finding('adequanto', 'hsts_missing', 'CRIT'),
            $this->finding('adequanto', 'gsc_clicks_drop', 'WARN'),
        ]);

        $sent = app(SeoAlertService::class)->dispatchForTeam($this->team);

        $this->assertSame(0, $sent);
        Queue::assertNotPushed(SendInsightAlert::class);
    }

    // ──────────────────────────────────────────────────
    // Findings with one cause
    // ──────────────────────────────────────────────────

    /** Production, 07/12: the four image sitemaps of a site, gone at once, made four inbox lines. */
    public function test_findings_of_one_code_first_seen_together_make_one_insight(): void
    {
        $sites = ['examplestore' => 'fr.examplestore.com', 'other' => 'other.com'];
        $findings = [
            ...array_map(fn (string $market) => $this->finding('examplestore', 'image_sitemap', 'WARN', $market), ['uk', 'fr', 'de', 'us']),
            $this->finding('examplestore', 'gsc_clicks_drop', 'WARN'),
            $this->finding('other', 'image_sitemap', 'WARN', 'fr'),
        ];

        $first = $this->sync($sites, $findings);
        $second = $this->sync($sites, $findings);

        $this->assertSame([3, 0], [$first['created'], $first['resolved']]);
        $this->assertSame([0, 3, 0], [$second['created'], $second['updated'], $second['resolved']]);
        $insight = $this->insight('examplestore|image_sitemap:uk');
        $this->assertStringEndsWith('(+3)', $insight->title);
        $this->assertSame(['uk', 'fr', 'de', 'us'], array_column($insight->payload['members'], 'target'));
        foreach (['uk', 'fr', 'de', 'us'] as $market) {
            $this->assertSame($insight->id, $second['states']['examplestore|image_sitemap:'.$market]['insight_id']);
        }
        $this->assertArrayNotHasKey('members', $this->insight('other|image_sitemap:fr')->payload);
    }

    public function test_finding_that_appears_after_the_group_gets_its_own_open_insight(): void
    {
        $sites = ['examplestore' => 'fr.examplestore.com'];
        $group = [$this->finding('examplestore', 'image_sitemap', 'WARN', 'uk'), $this->finding('examplestore', 'image_sitemap', 'WARN', 'fr')];
        $this->sync($sites, $group);
        $this->insight('examplestore|image_sitemap:uk')->update(['snoozed_until' => now()->addMonth()]);

        $result = $this->sync($sites, [...$group, $this->finding('examplestore', 'image_sitemap', 'WARN', 'es')]);

        $this->assertSame(1, $result['created']);
        $this->assertSame('open', $result['states']['examplestore|image_sitemap:es']['state']);
        $this->assertSame('snoozed', $result['states']['examplestore|image_sitemap:fr']['state']);
    }

    public function test_group_lives_until_its_last_finding_and_reopens_when_one_gets_worse(): void
    {
        $sites = ['examplestore' => 'fr.examplestore.com'];
        $this->sync($sites, [$this->finding('examplestore', 'image_sitemap', 'WARN', 'uk'), $this->finding('examplestore', 'image_sitemap', 'WARN', 'fr')]);
        $id = $this->insight('examplestore|image_sitemap:uk')->id;
        Insight::withoutGlobalScopes()->whereKey($id)->update(['acknowledged_at' => now()]);

        // The one that gave the fingerprint is fixed: the other keeps the insight.
        $fixed = $this->sync($sites, [$this->finding('examplestore', 'image_sitemap', 'WARN', 'fr')]);
        $this->assertSame([0, 1, 0], [$fixed['created'], $fixed['updated'], $fixed['resolved']]);
        $this->assertSame('acknowledged', $fixed['states']['examplestore|image_sitemap:fr']['state']);
        $this->assertStringNotContainsString('(+', Insight::withoutGlobalScopes()->find($id)->title);

        $worse = $this->sync($sites, [$this->finding('examplestore', 'image_sitemap', 'HIGH', 'fr')]);
        $this->assertSame(1, $worse['reopened']);
        $this->assertSame(['state' => 'open', 'until' => null, 'insight_id' => $id], $worse['states']['examplestore|image_sitemap:fr']);

        $this->assertSame(1, $this->sync($sites, [])['resolved']);
        $this->assertNull(Insight::withoutGlobalScopes()->find($id));
    }

    /** The four lines stored before the grouping stay snoozed instead of coming back as a new one. */
    public function test_insights_stored_one_by_one_are_not_regrouped(): void
    {
        $sites = ['examplestore' => 'fr.examplestore.com'];
        $uk = $this->finding('examplestore', 'image_sitemap', 'WARN', 'uk');
        $fr = $this->finding('examplestore', 'image_sitemap', 'WARN', 'fr');
        $this->sync($sites, [$uk]);
        $this->sync($sites, [$uk, $fr]);
        Insight::withoutGlobalScopes()->where('team_id', $this->team->id)->update(['snoozed_until' => now()->addMonth()]);

        $result = $this->sync($sites, [$uk, $fr]);

        $this->assertSame([0, 2, 0], [$result['created'], $result['updated'], $result['resolved']]);
        $this->assertSame(['snoozed'], array_values(array_unique(array_column($result['states'], 'state'))));
    }
}
