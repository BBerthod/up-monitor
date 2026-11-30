<?php

namespace Tests\Feature\Http\Controllers;

use App\Enums\KpiSource;
use App\Models\KpiSnapshot;
use App\Models\Monitor;
use App\Models\MonitorLighthouseScore;
use App\Models\SeoDaily;
use App\Models\Site;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Tests for KpiTrendsController.
 */
class KpiTrendsControllerTest extends TestCase
{
    use RefreshDatabase;

    private function createUserWithTeam(): User
    {
        $team = Team::factory()->create();

        return User::factory()->create(['team_id' => $team->id]);
    }

    // ──────────────────────────────────────────────────────────────────────
    // Auth guard
    // ──────────────────────────────────────────────────────────────────────

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get(route('kpi-trends.index'))->assertRedirect(route('login'));
    }

    // ──────────────────────────────────────────────────────────────────────
    // Payload structure
    // ──────────────────────────────────────────────────────────────────────

    public function test_renders_kpi_trends_page_with_required_props(): void
    {
        $user = $this->createUserWithTeam();

        $response = $this->actingAs($user)->get(route('kpi-trends.index'));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->component('KpiTrends')
            ->has('sites')
            ->has('lighthouse')
        );
    }

    public function test_sites_prop_contains_team_sites(): void
    {
        $user = $this->createUserWithTeam();
        Site::factory()->create([
            'team_id' => $user->team_id,
            'alias' => 'My Site',
            'primary_domain' => 'example.com',
        ]);

        $response = $this->actingAs($user)->get(route('kpi-trends.index'));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('sites', 1)
            ->where('sites.0.domain', 'example.com')
            ->has('sites.0.kpis')
            ->has('sites.0.kpis.gsc_clicks_28d')
            ->has('sites.0.kpis.gsc_impressions_28d')
            ->has('sites.0.kpis.gsc_position_28d')
            ->has('sites.0.kpis.bing_clicks_28d')
            ->has('sites.0.kpis.ga4_users_28d')
            ->has('sites.0.kpis.ttfb')
            ->has('sites.0.health_score')
        );
    }

    public function test_kpi_values_are_populated_from_snapshots(): void
    {
        $user = $this->createUserWithTeam();
        $site = Site::factory()->create([
            'team_id' => $user->team_id,
            'primary_domain' => 'mysite.com',
        ]);

        // Create a KpiSnapshot for this site.
        KpiSnapshot::factory()->create([
            'site' => 'mysite.com',
            'site_id' => $site->id,
            'source' => KpiSource::GSC->value,
            'metric' => 'clicks_28d',
            'value' => 1234.0,
            'captured_at' => now(),
        ]);

        $response = $this->actingAs($user)->get(route('kpi-trends.index'));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->where('sites.0.kpis.gsc_clicks_28d', 1234)
        );
    }

    public function test_health_score_exposes_seo_trend(): void
    {
        $user = $this->createUserWithTeam();
        $site = Site::factory()->create([
            'team_id' => $user->team_id,
            'primary_domain' => 'trend.example.com',
        ]);
        Monitor::factory()->create([
            'team_id' => $user->team_id,
            'site_id' => $site->id,
            'url' => 'https://trend.example.com/',
        ]);

        foreach ([[130, 5], [100, 28]] as [$value, $daysAgo]) {
            KpiSnapshot::create([
                'site' => 'trend.example.com',
                'site_id' => $site->id,
                'source' => KpiSource::GSC->value,
                'metric' => 'clicks_28d',
                'value' => $value,
                'period_days' => 28,
                'captured_at' => now()->subDays($daysAgo),
            ]);
        }

        $this->actingAs($user)->get(route('kpi-trends.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('sites.0.health_score.seo_trend.level', 'strong_up')
                ->where('sites.0.health_score.seo_trend.metric', 'clicks')
            );
    }

    public function test_tolerates_cached_health_entry_without_seo_trend(): void
    {
        $user = $this->createUserWithTeam();
        $site = Site::factory()->create([
            'team_id' => $user->team_id,
            'primary_domain' => 'cached.example.com',
        ]);
        $monitor = Monitor::factory()->create([
            'team_id' => $user->team_id,
            'site_id' => $site->id,
            'url' => 'https://cached.example.com/',
        ]);

        // Shape written by the previous release, still cached for 5 minutes.
        Cache::put("health:team:{$user->team_id}", [
            'sites' => [[
                'monitor_id' => $monitor->id,
                'site' => 'cached.example.com',
                'name' => $monitor->name,
                'score' => 88,
                'grade' => 'B',
                'trend' => 'flat',
                'breakdown' => [],
            ]],
            'computed_at' => now()->toIso8601String(),
        ], 300);

        $this->actingAs($user)->get(route('kpi-trends.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('sites.0.health_score.score', 88)
                ->where('sites.0.health_score.seo_trend', null)
            );
    }

    public function test_lighthouse_prop_is_grouped_per_monitor(): void
    {
        $user = $this->createUserWithTeam();
        $site = Site::factory()->create(['team_id' => $user->team_id, 'primary_domain' => 'lh.com']);
        $monitor = Monitor::factory()->for($user->team)->create(['site_id' => $site->id, 'url' => 'https://lh.com']);

        MonitorLighthouseScore::factory()->for($monitor)->create([
            'performance' => 90,
            'seo' => 85,
            'accessibility' => 92,
            'best_practices' => 88,
            'scored_at' => now(),
        ]);

        $response = $this->actingAs($user)->get(route('kpi-trends.index'));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('lighthouse', 1)
            ->where('lighthouse.0.monitor_id', $monitor->id)
            ->where('lighthouse.0.performance', 90)
            ->has('lighthouse.0.site_id')
            ->has('lighthouse.0.scored_at')
        );
    }

    public function test_lighthouse_returns_only_latest_score_per_monitor(): void
    {
        $user = $this->createUserWithTeam();
        $site = Site::factory()->create(['team_id' => $user->team_id, 'primary_domain' => 'lh2.com']);
        $monitor = Monitor::factory()->for($user->team)->create(['site_id' => $site->id, 'url' => 'https://lh2.com']);

        // Older score.
        MonitorLighthouseScore::factory()->for($monitor)->create([
            'performance' => 60,
            'scored_at' => now()->subDays(7),
        ]);
        // Newer score.
        MonitorLighthouseScore::factory()->for($monitor)->create([
            'performance' => 88,
            'scored_at' => now(),
        ]);

        $response = $this->actingAs($user)->get(route('kpi-trends.index'));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->has('lighthouse', 1)
            ->where('lighthouse.0.performance', 88)
        );
    }

    // ──────────────────────────────────────────────────────────────────────
    // Team isolation
    // ──────────────────────────────────────────────────────────────────────

    public function test_sites_from_another_team_do_not_appear(): void
    {
        $userA = $this->createUserWithTeam();
        $teamB = Team::factory()->create();

        Site::factory()->create(['team_id' => $userA->team_id, 'alias' => 'team-a-site', 'primary_domain' => 'a.com']);
        Site::factory()->create(['team_id' => $teamB->id, 'alias' => 'team-b-site', 'primary_domain' => 'b.com']);

        $response = $this->actingAs($userA)->get(route('kpi-trends.index'));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page->has('sites', 1));
    }

    public function test_two_sites_sharing_a_host_each_keep_their_own_health_score(): void
    {
        $user = $this->createUserWithTeam();
        $first = Site::factory()->create([
            'team_id' => $user->team_id,
            'alias' => 'a-first',
            'primary_domain' => 'shared.example.com',
        ]);
        $second = Site::factory()->create([
            'team_id' => $user->team_id,
            'alias' => 'b-second',
            'primary_domain' => 'shared.example.com',
        ]);
        $firstMonitor = Monitor::factory()->create([
            'team_id' => $user->team_id,
            'site_id' => $first->id,
            'url' => 'https://shared.example.com/',
        ]);
        $secondMonitor = Monitor::factory()->create([
            'team_id' => $user->team_id,
            'site_id' => $second->id,
            'url' => 'https://shared.example.com/other',
        ]);

        $entry = fn (Monitor $monitor, int $score): array => [
            'monitor_id' => $monitor->id,
            'site_id' => $monitor->site_id,
            'site' => 'shared.example.com',
            'name' => $monitor->name,
            'score' => $score,
            'grade' => 'B',
            'trend' => 'flat',
            'breakdown' => [],
        ];

        Cache::put("health:team:{$user->team_id}", [
            'sites' => [$entry($firstMonitor, 40), $entry($secondMonitor, 90)],
            'computed_at' => now()->toIso8601String(),
        ], 300);

        $this->actingAs($user)->get(route('kpi-trends.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('sites.0.id', $first->id)
                ->where('sites.0.health_score.score', 40)
                ->where('sites.1.id', $second->id)
                ->where('sites.1.health_score.score', 90)
            );
    }

    public function test_health_entry_without_site_id_falls_back_to_the_host(): void
    {
        $user = $this->createUserWithTeam();
        $site = Site::factory()->create([
            'team_id' => $user->team_id,
            'primary_domain' => 'legacy.example.com',
        ]);

        Cache::put("health:team:{$user->team_id}", [
            'sites' => [[
                'monitor_id' => 1,
                'site' => 'legacy.example.com',
                'name' => 'Legacy',
                'score' => 77,
                'grade' => 'B',
                'trend' => 'flat',
                'breakdown' => [],
            ]],
            'computed_at' => now()->toIso8601String(),
        ], 300);

        $this->actingAs($user)->get(route('kpi-trends.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('sites.0.id', $site->id)
                ->where('sites.0.health_score.score', 77)
            );
    }

    public function test_no_sites_for_user_without_team(): void
    {
        $user = User::factory()->create(['team_id' => null]);

        $response = $this->actingAs($user)->get(route('kpi-trends.index'));

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->where('sites', [])
            ->where('lighthouse', [])
        );
    }

    public function test_sites_carry_the_google_plus_bing_clicks_each_with_their_own_data(): void
    {
        $user = $this->createUserWithTeam();
        $withData = Site::factory()->create(['team_id' => $user->team_id, 'alias' => 'a-with', 'primary_domain' => 'a.example.com']);
        $without = Site::factory()->create(['team_id' => $user->team_id, 'alias' => 'b-without', 'primary_domain' => 'b.example.com']);
        $this->travelTo('2026-11-14 12:00:00');

        for ($i = 2; $i <= 60; $i++) {
            SeoDaily::factory()->create(['site_id' => $withData->id, 'engine' => 'google', 'day' => now()->subDays($i)->toDateString(), 'clicks' => 5]);
            SeoDaily::factory()->bing()->create(['site_id' => $withData->id, 'day' => now()->subDays($i)->toDateString(), 'clicks' => 1]);
        }

        $this->actingAs($user)->get(route('kpi-trends.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('sites.0.search_clicks.total', 168)
                ->where('sites.0.search_clicks.previous', 168)
                ->where('sites.0.search_clicks.change_pct', 0)
                ->where('sites.0.search_clicks.google.clicks', 140)
                ->where('sites.0.search_clicks.bing.clicks', 28)
                ->where('sites.1.search_clicks.total', null)
                ->where('sites.1.search_clicks.previous', null));
    }
}
