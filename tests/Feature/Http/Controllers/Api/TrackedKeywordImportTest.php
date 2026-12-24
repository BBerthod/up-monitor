<?php

namespace Tests\Feature\Http\Controllers\Api;

use App\Models\Site;
use App\Models\Team;
use App\Models\TrackedKeyword;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TrackedKeywordImportTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{User, Site} */
    private function userWithSite(): array
    {
        $team = Team::factory()->create();

        return [User::factory()->create(['team_id' => $team->id]), Site::factory()->for($team)->create(['primary_domain' => 'example.com', 'domains' => ['example.com', 'other.example.com']])];
    }

    /** @return array<string, mixed> */
    private function payload(): array
    {
        return ['source' => 'seedr', 'keywords' => [['keyword' => '  SEO   Tracking ', 'market' => 'en', 'target_url' => 'https://example.com/seo', 'is_target' => true]]];
    }

    public function test_authentication_capability_and_team_are_required(): void
    {
        [$user, $site] = $this->userWithSite();
        $url = "/api/sites/{$site->id}/tracked-keywords/import";
        $this->postJson($url, $this->payload())->assertUnauthorized();
        Sanctum::actingAs($user, ['seo:read']);
        $this->postJson($url, $this->payload())->assertForbidden();
        Sanctum::actingAs($user, ['keywords:write']);
        $other = Site::factory()->create();
        $this->postJson("/api/sites/{$other->id}/tracked-keywords/import", $this->payload())->assertForbidden();
    }

    public function test_unknown_market_foreign_domain_and_non_https_url_are_rejected(): void
    {
        [$user, $site] = $this->userWithSite();
        Sanctum::actingAs($user, ['keywords:write']);
        $url = "/api/sites/{$site->id}/tracked-keywords/import";
        $payload = $this->payload();
        $payload['keywords'][0]['market'] = 'unknown';
        $this->postJson($url, $payload)->assertUnprocessable()->assertJsonValidationErrors('keywords.0.market');
        foreach (['https://evil.com/seo', 'http://example.com/seo'] as $target) {
            $payload = $this->payload();
            $payload['keywords'][0]['target_url'] = $target;
            $this->postJson($url, $payload)->assertUnprocessable()->assertJsonValidationErrors('keywords.0.target_url');
        }
    }

    public function test_import_is_idempotent_and_updates_preserve_tracking_state(): void
    {
        [$user, $site] = $this->userWithSite();
        Sanctum::actingAs($user, ['keywords:write']);
        $url = "/api/sites/{$site->id}/tracked-keywords/import";
        $this->postJson($url, $this->payload())->assertOk()->assertExactJson(['created' => 1, 'updated' => 0, 'total' => 1]);
        $keyword = TrackedKeyword::sole();
        $this->assertSame('seo tracking', $keyword->keyword);
        $this->assertSame('weekly', $keyword->tier);
        $keyword->update(['tier' => 'daily', 'last_position' => 4, 'next_check_at' => now()->addDay()]);
        $nextCheck = $keyword->fresh()->next_check_at;

        $this->postJson($url, $this->payload())->assertOk()->assertExactJson(['created' => 0, 'updated' => 1, 'total' => 1]);
        $this->assertDatabaseCount('tracked_keywords', 1);
        $this->assertSame('daily', $keyword->fresh()->tier);
        $this->assertTrue($keyword->fresh()->active);
        $this->assertTrue($keyword->fresh()->next_check_at->equalTo($nextCheck));
        $this->assertSame(4, $keyword->fresh()->last_position);
    }

    public function test_importing_an_inactive_keyword_again_reactivates_it_and_makes_it_due(): void
    {
        [$user, $site] = $this->userWithSite();
        Sanctum::actingAs($user, ['keywords:write']);
        $url = "/api/sites/{$site->id}/tracked-keywords/import";
        $inactive = TrackedKeyword::factory()->for($site)->create([
            'keyword' => 'seo tracking', 'market' => 'en', 'tier' => 'monthly', 'last_position' => 9,
            'active' => false, 'next_check_at' => now()->addDays(20),
        ]);
        $otherMarket = TrackedKeyword::factory()->for($site)->create(['keyword' => 'seo tracking', 'market' => 'fr', 'active' => false]);

        $this->postJson($url, $this->payload())->assertOk()->assertExactJson(['created' => 0, 'updated' => 1, 'total' => 1]);

        $fresh = $inactive->fresh();
        $this->assertTrue($fresh->active);
        $this->assertNull($fresh->next_check_at);
        $this->assertSame('manual', $fresh->source);
        $this->assertTrue($fresh->is_target);
        $this->assertSame('monthly', $fresh->tier);
        $this->assertSame(9, $fresh->last_position);
        $this->assertFalse($otherMarket->fresh()->active);
    }

    public function test_a_variant_updates_the_existing_keyword_and_a_batch_creates_one(): void
    {
        [$user, $site] = $this->userWithSite();
        Sanctum::actingAs($user, ['keywords:write']);
        $url = "/api/sites/{$site->id}/tracked-keywords/import";
        $existing = TrackedKeyword::factory()->for($site)->create(['keyword' => 'énigme difficile', 'market' => 'en', 'source' => 'manual']);

        $this->postJson($url, ['source' => 'seedr', 'keywords' => [['keyword' => 'Enigme  Difficile', 'market' => 'en', 'is_target' => true]]])
            ->assertOk()->assertExactJson(['created' => 0, 'updated' => 1, 'total' => 1]);
        $this->assertDatabaseCount('tracked_keywords', 1);
        $this->assertTrue($existing->fresh()->is_target);
        $this->assertSame('énigme difficile', $existing->fresh()->keyword);

        $this->postJson($url, ['source' => 'seedr', 'keywords' => [
            ['keyword' => 'Porte-clés', 'market' => 'en'],
            ['keyword' => 'porte cles', 'market' => 'en'],
        ]])->assertOk()->assertExactJson(['created' => 1, 'updated' => 1, 'total' => 2]);
        $this->assertDatabaseCount('tracked_keywords', 2);
    }

    public function test_import_is_refused_when_it_would_exceed_the_active_keyword_cap(): void
    {
        config(['monitoring.keyword_serp.weekly_cap_per_site' => 3]);
        [$user, $site] = $this->userWithSite();
        Sanctum::actingAs($user, ['keywords:write']);
        $url = "/api/sites/{$site->id}/tracked-keywords/import";
        TrackedKeyword::factory()->for($site)->create(['keyword' => 'first', 'market' => 'en']);
        TrackedKeyword::factory()->for($site)->create(['keyword' => 'extra', 'market' => 'en']);
        $inactive = TrackedKeyword::factory()->for($site)->create(['keyword' => 'dormant', 'market' => 'en', 'active' => false]);
        TrackedKeyword::factory()->for(Site::factory())->count(3)->create();

        // One active slot is left: a new keyword plus a reactivation need two.
        $this->postJson($url, ['source' => 'seedr', 'keywords' => [
            ['keyword' => 'second', 'market' => 'en'],
            ['keyword' => 'Dormant', 'market' => 'en'],
        ]])->assertUnprocessable()->assertJsonValidationErrors(['keywords' => 'at most 3 active keywords']);
        $this->assertSame(2, $site->trackedKeywords()->where('active', true)->count());
        $this->assertFalse($inactive->fresh()->active);

        // Updates of active keywords take no slot; variants of one keyword take one.
        $this->postJson($url, ['source' => 'seedr', 'keywords' => [
            ['keyword' => 'First', 'market' => 'en'],
            ['keyword' => 'second', 'market' => 'en'],
            ['keyword' => 'Second', 'market' => 'en'],
        ]])->assertOk()->assertExactJson(['created' => 1, 'updated' => 2, 'total' => 3]);

        $this->postJson($url, ['source' => 'seedr', 'keywords' => [['keyword' => 'dormant', 'market' => 'en']]])
            ->assertUnprocessable()->assertJsonValidationErrors('keywords');
        $this->postJson($url, ['source' => 'seedr', 'keywords' => [['keyword' => 'second', 'market' => 'en', 'is_target' => true]]])->assertOk();
        $this->assertSame(3, $site->trackedKeywords()->where('active', true)->count());
    }

    public function test_optional_fields_are_preserved_and_a_secondary_domain_is_accepted(): void
    {
        [$user, $site] = $this->userWithSite();
        Sanctum::actingAs($user, ['keywords:write']);
        $payload = $this->payload();
        $payload['keywords'][0]['target_url'] = 'https://other.example.com/seo';
        $url = "/api/sites/{$site->id}/tracked-keywords/import";
        $this->postJson($url, $payload)->assertOk();
        unset($payload['keywords'][0]['target_url'], $payload['keywords'][0]['is_target']);
        $this->postJson($url, $payload)->assertOk();
        $this->assertDatabaseHas('tracked_keywords', ['target_url' => 'https://other.example.com/seo', 'is_target' => true]);
    }

    public function test_an_accented_variant_updates_the_gsc_keyword_and_keeps_its_source(): void
    {
        [$user, $site] = $this->userWithSite();
        Sanctum::actingAs($user, ['keywords:write']);
        $url = "/api/sites/{$site->id}/tracked-keywords/import";
        $gsc = TrackedKeyword::factory()->for($site)->create([
            'keyword' => 'foret de chaux', 'market' => 'fr', 'source' => 'gsc', 'is_target' => false, 'target_url' => null,
        ]);

        $this->postJson($url, ['source' => 'manual', 'keywords' => [[
            'keyword' => 'Forêt de Chaux', 'market' => 'fr', 'is_target' => true, 'target_url' => 'https://example.com/foret/',
        ]]])->assertOk()->assertExactJson(['created' => 0, 'updated' => 1, 'total' => 1]);

        $this->assertDatabaseCount('tracked_keywords', 1);
        $fresh = $gsc->fresh();
        $this->assertSame('gsc', $fresh->source);
        $this->assertSame('foret de chaux', $fresh->keyword);
        $this->assertTrue($fresh->is_target);
        $this->assertSame('https://example.com/foret/', $fresh->target_url);

        // Omitted optional fields are kept, and the source still does not move.
        $this->postJson($url, ['source' => 'seedr', 'keywords' => [['keyword' => 'forêt de chaux', 'market' => 'fr']]])
            ->assertOk()->assertExactJson(['created' => 0, 'updated' => 1, 'total' => 1]);
        $fresh = $gsc->fresh();
        $this->assertSame('gsc', $fresh->source);
        $this->assertTrue($fresh->is_target);
        $this->assertSame('https://example.com/foret/', $fresh->target_url);
    }

    public function test_a_new_keyword_takes_the_source_of_the_import(): void
    {
        [$user, $site] = $this->userWithSite();
        Sanctum::actingAs($user, ['keywords:write']);

        $this->postJson("/api/sites/{$site->id}/tracked-keywords/import", ['source' => 'manual', 'keywords' => [['keyword' => 'nouveau', 'market' => 'fr']]])
            ->assertOk()->assertExactJson(['created' => 1, 'updated' => 0, 'total' => 1]);
        $this->assertSame('manual', TrackedKeyword::sole()->source);
    }
}
