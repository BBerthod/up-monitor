<?php

namespace Tests\Feature\Services;

use App\Enums\InsightType;
use App\Enums\KpiSource;
use App\Models\Insight;
use App\Models\KpiSnapshot;
use App\Models\Monitor;
use App\Models\Team;
use App\Services\WhatChangedService;
use App\Support\InsightReportText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Site-level clicks in WhatChangedService are Google + Bing (SEARCH CLICKS NOTE):
 * the clicks change and the broken-GA4 check. Bing counts in a comparison only
 * when it has a value in both weeks.
 *
 * Same approach as WhatChangedVolumeFloorTest: subDays(2) = this week,
 * subDays(10) = last week, monitor host = snapshot site key.
 */
class WhatChangedSearchClicksTest extends TestCase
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

    private function snapshot(string $site, KpiSource $source, string $metric, float $value, int $daysAgo): void
    {
        KpiSnapshot::create([
            'site' => $site,
            'source' => $source->value,
            'metric' => $metric,
            'value' => $value,
            'period_days' => 28,
            'captured_at' => now()->subDays($daysAgo),
        ]);
    }

    private function google(string $site, float $current, float $previous): void
    {
        $this->snapshot($site, KpiSource::GSC, 'clicks_28d', $current, 2);
        $this->snapshot($site, KpiSource::GSC, 'clicks_28d', $previous, 10);
    }

    private function bing(string $site, ?float $current, ?float $previous): void
    {
        if ($current !== null) {
            $this->snapshot($site, KpiSource::BING, 'bing_clicks_28d', $current, 2);
        }

        if ($previous !== null) {
            $this->snapshot($site, KpiSource::BING, 'bing_clicks_28d', $previous, 10);
        }
    }

    /** Keeps the broken-GA4 detector silent in the clicks-change cases. */
    private function ga4Users(string $site, float $users = 100.0): void
    {
        $this->snapshot($site, KpiSource::GA4, 'users_28d', $users, 2);
    }

    private function clicksInsight(Team $team): ?Insight
    {
        return Insight::withoutGlobalScopes()
            ->where('team_id', $team->id)
            ->where('type', InsightType::TRAFFIC_CHANGE->value)
            ->whereJsonContains('payload->metric', 'clicks_28d')
            ->first();
    }

    private function clicksChanges(array $result, string $site): array
    {
        return array_values(array_filter(
            $result['changes'],
            fn ($c) => $c['site'] === $site && $c['metric'] === 'clicks_28d'
        ));
    }

    // ── Clicks change ──────────────────────────────────────────────────────

    public function test_google_drop_offset_by_bing_rise_creates_no_insight(): void
    {
        $site = 'offset.example.com';
        $team = $this->makeTeamWithMonitor($site);
        $this->google($site, 120.0, 200.0);  // -40 % on Google alone
        $this->bing($site, 130.0, 50.0);     // total 250 → 250
        $this->ga4Users($site);

        $result = $this->service->forTeam($team);

        $this->assertSame([], $this->clicksChanges($result, $site));
        $this->assertNull($this->clicksInsight($team));
    }

    public function test_total_decline_past_threshold_creates_insight_with_engines_and_detail(): void
    {
        $site = 'decline.example.com';
        $team = $this->makeTeamWithMonitor($site);
        $this->google($site, 100.0, 200.0);
        $this->bing($site, 60.0, 100.0);     // total 300 → 160 = -46.7 %
        $this->ga4Users($site);

        $result = $this->service->forTeam($team);

        $changes = $this->clicksChanges($result, $site);
        $this->assertCount(1, $changes);
        $this->assertEquals(300.0, $changes[0]['previous']);
        $this->assertEquals(160.0, $changes[0]['current']);
        $this->assertSame('Search clicks (Google + Bing)', $changes[0]['label']);

        $insight = $this->clicksInsight($team);
        $this->assertNotNull($insight);
        $this->assertSame('warning', $insight->severity->value);
        $this->assertSame('Search clicks (Google + Bing) -47% on decline.example.com (300 → 160)', $insight->title);
        $this->assertSame('clicks_28d', $insight->payload['metric']);
        $this->assertSame(['google', 'bing'], $insight->payload['engines']);
        $this->assertEquals(['previous' => 200.0, 'current' => 100.0], $insight->payload['google']);
        $this->assertEquals(['previous' => 100.0, 'current' => 60.0], $insight->payload['bing']);
        $this->assertEquals(300.0, $insight->payload['previous']);
        $this->assertEquals(160.0, $insight->payload['current']);
        $this->assertSame(
            'Clics (Google + Bing) : -47 % sur la période (300 → 160).',
            InsightReportText::for($insight),
        );
    }

    public function test_bing_appearing_this_week_does_not_read_as_a_rise(): void
    {
        $site = 'new-bing.example.com';
        $team = $this->makeTeamWithMonitor($site);
        $this->google($site, 100.0, 100.0);
        $this->bing($site, 80.0, null);      // no reference week: would be +80 % if mixed
        $this->ga4Users($site);

        $result = $this->service->forTeam($team);

        $this->assertSame([], $this->clicksChanges($result, $site));
        $this->assertNull($this->clicksInsight($team));
    }

    public function test_bing_missing_this_week_does_not_read_as_a_drop(): void
    {
        $site = 'lost-bing.example.com';
        $team = $this->makeTeamWithMonitor($site);
        $this->google($site, 100.0, 100.0);
        $this->bing($site, null, 300.0);     // would be -75 % if mixed
        $this->ga4Users($site);

        $result = $this->service->forTeam($team);

        $this->assertSame([], $this->clicksChanges($result, $site));
        $this->assertNull($this->clicksInsight($team));
    }

    public function test_volume_floor_applies_to_the_total(): void
    {
        // Floor 10 clicks: Google alone peaks at 6, the total at 12.
        $site = 'floor.example.com';
        $team = $this->makeTeamWithMonitor($site);
        $this->google($site, 3.0, 6.0);
        $this->bing($site, 3.0, 6.0);
        $this->ga4Users($site);

        $this->assertCount(1, $this->clicksChanges($this->service->forTeam($team), $site));

        // Total peaking at 8 stays under the floor.
        $quiet = 'floor-quiet.example.com';
        $quietTeam = $this->makeTeamWithMonitor($quiet);
        $this->google($quiet, 2.0, 4.0);
        $this->bing($quiet, 2.0, 4.0);
        $this->ga4Users($quiet);

        $this->assertSame([], $this->clicksChanges($this->service->forTeam($quietTeam), $quiet));
        $this->assertNull($this->clicksInsight($quietTeam));
    }

    public function test_site_without_bing_keeps_its_title_and_text(): void
    {
        $site = 'google-only.example.com';
        $team = $this->makeTeamWithMonitor($site);
        $this->google($site, 800.0, 1200.0);
        $this->ga4Users($site);

        $result = $this->service->forTeam($team);

        $this->assertSame('Clicks', $this->clicksChanges($result, $site)[0]['label']);

        $insight = $this->clicksInsight($team);
        $this->assertSame('Clicks -33% on google-only.example.com (1,200 → 800)', $insight->title);
        $this->assertSame(['google'], $insight->payload['engines']);
        $this->assertSame(['previous' => null, 'current' => null], $insight->payload['bing']);
        $this->assertSame("Clics : -33 % sur la période (1\u{202F}200 → 800).", InsightReportText::for($insight));
    }

    public function test_bing_alone_names_bing_only(): void
    {
        $site = 'bing-only.example.com';
        $team = $this->makeTeamWithMonitor($site);
        $this->bing($site, 50.0, 100.0);
        $this->ga4Users($site);

        $this->service->forTeam($team);

        $insight = $this->clicksInsight($team);
        $this->assertNotNull($insight);
        $this->assertSame(['bing'], $insight->payload['engines']);
        $this->assertStringStartsWith('Search clicks (Bing) -50%', $insight->title);
    }

    // ── Broken GA4 ─────────────────────────────────────────────────────────

    private function brokenGa4Insight(Team $team): Insight
    {
        return Insight::withoutGlobalScopes()
            ->where('team_id', $team->id)
            ->where('type', InsightType::TRAFFIC_CHANGE->value)
            ->where('title', 'like', 'GA4 reporting zero users%')
            ->firstOrFail();
    }

    public function test_broken_ga4_fires_on_bing_traffic_alone(): void
    {
        $site = 'ga4-bing.example.com';
        $team = $this->makeTeamWithMonitor($site);
        $this->ga4Users($site, 0.0);
        $this->bing($site, 300.0, null);

        $result = $this->service->forTeam($team);

        $this->assertContains($site, $result['ga4_broken_sites']);

        $insight = $this->brokenGa4Insight($team);
        $this->assertSame(
            'GA4 reporting zero users while search (Bing) shows traffic on ga4-bing.example.com — tracking tag likely broken',
            $insight->title,
        );
        $this->assertEquals(0.0, $insight->payload['gsc_clicks']);
        $this->assertEquals(300.0, $insight->payload['bing_clicks']);
        $this->assertEquals(300.0, $insight->payload['search_clicks']);
        $this->assertSame(['bing'], $insight->payload['engines']);
        $this->assertEquals(300.0, $insight->impact_score);
        $this->assertSame(
            'Google Analytics ne détecte aucun visiteur alors que la recherche (Bing) enregistre du trafic — le tag de suivi est probablement cassé.',
            InsightReportText::for($insight),
        );
    }

    public function test_broken_ga4_on_both_engines_names_both_and_scores_the_total(): void
    {
        $site = 'ga4-both.example.com';
        $team = $this->makeTeamWithMonitor($site);
        $this->ga4Users($site, 0.0);
        $this->snapshot($site, KpiSource::GSC, 'clicks_28d', 500.0, 2);
        $this->bing($site, 100.0, null);

        $this->service->forTeam($team);

        $insight = $this->brokenGa4Insight($team);
        $this->assertStringContainsString('while search (Google, Bing) shows traffic', $insight->title);
        $this->assertEquals(500.0, $insight->payload['gsc_clicks']);
        $this->assertEquals(600.0, $insight->payload['search_clicks']);
        $this->assertEquals(600.0, $insight->impact_score);
        $this->assertStringContainsString('la recherche (Google, Bing) enregistre du trafic', InsightReportText::for($insight));
    }

    public function test_broken_ga4_on_google_alone_keeps_the_search_console_title(): void
    {
        $site = 'ga4-google.example.com';
        $team = $this->makeTeamWithMonitor($site);
        $this->ga4Users($site, 0.0);
        $this->snapshot($site, KpiSource::GSC, 'clicks_28d', 500.0, 2);

        $this->service->forTeam($team);

        $insight = $this->brokenGa4Insight($team);
        $this->assertSame(
            'GA4 reporting zero users while Search Console shows traffic on ga4-google.example.com — tracking tag likely broken',
            $insight->title,
        );
        $this->assertNull($insight->payload['bing_clicks']);
        $this->assertSame(['google'], $insight->payload['engines']);
        $this->assertEquals(500.0, $insight->impact_score);
        $this->assertSame(
            'Google Analytics ne détecte aucun visiteur alors que Search Console enregistre du trafic — le tag de suivi est probablement cassé.',
            InsightReportText::for($insight),
        );
    }

    public function test_broken_ga4_stays_silent_when_search_shows_no_traffic(): void
    {
        $site = 'ga4-quiet.example.com';
        $team = $this->makeTeamWithMonitor($site);
        $this->ga4Users($site, 0.0);
        $this->bing($site, 0.0, null);

        $result = $this->service->forTeam($team);

        $this->assertNotContains($site, $result['ga4_broken_sites']);
    }
}
