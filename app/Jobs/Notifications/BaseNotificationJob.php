<?php

namespace App\Jobs\Notifications;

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
use Illuminate\Support\Facades\Log;
use Throwable;

abstract class BaseNotificationJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 30;

    public array $backoff = [30, 60, 120];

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

    abstract protected function send(): void;

    public function handle(): void
    {
        $circuitKey = "notification:{$this->channel->id}";

        if (CircuitBreaker::isOpen($circuitKey)) {
            Log::info('Notification skipped — circuit breaker open', [
                'channel_id' => $this->channel->id,
                'channel_type' => $this->channel->type->value,
                'event' => $this->event,
            ]);

            return;
        }

        try {
            $this->send();
            CircuitBreaker::recordSuccess($circuitKey);
        } catch (Throwable $e) {
            CircuitBreaker::recordFailure($circuitKey);
            throw $e;
        }

        $this->logSuccess();
    }

    public function failed(Throwable $e): void
    {
        Log::error('Notification delivery failed', [
            'channel_id' => $this->channel->id,
            'channel_type' => $this->channel->type->value,
            'event' => $this->event,
            'monitor_id' => $this->monitor->id,
            'error' => $e->getMessage(),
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
            'error_message' => substr($error, 0, 1000),
            'sent_at' => now(),
        ]);
    }
}
