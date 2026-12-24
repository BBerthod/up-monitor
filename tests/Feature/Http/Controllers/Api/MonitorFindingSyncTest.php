<?php

namespace Tests\Feature\Http\Controllers\Api;

use App\Models\Insight;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MonitorFindingSyncTest extends TestCase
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

    private function validPayload(): array
    {
        return [
            'run_id' => '2026-11-17T06:40Z',
            'sites' => [['alias' => 'adequanto', 'domain' => 'adequanto.com']],
            'findings' => [[
                'site_alias' => 'adequanto',
                'key' => 'hsts_missing',
                'code' => 'hsts_missing',
                'severity' => 'HIGH',
                'message' => 'HSTS absent',
                'target' => null,
            ]],
        ];
    }

    // ──────────────────────────────────────────────────
    // Happy path
    // ──────────────────────────────────────────────────

    public function test_sync_returns_counts_and_states_in_the_contract_shape(): void
    {
        $user = $this->createUserWithTeam();

        Sanctum::actingAs($user, ['*']);

        $response = $this->postJson(route('api.monitor-findings.sync'), $this->validPayload());

        $insight = Insight::withoutGlobalScopes()->where('team_id', $user->team_id)->sole();

        $response->assertOk();
        $response->assertExactJson(['data' => [
            'created' => 1,
            'updated' => 0,
            'resolved' => 0,
            'reopened' => 0,
            'states' => [
                'adequanto|hsts_missing' => ['state' => 'open', 'until' => null, 'insight_id' => $insight->id],
            ],
        ]]);
        $this->assertSame('monitor', $insight->source);
    }

    public function test_run_without_findings_returns_states_as_an_object(): void
    {
        $user = $this->createUserWithTeam();

        Sanctum::actingAs($user, ['*']);

        $response = $this->postJson(route('api.monitor-findings.sync'), array_merge(
            $this->validPayload(),
            ['findings' => []],
        ));

        $response->assertOk();
        $this->assertStringContainsString('"states":{}', $response->getContent());
    }

    // ──────────────────────────────────────────────────
    // Validation errors
    // ──────────────────────────────────────────────────

    public function test_rejects_unknown_severity(): void
    {
        $user = $this->createUserWithTeam();

        Sanctum::actingAs($user, ['*']);

        $payload = $this->validPayload();
        $payload['findings'][0]['severity'] = 'BLOCKER';

        $response = $this->postJson(route('api.monitor-findings.sync'), $payload);

        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['findings.0.severity']);
    }

    public function test_rejects_finding_whose_site_alias_is_not_in_sites(): void
    {
        $user = $this->createUserWithTeam();

        Sanctum::actingAs($user, ['*']);

        $payload = $this->validPayload();
        $payload['findings'][0]['site_alias'] = 'examplestore';

        $response = $this->postJson(route('api.monitor-findings.sync'), $payload);

        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['findings.0.site_alias']);
        $this->assertSame(0, Insight::withoutGlobalScopes()->count());
    }

    // ──────────────────────────────────────────────────
    // Authentication
    // ──────────────────────────────────────────────────

    public function test_unauthenticated_request_is_rejected(): void
    {
        $response = $this->postJson(route('api.monitor-findings.sync'), $this->validPayload());

        $response->assertUnauthorized();
    }
}
