<?php

namespace Tests\Feature\Http\Controllers;

use App\Models\Monitor;
use App\Models\MonitorCheck;
use App\Models\Team;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

class HealthControllerTest extends TestCase
{
    use RefreshDatabase;

    // ──────────────────────────────────────────────────
    // Healthy — 200
    // ──────────────────────────────────────────────────

    public function test_returns_200_when_checks_are_recent(): void
    {
        MonitorCheck::factory()->create(['checked_at' => now()->subSeconds(30)]);

        $response = $this->getJson('/api/health');

        $response->assertOk()
            ->assertJsonPath('status', 'healthy');
    }

    public function test_returns_200_with_no_monitors_yet(): void
    {
        // Fresh install: no checks at all is not a stall.
        $response = $this->getJson('/api/health');

        $response->assertOk()
            ->assertJsonPath('status', 'healthy');
    }

    public function test_response_structure_contains_checks_and_timestamp(): void
    {
        MonitorCheck::factory()->create(['checked_at' => now()->subSeconds(10)]);

        $response = $this->getJson('/api/health');

        $response->assertOk()
            ->assertJsonStructure([
                'status',
                'checks' => [
                    'redis',
                    'queue',
                    'scheduler',
                ],
                'timestamp',
            ]);
    }

    // ──────────────────────────────────────────────────
    // Stall detection — 503
    // ──────────────────────────────────────────────────

    public function test_returns_503_when_last_check_exceeds_stall_threshold(): void
    {
        $team = Team::factory()->create();

        // Monitor with a 1-minute interval; threshold will be max(10min, 2×1min) = 10 min.
        Monitor::factory()->for($team)->create([
            'is_active' => true,
            'interval' => 1,
        ]);

        // Last check is 15 minutes old — well past the 10-minute threshold.
        MonitorCheck::factory()->create(['checked_at' => now()->subMinutes(15)]);

        $response = $this->getJson('/api/health');

        $response->assertStatus(503)
            ->assertJsonPath('status', 'unhealthy');
    }

    public function test_returns_503_when_queue_backlog_exceeds_limit(): void
    {
        MonitorCheck::factory()->create(['checked_at' => now()->subSeconds(30)]);

        // Simulate a large queue backlog.
        Redis::shouldReceive('ping')->once()->andReturn(true);
        Redis::shouldReceive('connection')->with('queue')->once()->andReturnSelf();
        Redis::shouldReceive('llen')->with('queues:monitors')->once()->andReturn(1_001);

        $response = $this->getJson('/api/health');

        $response->assertStatus(503)
            ->assertJsonPath('status', 'unhealthy');
    }

    public function test_returns_503_when_redis_is_unreachable(): void
    {
        MonitorCheck::factory()->create(['checked_at' => now()->subSeconds(30)]);

        Redis::shouldReceive('ping')->once()->andThrow(new \Exception('Connection refused'));
        // Queue check falls back gracefully when Redis is down.
        Redis::shouldReceive('connection')->andThrow(new \Exception('Connection refused'));

        $response = $this->getJson('/api/health');

        $response->assertStatus(503)
            ->assertJsonPath('status', 'unhealthy');
    }

    // ──────────────────────────────────────────────────
    // Scheduler check detail
    // ──────────────────────────────────────────────────

    public function test_scheduler_check_includes_age_seconds(): void
    {
        MonitorCheck::factory()->create(['checked_at' => now()->subSeconds(45)]);

        $response = $this->getJson('/api/health');

        $response->assertOk();

        $ageSeconds = $response->json('checks.scheduler.value.latest_check_age_seconds');
        $this->assertIsInt($ageSeconds);
        $this->assertGreaterThanOrEqual(44, $ageSeconds);
    }

    public function test_scheduler_check_includes_latest_check_at(): void
    {
        $checkedAt = now()->subSeconds(45);
        MonitorCheck::factory()->create(['checked_at' => $checkedAt]);

        $response = $this->getJson('/api/health');

        $response->assertOk();
        $this->assertEquals(
            $checkedAt->timestamp,
            Carbon::parse($response->json('checks.scheduler.value.latest_check_at'))->timestamp,
        );
    }

    public function test_scheduler_check_value_is_an_object_with_null_fields_without_checks(): void
    {
        $response = $this->getJson('/api/health');

        $response->assertOk()
            ->assertJsonPath('checks.scheduler.status', 'ok')
            ->assertJsonPath('checks.scheduler.value.latest_check_at', null)
            ->assertJsonPath('checks.scheduler.value.latest_check_age_seconds', null)
            ->assertJsonPath('checks.scheduler.value.threshold_seconds', 600);
    }

    // ──────────────────────────────────────────────────
    // Scheduler heartbeat
    // ──────────────────────────────────────────────────

    public function test_recent_scheduler_tick_is_ok(): void
    {
        Cache::put('scheduler:last_tick_at', now()->subSeconds(60)->timestamp);

        $response = $this->getJson('/api/health');

        $response->assertOk()
            ->assertJsonPath('checks.scheduler_tick.status', 'ok')
            ->assertJsonPath('checks.scheduler_tick.value.threshold_seconds', 300);
        $this->assertGreaterThanOrEqual(59, $response->json('checks.scheduler_tick.value.last_tick_age_seconds'));
    }

    public function test_stale_scheduler_tick_returns_503(): void
    {
        Cache::put('scheduler:last_tick_at', now()->subSeconds(900)->timestamp);

        $response = $this->getJson('/api/health');

        $response->assertStatus(503)
            ->assertJsonPath('status', 'unhealthy')
            ->assertJsonPath('checks.scheduler_tick.status', 'fail');
        $this->assertGreaterThanOrEqual(899, $response->json('checks.scheduler_tick.value.last_tick_age_seconds'));
    }

    public function test_scheduler_tick_threshold_comes_from_config(): void
    {
        config(['monitoring.health.scheduler_tick_threshold_seconds' => 30]);
        Cache::put('scheduler:last_tick_at', now()->subSeconds(60)->timestamp);

        $this->getJson('/api/health')
            ->assertStatus(503)
            ->assertJsonPath('checks.scheduler_tick.value.threshold_seconds', 30);
    }

    public function test_missing_scheduler_tick_is_ok_with_null_value(): void
    {
        Cache::forget('scheduler:last_tick_at');

        $this->getJson('/api/health')
            ->assertOk()
            ->assertJsonPath('checks.scheduler_tick.status', 'ok')
            ->assertJsonPath('checks.scheduler_tick.value', null);
    }

    public function test_unreachable_cache_leaves_scheduler_tick_ok_with_null_value(): void
    {
        Cache::shouldReceive('get')->with('scheduler:last_tick_at')->andThrow(new \Exception('Connection refused'));

        $this->getJson('/api/health')
            ->assertOk()
            ->assertJsonPath('checks.scheduler_tick.status', 'ok')
            ->assertJsonPath('checks.scheduler_tick.value', null);
    }

    public function test_scheduled_task_writes_the_tick_key(): void
    {
        $this->freezeTime();
        Cache::forget('scheduler:last_tick_at');

        $event = collect(app(Schedule::class)->events())
            ->first(fn ($e) => $e->description === 'scheduler-tick');

        $this->assertNotNull($event, 'scheduler-tick task is not registered');
        $this->assertSame('* * * * *', $event->expression);

        $event->run(app());

        $this->assertEqualsWithDelta(now()->timestamp, Cache::get('scheduler:last_tick_at'), 2);
    }

    // ──────────────────────────────────────────────────
    // Caching
    // ──────────────────────────────────────────────────

    public function test_response_is_not_cacheable_when_healthy_or_unhealthy(): void
    {
        $this->getJson('/api/health')->assertOk()->assertHeader('Cache-Control', 'no-store, private');

        Cache::put('scheduler:last_tick_at', now()->subSeconds(900)->timestamp);

        $this->getJson('/api/health')->assertStatus(503)->assertHeader('Cache-Control', 'no-store, private');
    }
}
