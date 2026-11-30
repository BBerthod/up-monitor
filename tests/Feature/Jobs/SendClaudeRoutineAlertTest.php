<?php

namespace Tests\Feature\Jobs;

use App\DTOs\ClaudeRoutineFireResult;
use App\Enums\ChannelType;
use App\Enums\InsightSeverity;
use App\Enums\InsightType;
use App\Jobs\Notifications\SendClaudeRoutineAlert;
use App\Models\DeployEvent;
use App\Models\Insight;
use App\Models\Monitor;
use App\Models\MonitorCheck;
use App\Models\MonitorIncident;
use App\Models\NotificationChannel;
use App\Models\Team;
use App\Services\Claude\ClaudeRoutineClient;
use App\Services\FixPromptService;
use App\Support\CircuitBreaker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Mockery\MockInterface;
use RuntimeException;
use Tests\TestCase;

class SendClaudeRoutineAlertTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'sk-ant-oat01-test';

    private Team $team;

    private Monitor $monitor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->team = Team::factory()->create();
        $this->monitor = Monitor::factory()->create([
            'team_id' => $this->team->id,
            'name' => 'Example site',
            'url' => 'https://example.com/health',
        ]);
    }

    private function channel(array $settings = [], array $attributes = []): NotificationChannel
    {
        return NotificationChannel::factory()->for($this->team)->create(array_merge([
            'name' => 'Claude on-call',
            'type' => ChannelType::CLAUDE,
            'settings' => array_merge([
                'routine_id' => 'trig_test123',
                'token' => Crypt::encryptString(self::TOKEN),
                'max_per_hour' => 6,
            ], $settings),
        ], $attributes));
    }

    private function incident(): MonitorIncident
    {
        return MonitorIncident::factory()->create(['monitor_id' => $this->monitor->id]);
    }

    private function client(): MockInterface
    {
        return $this->mock(ClaudeRoutineClient::class);
    }

    private function ok(): ClaudeRoutineFireResult
    {
        return new ClaudeRoutineFireResult(ok: true, status: 200, sessionUrl: 'https://claude.ai/code/s1');
    }

    private function handleJob(NotificationChannel $channel, string $type, int $id): void
    {
        $job = new SendClaudeRoutineAlert($channel, $type, $id);
        app()->call([$job, 'handle']);
    }

    public function test_incident_fires_once_with_fix_prompt_text(): void
    {
        $channel = $this->channel();
        $incident = $this->incident();
        $firstLine = strtok(app(FixPromptService::class)->forIncident($incident->load('monitor')), "\n");

        $this->client()->shouldReceive('fire')->once()
            ->withArgs(function (string $routineId, string $token, string $text) use ($firstLine) {
                return $routineId === 'trig_test123'
                    && $token === self::TOKEN
                    && str_contains($text, 'https://example.com/health')
                    && str_contains($text, $firstLine);
            })
            ->andReturn($this->ok());

        $this->handleJob($channel, 'incident', $incident->id);
    }

    public function test_same_incident_twice_fires_once(): void
    {
        $channel = $this->channel();
        $incident = $this->incident();

        $this->client()->shouldReceive('fire')->once()->andReturn($this->ok());

        $this->handleJob($channel, 'incident', $incident->id);
        $this->handleJob($channel, 'incident', $incident->id);
    }

    public function test_a_retry_after_a_successful_fire_does_not_fire_again(): void
    {
        $channel = $this->channel();
        $incident = $this->incident();

        $this->client()->shouldReceive('fire')->once()->andReturn($this->ok());

        $job = new SendClaudeRoutineAlert($channel, 'incident', $incident->id);
        app()->call([$job, 'handle']);
        app()->call([$job, 'handle']);
    }

    public function test_500_releases_dedupe_and_throws(): void
    {
        $channel = $this->channel();
        $incident = $this->incident();

        $this->client()->shouldReceive('fire')->once()
            ->andReturn(new ClaudeRoutineFireResult(ok: false, status: 500, error: 'boom'));

        try {
            $this->handleJob($channel, 'incident', $incident->id);
            $this->fail('A retryable failure must throw so that the job is retried.');
        } catch (RuntimeException) {
            // expected
        }

        $this->assertFalse(Cache::has("claude_alert:{$channel->id}:incident:{$incident->id}"));
    }

    public function test_429_sets_a_lock_and_next_send_is_skipped(): void
    {
        $channel = $this->channel();
        $first = $this->incident();
        $second = $this->incident();

        $this->client()->shouldReceive('fire')->once()
            ->andReturn(new ClaudeRoutineFireResult(ok: false, status: 429, retryAfterSeconds: 120, error: 'rate limited'));

        $this->handleJob($channel, 'incident', $first->id);

        $this->assertTrue(Cache::has("claude_alert:lock:{$channel->id}"));

        $this->handleJob($channel, 'incident', $second->id);
    }

    public function test_4xx_is_logged_without_retry(): void
    {
        $channel = $this->channel();
        $incident = $this->incident();
        Log::spy();

        $this->client()->shouldReceive('fire')->once()
            ->andReturn(new ClaudeRoutineFireResult(ok: false, status: 401, error: 'unauthorized'));

        $this->handleJob($channel, 'incident', $incident->id);

        Log::shouldHaveReceived('error')->once();
    }

    public function test_rate_limit_caps_fires_per_hour(): void
    {
        $channel = $this->channel(['max_per_hour' => 2]);
        $incidents = [$this->incident(), $this->incident(), $this->incident()];

        $this->client()->shouldReceive('fire')->twice()->andReturn($this->ok());

        foreach ($incidents as $incident) {
            $this->handleJob($channel, 'incident', $incident->id);
        }
    }

    public function test_undecryptable_token_logs_and_skips(): void
    {
        $channel = $this->channel(['token' => 'plain']);
        $incident = $this->incident();
        Log::spy();

        $this->client()->shouldReceive('fire')->never();

        $this->handleJob($channel, 'incident', $incident->id);

        Log::shouldHaveReceived('error')->once()->withArgs(
            fn (string $message, array $context = []) => ! str_contains($message.json_encode($context), 'plain')
        );
    }

    public function test_inactive_channel_sends_nothing(): void
    {
        $channel = $this->channel(attributes: ['is_active' => false]);
        $incident = $this->incident();

        $this->client()->shouldReceive('fire')->never();

        $this->handleJob($channel, 'incident', $incident->id);
    }

    public function test_open_circuit_sends_nothing(): void
    {
        $channel = $this->channel();
        $incident = $this->incident();
        CircuitBreaker::recordFailure("claude_alert:{$channel->id}", threshold: 1);

        $this->client()->shouldReceive('fire')->never();

        $this->handleJob($channel, 'incident', $incident->id);
    }

    public function test_text_is_redacted_and_capped(): void
    {
        $channel = $this->channel();
        $incident = $this->incident();

        MonitorCheck::factory()->down()->create([
            'monitor_id' => $this->monitor->id,
            'error_message' => 'upstream said Bearer abc123secret rejected',
            'checked_at' => now(),
        ]);
        foreach (range(1, 5) as $i) {
            MonitorCheck::factory()->down()->create([
                'monitor_id' => $this->monitor->id,
                'error_message' => str_repeat('x', 3000),
                'checked_at' => now()->subMinutes($i),
            ]);
        }

        $this->client()->shouldReceive('fire')->once()
            ->withArgs(function (string $routineId, string $token, string $text) {
                return ! str_contains($text, 'abc123secret')
                    && str_contains($text, 'Bearer ***')
                    && mb_strlen($text) < 8000;
            })
            ->andReturn($this->ok());

        $this->handleJob($channel, 'incident', $incident->id);
    }

    public function test_server_health_insight_fires_with_context(): void
    {
        $channel = $this->channel();
        $insight = Insight::factory()->create([
            'team_id' => $this->team->id,
            'site' => 'srv-example',
            'type' => InsightType::SERVER_HEALTH,
            'severity' => InsightSeverity::CRITICAL,
            'title' => 'Server srv-example: disk at 97.0%',
            'payload' => ['metric' => 'disk', 'value' => 97.0, 'threshold' => 90.0, 'sites' => ['example.com']],
        ]);

        $this->client()->shouldReceive('fire')->once()
            ->withArgs(fn (string $r, string $t, string $text) => str_contains($text, 'Server srv-example: disk at 97.0%')
                && str_contains($text, 'example.com'))
            ->andReturn($this->ok());

        $this->handleJob($channel, 'insight', $insight->id);
    }

    public function test_deploy_fires_with_failed_smoke_tests(): void
    {
        $channel = $this->channel();
        $deploy = DeployEvent::create([
            'application_id' => 'app-1',
            'application_name' => 'Example app',
            'commit_sha' => 'abc1234',
            'deployed_at' => now(),
            'smoke_test_results' => [
                ['url' => 'https://example.com/', 'passed' => true, 'status_code' => 200, 'error' => null],
                ['url' => 'https://example.com/health', 'passed' => false, 'status_code' => 503, 'error' => 'Unexpected status'],
            ],
        ]);

        $this->client()->shouldReceive('fire')->once()
            ->withArgs(fn (string $r, string $t, string $text) => str_contains($text, 'Example app')
                && str_contains($text, 'https://example.com/health')
                && str_contains($text, '503'))
            ->andReturn($this->ok());

        $this->handleJob($channel, 'deploy', $deploy->id);
    }

    public function test_test_subject_skips_dedupe_and_starts_with_test(): void
    {
        $channel = $this->channel();

        $this->client()->shouldReceive('fire')->twice()
            ->withArgs(fn (string $r, string $t, string $text) => str_starts_with($text, 'TEST'))
            ->andReturn($this->ok());

        $this->handleJob($channel, 'test', 0);
        $this->handleJob($channel, 'test', 0);
    }

    public function test_test_subject_throws_on_failure(): void
    {
        $channel = $this->channel();

        $this->client()->shouldReceive('fire')->once()
            ->andReturn(new ClaudeRoutineFireResult(ok: false, status: 401, error: 'unauthorized'));

        $this->expectException(RuntimeException::class);

        $this->handleJob($channel, 'test', 0);
    }

    public function test_incident_whose_monitor_was_deleted_logs_and_sends_nothing(): void
    {
        $channel = $this->channel();
        $incident = $this->incident();
        Log::spy();

        // Leave an orphan incident, as if the monitor vanished between the two queries.
        DB::statement('SET session_replication_role = replica');
        DB::table('monitors')->where('id', $this->monitor->id)->delete();
        DB::statement('SET session_replication_role = DEFAULT');

        $this->client()->shouldReceive('fire')->never();

        $this->handleJob($channel, 'incident', $incident->id);

        Log::shouldHaveReceived('warning')->once();
    }

    public function test_a_retry_after_a_500_fires_again(): void
    {
        $channel = $this->channel();
        $incident = $this->incident();

        $this->client()->shouldReceive('fire')->twice()->andReturn(
            new ClaudeRoutineFireResult(ok: false, status: 500, error: 'boom'),
            $this->ok(),
        );

        $job = new SendClaudeRoutineAlert($channel, 'incident', $incident->id);

        try {
            app()->call([$job, 'handle']);
            $this->fail('A 500 must raise so that the job is retried.');
        } catch (RuntimeException) {
            // expected: the queue retries the same job
        }

        app()->call([$job, 'handle']);
    }

    public function test_a_retryable_failure_gives_the_hourly_slot_back(): void
    {
        $channel = $this->channel();
        $incident = $this->incident();

        $this->client()->shouldReceive('fire')->once()
            ->andReturn(new ClaudeRoutineFireResult(ok: false, status: 500, error: 'boom'));

        try {
            $this->handleJob($channel, 'incident', $incident->id);
        } catch (RuntimeException) {
            // expected
        }

        $this->assertSame(0, RateLimiter::attempts("claude_alert:rate:{$channel->id}"));
    }

    public function test_test_subject_on_open_circuit_throws(): void
    {
        $channel = $this->channel();
        CircuitBreaker::recordFailure("claude_alert:{$channel->id}", threshold: 1);

        $this->client()->shouldReceive('fire')->never();

        $this->expectException(RuntimeException::class);

        $this->handleJob($channel, 'test', 0);
    }

    public function test_five_consecutive_failures_open_the_circuit(): void
    {
        $channel = $this->channel();

        $this->client()->shouldReceive('fire')->times(5)
            ->andReturn(new ClaudeRoutineFireResult(ok: false, status: 500, error: 'boom'));

        foreach (range(1, 5) as $ignored) {
            try {
                $this->handleJob($channel, 'incident', $this->incident()->id);
            } catch (RuntimeException) {
                // expected
            }
        }

        $this->assertTrue(CircuitBreaker::isOpen("claude_alert:{$channel->id}"));

        // The sixth send is skipped without any HTTP call (fire() is expected five times only).
        $this->handleJob($channel, 'incident', $this->incident()->id);
    }

    public function test_test_subject_is_capped_at_two_calls_per_hour(): void
    {
        Http::fake(['https://api.anthropic.com/*' => Http::response(['claude_code_session_url' => 'https://claude.ai/code/s1'], 200)]);
        $channel = $this->channel();

        $this->handleJob($channel, 'test', 0);
        $this->handleJob($channel, 'test', 0);

        try {
            $this->handleJob($channel, 'test', 0);
            $this->fail('The third test within the hour must be refused.');
        } catch (RuntimeException $e) {
            $this->assertSame('Claude test already fired recently, retry later.', $e->getMessage());
        }

        Http::assertSentCount(2);
    }

    public function test_a_429_received_by_a_test_does_not_lock_the_channel(): void
    {
        Http::fake(['https://api.anthropic.com/*' => Http::sequence()
            ->push('rate limited', 429, ['Retry-After' => '120'])
            ->push(['claude_code_session_url' => 'https://claude.ai/code/s1'], 200)]);
        $channel = $this->channel();
        $incident = $this->incident();

        try {
            $this->handleJob($channel, 'test', 0);
            $this->fail('A 429 on a test must raise.');
        } catch (RuntimeException) {
            // expected
        }

        $this->assertFalse(Cache::has("claude_alert:lock:{$channel->id}"));

        $this->handleJob($channel, 'incident', $incident->id);

        Http::assertSentCount(2);
    }
}
