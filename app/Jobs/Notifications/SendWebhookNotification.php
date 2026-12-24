<?php

namespace App\Jobs\Notifications;

use App\Exceptions\NotificationNotDeliveredException;
use App\Exceptions\UnsafeUrlException;
use App\Support\SafeHttp;
use App\Support\UrlSafetyValidator;

class SendWebhookNotification extends BaseNotificationJob
{
    protected function send(): void
    {
        $url = $this->channel->settings['url'] ?? null;
        if (! $url) {
            throw new NotificationNotDeliveredException('Webhook channel has no url.');
        }

        try {
            UrlSafetyValidator::assertSafe($url);
        } catch (UnsafeUrlException $e) {
            throw new NotificationNotDeliveredException('Webhook URL blocked: '.$e->getMessage(), previous: $e);
        }

        $body = json_encode($this->buildPayload(), JSON_THROW_ON_ERROR);

        $headers = ['Content-Type' => 'application/json'];

        $secret = $this->channel->settings['secret'] ?? null;
        if (! empty($secret)) {
            $headers['X-Up-Signature'] = 'sha256='.hash_hmac('sha256', $body, $secret);
        }

        SafeHttp::client()->timeout(10)
            ->withHeaders($headers)
            ->withBody($body, 'application/json')
            ->post($url)
            ->throw();
    }
}
