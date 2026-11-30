<?php

namespace App\Jobs\Notifications;

use App\DTOs\ClaudeRoutineFireResult;
use App\Enums\ChannelType;
use App\Models\DeployEvent;
use App\Models\Insight;
use App\Models\MonitorIncident;
use App\Models\NotificationChannel;
use App\Services\Claude\ClaudeAlertText;
use App\Services\Claude\ClaudeRoutineClient;
use App\Support\CircuitBreaker;
use App\Support\SecretRedactor;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use RuntimeException;
use Throwable;

/**
 * Launches the Claude routine for one urgent subject (incident, insight, deploy) or for a
 * channel test.
 *
 * Firing a routine is not idempotent: every call creates a session. The dedupe key is
 * therefore taken BEFORE the call and only released when the call itself failed in a
 * retryable way, so that a retry after a successful fire (job failing later, worker
 * restart) never fires twice.
 */
class SendClaudeRoutineAlert implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 30;

    /** @var array<int, int> */
    public array $backoff = [30, 60, 120];

    private const DEDUPE_TTL_HOURS = 24;

    private const DEFAULT_LOCK_SECONDS = 600;

    private const RATE_WINDOW_SECONDS = 3600;

    private const TEST_PER_HOUR = 2;

    /**
     * @param  string  $subjectType  incident|insight|deploy|test
     */
    public function __construct(
        public NotificationChannel $channel,
        public string $subjectType,
        public int $subjectId,
    ) {
        $this->onQueue('notifications');
    }

    public function handle(ClaudeRoutineClient $client, ClaudeAlertText $texts): void
    {
        $channel = $this->channel;
        $isTest = $this->subjectType === 'test';

        // 1. Inactive or not a claude channel.
        if (! $channel->is_active || $channel->type !== ChannelType::CLAUDE) {
            return;
        }

        // 2. Unreadable token: log (never the token) and stop, a retry cannot fix it.
        $token = $channel->claudeToken();
        if ($token === null) {
            Log::error('Claude routine alert skipped — token missing or unreadable', $this->context());

            if ($isTest) {
                throw new RuntimeException('The routine token is missing or cannot be decrypted. Enter it again in the channel settings.');
            }

            return;
        }

        // 3. Lock after a 429, or open circuit breaker.
        if (Cache::has($this->lockKey()) || CircuitBreaker::isOpen($this->circuitKey())) {
            Log::info('Claude routine alert skipped — channel locked or circuit open', $this->context());

            if ($isTest) {
                throw new RuntimeException('The channel is paused after an API rate limit or repeated failures. Try again later.');
            }

            return;
        }

        // The test button has its own small cap: it must not be a way to burn the routine quota.
        if ($isTest && ! RateLimiter::attempt($this->testRateKey(), self::TEST_PER_HOUR, fn () => true, self::RATE_WINDOW_SECONDS)) {
            throw new RuntimeException('Claude test already fired recently, retry later.');
        }

        // 4. Dedupe per subject (also covers retries).
        if (! $isTest && ! Cache::add($this->dedupeKey(), 1, now()->addHours(self::DEDUPE_TTL_HOURS))) {
            return;
        }

        // 5. Hourly cap per channel. The dedupe key stays: the daily report catches up.
        if (! $isTest && ! $this->withinRateLimit()) {
            Log::warning('Claude routine alert skipped — hourly cap reached', $this->context());

            return;
        }

        // Building the text can fail (database, Dokploy): release the dedupe key so the retry fires.
        try {
            $text = $this->buildText($texts);
        } catch (Throwable $e) {
            Cache::forget($this->dedupeKey());

            throw $e;
        }

        if ($text === null) {
            return;
        }

        // 6. Fire.
        $result = $client->fire((string) ($channel->settings['routine_id'] ?? ''), $token, $text);

        $this->handleResult($result, $isTest);
    }

    public function failed(Throwable $e): void
    {
        Log::error('Claude routine alert failed', $this->context() + [
            'error' => SecretRedactor::redact($e->getMessage()),
        ]);
    }

    private function handleResult(ClaudeRoutineFireResult $result, bool $isTest): void
    {
        if ($result->ok) {
            CircuitBreaker::recordSuccess($this->circuitKey());
            Log::info('Claude routine fired', $this->context() + ['session_url' => $result->sessionUrl]);

            return;
        }

        if ($result->status === 429) {
            // A test must not lock the channel: that would cut the real alerts.
            if ($isTest) {
                throw new RuntimeException('The Claude API rate limit was reached. Try again later.');
            }

            Cache::put($this->lockKey(), 1, $result->retryAfterSeconds ?? self::DEFAULT_LOCK_SECONDS);
            Log::warning('Claude routine alert rate limited by the API — channel locked', $this->context() + [
                'retry_after' => $result->retryAfterSeconds,
            ]);

            return;
        }

        CircuitBreaker::recordFailure($this->circuitKey());

        if ($result->isRetryable()) {
            if (! $isTest) {
                // The call did not create a session: release both the dedupe key and the
                // hourly slot, so that retries do not eat the cap.
                Cache::forget($this->dedupeKey());
                RateLimiter::decrement($this->rateKey(), self::RATE_WINDOW_SECONDS);
            }

            throw new RuntimeException("Claude routine fire failed (HTTP {$result->status}): {$result->error}");
        }

        Log::error('Claude routine alert rejected by the API', $this->context() + [
            'status' => $result->status,
            'error' => $result->error,
        ]);

        if ($isTest) {
            throw new RuntimeException("Claude routine fire rejected (HTTP {$result->status}): {$result->error}");
        }
    }

    private function buildText(ClaudeAlertText $texts): ?string
    {
        $subject = match ($this->subjectType) {
            'incident' => MonitorIncident::withoutGlobalScopes()->with('monitor')->find($this->subjectId),
            'insight' => Insight::withoutGlobalScopes()->find($this->subjectId),
            'deploy' => DeployEvent::find($this->subjectId),
            default => null,
        };

        if ($this->subjectType === 'test') {
            return $texts->forTest($this->channel);
        }

        if ($subject === null) {
            Log::warning('Claude routine alert skipped — subject not found', $this->context());

            return null;
        }

        if ($subject instanceof MonitorIncident && $subject->monitor === null) {
            Log::warning('Claude routine alert skipped — the monitor of the incident no longer exists', $this->context());

            return null;
        }

        return match (true) {
            $subject instanceof MonitorIncident => $texts->forIncident($subject),
            $subject instanceof Insight => $texts->forInsight($subject),
            $subject instanceof DeployEvent => $texts->forDeploy($subject),
        };
    }

    private function withinRateLimit(): bool
    {
        $max = max(1, min(25, (int) ($this->channel->settings['max_per_hour'] ?? 6)));

        return RateLimiter::attempt($this->rateKey(), $max, fn () => true, self::RATE_WINDOW_SECONDS);
    }

    private function rateKey(): string
    {
        return "claude_alert:rate:{$this->channel->id}";
    }

    private function testRateKey(): string
    {
        return "claude_alert:test:{$this->channel->id}";
    }

    private function dedupeKey(): string
    {
        return "claude_alert:{$this->channel->id}:{$this->subjectType}:{$this->subjectId}";
    }

    private function lockKey(): string
    {
        return "claude_alert:lock:{$this->channel->id}";
    }

    private function circuitKey(): string
    {
        return "claude_alert:{$this->channel->id}";
    }

    /**
     * @return array<string, mixed>
     */
    private function context(): array
    {
        return [
            'channel_id' => $this->channel->id,
            'subject_type' => $this->subjectType,
            'subject_id' => $this->subjectId,
        ];
    }
}
