<?php

namespace Tests\Feature\Http\Controllers\Api;

use App\Models\DataForSeoSpend;
use App\Models\LabsSnapshot;
use App\Models\Site;
use App\Models\Team;
use App\Models\TrackedKeyword;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LabsApiTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{User, Site} */
    private function context(): array
    {
        $team = Team::factory()->create();

        return [User::factory()->create(['team_id' => $team->id]), Site::factory()->for($team)->create()];
    }

    private function snapshot(Site $site, string $kind, string $fetchedAt, array $rows): LabsSnapshot
    {
        $spend = DataForSeoSpend::create(['team_id' => $site->team_id, 'site_id' => $site->id, 'endpoint' => 'labs/'.$kind, 'tasks' => 1, 'row_count' => count($rows), 'cost_usd' => 0.0132, 'spent_at' => $fetchedAt]);
        $snapshot = LabsSnapshot::create(['site_id' => $site->id, 'kind' => $kind, 'market' => 'fr', 'location_code' => 2250, 'language_code' => 'fr',
            'target' => 'ergo.example', 'total_count' => 900, 'items_count' => count($rows), 'dataforseo_spend_id' => $spend->id, 'fetched_at' => $fetchedAt]);
        $kind === LabsSnapshot::KIND_RANKED_KEYWORDS ? $snapshot->rankedKeywords()->createMany($rows) : $snapshot->competitors()->createMany($rows);

        return $snapshot;
    }

    public function test_ranked_keywords_returns_the_latest_snapshot_with_tracking_state(): void
    {
        Http::preventStrayRequests();
        [$user, $site] = $this->context();
        Sanctum::actingAs($user, ['seo:read']);
        $this->snapshot($site, LabsSnapshot::KIND_RANKED_KEYWORDS, '2026-11-02 05:30:00', [['keyword' => 'old row', 'etv' => 999]]);
        $this->snapshot($site, LabsSnapshot::KIND_RANKED_KEYWORDS, '2026-12-02 05:30:00', [
            ['keyword' => 'chaise ergonomique', 'search_volume' => 900, 'position' => 12, 'etv' => 4.2],
            ['keyword' => 'bureau assis debout', 'search_volume' => 2400, 'keyword_difficulty' => 31, 'position' => 4, 'rank_absolute' => 6, 'url' => 'https://ergo.example/bureau', 'etv' => 120.5],
            ['keyword' => 'repose pied', 'search_volume' => null, 'etv' => null],
        ]);
        $tracked = TrackedKeyword::factory()->for($site)->create(['keyword' => 'bureau assis debout', 'market' => 'fr']);
        // Same keyword on another market or another site is not this one.
        TrackedKeyword::factory()->for($site)->create(['keyword' => 'chaise ergonomique', 'market' => 'de']);
        TrackedKeyword::factory()->create(['keyword' => 'repose pied', 'market' => 'fr']);

        $this->getJson("/api/sites/{$site->id}/labs/ranked-keywords?per_page=2")->assertOk()
            ->assertJsonPath('snapshot.fetched_at', '2026-12-02T05:30:00+00:00')
            ->assertJsonPath('snapshot.market', 'fr')
            ->assertJsonPath('snapshot.cost_usd', '0.013200')
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('data.0.keyword', 'bureau assis debout')
            ->assertJsonPath('data.0.tracked_keyword_id', $tracked->id)
            ->assertJsonPath('data.0.position', 4)
            ->assertJsonPath('data.1.keyword', 'chaise ergonomique')
            ->assertJsonPath('data.1.tracked_keyword_id', null);
        $this->getJson("/api/sites/{$site->id}/labs/ranked-keywords?per_page=2&page=2")->assertOk()
            ->assertJsonPath('data.0.keyword', 'repose pied')->assertJsonPath('data.0.tracked_keyword_id', null);
        Http::assertNothingSent();
    }

    public function test_competitors_returns_the_latest_snapshot_by_shared_keywords(): void
    {
        [$user, $site] = $this->context();
        Sanctum::actingAs($user, ['seo:read']);
        $this->snapshot($site, LabsSnapshot::KIND_COMPETITORS, '2026-12-02 05:30:00', [
            ['domain' => 'small.test', 'intersections' => 12, 'avg_position' => 30.5],
            ['domain' => 'rival.test', 'intersections' => 140, 'avg_position' => 12.4, 'organic_etv' => 5320.2, 'organic_count' => 9100],
        ]);

        $this->getJson("/api/sites/{$site->id}/labs/competitors")->assertOk()
            ->assertJsonPath('data.0.domain', 'rival.test')->assertJsonPath('data.0.organic_count', 9100)
            ->assertJsonPath('data.1.domain', 'small.test')
            ->assertJsonPath('snapshot.items_count', 2)->assertJsonPath('meta.per_page', 100);
    }

    public function test_missing_snapshot_access_and_validation(): void
    {
        [$user, $site] = $this->context();
        $other = Site::factory()->create();
        Sanctum::actingAs($user, ['seo:read']);
        $this->getJson("/api/sites/{$site->id}/labs/ranked-keywords")->assertNotFound();
        $this->getJson("/api/sites/{$site->id}/labs/competitors")->assertNotFound();
        $this->getJson("/api/sites/{$other->id}/labs/competitors")->assertNotFound();
        $this->getJson("/api/sites/{$site->id}/labs/competitors?per_page=501")->assertUnprocessable();
        Sanctum::actingAs($user, ['monitors:read']);
        $this->getJson("/api/sites/{$site->id}/labs/ranked-keywords")->assertForbidden();
    }
}
