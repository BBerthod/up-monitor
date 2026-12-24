<?php

namespace Tests\Feature\Http\Controllers;

use App\Models\Monitor;
use App\Models\MonitorIncident;
use App\Models\NotificationChannel;
use App\Models\Server;
use App\Models\Site;
use App\Models\StatusPage;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\AuthenticatesWithSessionCookie;
use Tests\TestCase;

/**
 * Feature tests for the session-authenticated search route used by the
 * global search (GlobalSearch.vue).
 *
 * Covers:
 *  - a web session reaches the route, while the token-only /api/search still
 *    turns that same session away
 *  - guests are not served
 *  - team isolation across every result group
 */
class SearchWebRouteTest extends TestCase
{
    use AuthenticatesWithSessionCookie;
    use RefreshDatabase;

    // ──────────────────────────────────────────────────
    // Helpers
    // ──────────────────────────────────────────────────

    private function createUserWithTeam(): User
    {
        $team = Team::factory()->create();

        return User::factory()->create(['team_id' => $team->id]);
    }

    /**
     * One record per search group, all matching the given term.
     *
     * @return array<string, int> record id keyed by response group
     */
    private function seedSearchableRecords(Team $team, string $term): array
    {
        $monitor = Monitor::factory()->for($team)->create([
            'name' => "{$term} monitor",
            'url' => 'https://example.com/'.$team->id,
        ]);

        return [
            'monitors' => $monitor->id,
            'incidents' => MonitorIncident::factory()->create(['monitor_id' => $monitor->id])->id,
            'notification_channels' => NotificationChannel::factory()->for($team)->create(['name' => "{$term} channel"])->id,
            'status_pages' => StatusPage::factory()->for($team)->create(['name' => "{$term} page"])->id,
            'sites' => Site::factory()->for($team)->create(['alias' => "{$term}-site"])->id,
            'servers' => Server::factory()->for($team)->create(['name' => "{$term}-server"])->id,
        ];
    }

    // ──────────────────────────────────────────────────
    // Session authentication
    // ──────────────────────────────────────────────────

    public function test_session_user_gets_results(): void
    {
        $user = $this->createUserWithTeam();
        $ids = $this->seedSearchableRecords($user->team, 'shared-term');

        $response = $this->actingAs($user)->getJson(route('search', ['q' => 'shared-term']));

        $response->assertOk();

        foreach ($ids as $group => $id) {
            $this->assertSame([$id], array_column($response->json($group), 'id'), "group {$group}");
        }
    }

    public function test_browser_session_cookie_reaches_search_but_not_the_token_api(): void
    {
        $user = $this->createUserWithTeam();
        $monitor = Monitor::factory()->for($user->team)->create(['name' => 'shared-term monitor']);

        $this->withSessionCookieFor($user)
            ->getJson(route('search', ['q' => 'shared-term']))
            ->assertOk()
            ->assertJsonPath('monitors.0.id', $monitor->id);

        // The regression this route fixes: /api/search only accepts a token.
        $this->withSessionCookieFor($user)
            ->getJson(route('api.search', ['q' => 'shared-term']))
            ->assertUnauthorized();
    }

    // ──────────────────────────────────────────────────
    // Auth guard
    // ──────────────────────────────────────────────────

    public function test_guest_json_request_is_rejected(): void
    {
        $this->getJson(route('search', ['q' => 'example']))->assertUnauthorized();
    }

    public function test_guest_browser_request_is_redirected_to_login(): void
    {
        $this->get(route('search', ['q' => 'example']))->assertRedirect(route('login'));
    }

    // ──────────────────────────────────────────────────
    // Team isolation — every group
    // ──────────────────────────────────────────────────

    public function test_results_are_team_scoped_in_every_group(): void
    {
        $userA = $this->createUserWithTeam();
        $userB = $this->createUserWithTeam();

        $idsA = $this->seedSearchableRecords($userA->team, 'shared-term');
        $idsB = $this->seedSearchableRecords($userB->team, 'shared-term');

        $response = $this->actingAs($userA)->getJson(route('search', ['q' => 'shared-term']));

        $response->assertOk();

        foreach ($idsB as $group => $idB) {
            $returned = array_column($response->json($group), 'id');

            $this->assertContains($idsA[$group], $returned, "group {$group}: own record missing");
            $this->assertNotContains($idB, $returned, "group {$group}: other team leaked");
        }
    }
}
