<?php

namespace Tests\Feature\Security;

use App\Models\Monitor;
use App\Models\Site;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LinkMonitorsApiIsolationTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_the_callers_team_is_processed_and_reported(): void
    {
        $teamA = Team::factory()->create();
        $teamB = Team::factory()->create();
        $user = User::factory()->create(['team_id' => $teamA->id]);

        Site::factory()->create(['team_id' => $teamA->id, 'primary_domain' => 'a-site.example', 'domains' => ['a-site.example']]);
        Site::factory()->create(['team_id' => $teamB->id, 'primary_domain' => 'b-site.example', 'domains' => ['b-site.example']]);
        $monitorA = Monitor::factory()->for($teamA)->create(['name' => 'Mine', 'url' => 'https://a-site.example/', 'site_id' => null]);
        $monitorB = Monitor::factory()->for($teamB)->create(['name' => 'Theirs', 'url' => 'https://b-site.example/', 'site_id' => null]);

        Sanctum::actingAs($user, ['*']);

        $response = $this->postJson('/api/sites/link-monitors');

        $response->assertOk();
        $this->assertStringContainsString('a-site.example', $response->json('output'));
        $this->assertStringNotContainsString('b-site.example', $response->json('output'));
        $this->assertStringNotContainsString('Theirs', $response->json('output'));
        $this->assertNotNull(Monitor::withoutGlobalScopes()->find($monitorA->id)->site_id);
        $this->assertNull(Monitor::withoutGlobalScopes()->find($monitorB->id)->site_id);
    }
}
