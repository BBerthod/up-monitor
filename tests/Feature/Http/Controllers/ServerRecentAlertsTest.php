<?php

namespace Tests\Feature\Http\Controllers;

use App\Enums\InsightSeverity;
use App\Enums\InsightType;
use App\Models\Insight;
use App\Models\Server;
use App\Models\ServerMetric;
use App\Models\Team;
use App\Models\User;
use App\Services\ServerHealthDetector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ServerRecentAlertsTest extends TestCase
{
    use RefreshDatabase;

    public function test_recent_alerts_include_auto_resolved_rows_and_exclude_old_other_type_server_and_team(): void
    {
        $this->freezeSecond();
        $this->withoutVite();
        Queue::fake();
        $user = User::factory()->create(['team_id' => Team::factory()->create()->id]);
        $server = Server::factory()->create(['team_id' => $user->team_id]);
        $attributes = [
            'team_id' => $user->team_id,
            'server_id' => $server->id,
            'site' => 'example.com',
            'type' => InsightType::SERVER_HEALTH,
            'severity' => InsightSeverity::CRITICAL,
            'title' => 'Server example: CPU sustained at 100.0%',
            'payload' => ['server_id' => $server->id, 'metric' => 'cpu', 'value' => 100, 'sites' => ['example.com']],
            'detected_at' => now()->subDays(4),
            'notified_at' => null,
            'acknowledged_at' => null,
        ];
        $resolved = Insight::factory()->create($attributes);
        $metric = ServerMetric::factory()->create([
            'server_id' => $server->id,
            'cpu_percent' => 10,
            'ram_percent' => 10,
            'disk_percent' => 10,
        ]);
        app(ServerHealthDetector::class)->evaluate($server, $metric);
        $this->assertNotNull($resolved->fresh()->acknowledged_at);

        $open = Insight::factory()->create(array_merge($attributes, [
            'detected_at' => now()->subHour(),
            'payload' => ['server_id' => $server->id, 'metric' => 'disk', 'value' => 99],
        ]));
        // Include the exact 30-day boundary, even if acknowledged or snoozed.
        $boundary = Insight::factory()->create(array_merge($attributes, [
            'detected_at' => now()->subDays(30),
            'acknowledged_at' => now()->subDays(29),
            'snoozed_until' => now()->addDay(),
        ]));
        Insight::factory()->create(array_merge($attributes, ['detected_at' => now()->subDays(30)->subSecond()]));
        Insight::factory()->create(array_merge($attributes, ['type' => InsightType::TRAFFIC_CHANGE]));
        $otherServer = Server::factory()->create(['team_id' => $user->team_id]);
        Insight::factory()->create(array_merge($attributes, [
            'server_id' => $otherServer->id,
            'payload' => ['server_id' => $otherServer->id, 'metric' => 'cpu', 'value' => 100],
        ]));
        Insight::factory()->create(array_merge($attributes, ['team_id' => Team::factory()->create()->id]));

        $this->actingAs($user)->get(route('servers.show', $server))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Servers/Show')
                ->has('recentAlerts', 3)
                ->where('recentAlerts.0.id', $open->id)
                ->where('recentAlerts.0.acknowledged_at', null)
                ->where('recentAlerts.1', [
                    'id' => $resolved->id,
                    'severity' => 'critical',
                    'title' => $resolved->title,
                    'detected_at' => $resolved->detected_at->toIso8601String(),
                    'acknowledged_at' => $resolved->fresh()->acknowledged_at->toIso8601String(),
                ])
                ->where('recentAlerts.2.id', $boundary->id)
            );
    }

    public function test_recent_alerts_are_limited_to_the_twenty_latest_without_payload(): void
    {
        $this->freezeSecond();
        $this->withoutVite();
        Queue::fake();
        $user = User::factory()->create(['team_id' => Team::factory()->create()->id]);
        $server = Server::factory()->create(['team_id' => $user->team_id]);
        $alerts = collect();
        foreach (range(0, 24) as $minutes) {
            $alerts->push(Insight::factory()->create([
                'team_id' => $user->team_id,
                'server_id' => $server->id,
                'type' => InsightType::SERVER_HEALTH,
                'payload' => ['server_id' => $server->id, 'metric' => 'cpu', 'value' => 99],
                'detected_at' => now()->subMinutes($minutes),
            ]));
        }

        $this->actingAs($user)->get(route('servers.show', $server))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('recentAlerts', 20)
                ->where('recentAlerts.0.id', $alerts[0]->id)
                ->where('recentAlerts.19.id', $alerts[19]->id)
                ->missing('recentAlerts.0.payload')
            );
    }
}
