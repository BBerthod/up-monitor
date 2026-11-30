<?php

namespace Tests\Feature\Http\Controllers\Api;

use App\Enums\SiteTrackingStatus;
use App\Models\Monitor;
use App\Models\SeoDaily;
use App\Models\Site;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SiteApiControllerTest extends TestCase
{
    use RefreshDatabase;

    // ──────────────────────────────────────────────────
    // Helpers
    // ──────────────────────────────────────────────────

    private function createUserWithTeam(): User
    {
        $team = Team::factory()->create();

        return User::factory()->create(['team_id' => $team->id]);
    }

    // ──────────────────────────────────────────────────
    // index — authentication + team isolation
    // ──────────────────────────────────────────────────

    public function test_requires_authentication(): void
    {
        $response = $this->getJson(route('api.sites.index'));

        $response->assertUnauthorized();
    }

    public function test_can_list_sites_via_api(): void
    {
        $userA = $this->createUserWithTeam();
        $userB = $this->createUserWithTeam();

        Site::factory()->count(2)->for($userA->team)->create();
        Site::factory()->count(1)->for($userB->team)->create();

        Sanctum::actingAs($userA, ['*']);

        $response = $this->getJson(route('api.sites.index'));

        $response->assertOk();
        $this->assertCount(2, $response->json('data'));
    }

    // ──────────────────────────────────────────────────
    // store
    // ──────────────────────────────────────────────────

    public function test_can_create_site_via_api(): void
    {
        $user = $this->createUserWithTeam();

        Sanctum::actingAs($user, ['*']);

        $response = $this->postJson(route('api.sites.store'), [
            'alias' => 'my-site',
            'primary_domain' => 'example.com',
            'domains' => ['example.com'],
            'type' => 'wordpress',
        ]);

        $response->assertCreated();
        $response->assertJsonPath('data.alias', 'my-site');
        $this->assertDatabaseHas('sites', [
            'team_id' => $user->team_id,
            'alias' => 'my-site',
        ]);
    }

    public function test_create_validates_required_fields(): void
    {
        $user = $this->createUserWithTeam();

        Sanctum::actingAs($user, ['*']);

        $response = $this->postJson(route('api.sites.store'), [
            'primary_domain' => 'example.com',
            'domains' => ['example.com'],
            'type' => 'wordpress',
            // alias intentionally omitted
        ]);

        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['alias']);
    }

    // ──────────────────────────────────────────────────
    // show — cross-team 404
    // ──────────────────────────────────────────────────

    public function test_can_show_own_site(): void
    {
        $user = $this->createUserWithTeam();
        $site = Site::factory()->for($user->team)->create();

        Sanctum::actingAs($user, ['*']);

        $response = $this->getJson(route('api.sites.show', $site));

        $response->assertOk();
        $response->assertJsonPath('data.id', $site->id);
    }

    public function test_cannot_access_other_team_site(): void
    {
        $userA = $this->createUserWithTeam();
        $userB = $this->createUserWithTeam();

        $siteB = Site::factory()->for($userB->team)->create();

        Sanctum::actingAs($userA, ['*']);

        $response = $this->getJson(route('api.sites.show', $siteB));

        // ScopedByTeam global scope filters out other teams' sites before the policy runs,
        // so route-model binding returns 404 rather than policy returning 403.
        $response->assertNotFound();
    }

    // ──────────────────────────────────────────────────
    // update
    // ──────────────────────────────────────────────────

    public function test_can_update_site_via_api(): void
    {
        $user = $this->createUserWithTeam();
        $site = Site::factory()->for($user->team)->create(['alias' => 'original-alias']);

        Sanctum::actingAs($user, ['*']);

        $response = $this->putJson(route('api.sites.update', $site), [
            'alias' => 'updated-alias',
            'primary_domain' => $site->primary_domain,
            'domains' => $site->domains,
            'type' => $site->type,
        ]);

        $response->assertOk();
        $response->assertJsonPath('data.alias', 'updated-alias');
        $this->assertDatabaseHas('sites', ['id' => $site->id, 'alias' => 'updated-alias']);
    }

    public function test_cannot_update_other_team_site(): void
    {
        $userA = $this->createUserWithTeam();
        $userB = $this->createUserWithTeam();

        $siteB = Site::factory()->for($userB->team)->create();

        Sanctum::actingAs($userA, ['*']);

        $response = $this->putJson(route('api.sites.update', $siteB), [
            'alias' => 'hacked',
        ]);

        // ScopedByTeam prevents cross-team sites from being found; route-model binding returns 404.
        $response->assertNotFound();
    }

    // ──────────────────────────────────────────────────
    // tracking status
    // ──────────────────────────────────────────────────

    public function test_can_put_a_site_aside_via_update(): void
    {
        $user = $this->createUserWithTeam();
        $site = Site::factory()->for($user->team)->create();
        $monitor = Monitor::factory()->for($user->team)->create(['site_id' => $site->id, 'is_active' => true]);

        Sanctum::actingAs($user, ['*']);

        $response = $this->putJson(route('api.sites.update', $site), [
            'tracking_status' => 'paused',
            'tracking_reason' => 'client on hold',
        ]);

        $response->assertOk();
        $response->assertJsonPath('data.tracking_status', 'paused');
        $response->assertJsonPath('data.tracking_reason', 'client on hold');
        $this->assertNotNull($response->json('data.tracking_changed_at'));
        $this->assertFalse($monitor->fresh()->is_active);
    }

    public function test_can_create_a_site_already_paused(): void
    {
        $user = $this->createUserWithTeam();

        Sanctum::actingAs($user, ['*']);

        $response = $this->postJson(route('api.sites.store'), [
            'alias' => 'aside-site',
            'primary_domain' => 'example.com',
            'domains' => ['example.com'],
            'type' => 'wordpress',
            'tracking_status' => 'paused',
        ]);

        $response->assertCreated();
        $response->assertJsonPath('data.tracking_status', 'paused');
        $this->assertDatabaseHas('sites', ['alias' => 'aside-site', 'tracking_status' => 'paused']);
    }

    public function test_rejects_an_unknown_tracking_status_or_a_too_long_reason(): void
    {
        $user = $this->createUserWithTeam();
        $site = Site::factory()->for($user->team)->create();

        Sanctum::actingAs($user, ['*']);

        $this->putJson(route('api.sites.update', $site), ['tracking_status' => 'archived'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('tracking_status');

        $this->putJson(route('api.sites.update', $site), [
            'tracking_status' => 'paused',
            'tracking_reason' => str_repeat('a', 256),
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('tracking_reason');

        $this->assertSame(SiteTrackingStatus::TRACKED, $site->fresh()->tracking_status);
    }

    public function test_index_lists_every_site_by_default_and_filters_by_tracking_status(): void
    {
        $user = $this->createUserWithTeam();
        Site::factory()->for($user->team)->create();
        $paused = Site::factory()->for($user->team)->create(['tracking_status' => SiteTrackingStatus::PAUSED]);
        Site::factory()->for($user->team)->create(['tracking_status' => SiteTrackingStatus::DROPPED]);

        Sanctum::actingAs($user, ['*']);

        $this->assertCount(3, $this->getJson(route('api.sites.index'))->json('data'));

        $filtered = $this->getJson(route('api.sites.index', ['tracking' => 'paused']));
        $filtered->assertOk();
        $this->assertSame([$paused->id], array_column($filtered->json('data'), 'id'));

        $this->getJson(route('api.sites.index', ['tracking' => 'nope']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('tracking');
    }

    // ──────────────────────────────────────────────────
    // destroy
    // ──────────────────────────────────────────────────

    public function test_can_destroy_own_site(): void
    {
        $user = $this->createUserWithTeam();
        $site = Site::factory()->for($user->team)->create();

        Sanctum::actingAs($user, ['*']);

        $response = $this->deleteJson(route('api.sites.destroy', $site));

        $response->assertNoContent();
        $this->assertDatabaseMissing('sites', ['id' => $site->id]);
    }

    public function test_cannot_destroy_other_team_site(): void
    {
        $userA = $this->createUserWithTeam();
        $userB = $this->createUserWithTeam();

        $siteB = Site::factory()->for($userB->team)->create();

        Sanctum::actingAs($userA, ['*']);

        $response = $this->deleteJson(route('api.sites.destroy', $siteB));

        // ScopedByTeam prevents cross-team sites from being found; route-model binding returns 404.
        $response->assertNotFound();
        $this->assertDatabaseHas('sites', ['id' => $siteB->id]);
    }

    public function test_site_resource_exposes_the_google_plus_bing_clicks_in_list_and_detail(): void
    {
        $user = $this->createUserWithTeam();
        $site = Site::factory()->for($user->team)->create(['primary_domain' => 'example.com']);
        $this->travelTo('2026-11-14 12:00:00');

        for ($i = 2; $i <= 60; $i++) {
            SeoDaily::factory()->create(['site_id' => $site->id, 'engine' => 'google', 'day' => now()->subDays($i)->toDateString(), 'clicks' => 10]);
        }
        for ($i = 2; $i <= 30; $i++) {
            SeoDaily::factory()->bing()->create(['site_id' => $site->id, 'day' => now()->subDays($i)->toDateString(), 'clicks' => 2]);
        }

        Sanctum::actingAs($user, ['*']);

        // Bing has no full previous window: no previous total, no change.
        $this->getJson(route('api.sites.index'))
            ->assertOk()
            ->assertJsonPath('data.0.kpis.search_clicks_28d', 336)
            ->assertJsonPath('data.0.kpis.search_clicks_prev_28d', null)
            ->assertJsonPath('data.0.kpis.search_clicks_change_pct', null);

        $this->getJson(route('api.sites.show', $site))
            ->assertOk()
            ->assertJsonPath('data.kpis.search_clicks_28d', 336)
            ->assertJsonPath('data.kpis.gsc_clicks_28d', null);
    }
}
