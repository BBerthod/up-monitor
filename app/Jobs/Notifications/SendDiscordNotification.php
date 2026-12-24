<?php

namespace App\Jobs\Notifications;

use App\Exceptions\NotificationNotDeliveredException;
use App\Exceptions\UnsafeUrlException;
use App\Support\SafeHttp;
use App\Support\UrlSafetyValidator;

class SendDiscordNotification extends BaseNotificationJob
{
    protected function send(): void
    {
        $webhookUrl = $this->channel->settings['webhook_url'] ?? null;
        if (! $webhookUrl) {
            throw new NotificationNotDeliveredException('Discord channel has no webhook_url.');
        }

        try {
            UrlSafetyValidator::assertSafe($webhookUrl);
        } catch (UnsafeUrlException $e) {
            throw new NotificationNotDeliveredException('Discord URL blocked: '.$e->getMessage(), previous: $e);
        }

        $color = match ($this->event) {
            'down' => 15158332,
            'flapping' => 16750848,
            default => 3066993,
        };
        $title = $this->isFlapEvent()
            ? '[Up] '.$this->flapCopy()
            : '[Up] '.$this->monitor->name.' is '.($this->event === 'down' ? 'Down' : 'Up');

        SafeHttp::client()->timeout(10)->post($webhookUrl, [
            'embeds' => [[
                'title' => $title,
                'url' => $this->monitor->url,
                'color' => $color,
                'fields' => array_filter([
                    ['name' => 'URL', 'value' => $this->monitor->url, 'inline' => false],
                    $this->check ? ['name' => 'Status Code', 'value' => (string) $this->check->status_code, 'inline' => true] : null,
                    $this->check ? ['name' => 'Response Time', 'value' => "{$this->check->response_time_ms}ms", 'inline' => true] : null,
                    ['name' => 'Cause', 'value' => ucfirst(str_replace('_', ' ', $this->incident->cause->value)), 'inline' => true],
                ]),
                'timestamp' => now()->toIso8601String(),
                'footer' => ['text' => config('app.name')],
            ]],
        ])->throw();
    }
}
