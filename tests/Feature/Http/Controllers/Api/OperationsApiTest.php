<?php

namespace Tests\Feature\Http\Controllers\Api;

use App\Models\DeployEvent;
use App\Models\Heartbeat;
use App\Models\Insight;
use App\Models\Monitor;
use App\Models\MonitorCheck;
use App\Models\MonitorIncident;
use App\Models\MonitorLighthouseScore;
use App\Models\Server;
use App\Models\ServerMetric;
use App\Models\Team;
use App\Models\User;
use App\Models\WarmRun;
use App\Models\WarmSite;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OperationsApiTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        $this->team = Team::factory()->create();
        Sanctum::actingAs(User::factory()->create(['team_id' => $this->team->id]), ['*']);
    }

    /** A monitor with a fresh check, so the scheduler looks alive. */
    private function aliveMonitor(array $attributes = []): Monitor
    {
        $monitor = Monitor::factory()->create(['team_id' => $this->team->id] + $attributes);
        MonitorCheck::factory()->create(['monitor_id' => $monitor->id, 'checked_at' => now()]);

        return $monitor;
    }

    public function test_all_endpoints_require_authentication(): void
    {
        $this->app['auth']->forgetGuards();

        foreach (['overview', 'incidents', 'insights', 'servers', 'warm-sites', 'deployments', 'heartbeats', 'lighthouse', 'failed-jobs'] as $path) {
            $this->getJson("/api/{$path}")->assertUnauthorized();
        }
    }

    private function failedJob(string $job, \DateTimeInterface $failedAt, string $exception = 'RuntimeException: boom'): string
    {
        $uuid = (string) Str::uuid();
        DB::table('failed_jobs')->insert([
            'uuid' => $uuid,
            'connection' => 'redis',
            'queue' => 'monitors',
            'payload' => json_encode(['displayName' => $job, 'data' => ['command' => 'secret-payload']]),
            'exception' => $exception,
            'failed_at' => $failedAt,
        ]);

        return $uuid;
    }

    public function test_failed_jobs_are_listed_newest_first(): void
    {
        $older = $this->failedJob('App\\Jobs\\Older', now()->subHours(3));
        $newer = $this->failedJob('App\\Jobs\\Newer', now()->subHour());

        $this->getJson('/api/failed-jobs')
            ->assertOk()
            ->assertJsonPath('total', 2)
            ->assertJsonPath('data.0.uuid', $newer)
            ->assertJsonPath('data.0.job', 'App\\Jobs\\Newer')
            ->assertJsonPath('data.0.queue', 'monitors')
            ->assertJsonPath('data.1.uuid', $older);
    }

    public function test_failed_jobs_hours_filter(): void
    {
        $this->failedJob('App\\Jobs\\Old', now()->subHours(30));
        $recent = $this->failedJob('App\\Jobs\\Recent', now()->subHour());

        $this->getJson('/api/failed-jobs')->assertJsonCount(1, 'data')->assertJsonPath('data.0.uuid', $recent);
        $this->getJson('/api/failed-jobs?hours=48')->assertJsonCount(2, 'data')->assertJsonPath('window_hours', 48);
    }

    public function test_failed_jobs_expose_only_the_truncated_first_exception_line(): void
    {
        Sanctum::actingAs(User::factory()->superAdmin()->create(['team_id' => $this->team->id]), ['*']);
        $this->failedJob('App\\Jobs\\Boom', now(), str_repeat('é', 400)."\n#0 secret-trace");

        $response = $this->getJson('/api/failed-jobs')->assertOk();

        $this->assertSame(str_repeat('é', 300), $response->json('data.0.exception'));
        $this->assertSame(['id', 'uuid', 'queue', 'job', 'failed_at', 'exception'], array_keys($response->json('data.0')));
        $this->assertStringNotContainsString('secret-', $response->getContent());
    }

    public function test_failed_jobs_exception_is_hidden_from_users_who_do_not_run_the_instance(): void
    {
        $uuid = $this->failedJob('App\\Jobs\\OtherTeam', now(), 'RuntimeException: other-team.example.com unreachable');

        foreach (['member', 'admin'] as $role) {
            Sanctum::actingAs(User::factory()->create(['team_id' => $this->team->id, 'role' => $role]), ['*']);

            $response = $this->getJson('/api/failed-jobs')
                ->assertOk()
                ->assertJsonPath('total', 1)
                ->assertJsonPath('data.0.uuid', $uuid)
                ->assertJsonPath('data.0.job', 'App\\Jobs\\OtherTeam')
                ->assertJsonPath('data.0.exception', null);
            $this->assertSame(['id', 'uuid', 'queue', 'job', 'failed_at', 'exception'], array_keys($response->json('data.0')));
            $this->assertStringNotContainsString('other-team.example.com', $response->getContent());
        }
    }

    public function test_failed_jobs_exception_is_masked_before_it_is_truncated(): void
    {
        Sanctum::actingAs(User::factory()->superAdmin()->create(['team_id' => $this->team->id]), ['*']);
        // The limit falls inside the password: cut first, it would no longer be recognized as one.
        $this->failedJob('App\\Jobs\\Boom', now(), str_repeat('x', 277).' https://user:fakePassword@example.com/repo.git');

        $exception = $this->getJson('/api/failed-jobs')->assertOk()->json('data.0.exception');

        $this->assertStringEndsWith('x https://user:***@examp', $exception);
    }

    public function test_lighthouse_ignores_stale_unauditable_and_disabled_monitors(): void
    {
        $make = function (string $url, array $attributes, int $daysOld): Monitor {
            $monitor = Monitor::factory()->create(['team_id' => $this->team->id, 'url' => $url, 'lighthouse_enabled' => true, ...$attributes]);
            MonitorLighthouseScore::factory()->create([
                'monitor_id' => $monitor->id,
                'performance' => 30,
                'scored_at' => now()->subDays($daysOld),
            ]);

            return $monitor;
        };

        $fresh = $make('https://example.com/', [], 1);
        $make('https://example.com/stale/', [], 40);
        $make('https://example.com/go/offer', [], 1);
        $make('https://example.com/off/', ['lighthouse_enabled' => false], 1);
        $make('https://example.com/paused/', ['is_active' => false], 1);

        $response = $this->getJson('/api/lighthouse?below=60')->assertOk();

        $response->assertJsonPath('monitors_scored', 1);
        $response->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.monitor_id', $fresh->id);
    }

    public function test_lighthouse_returns_the_lcp_element(): void
    {
        $monitor = Monitor::factory()->create(['team_id' => $this->team->id, 'url' => 'https://example.com/', 'lighthouse_enabled' => true]);
        MonitorLighthouseScore::factory()->create([
            'monitor_id' => $monitor->id,
            'performance' => 30,
            'lcp_element' => 'body > div.fc-dialog-container',
            'scored_at' => now(),
        ]);

        $this->getJson('/api/lighthouse?below=60')
            ->assertOk()
            ->assertJsonPath('data.0.lcp_element', 'body > div.fc-dialog-container');
    }

    public function test_overview_is_ok_when_everything_is_healthy(): void
    {
        $this->aliveMonitor();

        $response = $this->getJson('/api/overview');

        $response->assertOk()
            ->assertJsonPath('verdict', 'ok')
            ->assertJsonPath('attention', [])
            ->assertJsonPath('monitors.active', 1)
            ->assertJsonStructure([
                'generated_at', 'verdict', 'attention', 'monitors', 'incidents', 'insights',
                'servers', 'warming', 'deployments', 'heartbeats', 'lighthouse', 'queues',
            ]);
    }

    public function test_overview_is_critical_when_no_monitor_has_checked_recently(): void
    {
        Monitor::factory()->create(['team_id' => $this->team->id]);

        $this->getJson('/api/overview')
            ->assertOk()
            ->assertJsonPath('verdict', 'critical')
            ->assertJsonFragment(['title' => 'Aucun check de monitor récent']);
    }

    public function test_open_incident_is_critical_and_listed(): void
    {
        $monitor = $this->aliveMonitor(['name' => 'Site A']);
        MonitorIncident::factory()->create(['monitor_id' => $monitor->id, 'started_at' => now()->subMinutes(45)]);

        $response = $this->getJson('/api/overview');

        $response->assertOk()
            ->assertJsonPath('verdict', 'critical')
            ->assertJsonPath('monitors.down_now', 1)
            ->assertJsonPath('incidents.open', 1)
            ->assertJsonFragment(['title' => 'Incident ouvert: Site A']);
    }

    public function test_incidents_endpoint_filters_by_status_and_window(): void
    {
        $monitor = $this->aliveMonitor();
        MonitorIncident::factory()->create(['monitor_id' => $monitor->id, 'started_at' => now()->subHours(2)]);
        MonitorIncident::factory()->resolved()->create(['monitor_id' => $monitor->id, 'started_at' => now()->subHours(5)]);
        MonitorIncident::factory()->resolved()->create(['monitor_id' => $monitor->id, 'started_at' => now()->subDays(10)]);

        $this->getJson('/api/incidents?status=open')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/incidents?status=resolved&hours=24')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/incidents?hours=24')->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_incidents_endpoint_exposes_response_body_excerpt(): void
    {
        $monitor = $this->aliveMonitor();
        $body = '{"status":"error","failed":["scheduler"]}';
        MonitorIncident::factory()->create(['monitor_id' => $monitor->id, 'response_body_excerpt' => $body]);
        MonitorIncident::factory()->create(['monitor_id' => $monitor->id, 'started_at' => now()->subHours(3)]);

        $this->getJson('/api/incidents')
            ->assertOk()
            ->assertJsonPath('data.0.response_body_excerpt', $body)
            ->assertJsonPath('data.1.response_body_excerpt', null);
    }

    public function test_incidents_endpoint_exposes_network_error_detail(): void
    {
        $monitor = $this->aliveMonitor();
        $detail = ['type' => 'timeout', 'errno' => 28, 'message' => 'cURL error 28: Operation timed out', 'timings_ms' => ['namelookup' => 12, 'connect' => 46, 'appconnect' => 0, 'total' => 10001]];
        MonitorIncident::factory()->create(['monitor_id' => $monitor->id, 'network_error_detail' => $detail]);
        MonitorIncident::factory()->create(['monitor_id' => $monitor->id, 'started_at' => now()->subHours(3)]);

        $this->getJson('/api/incidents')
            ->assertOk()
            ->assertJsonPath('data.0.network_error_detail', $detail)
            ->assertJsonPath('data.1.network_error_detail', null);
    }

    public function test_incidents_of_other_teams_are_not_visible(): void
    {
        $other = Monitor::factory()->create();
        MonitorIncident::factory()->create(['monitor_id' => $other->id]);

        $this->getJson('/api/incidents')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_insights_default_to_open_and_critical_first(): void
    {
        Insight::factory()->create(['team_id' => $this->team->id, 'severity' => 'info', 'title' => 'Info one']);
        Insight::factory()->create(['team_id' => $this->team->id, 'severity' => 'critical', 'title' => 'Critical one']);
        Insight::factory()->acknowledged()->create(['team_id' => $this->team->id, 'severity' => 'critical', 'title' => 'Done']);
        Insight::factory()->create(['team_id' => Team::factory()->create()->id, 'severity' => 'critical', 'title' => 'Other team']);

        $response = $this->getJson('/api/insights');

        $response->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.title', 'Critical one')
            ->assertJsonPath('counts_by_severity.critical', 1);
    }

    public function test_server_states_are_derived_from_latest_metric(): void
    {
        $healthy = Server::factory()->create(['team_id' => $this->team->id, 'name' => 'healthy']);
        ServerMetric::factory()->create(['server_id' => $healthy->id, 'cpu_percent' => 10, 'ram_percent' => 30, 'disk_percent' => 40, 'captured_at' => now()]);

        $full = Server::factory()->create(['team_id' => $this->team->id, 'name' => 'full-disk']);
        ServerMetric::factory()->create(['server_id' => $full->id, 'cpu_percent' => 10, 'ram_percent' => 30, 'disk_percent' => 99, 'captured_at' => now()]);

        $silent = Server::factory()->create(['team_id' => $this->team->id, 'name' => 'silent']);
        ServerMetric::factory()->create(['server_id' => $silent->id, 'captured_at' => now()->subHours(3)]);

        $states = collect($this->getJson('/api/servers')->assertOk()->json())->pluck('state', 'name');

        $this->assertSame('ok', $states['healthy']);
        $this->assertSame('critical', $states['full-disk']);
        $this->assertSame('silent', $states['silent']);
    }

    public function test_silent_server_is_reported_in_attention(): void
    {
        $this->aliveMonitor();
        $server = Server::factory()->create(['team_id' => $this->team->id, 'name' => 'ghost']);
        ServerMetric::factory()->create(['server_id' => $server->id, 'captured_at' => now()->subHours(2)]);

        $this->getJson('/api/overview')
            ->assertOk()
            ->assertJsonPath('verdict', 'critical')
            ->assertJsonFragment(['title' => 'Serveur muet: ghost']);
    }

    public function test_server_metrics_endpoint_summarises_the_window(): void
    {
        $server = Server::factory()->create(['team_id' => $this->team->id]);
        ServerMetric::factory()->create(['server_id' => $server->id, 'cpu_percent' => 20, 'captured_at' => now()->subHour()]);
        ServerMetric::factory()->create(['server_id' => $server->id, 'cpu_percent' => 60, 'captured_at' => now()->subMinutes(5)]);

        $this->getJson("/api/servers/{$server->id}/metrics?hours=24")
            ->assertOk()
            ->assertJsonPath('summary.points', 2)
            ->assertJsonPath('summary.cpu_max', 60);
    }

    public function test_warming_flags_overdue_and_failed_sites(): void
    {
        $this->aliveMonitor();
        WarmSite::factory()->create(['team_id' => $this->team->id, 'name' => 'Stale warm', 'frequency_minutes' => 60, 'last_warmed_at' => now()->subHours(6)]);
        $failing = WarmSite::factory()->create(['team_id' => $this->team->id, 'name' => 'Failing warm', 'frequency_minutes' => 60, 'last_warmed_at' => now()]);
        WarmRun::factory()->failed()->create(['warm_site_id' => $failing->id, 'started_at' => now()->subMinutes(5)]);
        WarmSite::factory()->inactive()->create(['team_id' => $this->team->id, 'name' => 'Off warm']);

        $response = $this->getJson('/api/overview');

        $response->assertOk()
            ->assertJsonFragment(['title' => 'Cache warming en retard: Stale warm'])
            ->assertJsonFragment(['title' => 'Dernier warming en échec: Failing warm'])
            ->assertJsonPath('warming.total', 3)
            ->assertJsonPath('warming.active', 2)
            ->assertJsonPath('warming.disabled.0', 'Off warm');
    }

    public function test_warm_runs_endpoint_lists_runs(): void
    {
        $site = WarmSite::factory()->create(['team_id' => $this->team->id]);
        WarmRun::factory()->count(3)->create(['warm_site_id' => $site->id]);

        $this->getJson("/api/warm-sites/{$site->id}/runs?limit=2")
            ->assertOk()
            ->assertJsonCount(2, 'data');
    }

    public function test_warming_overview_exposes_verified_and_first_access_hit_ratio(): void
    {
        $this->aliveMonitor();
        $site = WarmSite::factory()->create(['team_id' => $this->team->id, 'last_warmed_at' => now()]);
        WarmRun::factory()->create([
            'warm_site_id' => $site->id,
            'urls_total' => 100,
            'urls_hit' => 0,
            'urls_miss' => 100,
            'urls_error' => 0,
            'verify_total' => 10,
            'verify_hit' => 9,
            'started_at' => now()->subMinutes(5),
        ]);

        $run = $this->getJson('/api/overview')->assertOk()->json('warming.data.0.latest_completed_run');

        $this->assertSame(0.9, $run['hit_ratio']);
        $this->assertEquals(0.0, $run['first_access_hit_ratio']);
        $this->assertSame(10, $run['verify_total']);
    }

    public function test_failed_deployment_is_critical(): void
    {
        $this->aliveMonitor();
        DeployEvent::create([
            'team_id' => $this->team->id,
            'application_id' => 'app-1',
            'application_name' => 'Wexample',
            'commit_sha' => 'abcdef1234567890',
            'deployed_at' => now()->subHour(),
            'smoke_test_status' => 'failed',
            'smoke_test_results' => [['url' => 'https://example.com', 'ok' => false]],
            'rollback_triggered' => true,
        ]);
        DeployEvent::create([
            'team_id' => $this->team->id,
            'application_id' => 'app-2',
            'application_name' => 'Old',
            'deployed_at' => now()->subDays(10),
            'smoke_test_status' => 'failed',
        ]);

        $this->getJson('/api/overview')
            ->assertOk()
            ->assertJsonPath('verdict', 'critical')
            ->assertJsonPath('deployments.counts_by_status.failed', 1)
            ->assertJsonFragment(['title' => 'Déploiement KO: Wexample']);

        $this->getJson('/api/deployments?status=failed&hours=2')->assertOk()->assertJsonCount(1, 'data');
    }

    private function deploy(string $app, string $status, int $hoursAgo, ?string $commit = 'abcdef1234567890'): DeployEvent
    {
        return DeployEvent::create([
            'team_id' => $this->team->id,
            'application_id' => $app,
            'application_name' => $app,
            'commit_sha' => $commit,
            'deployed_at' => now()->subHours($hoursAgo),
            'smoke_test_status' => $status,
        ]);
    }

    public function test_failed_deployment_followed_by_a_success_is_recovered(): void
    {
        $this->aliveMonitor();
        $this->deploy('aiguik-api', 'failed', 5);
        $this->deploy('aiguik-api', 'failed', 4);
        $this->deploy('aiguik-api', 'passed', 3);

        $response = $this->getJson('/api/overview')->assertOk()
            ->assertJsonPath('verdict', 'ok')
            ->assertJsonPath('attention', [])
            ->assertJsonCount(2, 'deployments.recovered_failures')
            ->assertJsonCount(3, 'deployments.data');
        $this->assertSame(2, $response->json('deployments.counts_by_status.failed'));
    }

    public function test_empty_commit_is_not_shown_in_the_attention_detail(): void
    {
        $this->aliveMonitor();
        $this->deploy('aiguik-api', 'failed', 1, null);

        $detail = collect($this->getJson('/api/overview')->json('attention'))->firstWhere('area', 'deployments')['detail'];

        $this->assertSame('smoke tests failed', $detail);
    }

    public function test_failed_latest_deployment_is_reported_once_per_application(): void
    {
        $this->aliveMonitor();
        $this->deploy('aiguik-api', 'failed', 5);
        $this->deploy('aiguik-api', 'failed', 4);

        $response = $this->getJson('/api/overview')->assertOk()
            ->assertJsonPath('verdict', 'critical')
            ->assertJsonCount(0, 'deployments.recovered_failures');

        $titles = collect($response->json('attention'))->where('area', 'deployments')->pluck('title');
        $this->assertSame(['Déploiement KO: aiguik-api'], $titles->all());
    }

    public function test_deployments_and_their_counts_are_limited_to_the_token_team(): void
    {
        $this->aliveMonitor();
        $other = Team::factory()->create();
        $event = fn (?int $teamId, string $name): DeployEvent => DeployEvent::create([
            'team_id' => $teamId,
            'application_id' => 'app-example',
            'application_name' => $name,
            'deployed_at' => now()->subHour(),
            'smoke_test_status' => 'failed',
        ]);
        $mine = $event($this->team->id, 'Example A');
        $event($other->id, 'Example B');
        $event($other->id, 'Example B');
        $event(null, 'Example unattributed');

        $this->getJson('/api/deployments')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $mine->id)
            ->assertJsonPath('counts_by_status.failed', 1);

        $this->getJson('/api/overview')
            ->assertOk()
            ->assertJsonCount(1, 'deployments.data')
            ->assertJsonPath('deployments.data.0.id', $mine->id)
            ->assertJsonPath('deployments.counts_by_status.failed', 1)
            ->assertJsonFragment(['title' => 'Déploiement KO: Example A'])
            ->assertJsonMissing(['title' => 'Déploiement KO: Example B'])
            ->assertJsonMissing(['title' => 'Déploiement KO: Example unattributed']);
    }

    public function test_user_without_team_sees_no_deployment_through_the_api(): void
    {
        Sanctum::actingAs(User::factory()->create(['team_id' => null]), ['*']);
        DeployEvent::create([
            'team_id' => null,
            'application_id' => 'app-example',
            'application_name' => 'Example unattributed',
            'deployed_at' => now()->subHour(),
            'smoke_test_status' => 'failed',
        ]);

        $this->getJson('/api/deployments')
            ->assertOk()
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('counts_by_status', []);
    }

    public function test_failed_dokploy_webhook_does_not_leak_the_git_token_through_the_api(): void
    {
        $this->aliveMonitor();
        config()->set('services.dokploy.webhook_secret', 'valid-secret');
        $token = 'ghs_FAKE_eyJhbGciOiJIUzI1NiJ9.eyJmYWtlIjoicGF5bG9hZCJ9.c2lnbmF0dXJl';

        $this->postJson(route('api.deploy-hooks.dokploy'), [
            'applicationName' => 'Example',
            'buildLink' => 'https://dokploy.example/dashboard/project/p1/environment/e1/services/application/app123?tab=deployments',
            'timestamp' => now()->toIso8601String(),
            'status' => 'error',
            'errorMessage' => 'git clone --branch main --depth 1  https\://oauth2\:'.$token.'@github.com/Owner/Repo.git /tmp/x',
        ], ['X-Dokploy-Secret' => 'valid-secret'])->assertOk();

        foreach (['/api/deployments', '/api/overview'] as $path) {
            $body = $this->getJson($path)->assertOk()->getContent();

            $this->assertStringNotContainsString('ghs_FAKE', $body);
            $this->assertStringNotContainsString('eyJhbGci', $body);
        }

        $this->getJson('/api/deployments')->assertJsonFragment(['passed' => false]);
    }

    public function test_overdue_heartbeat_is_reported_and_unstarted_one_is_not(): void
    {
        $this->aliveMonitor();
        Heartbeat::factory()->overdue()->create(['team_id' => $this->team->id, 'name' => 'nightly-build']);
        Heartbeat::factory()->create(['team_id' => $this->team->id, 'name' => 'never', 'last_ping_at' => null]);

        $this->getJson('/api/heartbeats')
            ->assertOk()
            ->assertJsonPath('total', 2)
            ->assertJsonPath('overdue', 1);

        $this->getJson('/api/overview')
            ->assertOk()
            ->assertJsonFragment(['title' => 'Heartbeat manqué: nightly-build']);
    }

    public function test_responses_never_leak_secrets(): void
    {
        $this->aliveMonitor();
        $server = Server::factory()->create(['team_id' => $this->team->id, 'metrics_token' => 'SECRET-DOKPLOY-TOKEN']);
        ServerMetric::factory()->create(['server_id' => $server->id]);
        Heartbeat::factory()->create(['team_id' => $this->team->id]);

        $body = $this->getJson('/api/overview')->assertOk()->getContent();

        $this->assertStringNotContainsString('SECRET-DOKPLOY-TOKEN', $body);
        $this->assertStringNotContainsString('token_hash', $body);
        $this->assertStringNotContainsString('metrics_token', $body);
    }
}
