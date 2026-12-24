<?php

namespace Tests\Feature\Security;

use App\Enums\InsightSeverity;
use App\Enums\InsightType;
use App\Models\Heartbeat;
use App\Models\Insight;
use App\Models\Server;
use App\Models\ServerMetric;
use App\Models\Team;
use App\Models\User;
use App\Services\ServerHealthDetector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Several alert guards find "their" insight by an id kept in the payload. An
 * insight pushed through POST /api/insights must never be able to stand in for
 * one of those rows, or a team could silence or read the alerts of another.
 */
class InsightIngestionTeamIsolationTest extends TestCase
{
    use RefreshDatabase;

    private function actAsOtherTeam(): User
    {
        $user = User::factory()->create(['team_id' => Team::factory()->create()->id]);
        Sanctum::actingAs($user, ['*']);

        return $user;
    }

    /** @param  array<string, mixed>  $payload */
    private function ingest(InsightType $type, array $payload): \Illuminate\Testing\TestResponse
    {
        return $this->postJson(route('api.insights.store'), [
            'type' => $type->value,
            'severity' => InsightSeverity::CRITICAL->value,
            'title' => 'Pushed insight',
            'site' => 'example.com',
            'payload' => $payload,
        ]);
    }

    /** @return array<string, array{InsightType, array<string, mixed>}> */
    public static function instanceOwnedInsights(): array
    {
        return [
            'server heartbeat' => [InsightType::SERVER_HEALTH, ['server_id' => 1, 'metric' => 'heartbeat']],
            'server metric' => [InsightType::SERVER_HEALTH, ['server_id' => 1, 'metric' => 'disk']],
            'container' => [InsightType::CONTAINER_HEALTH, ['server_id' => 1, 'container_key' => 'web', 'rule' => 'down']],
            'missed heartbeat' => [InsightType::HEARTBEAT_MISSED, ['heartbeat_id' => 1]],
            'failed heartbeat' => [InsightType::HEARTBEAT_FAILED, ['heartbeat_id' => 1]],
            'warming' => [InsightType::WARMING_DISABLED, ['warm_site_id' => 1]],
            'vikunja mapping' => [InsightType::VIKUNJA_UNMAPPED_SITE, ['site_id' => 1]],
        ];
    }

    /** @param  array<string, mixed>  $payload */
    #[DataProvider('instanceOwnedInsights')]
    public function test_types_raised_only_by_up_itself_are_refused(InsightType $type, array $payload): void
    {
        $this->actAsOtherTeam();

        $this->ingest($type, $payload)->assertUnprocessable()->assertJsonValidationErrors(['type']);

        $this->assertDatabaseCount('insights', 0);
    }

    public function test_the_orphan_monitor_marker_of_a_team_cannot_be_pushed(): void
    {
        $this->actAsOtherTeam();

        $this->ingest(InsightType::HEALTH_DROP, ['marker' => 'orphan_monitors:team:1'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['payload.marker']);

        $this->assertDatabaseCount('insights', 0);
    }

    public function test_the_types_pushed_by_the_monitor_report_are_still_accepted(): void
    {
        $this->actAsOtherTeam();

        foreach ([InsightType::SSL_EXPIRY, InsightType::DOMAIN_EXPIRY, InsightType::UPTIME_INCIDENT, InsightType::HEALTH_DROP] as $type) {
            $this->ingest($type, ['days_remaining' => 7])->assertCreated();
        }

        $this->assertDatabaseCount('insights', 4);
    }

    public function test_another_team_cannot_silence_the_silent_server_alert(): void
    {
        $server = Server::factory()->create();
        ServerMetric::factory()->for($server)->create(['captured_at' => now()->subHour()]);

        $this->actAsOtherTeam();
        $this->ingest(InsightType::SERVER_HEALTH, ['server_id' => $server->id, 'metric' => 'heartbeat']);
        $this->app['auth']->forgetGuards();

        $this->artisan('servers:heartbeat-check')->assertExitCode(0);

        $this->assertDatabaseHas('insights', ['team_id' => $server->team_id, 'server_id' => $server->id]);
    }

    public function test_the_server_detector_ignores_a_row_of_another_team(): void
    {
        $server = Server::factory()->create();
        $foreign = Insight::factory()->create([
            'team_id' => Team::factory()->create()->id,
            'type' => InsightType::SERVER_HEALTH->value,
            'title' => 'Foreign row',
            'payload' => ['server_id' => $server->id, 'metric' => 'disk'],
            'detected_at' => now()->subMonth(),
            'snoozed_until' => now()->addMonth(),
        ]);
        $metric = ServerMetric::factory()->for($server)->create(['disk_percent' => 99, 'ram_percent' => 10, 'cpu_percent' => 10]);

        $this->assertSame(1, app(ServerHealthDetector::class)->evaluate($server, $metric));

        $this->assertSame($foreign->team_id, $foreign->fresh()->team_id);
        $this->assertSame('Foreign row', $foreign->fresh()->title);
    }

    public function test_the_heartbeat_refresh_never_writes_into_a_row_of_another_team(): void
    {
        $heartbeat = Heartbeat::factory()->overdue()->create(['name' => 'private job', 'alerted_at' => now()->subHour()]);
        $foreign = Insight::factory()->create([
            'team_id' => Team::factory()->create()->id,
            'type' => InsightType::HEARTBEAT_MISSED->value,
            'title' => 'Foreign row',
            'payload' => ['heartbeat_id' => $heartbeat->id],
        ]);

        $this->artisan('heartbeats:check')->assertExitCode(0);

        $this->assertSame('Foreign row', $foreign->fresh()->title);
    }
}
