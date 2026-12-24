<?php

namespace Tests\Feature\Http\Controllers;

use App\Enums\HeartbeatKind;
use App\Models\Heartbeat;
use App\Models\HeartbeatPing;
use App\Models\Site;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Feature tests for the /heartbeats management page.
 *
 * The plain token is revealed once (flash "newHeartbeat") on creation and on
 * rotation; only its hash is stored.
 */
class HeartbeatWebControllerTest extends TestCase
{
    use RefreshDatabase;

    private function userWithTeam(): User
    {
        return User::factory()->create(['team_id' => Team::factory()->create()->id]);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Nightly backup',
            'kind' => 'backup',
            'expected_period_minutes' => 1440,
            'grace_minutes' => 30,
            'site_id' => null,
            'is_active' => true,
        ], $overrides);
    }

    // ──────────────────────────────────────────────────────────────────────
    // Access
    // ──────────────────────────────────────────────────────────────────────

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get(route('heartbeats.index'))->assertRedirect(route('login'));
    }

    public function test_user_without_team_is_forbidden(): void
    {
        $user = User::factory()->create(['team_id' => null]);

        $this->actingAs($user)->get(route('heartbeats.index'))->assertForbidden();
    }

    // ──────────────────────────────────────────────────────────────────────
    // Index
    // ──────────────────────────────────────────────────────────────────────

    public function test_index_lists_only_the_teams_heartbeats_with_state_and_recent_pings(): void
    {
        $user = $this->userWithTeam();
        Heartbeat::factory()->create(['team_id' => $user->team_id, 'name' => 'a-healthy']);
        Heartbeat::factory()->neverPinged()->create(['team_id' => $user->team_id, 'name' => 'b-never']);
        Heartbeat::factory()->overdue()->create(['team_id' => $user->team_id, 'name' => 'c-late']);
        Heartbeat::factory()->create(['team_id' => $user->team_id, 'name' => 'd-paused', 'is_active' => false]);
        $failed = Heartbeat::factory()->create(['team_id' => $user->team_id, 'name' => 'e-failed']);
        HeartbeatPing::factory()->for($failed)->failed(3)->create();
        $backup = Heartbeat::factory()->backup()->create(['team_id' => $user->team_id, 'name' => 'f-backup']);
        HeartbeatPing::factory()->for($backup)->withSize(2048)->create(['duration_seconds' => 61]);
        Heartbeat::factory()->create(['name' => 'other team']);

        $this->actingAs($user)->get(route('heartbeats.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Heartbeats/Index')
                ->has('heartbeats', 6)
                ->where('heartbeats.0.state', 'healthy')
                ->where('heartbeats.1.state', 'never')
                ->where('heartbeats.2.state', 'late')
                ->where('heartbeats.3.state', 'paused')
                ->where('heartbeats.4.state', 'failed')
                ->where('heartbeats.4.pings.0.exit_code', 3)
                ->where('heartbeats.5.kind', 'backup')
                ->where('heartbeats.5.last_size_bytes', 2048)
                ->where('heartbeats.5.last_duration_seconds', 61)
                ->has('sites')
            );
    }

    public function test_index_never_exposes_a_token_hash(): void
    {
        $user = $this->userWithTeam();
        Heartbeat::factory()->create(['team_id' => $user->team_id]);

        $this->actingAs($user)->get(route('heartbeats.index'))
            ->assertInertia(fn ($page) => $page
                ->missing('heartbeats.0.token_hash')
                ->missing('heartbeats.0.token')
            );
    }

    // ──────────────────────────────────────────────────────────────────────
    // Create: the token is shown once
    // ──────────────────────────────────────────────────────────────────────

    public function test_store_creates_the_heartbeat_and_reveals_the_token_once(): void
    {
        $user = $this->userWithTeam();

        $this->actingAs($user)->post(route('heartbeats.store'), $this->payload())
            ->assertRedirect(route('heartbeats.index'))
            ->assertSessionHas('newHeartbeat');

        $heartbeat = Heartbeat::withoutGlobalScopes()->sole();
        $this->assertSame($user->team_id, $heartbeat->team_id);
        $this->assertSame(HeartbeatKind::BACKUP, $heartbeat->kind);
        $this->assertSame(1440, $heartbeat->expected_period_minutes);
        $this->assertSame(30, $heartbeat->grace_minutes);

        // First render after the redirect carries the token, with the full ping URL.
        $this->actingAs($user)->get(route('heartbeats.index'))
            ->assertInertia(function ($page) use ($heartbeat) {
                $page->where('flash.newHeartbeat.id', $heartbeat->id);
                $page->where('flash.newHeartbeat.kind', 'backup');
                $page->has('flash.newHeartbeat.token');
                $page->where('flash.newHeartbeat.url', fn ($url) => str_contains($url, '/api/heartbeat/'));
            });

        // It is gone on the next render.
        $this->actingAs($user)->get(route('heartbeats.index'))
            ->assertInertia(fn ($page) => $page->where('flash.newHeartbeat', null));
    }

    public function test_revealed_token_pings_the_new_heartbeat(): void
    {
        $user = $this->userWithTeam();

        $response = $this->actingAs($user)->post(route('heartbeats.store'), $this->payload());
        $revealed = $response->getSession()->get('newHeartbeat');

        $this->assertSame(Heartbeat::hashToken($revealed['token']), Heartbeat::withoutGlobalScopes()->sole()->token_hash);
        $this->getJson('/api/heartbeat/'.$revealed['token'])->assertOk();
    }

    public function test_store_validates_the_fields(): void
    {
        $user = $this->userWithTeam();

        $this->actingAs($user)->post(route('heartbeats.store'), $this->payload([
            'name' => '',
            'kind' => 'weekly',
            'expected_period_minutes' => 0,
            'grace_minutes' => 10081,
        ]))->assertSessionHasErrors(['name', 'kind', 'expected_period_minutes', 'grace_minutes']);

        $this->actingAs($user)->post(route('heartbeats.store'), $this->payload([
            'expected_period_minutes' => 525601,
        ]))->assertSessionHasErrors(['expected_period_minutes']);

        $this->assertSame(0, Heartbeat::withoutGlobalScopes()->count());
    }

    public function test_store_accepts_a_site_of_the_own_team(): void
    {
        $user = $this->userWithTeam();
        $site = Site::factory()->create(['team_id' => $user->team_id]);

        $this->actingAs($user)->post(route('heartbeats.store'), $this->payload(['site_id' => $site->id]))
            ->assertSessionHasNoErrors();

        $this->assertSame($site->id, Heartbeat::withoutGlobalScopes()->sole()->site_id);
    }

    public function test_store_refuses_a_site_of_another_team(): void
    {
        $user = $this->userWithTeam();
        $foreignSite = Site::factory()->create();

        $this->actingAs($user)->post(route('heartbeats.store'), $this->payload(['site_id' => $foreignSite->id]))
            ->assertSessionHasErrors('site_id');

        $this->assertSame(0, Heartbeat::withoutGlobalScopes()->count());
    }

    // ──────────────────────────────────────────────────────────────────────
    // Update / pause
    // ──────────────────────────────────────────────────────────────────────

    public function test_update_changes_the_fields(): void
    {
        $user = $this->userWithTeam();
        $heartbeat = Heartbeat::factory()->create(['team_id' => $user->team_id]);

        $this->actingAs($user)->put(route('heartbeats.update', $heartbeat), $this->payload([
            'name' => 'Renamed',
            'kind' => 'cron',
            'expected_period_minutes' => 60,
            'grace_minutes' => 5,
        ]))->assertRedirect(route('heartbeats.index'));

        $fresh = $heartbeat->fresh();
        $this->assertSame('Renamed', $fresh->name);
        $this->assertSame(HeartbeatKind::CRON, $fresh->kind);
        $this->assertSame(5, $fresh->grace_minutes);
    }

    public function test_update_can_pause_and_resume(): void
    {
        $user = $this->userWithTeam();
        $heartbeat = Heartbeat::factory()->create(['team_id' => $user->team_id]);

        $this->actingAs($user)->put(route('heartbeats.update', $heartbeat), $this->payload(['kind' => 'cron', 'is_active' => false]));
        $this->assertFalse($heartbeat->fresh()->is_active);

        $this->actingAs($user)->put(route('heartbeats.update', $heartbeat), $this->payload(['kind' => 'cron', 'is_active' => true]));
        $this->assertTrue($heartbeat->fresh()->is_active);
    }

    public function test_update_does_not_change_the_token(): void
    {
        $user = $this->userWithTeam();
        $heartbeat = Heartbeat::factory()->create(['team_id' => $user->team_id]);
        $hash = $heartbeat->token_hash;

        $this->actingAs($user)->put(route('heartbeats.update', $heartbeat), $this->payload(['kind' => 'cron']));

        $this->assertSame($hash, $heartbeat->fresh()->token_hash);
    }

    // ──────────────────────────────────────────────────────────────────────
    // Delete
    // ──────────────────────────────────────────────────────────────────────

    public function test_destroy_deletes_the_heartbeat_and_its_pings(): void
    {
        $user = $this->userWithTeam();
        $heartbeat = Heartbeat::factory()->create(['team_id' => $user->team_id]);
        HeartbeatPing::factory()->for($heartbeat)->create();

        $this->actingAs($user)->delete(route('heartbeats.destroy', $heartbeat))
            ->assertRedirect(route('heartbeats.index'));

        $this->assertSame(0, Heartbeat::withoutGlobalScopes()->count());
        $this->assertSame(0, HeartbeatPing::query()->count());
    }

    // ──────────────────────────────────────────────────────────────────────
    // Rotation
    // ──────────────────────────────────────────────────────────────────────

    public function test_rotation_invalidates_the_old_token_and_reveals_a_new_one(): void
    {
        $user = $this->userWithTeam();
        $heartbeat = Heartbeat::factory()->create(['team_id' => $user->team_id]);
        $old = $heartbeat->regenerateToken();
        $heartbeat->save();
        $this->getJson("/api/heartbeat/{$old}")->assertOk();

        $response = $this->actingAs($user)->post(route('heartbeats.rotate-token', $heartbeat))
            ->assertRedirect(route('heartbeats.index'))
            ->assertSessionHas('newHeartbeat');
        $new = $response->getSession()->get('newHeartbeat')['token'];

        $this->assertNotSame($old, $new);
        $this->getJson("/api/heartbeat/{$old}")->assertStatus(401);
        $this->getJson("/api/heartbeat/{$new}")->assertOk();
    }

    // ──────────────────────────────────────────────────────────────────────
    // Team isolation
    // ──────────────────────────────────────────────────────────────────────

    public function test_another_teams_user_cannot_touch_a_heartbeat(): void
    {
        $owner = $this->userWithTeam();
        $intruder = $this->userWithTeam();
        $heartbeat = Heartbeat::factory()->create(['team_id' => $owner->team_id, 'name' => 'Untouched']);
        $hash = $heartbeat->token_hash;

        $statuses = [
            $this->actingAs($intruder)->put(route('heartbeats.update', $heartbeat), $this->payload(['name' => 'Hijacked']))->status(),
            $this->actingAs($intruder)->post(route('heartbeats.rotate-token', $heartbeat))->status(),
            $this->actingAs($intruder)->delete(route('heartbeats.destroy', $heartbeat))->status(),
        ];

        foreach ($statuses as $status) {
            $this->assertContains($status, [403, 404]);
        }

        $fresh = Heartbeat::withoutGlobalScopes()->find($heartbeat->id);
        $this->assertNotNull($fresh);
        $this->assertSame('Untouched', $fresh->name);
        $this->assertSame($hash, $fresh->token_hash);
    }
}
