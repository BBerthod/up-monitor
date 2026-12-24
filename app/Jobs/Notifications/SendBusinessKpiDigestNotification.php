<?php

namespace App\Jobs\Notifications;

use App\Jobs\Middleware\MaskChannelSecrets;
use App\Models\NotificationChannel;
use App\Support\CircuitBreaker;
use App\Support\SafeHttp;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Posts the grouped business-KPI webhook of a collection wave (built by
 * KpiRegressionDetector::flushTtfbWebhookDigest) to one webhook channel.
 *
 * Same delivery as SendBusinessKpiNotification::sendWebhook(): unsigned JSON
 * POST through SafeHttp, behind the channel's circuit breaker.
 */
class SendBusinessKpiDigestNotification implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 30;

    public array $backoff = [30, 60, 120];

    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public readonly NotificationChannel $channel,
        public readonly array $payload,
    ) {
        $this->onQueue('notifications');
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new MaskChannelSecrets($this->channel)];
    }

    public function handle(): void
    {
        $url = $this->channel->settings['url'] ?? null;
        if (! $url) {
            return;
        }

        $circuitKey = "notification:{$this->channel->id}";

        if (CircuitBreaker::isOpen($circuitKey)) {
            Log::info('Business KPI digest skipped — circuit breaker open', [
                'channel_id' => $this->channel->id,
            ]);

            return;
        }

        try {
            SafeHttp::client()->timeout(10)->post($url, $this->payload)->throw();
            CircuitBreaker::recordSuccess($circuitKey);
        } catch (Throwable $e) {
            CircuitBreaker::recordFailure($circuitKey);
            throw $e;
        }
    }

    public function failed(Throwable $e): void
    {
        Log::error('Business KPI digest delivery failed', [
            'channel_id' => $this->channel->id,
            'count' => $this->payload['count'] ?? null,
            'error' => $this->channel->maskSecrets($e->getMessage()),
        ]);
    }
}
