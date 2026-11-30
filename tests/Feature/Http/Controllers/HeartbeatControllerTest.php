<?php

namespace Tests\Feature\Http\Controllers;

use App\Enums\HeartbeatPingStatus;
use App\Enums\InsightSeverity;
use App\Enums\InsightType;
use App\Jobs\Notifications\SendInsightAlert;
use App\Models\Heartbeat;
use App\Models\HeartbeatPing;
use App\Models\Insight;
use App\Models\NotificationChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Tests for the heartbeat ping endpoint.
 *
 * The caller here is a crontab line, not an application: the realistic
 * integration is a trailing `curl` after the real work, which is why the token
 * is accepted in the path as well as in a Bearer header.
 */
class HeartbeatControllerTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Create a heartbeat and return it with its plain token.
     *
     * @return array{0: Heartbeat, 1: string}
     */
    private function makeHeartbeat(array $attributes = []): array
    {
        $plain = Str::random(48);

        $heartbeat = Heartbeat::factory()->create(array_merge([
            'token_hash' => Heartbeat::hashToken($plain),
        ], $attributes));

        return [$heartbeat, $plain];
    }

    // ──────────────────────────────────────────────────────────────────────
    // 1. Ping via the path — the crontab shape
    // ──────────────────────────────────────────────────────────────────────

    public function test_ping_with_path_token_records_the_ping(): void
    {
        [$heartbeat, $token] = $this->makeHeartbeat(['last_ping_at' => now()->subHour()]);

        $this->getJson("/api/heartbeat/{$token}")
            ->assertOk()
            ->assertJsonPath('status', 'ok');

        $this->assertTrue($heartbeat->fresh()->last_ping_at->isAfter(now()->subMinute()));
    }

    public function test_ping_accepts_post_as_well_as_get(): void
    {
        [$heartbeat, $token] = $this->makeHeartbeat();

        $this->postJson("/api/heartbeat/{$token}")->assertOk();

        $this->assertNotNull($heartbeat->fresh()->last_ping_at);
    }

    // ──────────────────────────────────────────────────────────────────────
    // 2. Ping via Bearer — the preferred shape
    // ──────────────────────────────────────────────────────────────────────

    public function test_ping_with_bearer_token(): void
    {
        [$heartbeat, $token] = $this->makeHeartbeat();

        $this->postJson('/api/heartbeat', [], ['Authorization' => "Bearer {$token}"])
            ->assertOk();

        $this->assertNotNull($heartbeat->fresh()->last_ping_at);
    }

    // ──────────────────────────────────────────────────────────────────────
    // 3. Authentication
    // ──────────────────────────────────────────────────────────────────────

    public function test_unknown_token_is_rejected(): void
    {
        $this->getJson('/api/heartbeat/'.Str::random(48))->assertStatus(401);
    }

    public function test_missing_token_is_rejected(): void
    {
        $this->postJson('/api/heartbeat')->assertStatus(401);
    }

    public function test_inactive_heartbeat_token_is_rejected(): void
    {
        [, $token] = $this->makeHeartbeat(['is_active' => false]);

        $this->getJson("/api/heartbeat/{$token}")->assertStatus(401);
    }

    // ──────────────────────────────────────────────────────────────────────
    // 4. Recovery — a ping re-arms the switch and closes the insight
    // ──────────────────────────────────────────────────────────────────────

    public function test_ping_clears_the_alert_stamp(): void
    {
        [$heartbeat, $token] = $this->makeHeartbeat(['alerted_at' => now()->subHour()]);

        $this->getJson("/api/heartbeat/{$token}")->assertOk();

        // While alerted_at is set the sweep stays quiet, so failing to clear it
        // would silence this heartbeat permanently after its first outage.
        $this->assertNull($heartbeat->fresh()->alerted_at);
    }

    public function test_ping_resolves_the_open_insight(): void
    {
        [$heartbeat, $token] = $this->makeHeartbeat(['alerted_at' => now()->subHour()]);

        $insight = Insight::create([
            'team_id' => $heartbeat->team_id,
            'site' => 'portfolio',
            'type' => InsightType::HEARTBEAT_MISSED->value,
            'severity' => InsightSeverity::WARNING->value,
            'title' => 'Scheduled task stopped reporting',
            'payload' => ['heartbeat_id' => $heartbeat->id],
            'impact_score' => 40,
            'detected_at' => now()->subHour(),
        ]);

        $this->getJson("/api/heartbeat/{$token}")
            ->assertOk()
            ->assertJsonPath('recovered', true);

        $this->assertNotNull($insight->fresh()->acknowledged_at);
    }

    public function test_returning_heartbeat_dispatches_recovery_once_only_for_notified_open_alerts(): void
    {
        Queue::fake();
        [$heartbeat, $token] = $this->makeHeartbeat(['alerted_at' => now()->subHour()]);
        NotificationChannel::factory()->slack()->create(['team_id' => $heartbeat->team_id]);
        $attributes = [
            'team_id' => $heartbeat->team_id,
            'type' => InsightType::HEARTBEAT_MISSED,
            'severity' => InsightSeverity::CRITICAL,
            'payload' => ['heartbeat_id' => $heartbeat->id],
            'detected_at' => now()->subHour(),
            'notified_at' => now()->subMinutes(30),
            'acknowledged_at' => null,
        ];
        $notified = Insight::factory()->create($attributes);
        $unnotified = Insight::factory()->create(array_merge($attributes, ['notified_at' => null]));
        Insight::factory()->create(array_merge($attributes, ['acknowledged_at' => now()->subMinute()]));

        $this->getJson("/api/heartbeat/{$token}")->assertOk();
        $this->getJson("/api/heartbeat/{$token}")->assertOk();

        Queue::assertPushed(SendInsightAlert::class, 1);
        Queue::assertPushed(SendInsightAlert::class, fn ($job) => $job->kind === 'recovery'
            && $job->insight->id === $notified->id
            && $job->afterCommit === true
            && $job->insight->acknowledged_at !== null
        );
        $this->assertNotNull($notified->fresh()->acknowledged_at);
        $this->assertNotNull($unnotified->fresh()->acknowledged_at);
    }

    public function test_ping_does_not_resolve_another_heartbeats_insight(): void
    {
        [$heartbeat, $token] = $this->makeHeartbeat(['alerted_at' => now()->subHour()]);
        [$other] = $this->makeHeartbeat(['team_id' => $heartbeat->team_id]);

        $otherInsight = Insight::create([
            'team_id' => $heartbeat->team_id,
            'site' => 'portfolio',
            'type' => InsightType::HEARTBEAT_MISSED->value,
            'severity' => InsightSeverity::WARNING->value,
            'title' => 'A different task stopped reporting',
            'payload' => ['heartbeat_id' => $other->id],
            'impact_score' => 40,
            'detected_at' => now()->subHour(),
        ]);

        $this->getJson("/api/heartbeat/{$token}")->assertOk();

        // Recovering one task must not silence another's outage.
        $this->assertNull($otherInsight->fresh()->acknowledged_at);
    }

    // ──────────────────────────────────────────────────────────────────────
    // 5. The response tells the caller when it is next expected
    // ──────────────────────────────────────────────────────────────────────

    public function test_response_reports_the_next_deadline(): void
    {
        [, $token] = $this->makeHeartbeat([
            'expected_period_minutes' => 60,
            'grace_minutes' => 10,
        ]);

        $response = $this->getJson("/api/heartbeat/{$token}")->assertOk();

        $nextDue = $response->json('next_due_at');

        $this->assertNotNull($nextDue);
        // now + 60 + 10, give or take the second the request took.
        $this->assertTrue(now()->addMinutes(69)->lessThan($nextDue));
    }

    // ──────────────────────────────────────────────────────────────────────
    // 6. Enriched pings: status, duration, size, exit code, message
    // ──────────────────────────────────────────────────────────────────────

    private function failedInsights(Heartbeat $heartbeat)
    {
        return Insight::withoutGlobalScopes()
            ->where('type', InsightType::HEARTBEAT_FAILED->value)
            ->where('payload->heartbeat_id', $heartbeat->id);
    }

    public function test_bare_ping_is_recorded_as_a_success_and_behaves_as_before(): void
    {
        [$heartbeat, $token] = $this->makeHeartbeat(['last_ping_at' => now()->subHour()]);

        $this->getJson("/api/heartbeat/{$token}")->assertOk()->assertJsonPath('status', 'ok');

        $ping = $heartbeat->pings()->sole();
        $this->assertSame(HeartbeatPingStatus::SUCCESS, $ping->status);
        $this->assertNull($ping->duration_seconds);
        $this->assertNull($ping->size_bytes);
        $this->assertNull($ping->exit_code);
        $this->assertNull($ping->message);
        $this->assertTrue($heartbeat->fresh()->last_ping_at->isAfter(now()->subMinute()));
    }

    public function test_ping_parameters_are_stored_from_the_query_string(): void
    {
        [$heartbeat, $token] = $this->makeHeartbeat();

        $this->getJson("/api/heartbeat/{$token}?status=success&duration_seconds=95&size_bytes=1234567&exit_code=0&message=done")
            ->assertOk();

        $ping = $heartbeat->pings()->sole();
        $this->assertSame(95, $ping->duration_seconds);
        $this->assertSame(1234567, $ping->size_bytes);
        $this->assertSame(0, $ping->exit_code);
        $this->assertSame('done', $ping->message);
    }

    public function test_ping_parameters_are_accepted_in_a_json_body(): void
    {
        [$heartbeat, $token] = $this->makeHeartbeat();

        $this->postJson('/api/heartbeat', ['status' => 'fail', 'exit_code' => 2], ['Authorization' => "Bearer {$token}"])
            ->assertOk();

        $this->assertSame(HeartbeatPingStatus::FAIL, $heartbeat->pings()->sole()->status);
    }

    public function test_start_ping_records_a_row_without_moving_the_deadline_or_the_alert(): void
    {
        $lastPing = now()->subHours(3)->startOfSecond();
        [$heartbeat, $token] = $this->makeHeartbeat(['last_ping_at' => $lastPing, 'alerted_at' => now()->subHour()]);
        $missed = Insight::factory()->create([
            'team_id' => $heartbeat->team_id,
            'type' => InsightType::HEARTBEAT_MISSED,
            'payload' => ['heartbeat_id' => $heartbeat->id],
            'acknowledged_at' => null,
        ]);

        $this->getJson("/api/heartbeat/{$token}?status=start")->assertOk()->assertJsonPath('recovered', false);

        $fresh = $heartbeat->fresh();
        $this->assertTrue($fresh->last_ping_at->equalTo($lastPing));
        $this->assertNotNull($fresh->alerted_at);
        $this->assertNull($missed->fresh()->acknowledged_at);
        $this->assertSame(HeartbeatPingStatus::START, $heartbeat->pings()->sole()->status);
    }

    public function test_fail_ping_updates_last_ping_and_opens_a_single_critical_insight_even_when_repeated(): void
    {
        [$heartbeat, $token] = $this->makeHeartbeat(['last_ping_at' => now()->subHour()]);

        $this->getJson("/api/heartbeat/{$token}?status=fail&exit_code=2&message=disk+full")->assertOk();
        $this->getJson("/api/heartbeat/{$token}?status=fail&exit_code=2&message=disk+full")->assertOk();

        $this->assertTrue($heartbeat->fresh()->last_ping_at->isAfter(now()->subMinute()));
        $this->assertSame(2, $heartbeat->pings()->count());

        $insight = $this->failedInsights($heartbeat)->sole();
        $this->assertSame(InsightSeverity::CRITICAL, $insight->severity);
        $this->assertSame('failure', $insight->payload['reason']);
        $this->assertSame($heartbeat->id, $insight->payload['heartbeat_id']);
        $this->assertSame($heartbeat->name, $insight->payload['name']);
        $this->assertSame('cron', $insight->payload['kind']);
        $this->assertSame(2, $insight->payload['exit_code']);
        $this->assertSame('disk full', $insight->payload['message']);
    }

    public function test_success_closes_the_open_failure_insight(): void
    {
        [$heartbeat, $token] = $this->makeHeartbeat();

        $this->getJson("/api/heartbeat/{$token}?status=fail")->assertOk();
        $insight = $this->failedInsights($heartbeat)->sole();
        $this->assertNull($insight->acknowledged_at);

        $this->getJson("/api/heartbeat/{$token}?status=success")
            ->assertOk()
            ->assertJsonPath('recovered', true);

        $this->assertNotNull($insight->fresh()->acknowledged_at);
    }

    public function test_a_failure_after_a_closed_one_opens_a_new_insight(): void
    {
        [$heartbeat, $token] = $this->makeHeartbeat();

        $this->getJson("/api/heartbeat/{$token}?status=fail")->assertOk();
        $this->getJson("/api/heartbeat/{$token}")->assertOk();
        $this->getJson("/api/heartbeat/{$token}?status=fail")->assertOk();

        $this->assertSame(2, $this->failedInsights($heartbeat)->count());
        $this->assertSame(1, $this->failedInsights($heartbeat)->whereNull('acknowledged_at')->count());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function invalidPingQueries(): array
    {
        return [
            'unknown status' => ['status=bogus'],
            'negative duration' => ['duration_seconds=-1'],
            'duration above a week' => ['duration_seconds=604801'],
            'non numeric size' => ['size_bytes=abc'],
            'negative size' => ['size_bytes=-5'],
            'size above 2^53' => ['size_bytes=9007199254740993'],
            'exit code above 255' => ['exit_code=256'],
            'message too long' => ['message='.str_repeat('a', 256)],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidPingQueries')]
    public function test_invalid_parameters_return_422_and_write_nothing(string $query): void
    {
        [$heartbeat, $token] = $this->makeHeartbeat(['last_ping_at' => now()->subHour()]);
        $before = $heartbeat->last_ping_at;

        // Plain GET, no Accept: application/json — the way a crontab curl calls it.
        $this->get("/api/heartbeat/{$token}?{$query}")->assertStatus(422);

        $this->assertSame(0, HeartbeatPing::query()->count());
        $this->assertTrue($heartbeat->fresh()->last_ping_at->equalTo($before));
    }

    public function test_unknown_token_stays_401_even_with_invalid_parameters(): void
    {
        $this->getJson('/api/heartbeat/'.Str::random(48).'?status=bogus')->assertStatus(401);
    }

    // ──────────────────────────────────────────────────────────────────────
    // 7. Abnormally small backups
    // ──────────────────────────────────────────────────────────────────────

    /**
     * @param  list<int>  $sizes  oldest first
     */
    private function seedSuccessSizes(Heartbeat $heartbeat, array $sizes): void
    {
        foreach ($sizes as $size) {
            HeartbeatPing::factory()->for($heartbeat)->withSize($size)->create();
        }
    }

    public function test_no_size_alert_with_fewer_than_three_previous_sizes(): void
    {
        [$heartbeat, $token] = $this->makeHeartbeat(['kind' => 'backup']);
        $this->seedSuccessSizes($heartbeat, [1000, 1000]);

        $this->getJson("/api/heartbeat/{$token}?size_bytes=1")->assertOk();

        $this->assertSame(0, $this->failedInsights($heartbeat)->count());
    }

    public function test_backup_below_the_ratio_of_the_median_raises_a_warning(): void
    {
        [$heartbeat, $token] = $this->makeHeartbeat(['kind' => 'backup']);
        $this->seedSuccessSizes($heartbeat, [5000, 1000, 1000, 1000, 1200]);

        $this->getJson("/api/heartbeat/{$token}?size_bytes=499")->assertOk();

        $insight = $this->failedInsights($heartbeat)->sole();
        $this->assertSame(InsightSeverity::WARNING, $insight->severity);
        $this->assertSame('size_drop', $insight->payload['reason']);
        $this->assertSame(499, $insight->payload['size_bytes']);
        // Median of the last five: 5000, 1000, 1000, 1000, 1200 -> 1000.
        $this->assertSame(1000, $insight->payload['median_bytes']);
        $this->assertSame('backup', $insight->payload['kind']);
    }

    public function test_backup_at_exactly_the_ratio_is_not_flagged(): void
    {
        [$heartbeat, $token] = $this->makeHeartbeat(['kind' => 'backup']);
        $this->seedSuccessSizes($heartbeat, [1000, 1000, 1000]);

        $this->getJson("/api/heartbeat/{$token}?size_bytes=500")->assertOk();

        $this->assertSame(0, $this->failedInsights($heartbeat)->count());
    }

    public function test_ratio_comes_from_config(): void
    {
        config(['monitoring.heartbeats.backup_size_drop_ratio' => 0.9]);
        [$heartbeat, $token] = $this->makeHeartbeat(['kind' => 'backup']);
        $this->seedSuccessSizes($heartbeat, [1000, 1000, 1000]);

        $this->getJson("/api/heartbeat/{$token}?size_bytes=800")->assertOk();

        $this->assertSame(1, $this->failedInsights($heartbeat)->count());
    }

    public function test_cron_heartbeat_never_gets_a_size_alert(): void
    {
        [$heartbeat, $token] = $this->makeHeartbeat();
        $this->seedSuccessSizes($heartbeat, [1000, 1000, 1000, 1000]);

        $this->getJson("/api/heartbeat/{$token}?size_bytes=1")->assertOk();

        $this->assertSame(0, $this->failedInsights($heartbeat)->count());
    }

    public function test_size_alert_is_not_duplicated_and_closes_on_a_normal_size(): void
    {
        [$heartbeat, $token] = $this->makeHeartbeat(['kind' => 'backup']);
        $this->seedSuccessSizes($heartbeat, [1000, 1000, 1000, 1000]);

        $this->getJson("/api/heartbeat/{$token}?size_bytes=10")->assertOk();
        $this->getJson("/api/heartbeat/{$token}?size_bytes=20")->assertOk();
        $this->assertSame(1, $this->failedInsights($heartbeat)->count());

        $this->getJson("/api/heartbeat/{$token}?size_bytes=1000")->assertOk();

        $this->assertNotNull($this->failedInsights($heartbeat)->sole()->acknowledged_at);
    }

    public function test_a_success_without_size_leaves_the_size_alert_open(): void
    {
        [$heartbeat, $token] = $this->makeHeartbeat(['kind' => 'backup']);
        $this->seedSuccessSizes($heartbeat, [1000, 1000, 1000]);

        $this->getJson("/api/heartbeat/{$token}?size_bytes=10")->assertOk();
        $this->getJson("/api/heartbeat/{$token}")->assertOk();

        $this->assertNull($this->failedInsights($heartbeat)->sole()->acknowledged_at);
    }
}
