<?php

namespace Tests\Feature\Http\Controllers\Api;

use App\Enums\RecommendationKind;
use App\Enums\RecommendationLevel;
use App\Models\Site;
use App\Models\SiteRecommendation;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SiteRecommendationApiTest extends TestCase
{
    use RefreshDatabase;

    private function userWithSite(): array
    {
        $team = Team::factory()->create();
        $user = User::factory()->create(['team_id' => $team->id]);
        $site = Site::factory()->for($team)->create(['alias' => 'alpha']);

        return [$user, $site];
    }

    private function batchPayload(array $items = [], array $overrides = []): array
    {
        return array_merge([
            'run_id' => 'run-1',
            'recommendations' => $items ?: [['kind' => 'problem', 'title' => 'Thin category pages']],
        ], $overrides);
    }

    public function test_create_existing_preserves_omitted_fields_and_returns_ok(): void
    {
        [$user, $site] = $this->userWithSite();
        Sanctum::actingAs($user, ['seo:write']);
        $url = route('api.sites.recommendations.store', $site);
        $first = $this->postJson($url, ['kind' => 'action', 'title' => 'Improve titles', 'detail' => 'Keep', 'impact' => 'high', 'run_id' => 'original'])
            ->assertCreated()->json('data.id');
        $this->postJson($url, ['kind' => 'action', 'title' => 'IMPROVE titles!'])
            ->assertOk()->assertJsonPath('data.id', $first)->assertJsonPath('data.detail', 'Keep')
            ->assertJsonPath('data.impact', 'high')->assertJsonPath('data.source_run_id', 'original');
        $this->postJson($url, ['kind' => 'action', 'title' => 'Improve titles', 'detail' => null])
            ->assertOk()->assertJsonPath('data.detail', null)->assertJsonPath('data.impact', 'high');
        $this->assertSame(1, SiteRecommendation::withoutGlobalScopes()->count());
    }

    public function test_create_recommendation_and_guards(): void
    {
        [$user, $site] = $this->userWithSite();
        Sanctum::actingAs($user, ['seo:write']);
        $url = route('api.sites.recommendations.store', $site);
        $this->postJson($url, ['kind' => 'action', 'title' => 'Improve titles'])
            ->assertCreated()->assertJsonPath('data.status', 'open')->assertJsonPath('data.site_id', $site->id);
        $this->postJson($url, [])->assertUnprocessable()->assertJsonValidationErrors(['kind', 'title']);
        $foreign = Site::factory()->create();
        $this->postJson(route('api.sites.recommendations.store', $foreign), ['kind' => 'action', 'title' => 'x'])->assertNotFound();
        Sanctum::actingAs($user, ['seo:read']);
        $this->postJson($url, ['kind' => 'action', 'title' => 'x'])->assertForbidden();
    }

    public function test_requires_authentication(): void
    {
        $site = Site::factory()->create();

        $this->getJson(route('api.sites.recommendations.index', $site))->assertUnauthorized();
        $this->getJson(route('api.recommendations.index'))->assertUnauthorized();
        $this->postJson(route('api.sites.recommendations.batch', $site), [])->assertUnauthorized();
    }

    public function test_batch_creates_then_reports_counters(): void
    {
        [$user, $site] = $this->userWithSite();
        Sanctum::actingAs($user, ['*']);

        $this->postJson(route('api.sites.recommendations.batch', $site), $this->batchPayload([
            ['kind' => 'problem', 'title' => 'Thin category pages', 'facet' => 'content', 'impact' => 'high', 'effort' => 'low', 'detail' => 'd', 'evidence' => 'e'],
            ['kind' => 'action', 'title' => 'Add internal links'],
        ], ['seen_on' => '2026-11-09']))
            ->assertOk()
            ->assertExactJson(['created' => 2, 'updated' => 0, 'kept_closed' => 0]);

        $this->assertDatabaseHas('site_recommendations', [
            'team_id' => $site->team_id,
            'site_id' => $site->id,
            'kind' => 'problem',
            'status' => 'open',
            'source_run_id' => 'run-1',
            'first_seen_on' => '2026-11-09',
        ]);

        $this->postJson(route('api.sites.recommendations.batch', $site), $this->batchPayload([
            ['kind' => 'problem', 'title' => 'thin category PAGES'],
        ], ['run_id' => 'run-2']))
            ->assertOk()
            ->assertExactJson(['created' => 0, 'updated' => 1, 'kept_closed' => 0]);

        $this->assertSame(2, SiteRecommendation::withoutGlobalScopes()->count());
    }

    public function test_batch_validation(): void
    {
        [$user, $site] = $this->userWithSite();
        Sanctum::actingAs($user, ['*']);
        $url = route('api.sites.recommendations.batch', $site);

        $this->postJson($url, $this->batchPayload([['kind' => 'idea', 'title' => 'x']]))
            ->assertJsonValidationErrors('recommendations.0.kind');

        $this->postJson($url, $this->batchPayload([['kind' => 'problem', 'title' => '???']]))
            ->assertJsonValidationErrors('recommendations.0.title');

        $this->postJson($url, $this->batchPayload([['kind' => 'problem', 'title' => 'x', 'impact' => 'huge']]))
            ->assertJsonValidationErrors('recommendations.0.impact');

        $this->postJson($url, $this->batchPayload([['kind' => 'problem', 'title' => 'x', 'detail' => str_repeat('a', 20001)]]))
            ->assertJsonValidationErrors('recommendations.0.detail');

        $this->postJson($url, $this->batchPayload([['kind' => 'problem', 'title' => 'x']], ['seen_on' => now()->addDay()->toDateString()]))
            ->assertJsonValidationErrors('seen_on');

        $this->postJson($url, ['recommendations' => [['kind' => 'problem', 'title' => 'x']]])
            ->assertJsonValidationErrors('run_id');

        $this->postJson($url, ['run_id' => 'r', 'recommendations' => []])
            ->assertJsonValidationErrors('recommendations');

        $tooMany = array_fill(0, 101, ['kind' => 'problem', 'title' => 'x']);
        $this->postJson($url, ['run_id' => 'r', 'recommendations' => $tooMany])
            ->assertJsonValidationErrors('recommendations');

        $this->assertSame(0, SiteRecommendation::withoutGlobalScopes()->count());
    }

    public function test_batch_of_100_items_is_accepted(): void
    {
        [$user, $site] = $this->userWithSite();
        Sanctum::actingAs($user, ['*']);

        $items = array_map(fn (int $i) => ['kind' => 'action', 'title' => "Action number {$i}"], range(1, 100));

        $this->postJson(route('api.sites.recommendations.batch', $site), ['run_id' => 'r', 'recommendations' => $items])
            ->assertOk()
            ->assertJson(['created' => 100]);
    }

    public function test_lists_site_recommendations_ranked_with_filters(): void
    {
        [$user, $site] = $this->userWithSite();
        $other = Site::factory()->for($user->team)->create();

        SiteRecommendation::factory()->forSite($site)->impact(RecommendationLevel::LOW)->create(['title' => 'low']);
        SiteRecommendation::factory()->forSite($site)->impact(RecommendationLevel::HIGH)->create(['title' => 'high']);
        SiteRecommendation::factory()->forSite($site)->done()->create(['title' => 'finished']);
        SiteRecommendation::factory()->forSite($site)->kind(RecommendationKind::ACTION)->create(['title' => 'an action']);
        SiteRecommendation::factory()->forSite($other)->create(['title' => 'other site']);
        SiteRecommendation::factory()->create(['title' => 'other team']);

        Sanctum::actingAs($user, ['*']);

        $titles = fn (array $query): array => array_column(
            $this->getJson(route('api.sites.recommendations.index', ['site' => $site] + $query))->assertOk()->json('data'),
            'title',
        );

        $this->assertSame(['high', 'finished', 'an action', 'low'], $titles([]));
        $this->assertSame(['finished'], $titles(['status' => 'done']));
        $this->assertSame(['an action'], $titles(['kind' => 'action']));
        $this->assertSame('high', $titles(['status' => 'open', 'kind' => 'problem'])[0]);

        $row = $this->getJson(route('api.sites.recommendations.index', $site))->json('data.0');
        $this->assertSame('alpha', $row['site_alias']);
        $this->assertSame($site->id, $row['site_id']);
    }

    public function test_team_list_carries_site_alias_and_filters_by_site(): void
    {
        [$user, $site] = $this->userWithSite();
        $other = Site::factory()->for($user->team)->create(['alias' => 'beta']);

        SiteRecommendation::factory()->forSite($site)->create(['title' => 'a']);
        SiteRecommendation::factory()->forSite($other)->create(['title' => 'b']);
        SiteRecommendation::factory()->forSite($other)->done()->create(['title' => 'c']);
        SiteRecommendation::factory()->create(['title' => 'foreign']);

        Sanctum::actingAs($user, ['*']);

        $all = $this->getJson(route('api.recommendations.index'))->assertOk()->json('data');
        $this->assertEqualsCanonicalizing(['a', 'b', 'c'], array_column($all, 'title'));

        $open = $this->getJson(route('api.recommendations.index', ['status' => 'open']))->json('data');
        $this->assertEqualsCanonicalizing(['a', 'b'], array_column($open, 'title'));

        $bySite = $this->getJson(route('api.recommendations.index', ['status' => 'open', 'site_id' => $other->id]))->json('data');
        $this->assertSame(['b'], array_column($bySite, 'title'));
        $this->assertSame($other->id, $bySite[0]['site_id']);
        $this->assertSame('beta', $bySite[0]['site_alias']);
        $this->assertArrayHasKey('kanban_url', $bySite[0]);
    }

    public function test_measuring_status_can_be_set_and_filtered(): void
    {
        [$user, $site] = $this->userWithSite();
        Sanctum::actingAs($user, ['seo:write', 'seo:read']);
        $rec = SiteRecommendation::factory()->forSite($site)->create();
        $this->patchJson(route('api.recommendations.update', $rec), ['status' => 'measuring'])
            ->assertOk()->assertJsonPath('data.status', 'measuring');
        $this->getJson(route('api.sites.recommendations.index', ['site' => $site, 'status' => 'measuring']))
            ->assertOk()->assertJsonCount(1, 'data');
        $this->postJson(route('api.sites.recommendations.batch', $site), $this->batchPayload([
            ['kind' => $rec->kind->value, 'title' => $rec->title],
        ]))->assertOk();
        $this->assertSame('measuring', $rec->fresh()->status->value);
    }

    public function test_patch_changes_only_the_status(): void
    {
        [$user, $site] = $this->userWithSite();
        $rec = SiteRecommendation::factory()->forSite($site)->create(['title' => 'keep me', 'detail' => 'original']);
        Sanctum::actingAs($user, ['*']);

        $this->patchJson(route('api.recommendations.update', $rec), [
            'status' => 'dismissed', 'title' => 'hacked', 'detail' => 'changed', 'impact' => 'low', 'site_id' => 999,
        ])->assertOk()->assertJsonPath('data.status', 'dismissed');

        $rec->refresh();
        $this->assertSame('dismissed', $rec->status->value);
        $this->assertNotNull($rec->status_changed_at);
        $this->assertSame('keep me', $rec->title);
        $this->assertSame('original', $rec->detail);
        $this->assertSame($site->id, $rec->site_id);
    }

    public function test_patch_rejects_unknown_or_missing_status(): void
    {
        [$user, $site] = $this->userWithSite();
        $rec = SiteRecommendation::factory()->forSite($site)->create();
        Sanctum::actingAs($user, ['*']);

        $this->patchJson(route('api.recommendations.update', $rec), ['status' => 'archived'])->assertJsonValidationErrors('status');
        $this->patchJson(route('api.recommendations.update', $rec), [])->assertJsonValidationErrors('status');
    }

    public function test_other_team_gets_404_everywhere(): void
    {
        [$user] = $this->userWithSite();
        $foreignSite = Site::factory()->create();
        $foreign = SiteRecommendation::factory()->forSite($foreignSite)->create();
        Sanctum::actingAs($user, ['*']);

        $this->getJson(route('api.sites.recommendations.index', $foreignSite))->assertNotFound();
        $this->postJson(route('api.sites.recommendations.batch', $foreignSite), $this->batchPayload())->assertNotFound();
        $this->patchJson(route('api.recommendations.update', $foreign), ['status' => 'done'])->assertNotFound();

        $this->assertSame('open', $foreign->fresh()->status->value);
        $this->assertSame(1, SiteRecommendation::withoutGlobalScopes()->count());
    }
}
