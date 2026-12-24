<?php

namespace Tests\Feature\Http\Controllers\Api;

use App\Events\ContainersSnapshotReceived;
use App\Models\Heartbeat;
use App\Models\Server;
use App\Models\ServerContainer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ContainerSnapshotControllerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Event::fake([ContainersSnapshotReceived::class]);
        $this->travelTo(Carbon::parse($this->snapshot()['captured_at']));
    }

    public function test_rejects_missing_or_unknown_token_with_401(): void
    {
        $this->postSnapshot([])->assertUnauthorized();
        $this->postSnapshot([], 'unknown-example-token')->assertUnauthorized();
        $this->assertDatabaseCount('server_containers', 0);
    }

    public function test_rejects_inactive_server(): void
    {
        [$server, $token] = $this->makeActiveServerWithToken();
        $server->update(['is_active' => false]);

        $this->postSnapshot([], $token)->assertUnauthorized();
    }

    public function test_validates_payload_with_422(): void
    {
        [, $token] = $this->makeActiveServerWithToken();
        $snapshot = $this->snapshot();
        $snapshot['containers'][0]['state'] = 'unknown';
        $this->postSnapshot($snapshot, $token)->assertUnprocessable()->assertJsonValidationErrors('containers.0.state');

        $snapshot = $this->snapshot();
        $snapshot['containers'] = array_fill(0, 1001, $snapshot['containers'][0]);
        $this->postSnapshot($snapshot, $token)->assertUnprocessable()->assertJsonValidationErrors('containers');
        $this->assertDatabaseCount('server_containers', 0);

        $snapshot = $this->snapshot();
        $snapshot['padding'] = str_repeat('x', 2 * 1024 * 1024);
        $this->postSnapshot($snapshot, $token)->assertStatus(413);
    }

    public function test_accepts_fixture_and_returns_counts(): void
    {
        [$server, $token] = $this->makeActiveServerWithToken();

        $response = $this->postSnapshot($this->snapshot(), $token)->assertCreated()->assertJsonPath('services', 7);

        $this->assertGreaterThanOrEqual(1, $response->json('events'));
        $this->assertDatabaseCount('server_containers', 7);
        $this->assertDatabaseCount('container_metrics', 7);
        $this->assertSame(160820, Cache::get('containers:host:'.$server->id)['mem_total_mb']);
        $this->assertSame(64, Cache::get('containers:host:'.$server->id)['nproc']);
        $this->assertNotNull(Cache::get('containers:last:'.$server->id));
    }

    public function test_rejects_snapshot_captured_in_the_future(): void
    {
        [, $token] = $this->makeActiveServerWithToken();
        $snapshot = $this->snapshot();
        $snapshot['captured_at'] = now()->addMinutes(5)->addSecond()->toIso8601String();

        $this->postSnapshot($snapshot, $token)->assertUnprocessable()->assertJsonValidationErrors('captured_at');
        $this->assertDatabaseCount('server_containers', 0);
    }

    public function test_rejects_snapshot_captured_too_long_ago(): void
    {
        [, $token] = $this->makeActiveServerWithToken();
        $snapshot = $this->snapshot();
        $snapshot['captured_at'] = now()->subDay()->subSecond()->toIso8601String();

        $this->postSnapshot($snapshot, $token)->assertUnprocessable()->assertJsonValidationErrors('captured_at');
        $this->assertDatabaseCount('server_containers', 0);
    }

    #[DataProvider('captureWindowBoundaries')]
    public function test_accepts_snapshot_at_capture_window_boundaries(string $capturedAt): void
    {
        [, $token] = $this->makeActiveServerWithToken();
        $snapshot = $this->snapshot();
        $snapshot['captured_at'] = $capturedAt;

        $this->postSnapshot($snapshot, $token)->assertCreated();
    }

    public static function captureWindowBoundaries(): array
    {
        return [
            'one day ago' => ['2026-11-08T16:00:00Z'],
            'five minutes ahead' => ['2026-11-09T16:05:00Z'],
        ];
    }

    public function test_accepts_a_container_in_removing_state(): void
    {
        [, $token] = $this->makeActiveServerWithToken();
        $snapshot = $this->snapshot();
        $snapshot['containers'] = [$snapshot['containers'][7]];
        $snapshot['containers'][0]['state'] = 'removing';
        $snapshot['services'] = [];
        $snapshot['tasks'] = [];

        $this->postSnapshot($snapshot, $token)->assertCreated();
        $this->assertDatabaseHas('server_containers', [
            'key' => 'container:tool-example', 'state' => 'removing', 'cpu_percent' => 0, 'mem_used_mb' => 0,
        ]);
    }

    #[DataProvider('invalidDockerNames')]
    public function test_rejects_service_names_outside_docker_charset(string $field, string $name): void
    {
        [, $token] = $this->makeActiveServerWithToken();
        $snapshot = $this->snapshot();
        data_set($snapshot, $field, $name);

        $this->postSnapshot($snapshot, $token)->assertUnprocessable()->assertJsonValidationErrors($field);
        $this->assertDatabaseCount('server_containers', 0);
    }

    public static function invalidDockerNames(): iterable
    {
        foreach (['containers.0.name', 'containers.0.swarm_service', 'containers.0.compose_project', 'containers.0.compose_service', 'services.0.name', 'tasks.0.service'] as $field) {
            foreach (["app-example\nforged-title", '<https://example.com|app-example>', '[app-example](https://example.com)', '-app-example', 'app example'] as $index => $name) {
                yield $field.'-'.$index => [$field, $name];
            }
        }
    }

    public function test_container_ingest_throttle_is_not_shared_with_other_public_routes(): void
    {
        [, $token] = $this->makeActiveServerWithToken();
        $heartbeatToken = 'heartbeat-example-token';
        Heartbeat::factory()->create(['token_hash' => Heartbeat::hashToken($heartbeatToken)]);

        for ($i = 0; $i < 6; $i++) {
            $this->getJson(route('api.heartbeat.ping.token', ['token' => $heartbeatToken]))->assertOk();
        }

        $this->postSnapshot($this->snapshot(), $token)->assertCreated();
    }

    public function test_container_ingest_throttle_is_limited_per_bearer_token(): void
    {
        [, $firstToken] = $this->makeActiveServerWithToken();
        [, $secondToken] = $this->makeActiveServerWithToken();
        $snapshot = $this->snapshot();
        $this->postSnapshot($snapshot, $firstToken)->assertCreated();

        for ($i = 0; $i < 5; $i++) {
            $this->postSnapshot($snapshot, $firstToken)->assertOk();
        }

        $this->postSnapshot($snapshot, $firstToken)->assertTooManyRequests();
        $this->postSnapshot($snapshot, $secondToken)->assertCreated();
    }

    public function test_deduplicates_within_30_seconds(): void
    {
        [, $token] = $this->makeActiveServerWithToken();
        $this->postSnapshot($this->snapshot(), $token)->assertCreated();
        $events = DB::table('container_events')->count();

        $this->postSnapshot($this->snapshot(), $token)->assertOk()->assertJsonPath('deduplicated', true);
        $this->assertDatabaseCount('server_containers', 7);
        $this->assertDatabaseCount('container_metrics', 7);
        $this->assertDatabaseCount('container_events', $events);

        $this->travel(31)->seconds();
        $this->postSnapshot($this->snapshot(), $token)->assertCreated()->assertJsonPath('events', 0);
    }

    public function test_unknown_fields_are_not_stored(): void
    {
        [, $token] = $this->makeActiveServerWithToken();
        $snapshot = $this->snapshot();
        $snapshot['containers'][0]['env'] = ['SECRET_SENTINEL' => 'do-not-store-example'];

        $this->postSnapshot($snapshot, $token)->assertCreated();

        foreach (['server_containers', 'container_metrics', 'container_events'] as $table) {
            $this->assertStringNotContainsString('do-not-store-example', json_encode(DB::table($table)->get(), JSON_THROW_ON_ERROR));
        }
        $this->assertArrayNotHasKey('env', ServerContainer::firstOrFail()->getAttributes());
    }

    public function test_broadcasts_snapshot_event(): void
    {
        $this->travelTo(Carbon::parse($this->snapshot()['captured_at']));
        [$server, $token] = $this->makeActiveServerWithToken();

        $this->postSnapshot($this->snapshot(), $token)->assertCreated();

        Event::assertDispatched(ContainersSnapshotReceived::class, function (ContainersSnapshotReceived $event) use ($server): bool {
            $this->assertSame('private-team.'.$server->team_id, $event->broadcastOn()->name);
            $this->assertSame('server.containers.received', $event->broadcastAs());
            // No stopped_failed warning yet: the failed cron has only just been seen stopped.
            $this->assertSame([
                'server' => ['id' => $server->id, 'name' => $server->name],
                'counts' => ['total' => 7, 'critical' => 0, 'warning' => 1],
                'captured_at' => '2026-11-09T16:00:00+00:00',
            ], $event->broadcastWith());

            return true;
        });

        DB::table('insights')->insert([
            [
                'team_id' => $server->team_id, 'server_id' => $server->id, 'site' => 'example.com',
                'type' => 'container_health', 'severity' => 'critical', 'title' => 'Example critical condition',
                'detected_at' => now(), 'acknowledged_at' => null,
            ],
            [
                'team_id' => $server->team_id, 'server_id' => $server->id, 'site' => 'example.com',
                'type' => 'container_health', 'severity' => 'warning', 'title' => 'Example warning condition',
                'detected_at' => now(), 'acknowledged_at' => null,
            ],
            [
                'team_id' => $server->team_id, 'server_id' => $server->id, 'site' => 'example.com',
                'type' => 'container_health', 'severity' => 'critical', 'title' => 'Example resolved condition',
                'detected_at' => now(), 'acknowledged_at' => now(),
            ],
        ]);
        $otherServer = Server::factory()->withoutMonitoring()->create(['team_id' => $server->team_id]);
        DB::table('insights')->insert([
            'team_id' => $server->team_id, 'server_id' => $otherServer->id, 'site' => 'other.example.com',
            'type' => 'container_health', 'severity' => 'critical', 'title' => 'Other server condition',
            'detected_at' => now(),
        ]);
        Event::fake([ContainersSnapshotReceived::class]);
        $this->travel(31)->seconds();
        $this->postSnapshot($this->snapshot(), $token)->assertCreated();
        Event::assertDispatched(ContainersSnapshotReceived::class, fn (ContainersSnapshotReceived $event): bool => $event->counts === ['total' => 7, 'critical' => 1, 'warning' => 2]);
    }

    private function snapshot(): array
    {
        return json_decode(file_get_contents(base_path('tests/Fixtures/containers/snapshot.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    private function makeActiveServerWithToken(): array
    {
        $plain = Server::generateIngestToken();
        $server = Server::factory()->withoutMonitoring()->create([
            'is_active' => true,
            'ingest_token_hash' => Server::hashIngestToken($plain),
        ]);

        return [$server, $plain];
    }

    private function postSnapshot(array $snapshot, ?string $token = null): TestResponse
    {
        return $this->postJson(route('api.servers.containers'), $snapshot, $token === null ? [] : ['Authorization' => 'Bearer '.$token]);
    }
}
