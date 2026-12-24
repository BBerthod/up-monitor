<?php

namespace App\Jobs\Notifications;

use App\Exceptions\NotificationNotDeliveredException;
use App\Jobs\Middleware\MaskChannelSecrets;
use App\Models\Monitor;
use App\Models\MonitorCheck;
use App\Models\MonitorIncident;
use App\Models\NotificationChannel;
use App\Models\NotificationLog;
use App\Services\MonitorFlapDampener;
use App\Support\CircuitBreaker;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

abstract class BaseNotificationJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 30;

    public array $backoff = [30, 60, 120];

    /** Delay between two looks at a channel cut by the circuit breaker. */
    private const CUT_CHANNEL_RETRY_SECONDS = 60;

    /** How long an alert waits for a cut channel before it is recorded as failed. */
    private const CUT_CHANNEL_MAX_WAIT_SECONDS = 6 * 3600;

    private const DOWN_STATE_TTL_DAYS = 7;

    private const DOWN_DELIVERED = 'delivered';

    // Declared defaults also cover jobs serialized before these properties existed.
    public ?int $waitingSince = null;

    public ?string $downToken = null;

    /**
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        public NotificationChannel $channel,
        public string $event,
        public Monitor $monitor,
        public MonitorIncident $incident,
        public ?MonitorCheck $check = null,
        public array $meta = [],
    ) {
        $this->onQueue('notifications');
    }

    /**
     * @throws NotificationNotDeliveredException when no recipient accepted the message
     */
    abstract protected function send(): void;

    /**
     * Send now, for the channel test button: the models are not stored, so the job
     * cannot go through a queue, even the sync one. A failed test does not count
     * toward the circuit breaker, which would cut the real alerts.
     */
    public function sendTest(): void
    {
        $this->send();
        CircuitBreaker::recordSuccess("notification:{$this->channel->id}");
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new MaskChannelSecrets($this->channel)];
    }

    public function handle(): void
    {
        if ($this->isObsolete()) {
            return;
        }

        $circuitKey = "notification:{$this->channel->id}";

        if (CircuitBreaker::isOpen($circuitKey)) {
            $this->waitForChannel();

            return;
        }

        try {
            $this->send();
            CircuitBreaker::recordSuccess($circuitKey);
        } catch (NotificationNotDeliveredException $e) {
            $this->markDownUndelivered();

            // fail() writes to failed_jobs without going through the middleware.
            $e = (new MaskChannelSecrets($this->channel))->mask($e);

            // Without a queue job (direct call), nothing else would record the failure.
            $this->job === null ? $this->failed($e) : $this->fail($e);

            return;
        } catch (Throwable $e) {
            CircuitBreaker::recordFailure($circuitKey);
            $this->markDownUndelivered();
            throw $e;
        }

        if ($this->event === 'down') {
            Cache::put($this->downStateKey(), self::DOWN_DELIVERED, now()->addDays(self::DOWN_STATE_TTL_DAYS));
        }

        $this->logSuccess();
    }

    /**
     * Requeue the alert until the circuit breaker lets the channel through again.
     *
     * A copy is dispatched rather than this job released: a release consumes one of
     * the few $tries, which are meant for real send failures.
     */
    private function waitForChannel(): void
    {
        $this->waitingSince ??= now()->timestamp;
        $this->markDownUndelivered();

        // The sync driver ignores delays: waiting there would loop forever.
        if ($this->job?->getConnectionName() === 'sync'
            || now()->timestamp - $this->waitingSince >= self::CUT_CHANNEL_MAX_WAIT_SECONDS) {
            $this->logFailure('Not sent: the channel stayed cut after repeated failures.');

            return;
        }

        $copy = clone $this;
        $copy->job = null;
        dispatch($copy->delay(self::CUT_CHANNEL_RETRY_SECONDS));

        Log::info('Notification postponed — circuit breaker open', [
            'channel_id' => $this->channel->id,
            'channel_type' => $this->channel->type->value,
            'event' => $this->event,
        ]);
    }

    /**
     * Whether time has overtaken this message. A down alert that comes back from the
     * queue must not announce a finished outage nor repeat one already announced, and
     * a recovery makes no sense on a channel that never got its down alert.
     */
    private function isObsolete(): bool
    {
        $downState = Cache::get($this->downStateKey());

        if ($this->event === 'up') {
            $orphan = $downState !== null && $downState !== self::DOWN_DELIVERED;

            if ($orphan) {
                Log::info('Recovery not sent — its down alert was not delivered', $this->obsoleteContext());
            }

            return $orphan;
        }

        $isRetry = $this->waitingSince !== null || $this->attempts() > 1;

        if ($this->event !== 'down' || ! $isRetry) {
            return false;
        }

        if ($downState !== null && $downState !== $this->downToken()) {
            Log::info('Down alert not repeated — a newer one took over', $this->obsoleteContext());

            return true;
        }

        if ($this->incident->fresh()?->resolved_at === null) {
            return false;
        }

        $this->logFailure('Not sent: the outage ended before the channel accepted the alert.');

        return true;
    }

    private function markDownUndelivered(): void
    {
        if ($this->event !== 'down') {
            return;
        }

        Cache::put($this->downStateKey(), $this->downToken(), now()->addDays(self::DOWN_STATE_TTL_DAYS));
    }

    /** Identifies one alert across its retries and its postponed copies. */
    private function downToken(): string
    {
        return $this->downToken ??= $this->job?->uuid() ?? (string) Str::uuid();
    }

    private function downStateKey(): string
    {
        return "notify:down-state:{$this->channel->id}:{$this->incident->id}";
    }

    /**
     * @return array<string, mixed>
     */
    private function obsoleteContext(): array
    {
        return [
            'channel_id' => $this->channel->id,
            'incident_id' => $this->incident->id,
        ];
    }

    public function failed(Throwable $e): void
    {
        Log::error('Notification delivery failed', [
            'channel_id' => $this->channel->id,
            'channel_type' => $this->channel->type->value,
            'event' => $this->event,
            'monitor_id' => $this->monitor->id,
            'error' => $this->channel->maskSecrets($e->getMessage()),
        ]);

        $this->logFailure($e->getMessage());
    }

    protected function buildPayload(): array
    {
        $payload = [
            'monitor' => [
                'id' => $this->monitor->id,
                'name' => $this->monitor->name,
                'url' => $this->monitor->url,
            ],
            'event' => "monitor.{$this->event}",
            'incident' => [
                'id' => $this->incident->id,
                'cause' => $this->incident->cause->value,
                'started_at' => $this->incident->started_at->toIso8601String(),
            ],
            'check' => $this->check ? [
                'status_code' => $this->check->status_code,
                'response_time_ms' => $this->check->response_time_ms,
            ] : null,
        ];

        if ($this->isFlapEvent()) {
            $payload['message'] = $this->flapCopy();
            $payload['meta'] = $this->meta;
        }

        return $payload;
    }

    protected function isFlapEvent(): bool
    {
        return $this->event === 'flapping' || $this->event === 'stable';
    }

    protected function flapCopy(): string
    {
        $name = $this->monitor->name;
        $count = (int) ($this->meta['incident_count'] ?? 0);
        $window = MonitorFlapDampener::formatMinutes((int) ($this->meta['window_minutes'] ?? config('monitoring.flapping.window_minutes', 120)));
        $stable = MonitorFlapDampener::formatMinutes((int) ($this->meta['stable_minutes'] ?? config('monitoring.flapping.stable_minutes', 30)));

        return match ($this->event) {
            'flapping' => "Monitor {$name} is flapping: {$count} incidents in the last {$window} — down/up alerts muted until it stays stable for {$stable}",
            'stable' => "Monitor {$name} is stable again ({$count} incidents while flapping)",
            default => $name,
        };
    }

    protected function logSuccess(): void
    {
        NotificationLog::create([
            'notification_channel_id' => $this->channel->id,
            'monitor_id' => $this->monitor->id,
            'monitor_incident_id' => $this->incident->id,
            'event' => $this->event,
            'channel_type' => $this->channel->type->value,
            'status' => 'sent',
            'sent_at' => now(),
        ]);
    }

    protected function logFailure(string $error): void
    {
        NotificationLog::create([
            'notification_channel_id' => $this->channel->id,
            'monitor_id' => $this->monitor->id,
            'monitor_incident_id' => $this->incident->id,
            'event' => $this->event,
            'channel_type' => $this->channel->type->value,
            'status' => 'failed',
            'error_message' => mb_strcut($this->channel->maskSecrets($error), 0, 1000),
            'sent_at' => now(),
        ]);
    }
}
