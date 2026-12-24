<?php

namespace Tests\Feature\Http\Controllers\Api;

use App\Enums\InsightType;
use App\Models\Insight;
use App\Models\SerpResult;
use App\Models\SerpSnapshot;
use App\Models\Site;
use App\Models\Team;
use App\Models\TrackedKeyword;
use App\Models\TrackedKeywordDaily;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class KeywordSeoApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();
    }

    /** @return array{User, Site, TrackedKeyword} */
    private function context(): array
    {
        $team = Team::factory()->create();
        $user = User::factory()->create(['team_id' => $team->id]);
        $site = Site::factory()->for($team)->create();
        $keyword = TrackedKeyword::factory()->for($site)->create(['keyword' => 'seo tracking']);

        return [$user, $site, $keyword];
    }

    /** @return list<string> */
    private function urls(Site $site, TrackedKeyword $keyword): array
    {
        return [
            "/api/sites/{$site->id}/tracked-keywords",
            "/api/tracked-keywords/{$keyword->id}/history",
            "/api/tracked-keywords/{$keyword->id}/serp/latest",
            "/api/sites/{$site->id}/serp/competitors",
            "/api/sites/{$site->id}/serp/health",
            "/api/sites/{$site->id}/serp/ai-overviews",
            "/api/sites/{$site->id}/seo-insights",
        ];
    }

    public function test_keyword_read_exposes_inactive_state_even_when_tier_is_daily(): void
    {
        [$user, $site, $keyword] = $this->context();
        Sanctum::actingAs($user, ['seo:read']);
        $keyword->update(['active' => false, 'tier' => 'daily']);
        $this->getJson("/api/sites/{$site->id}/tracked-keywords?active=0")->assertOk()
            ->assertJsonPath('data.0.active', false)->assertJsonPath('data.0.tier', 'daily');
        $this->getJson("/api/sites/{$site->id}/tracked-keywords?active=1")->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_latest_exposes_persisted_provider_metadata_and_legacy_null(): void
    {
        [$user, $site, $keyword] = $this->context();
        Sanctum::actingAs($user, ['seo:read']);
        $snapshot = SerpSnapshot::factory()->for($keyword)->create();
        $this->getJson("/api/tracked-keywords/{$keyword->id}/serp/latest")->assertOk()->assertJsonPath('data.provider_metadata', null);
        $metadata = ['provider_task_id' => 'task', 'request' => ['location_code' => 2250], 'response' => ['se_domain' => 'google.com'], 'items_by_type' => ['organic' => 17]];
        $snapshot->update(['provider_metadata' => $metadata]);
        $this->getJson("/api/tracked-keywords/{$keyword->id}/serp/latest")->assertOk()->assertJsonPath('data.provider_metadata', $metadata);
    }

    public function test_health_returns_observation_counts(): void
    {
        [$user, $site, $keyword] = $this->context();
        Sanctum::actingAs($user, ['seo:read']);
        TrackedKeywordDaily::factory()->for($keyword)->create(['day' => now()->subDay(), 'position' => 4]);
        SerpSnapshot::factory()->for($keyword)->create(['checked_at' => now()->subDay(), 'position' => null]);
        $this->getJson("/api/sites/{$site->id}/serp/health")->assertOk()
            ->assertJsonPath('data.eligible_snapshots', 1)
            ->assertJsonPath('data.snapshots_without_position', 1)
            ->assertJsonPath('data.share_without_position', 1);
    }

    public function test_health_accepts_a_minimum_of_impressions(): void
    {
        [$user, $site, $keyword] = $this->context();
        Sanctum::actingAs($user, ['seo:read']);
        TrackedKeywordDaily::factory()->for($keyword)->create(['day' => now()->subDay(), 'position' => 4, 'impressions' => 7]);
        SerpSnapshot::factory()->for($keyword)->create(['checked_at' => now()->subDay(), 'position' => null]);
        $this->getJson("/api/sites/{$site->id}/serp/health")->assertOk()
            ->assertJsonPath('data.min_impressions', 20)
            ->assertJsonPath('data.keywords_below_min_impressions', 1)
            ->assertJsonPath('data.eligible_snapshots', 0);
        $this->getJson("/api/sites/{$site->id}/serp/health?min_impressions=0")->assertOk()
            ->assertJsonPath('data.min_impressions', 0)
            ->assertJsonPath('data.keywords_below_min_impressions', 0)
            ->assertJsonPath('data.eligible_snapshots', 1);
        $this->getJson("/api/sites/{$site->id}/serp/health?min_impressions=-1")->assertUnprocessable();
    }

    public function test_every_route_requires_authentication(): void
    {
        [, $site, $keyword] = $this->context();
        foreach ($this->urls($site, $keyword) as $url) {
            $this->getJson($url)->assertUnauthorized();
        }
    }

    public function test_every_route_requires_the_read_ability(): void
    {
        [$user, $site, $keyword] = $this->context();
        Sanctum::actingAs($user, ['keywords:write']);
        foreach ($this->urls($site, $keyword) as $url) {
            $this->getJson($url)->assertForbidden();
        }
    }

    public function test_every_route_refuses_another_teams_data(): void
    {
        [$user] = $this->context();
        [, $site, $keyword] = $this->context();
        SerpSnapshot::factory()->for($keyword)->create();
        Sanctum::actingAs($user, ['seo:read']);
        foreach ($this->urls($site, $keyword) as $url) {
            $this->assertContains($this->getJson($url)->status(), [403, 404]);
        }
    }

    public function test_every_route_accepts_a_wildcard_token(): void
    {
        [$user, $site, $keyword] = $this->context();
        SerpSnapshot::factory()->for($keyword)->create();
        Sanctum::actingAs($user, ['*']);
        foreach ($this->urls($site, $keyword) as $url) {
            $this->getJson($url)->assertOk();
        }
    }

    public function test_list_returns_latest_serp_and_sorts_null_positions_last(): void
    {
        [$user, $site, $keyword] = $this->context();
        $ranked = TrackedKeyword::factory()->for($site)->create(['keyword' => 'beta', 'last_position' => 3]);
        $first = TrackedKeyword::factory()->for($site)->create(['keyword' => 'alpha', 'last_position' => 3]);
        SerpSnapshot::factory()->for($first)->create(['checked_at' => now()->subDay(), 'position' => 8]);
        SerpSnapshot::factory()->for($first)->create(['position' => 3, 'has_ai_overview' => true, 'local_pack_position' => 2, 'knowledge_panel_ours' => true]);
        Sanctum::actingAs($user, ['seo:read']);

        $response = $this->getJson("/api/sites/{$site->id}/tracked-keywords")->assertOk()
            ->assertJsonStructure(['data' => [['id', 'keyword', 'market', 'source', 'tier', 'is_target', 'target_url', 'monthly_revenue', 'gsc_impressions_28d', 'last_position', 'last_checked_at', 'last_seen_top20_at', 'next_check_at', 'local_pack_position', 'knowledge_panel_ours', 'latest_serp']], 'links', 'meta'])
            ->assertJsonPath('data.0.latest_serp.position', 3)
            ->assertJsonPath('data.0.latest_serp.has_ai_overview', true)
            ->assertJsonPath('data.0.local_pack_position', 2)
            ->assertJsonPath('data.0.knowledge_panel_ours', true)
            ->assertJsonPath('data.2.local_pack_position', null)
            ->assertJsonPath('data.2.knowledge_panel_ours', null)
            ->assertJsonPath('data.2.latest_serp', null)
            ->assertJsonPath('meta.per_page', 50);
        $this->assertSame([$first->id, $ranked->id, $keyword->id], array_column($response->json('data'), 'id'));
    }

    public function test_list_filters_and_literal_like_characters(): void
    {
        [$user, $site] = $this->context();
        $literal = TrackedKeyword::factory()->for($site)->create(['keyword' => '100%_\\ match', 'market' => 'en', 'tier' => 'daily', 'active' => false, 'is_target' => true]);
        TrackedKeyword::factory()->for($site)->create(['keyword' => '100xx match']);
        Sanctum::actingAs($user, ['seo:read']);
        $url = "/api/sites/{$site->id}/tracked-keywords";
        foreach (['%', '_', '\\', '100%_\\'] as $q) {
            $this->getJson($url.'?'.http_build_query(['q' => $q]))->assertOk()
                ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $literal->id);
        }
        $this->getJson($url.'?market=en&tier=daily&active=0&is_target=1')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $literal->id);
        $this->getJson($url.'?active=1&is_target=1')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_history_includes_only_the_requested_days_and_business_fields(): void
    {
        [$user, , $keyword] = $this->context();
        foreach ([89, 1, 90] as $days) {
            TrackedKeywordDaily::factory()->for($keyword)->create(['day' => today()->subDays($days), 'clicks' => $days]);
            SerpSnapshot::factory()->for($keyword)->create(['checked_at' => now()->subDays($days), 'position' => $days]);
        }
        SerpSnapshot::factory()->for($keyword)->create(['checked_at' => today()->endOfDay(), 'position' => 2]);
        Sanctum::actingAs($user, ['seo:read']);
        $url = "/api/tracked-keywords/{$keyword->id}/history";
        $this->getJson($url)->assertOk()
            ->assertJsonStructure(['keyword' => ['id', 'keyword', 'market', 'source', 'tier', 'is_target', 'target_url', 'monthly_revenue', 'gsc_impressions_28d', 'last_position', 'last_checked_at', 'last_seen_top20_at', 'next_check_at'], 'gsc_daily' => [['day', 'clicks', 'impressions', 'ctr', 'position', 'page']], 'serp' => [['checked_at', 'position', 'our_url', 'target_matched', 'features', 'has_ai_overview', 'ai_overview_cites_us']]])
            ->assertJsonCount(2, 'gsc_daily')->assertJsonCount(3, 'serp')
            ->assertJsonPath('keyword.id', $keyword->id)->assertJsonPath('gsc_daily.0.clicks', 89)
            ->assertJsonPath('serp.2.position', 2)->assertJsonMissingPath('keyword.latest_serp')
            ->assertJsonMissingPath('serp.0.results');
        $this->getJson($url.'?'.http_build_query(['from' => today()->subDay()->toDateString(), 'to' => today()->subDay()->toDateString()]))
            ->assertOk()->assertJsonCount(1, 'gsc_daily')->assertJsonCount(1, 'serp');
    }

    public function test_latest_snapshot_includes_ordered_results_and_missing_snapshot_is_json_404(): void
    {
        [$user, , $keyword] = $this->context();
        Sanctum::actingAs($user, ['seo:read']);
        $url = "/api/tracked-keywords/{$keyword->id}/serp/latest";
        $this->getJson($url)->assertNotFound()->assertJsonStructure(['message']);
        SerpSnapshot::factory()->for($keyword)->create(['checked_at' => now()->subDay(), 'position' => 20]);
        $snapshot = SerpSnapshot::factory()->for($keyword)->create(['position' => 4]);
        foreach ([5, 1] as $rank) {
            SerpResult::factory()->for($snapshot, 'snapshot')->create(['rank_absolute' => $rank]);
        }
        $this->getJson($url)->assertOk()
            ->assertJsonStructure(['data' => ['checked_at', 'position', 'our_url', 'target_matched', 'features', 'has_ai_overview', 'ai_overview_cites_us', 'results' => [['rank_absolute', 'rank_group', 'type', 'domain', 'url', 'title', 'is_ours']]]])
            ->assertJsonPath('data.position', 4)->assertJsonPath('data.results.0.rank_absolute', 1)
            ->assertJsonPath('data.results.1.rank_absolute', 5);
    }

    public function test_list_and_latest_expose_local_pack_position_and_knowledge_panel_ownership(): void
    {
        [$user, $site, $keyword] = $this->context();
        $other = TrackedKeyword::factory()->for($site)->create(['last_position' => 1]);
        SerpSnapshot::factory()->for($keyword)->create(['checked_at' => now()->subDay(), 'local_pack_position' => 5, 'knowledge_panel_ours' => false]);
        SerpSnapshot::factory()->for($keyword)->create(['local_pack_position' => 2, 'knowledge_panel_ours' => true]);
        SerpSnapshot::factory()->for($other)->create();
        Sanctum::actingAs($user, ['seo:read']);

        $this->getJson("/api/sites/{$site->id}/tracked-keywords")->assertOk()
            ->assertJsonPath('data.0.id', $other->id)
            ->assertJsonPath('data.0.latest_serp.local_pack_position', null)
            ->assertJsonPath('data.0.latest_serp.knowledge_panel_ours', null)
            ->assertJsonPath('data.1.latest_serp.local_pack_position', 2)
            ->assertJsonPath('data.1.latest_serp.knowledge_panel_ours', true);
        $this->getJson("/api/tracked-keywords/{$keyword->id}/serp/latest")->assertOk()
            ->assertJsonPath('data.local_pack_position', 2)
            ->assertJsonPath('data.knowledge_panel_ours', true);
        $this->getJson("/api/tracked-keywords/{$keyword->id}/history")->assertOk()
            ->assertJsonPath('serp.0.local_pack_position', 5)
            ->assertJsonPath('serp.0.knowledge_panel_ours', false);
    }

    public function test_list_history_and_latest_expose_the_depth_checked(): void
    {
        [$user, $site, $keyword] = $this->context();
        SerpSnapshot::factory()->for($keyword)->create(['checked_at' => now()->subDay(), 'depth' => 20, 'position' => 9]);
        SerpSnapshot::factory()->for($keyword)->create(['depth' => 10, 'position' => null]);
        Sanctum::actingAs($user, ['seo:read']);

        $this->getJson("/api/sites/{$site->id}/tracked-keywords")->assertOk()
            ->assertJsonPath('data.0.latest_serp.depth', 10)
            ->assertJsonPath('data.0.latest_serp.position', null);
        $this->getJson("/api/tracked-keywords/{$keyword->id}/serp/latest")->assertOk()
            ->assertJsonPath('data.depth', 10);
        $this->getJson("/api/tracked-keywords/{$keyword->id}/history")->assertOk()
            ->assertJsonPath('serp.0.depth', 20)
            ->assertJsonPath('serp.1.depth', 10);
    }

    public function test_reports_expose_the_existing_service_results(): void
    {
        [$user, $site, $keyword] = $this->context();
        $second = TrackedKeyword::factory()->for($site)->create();
        foreach ([$keyword, $second] as $tracked) {
            $snapshot = SerpSnapshot::factory()->for($tracked)->create(['has_ai_overview' => true, 'ai_overview_cites_us' => true]);
            SerpResult::factory()->for($snapshot, 'snapshot')->create(['domain' => 'competitor.test', 'rank_group' => 2]);
        }
        Sanctum::actingAs($user, ['seo:read']);
        $this->getJson("/api/sites/{$site->id}/serp/competitors")->assertOk()
            ->assertJsonStructure(['data' => [['domain', 'keywords', 'avg_position', 'best_position']]])
            ->assertJsonPath('data.0.domain', 'competitor.test')->assertJsonPath('data.0.keywords', 2);
        $this->getJson("/api/sites/{$site->id}/serp/ai-overviews")->assertOk()
            ->assertJsonStructure(['data' => ['snapshots', 'with_ai_overview', 'citing_us', 'share_citing', 'keywords' => [['keyword', 'market', 'cites_us']]]])
            ->assertJsonPath('data.snapshots', 2)->assertJsonPath('data.citing_us', 2);
    }

    public function test_insights_filter_domain_site_date_and_acknowledgement(): void
    {
        [$user, $site] = $this->context();
        $attributes = ['team_id' => $site->team_id, 'site_id' => $site->id, 'type' => InsightType::KEYWORD_DROP];
        $open = Insight::factory()->create($attributes + ['detected_at' => now()->subDay()]);
        $ack = Insight::factory()->acknowledged()->create($attributes);
        Insight::factory()->create($attributes + ['detected_at' => now()->subDays(91)]);
        Insight::factory()->create(array_replace($attributes, ['type' => InsightType::UPTIME_INCIDENT]));
        Insight::factory()->create(array_replace($attributes, ['site_id' => Site::factory()->for($site->team)->create()->id]));
        Insight::factory()->create(array_replace($attributes, ['team_id' => Team::factory()->create()->id]));
        Sanctum::actingAs($user, ['seo:read']);
        $url = "/api/sites/{$site->id}/seo-insights";
        $this->getJson($url)->assertOk()
            ->assertJsonStructure(['data' => [['id', 'type', 'severity', 'title', 'payload', 'detected_at', 'acknowledged_at']], 'links', 'meta'])
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $open->id)->assertJsonPath('data.0.type', 'keyword_drop');
        $this->getJson($url.'?include_acknowledged=1')->assertOk()
            ->assertJsonCount(2, 'data')->assertJsonPath('data.0.id', $ack->id);
        $this->getJson($url.'?days=365&per_page=1')->assertOk()->assertJsonPath('meta.total', 2)->assertJsonCount(1, 'data');
    }

    public function test_validation_rejects_invalid_filters_and_windows(): void
    {
        [$user, $site, $keyword] = $this->context();
        Sanctum::actingAs($user, ['seo:read']);
        $cases = [
            ["/api/sites/{$site->id}/tracked-keywords", ['per_page' => 500], 'per_page'],
            ["/api/sites/{$site->id}/tracked-keywords", ['market' => 'unknown'], 'market'],
            ["/api/sites/{$site->id}/tracked-keywords", ['tier' => 'hourly'], 'tier'],
            ["/api/sites/{$site->id}/tracked-keywords", ['active' => 'yes'], 'active'],
            ["/api/sites/{$site->id}/seo-insights", ['per_page' => 500], 'per_page'],
            ["/api/sites/{$site->id}/seo-insights", ['days' => 400], 'days'],
            ["/api/sites/{$site->id}/serp/competitors", ['days' => 400], 'days'],
            ["/api/sites/{$site->id}/serp/competitors", ['limit' => 101], 'limit'],
            ["/api/sites/{$site->id}/serp/ai-overviews", ['days' => 400], 'days'],
            ["/api/tracked-keywords/{$keyword->id}/history", ['from' => '2026-11-02', 'to' => '2026-11-01'], 'to'],
            ["/api/tracked-keywords/{$keyword->id}/history", ['from' => '2025-01-01', 'to' => '2026-11-01'], 'from'],
            ["/api/tracked-keywords/{$keyword->id}/history", ['from' => today()->addDay()->toDateString()], 'to'],
        ];
        foreach ($cases as [$url, $query, $field]) {
            $this->getJson($url.'?'.http_build_query($query))->assertUnprocessable()->assertJsonValidationErrors($field);
        }
        $this->getJson("/api/tracked-keywords/{$keyword->id}/history?".http_build_query([
            'from' => today()->subDays(399)->toDateString(), 'to' => today()->toDateString(),
        ]))->assertOk();
    }
}
