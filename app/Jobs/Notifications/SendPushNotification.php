<?php

namespace App\Jobs\Notifications;

use App\Exceptions\NotificationNotDeliveredException;
use App\Exceptions\UnsafeUrlException;
use App\Models\PushSubscription;
use App\Support\UrlSafetyValidator;
use App\Support\WebPushFactory;
use Illuminate\Support\Facades\Log;
use Minishlink\WebPush\Subscription;
use Throwable;

class SendPushNotification extends BaseNotificationJob
{
    public int $timeout = 120;

    protected function send(): void
    {
        try {
            $webPush = app(WebPushFactory::class)->make();
        } catch (\Exception $e) {
            throw new NotificationNotDeliveredException('WebPush initialization failed: '.$e->getMessage(), previous: $e);
        }

        if ($this->isFlapEvent()) {
            $payload = json_encode([
                'title' => '[Up] '.$this->flapCopy(),
                'body' => "URL: {$this->monitor->url}",
                'data' => ['url' => config('app.url')."/monitors/{$this->monitor->id}"],
            ]);
        } else {
            $statusText = $this->event === 'down' ? 'Down' : 'Up';

            $payload = json_encode([
                'title' => "[Up] {$this->monitor->name} is {$statusText}",
                'body' => "URL: {$this->monitor->url} - Cause: ".ucfirst(str_replace('_', ' ', $this->incident->cause->value)),
                'data' => ['url' => config('app.url')."/monitors/{$this->monitor->id}"],
            ]);
        }

        $userIds = $this->channel->team->users()->pluck('id');
        $subscriptions = PushSubscription::whereIn('user_id', $userIds)->get();

        $accepted = 0;

        foreach ($subscriptions as $dbSubscription) {
            // Guard against SSRF via a tampered push endpoint stored in the DB.
            try {
                UrlSafetyValidator::assertSafe($dbSubscription->endpoint);
            } catch (UnsafeUrlException $e) {
                Log::warning('Push subscription endpoint blocked by SSRF guard', [
                    'endpoint' => $dbSubscription->endpoint,
                    'reason' => $e->getMessage(),
                ]);

                continue;
            }

            $report = null;
            try {
                $report = $webPush->sendOneNotification(Subscription::create([
                    'endpoint' => $dbSubscription->endpoint,
                    'publicKey' => $dbSubscription->p256dh,
                    'authToken' => $dbSubscription->auth,
                ]), $payload);
                $reason = $report->getReason();
            } catch (Throwable $e) {
                // Unusable keys: the other subscriptions must still be served.
                $reason = $e->getMessage();
            }

            if ($report?->isSuccess()) {
                $accepted++;

                // Reset failure counter on success so transient errors don't accumulate.
                if ($dbSubscription->failure_count > 0) {
                    $dbSubscription->update(['failure_count' => 0]);
                }

                continue;
            }

            if ($report?->isSubscriptionExpired()) {
                $dbSubscription->delete();
                Log::info('Deleted expired push subscription', ['endpoint' => $dbSubscription->endpoint]);
            } else {
                // Track consecutive non-410 failures. After 3 failures the browser
                // endpoint is considered permanently unreachable (e.g. revoked, stale).
                $newCount = $dbSubscription->failure_count + 1;

                if ($newCount >= 3) {
                    $dbSubscription->delete();
                    Log::warning('Deleted push subscription after 3 consecutive failures', [
                        'endpoint' => $dbSubscription->endpoint,
                        'reason' => $reason,
                    ]);
                } else {
                    $dbSubscription->update(['failure_count' => $newCount]);
                    Log::error('Push notification failed', [
                        'endpoint' => $dbSubscription->endpoint,
                        'reason' => $reason,
                        'failure_count' => $newCount,
                    ]);
                }
            }
        }

        // Not retried: a second run would push the failure counters above toward
        // deleting the subscriptions of a push service that is only briefly down.
        if ($accepted === 0) {
            throw new NotificationNotDeliveredException('No subscribed device accepted the push notification.');
        }
    }
}
