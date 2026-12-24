<?php

namespace Tests\Feature\Http\Controllers\Api;

use App\Models\Site;
use App\Models\Team;
use App\Models\TrackedKeyword;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TrackedKeywordUpdateTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{User, Site} */
    private function userWithSite(): array
    {
        $team = Team::factory()->create();

        return [User::factory()->create(['team_id' => $team->id]), Site::factory()->for($team)->create(['primary_domain' => 'example.com'])];
    }

    public function test_pausing_a_keyword_frees_a_slot_for_the_next_import(): void
    {
        config(['monitoring.keyword_serp.weekly_cap_per_site' => 2]);
        [$user, $site] = $this->userWithSite();
        Sanctum::actingAs($user, ['keywords:write']);
        $keyword = TrackedKeyword::factory()->for($site)->create(['keyword' => 'first', 'tier' => 'daily']);
        TrackedKeyword::factory()->for($site)->create(['keyword' => 'second']);
        $import = ['source' => 'seedr', 'keywords' => [['keyword' => 'third', 'market' => 'en']]];
        $this->postJson("/api/sites/{$site->id}/tracked-keywords/import", $import)->assertUnprocessable();

        $this->patchJson("/api/sites/{$site->id}/tracked-keywords/{$keyword->id}", ['tier' => 'paused'])
            ->assertOk()
            ->assertJsonPath('data.id', $keyword->id)
            ->assertJsonPath('data.keyword', 'first')
            ->assertJsonPath('data.tier', 'paused')
            ->assertJsonPath('data.latest_serp', null);

        $fresh = $keyword->fresh();
        $this->assertSame('paused', $fresh->tier);
        $this->assertTrue($fresh->tier_locked);
        $this->assertNotNull($fresh->tier_changed_at);
        $this->assertTrue($fresh->active);

        $this->postJson("/api/sites/{$site->id}/tracked-keywords/import", $import)
            ->assertOk()->assertExactJson(['created' => 1, 'updated' => 0, 'total' => 1]);
    }

    public function test_a_paused_keyword_comes_back_to_an_active_tier_when_a_slot_is_left(): void
    {
        config(['monitoring.keyword_serp.weekly_cap_per_site' => 2]);
        [$user, $site] = $this->userWithSite();
        Sanctum::actingAs($user, ['keywords:write']);
        $keyword = TrackedKeyword::factory()->for($site)->create(['tier' => 'paused']);
        TrackedKeyword::factory()->for($site)->create();

        $this->patchJson("/api/sites/{$site->id}/tracked-keywords/{$keyword->id}", ['tier' => 'weekly'])
            ->assertOk()->assertJsonPath('data.tier', 'weekly');
        $this->assertSame('weekly', $keyword->fresh()->tier);
    }

    public function test_reactivation_is_refused_when_the_active_keyword_cap_is_reached(): void
    {
        config(['monitoring.keyword_serp.weekly_cap_per_site' => 2]);
        [$user, $site] = $this->userWithSite();
        Sanctum::actingAs($user, ['keywords:write']);
        $paused = TrackedKeyword::factory()->for($site)->create(['tier' => 'paused']);
        TrackedKeyword::factory()->for($site)->count(2)->create();

        $this->patchJson("/api/sites/{$site->id}/tracked-keywords/{$paused->id}", ['tier' => 'daily'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['tier' => 'A site can have at most 2 active keywords: this import needs 1 more, 0 left.']);
        $this->assertSame('paused', $paused->fresh()->tier);
    }

    public function test_fields_other_than_tier_are_rejected_and_nothing_is_saved(): void
    {
        [$user, $site] = $this->userWithSite();
        Sanctum::actingAs($user, ['keywords:write']);
        $keyword = TrackedKeyword::factory()->for($site)->create(['tier' => 'daily', 'is_target' => false, 'target_url' => null]);
        $url = "/api/sites/{$site->id}/tracked-keywords/{$keyword->id}";
        $before = $keyword->fresh()->getAttributes();

        foreach ([
            ['tier' => 'weekly', 'is_target' => true],
            ['tier' => 'weekly', 'target_url' => 'https://example.com/riddles-de-noel/'],
            ['is_target' => true, 'target_url' => 'https://example.com/riddles-de-noel/'],
        ] as $payload) {
            $response = $this->patchJson($url, $payload)->assertUnprocessable();
            foreach (array_diff(array_keys($payload), ['tier']) as $field) {
                $response->assertJsonValidationErrors([$field => "The {$field} field cannot be changed here"]);
                $this->assertStringContainsString('POST /sites/{site}/tracked-keywords/import', $response->json("errors.{$field}.0"));
            }
            $this->assertSame($before, $keyword->fresh()->getAttributes());
        }

        $this->patchJson($url, ['tier' => 'weekly'])->assertOk()->assertJsonPath('data.tier', 'weekly');
    }

    public function test_a_token_without_keywords_write_is_forbidden(): void
    {
        [$user, $site] = $this->userWithSite();
        $keyword = TrackedKeyword::factory()->for($site)->create();
        $url = "/api/sites/{$site->id}/tracked-keywords/{$keyword->id}";
        $this->patchJson($url, ['tier' => 'paused'])->assertUnauthorized();

        Sanctum::actingAs($user, ['seo:read']);
        $this->patchJson($url, ['tier' => 'paused'])->assertForbidden();
        $this->assertSame('weekly', $keyword->fresh()->tier);
    }

    public function test_a_keyword_of_another_site_is_not_found(): void
    {
        [$user, $site] = $this->userWithSite();
        Sanctum::actingAs($user, ['keywords:write']);
        $sibling = Site::factory()->for($site->team)->create();
        $foreign = TrackedKeyword::factory()->for($sibling)->create();

        $this->patchJson("/api/sites/{$site->id}/tracked-keywords/{$foreign->id}", ['tier' => 'paused'])->assertNotFound();
        $this->patchJson("/api/sites/{$site->id}/tracked-keywords/999999", ['tier' => 'paused'])->assertNotFound();
        $this->assertSame('weekly', $foreign->fresh()->tier);
    }

    public function test_another_teams_site_and_an_unknown_tier_are_rejected(): void
    {
        [$user, $site] = $this->userWithSite();
        Sanctum::actingAs($user, ['keywords:write']);
        $keyword = TrackedKeyword::factory()->for($site)->create();
        $other = TrackedKeyword::factory()->create();

        $this->patchJson("/api/sites/{$other->site_id}/tracked-keywords/{$other->id}", ['tier' => 'paused'])->assertForbidden();
        $this->patchJson("/api/sites/{$site->id}/tracked-keywords/{$keyword->id}", ['tier' => 'hourly'])
            ->assertUnprocessable()->assertJsonValidationErrors('tier');
        $this->patchJson("/api/sites/{$site->id}/tracked-keywords/{$keyword->id}", [])
            ->assertUnprocessable()->assertJsonValidationErrors('tier');
    }
}
