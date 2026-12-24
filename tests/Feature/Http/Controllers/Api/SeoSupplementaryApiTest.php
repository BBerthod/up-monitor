<?php

namespace Tests\Feature\Http\Controllers\Api;

use App\Models\AiReferralDaily;
use App\Models\SearchEngineUpdate;
use App\Models\Site;
use App\Models\Team;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SeoSupplementaryApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-14 12:00:00'));
        $this->freezeSecond();
    }

    private function userWithSite(): array
    {
        $team = Team::factory()->create();

        return [User::factory()->create(['team_id' => $team->id]), Site::factory()->for($team)->create()];
    }

    public function test_both_routes_require_authentication_and_the_seo_read_ability(): void
    {
        [$user, $site] = $this->userWithSite();
        $urls = ['/api/search-engine-updates', "/api/sites/{$site->id}/ai-referrals"];
        foreach ($urls as $url) {
            $this->getJson($url)->assertUnauthorized();
        }
        Sanctum::actingAs($user, ['sites:read']);
        foreach ($urls as $url) {
            $this->getJson($url)->assertForbidden();
        }
    }

    public function test_updates_are_public_to_seo_tokens_filtered_by_start_date_and_sorted_newest_first(): void
    {
        Sanctum::actingAs(User::factory()->create(), ['seo:read']);
        SearchEngineUpdate::factory()->create(['external_id' => 'old', 'started_at' => '2026-10-31 23:59:59']);
        SearchEngineUpdate::factory()->create(['external_id' => 'first', 'started_at' => '2026-11-01 00:00:00']);
        SearchEngineUpdate::factory()->create(['external_id' => 'last', 'started_at' => '2026-11-10 23:59:59']);
        SearchEngineUpdate::factory()->create(['external_id' => 'later', 'started_at' => '2026-11-11 00:00:00']);

        $response = $this->getJson('/api/search-engine-updates?from=2026-11-01&to=2026-11-10')->assertOk();
        $this->assertSame(['last', 'first'], array_column($response->json('data'), 'external_id'));
        $response->assertJsonStructure(['data' => [['engine', 'external_id', 'name', 'kind', 'service', 'started_at', 'ended_at', 'source_url']]]);
    }

    public function test_update_default_and_maximum_ranges_are_inclusive(): void
    {
        Sanctum::actingAs(User::factory()->create(), ['seo:read']);
        SearchEngineUpdate::factory()->create(['external_id' => 'included', 'started_at' => now()->startOfDay()->subDays(364)]);
        SearchEngineUpdate::factory()->create(['external_id' => 'excluded', 'started_at' => now()->startOfDay()->subDays(365)]);
        $this->getJson('/api/search-engine-updates')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.external_id', 'included');
        $this->getJson('/api/search-engine-updates?from=2023-11-15&to=2026-11-14')->assertOk();
        $this->getJson('/api/search-engine-updates?from=2023-11-14&to=2026-11-14')->assertUnprocessable()->assertJsonValidationErrors('from');
        $this->getJson('/api/search-engine-updates?from=bad')->assertUnprocessable();
        $this->getJson('/api/search-engine-updates?from=2026-12-01')->assertUnprocessable()->assertJsonValidationErrors('to');
    }

    public function test_ai_referrals_group_by_day_with_source_details(): void
    {
        [$user, $site] = $this->userWithSite();
        $other = Site::factory()->for($site->team)->create();
        AiReferralDaily::factory()->for($site)->create(['day' => '2026-11-12']);
        AiReferralDaily::factory()->for($site)->create([
            'day' => '2026-11-12', 'source' => 'claude.ai', 'sessions' => 5, 'engaged_sessions' => 3, 'conversions' => 2,
            'landing_pages' => [['path' => '/claude', 'sessions' => 5]],
        ]);
        AiReferralDaily::factory()->for($site)->create(['day' => '2026-11-13']);
        AiReferralDaily::factory()->for($site)->create(['day' => '2026-10-01']);
        AiReferralDaily::factory()->for($other)->create(['day' => '2026-11-12']);
        Sanctum::actingAs($user, ['seo:read']);

        $response = $this->getJson("/api/sites/{$site->id}/ai-referrals?from=2026-11-12&to=2026-11-13")->assertOk();
        $response->assertJsonCount(2, 'data')->assertJsonPath('data.0.day', '2026-11-12')
            ->assertJsonPath('data.0.sessions', 15)->assertJsonPath('data.0.engaged_sessions', 10)
            ->assertJsonPath('data.0.conversions', 3)->assertJsonCount(2, 'data.0.sources')
            ->assertJsonPath('data.1.sessions', 10);
    }

    public function test_ai_referrals_group_by_source_and_merge_landing_pages(): void
    {
        [$user, $site] = $this->userWithSite();
        AiReferralDaily::factory()->for($site)->create(['day' => '2026-11-12']);
        AiReferralDaily::factory()->for($site)->create([
            'day' => '2026-11-13', 'sessions' => 20,
            'landing_pages' => [['path' => '/', 'sessions' => 15], ['path' => '/other', 'sessions' => 5]],
        ]);
        AiReferralDaily::factory()->for($site)->create(['day' => '2026-11-12', 'source' => 'claude.ai']);
        Sanctum::actingAs($user, ['seo:read']);

        $response = $this->getJson("/api/sites/{$site->id}/ai-referrals?from=2026-11-12&to=2026-11-13&group=source")->assertOk();
        $response->assertJsonCount(2, 'data')->assertJsonPath('data.0.source', 'chatgpt.com')
            ->assertJsonPath('data.0.sessions', 30)->assertJsonPath('data.0.engaged_sessions', 14)
            ->assertJsonPath('data.0.conversions', 2)->assertJsonPath('data.0.landing_pages', [
                ['path' => '/', 'sessions' => 25], ['path' => '/other', 'sessions' => 5],
            ]);
    }

    public function test_another_teams_site_is_refused(): void
    {
        [$user] = $this->userWithSite();
        $foreign = Site::factory()->create();
        Sanctum::actingAs($user, ['seo:read']);
        $this->getJson("/api/sites/{$foreign->id}/ai-referrals")->assertNotFound();
    }

    public function test_ai_default_window_validation_and_empty_results(): void
    {
        [$user, $site] = $this->userWithSite();
        Sanctum::actingAs($user, ['seo:read']);
        $url = "/api/sites/{$site->id}/ai-referrals";
        $this->getJson($url)->assertOk()->assertExactJson(['data' => []]);
        AiReferralDaily::factory()->for($site)->create(['day' => now()->subDays(89)->toDateString()]);
        AiReferralDaily::factory()->for($site)->create(['day' => now()->subDays(90)->toDateString()]);
        $this->getJson($url)->assertOk()->assertJsonCount(1, 'data');
        $this->getJson($url.'?group=invalid')->assertUnprocessable()->assertJsonValidationErrors('group');
        $this->getJson($url.'?from=2025-01-01&to=2026-11-14')->assertUnprocessable()->assertJsonValidationErrors('from');
        $this->getJson($url.'?from=2026-12-01')->assertUnprocessable()->assertJsonValidationErrors('to');
        $this->getJson($url.'?from=bad')->assertUnprocessable();
        $this->getJson($url.'?from='.now()->subDays(399)->toDateString())->assertOk();
        $this->getJson($url.'?from='.now()->subDays(400)->toDateString())->assertUnprocessable();
    }
}
