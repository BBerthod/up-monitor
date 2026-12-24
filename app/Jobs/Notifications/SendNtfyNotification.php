<?php

namespace App\Jobs\Notifications;

use App\Exceptions\NotificationNotDeliveredException;
use App\Support\NtfyPublisher;

class SendNtfyNotification extends BaseNotificationJob
{
    protected function send(): void
    {
        $settings = $this->channel->settings ?? [];

        if ($this->isFlapEvent()) {
            $sent = NtfyPublisher::publish(
                $settings,
                '[Up] '.$this->flapCopy(),
                "URL: {$this->monitor->url}",
                NtfyPublisher::PRIORITY_DEFAULT,
                [$this->event === 'flapping' ? 'warning' : 'white_check_mark'],
                config('app.url')."/monitors/{$this->monitor->id}",
            );
        } else {
            $isDown = $this->event === 'down';

            $sent = NtfyPublisher::publish(
                $settings,
                '[Up] '.$this->monitor->name.' is '.($isDown ? 'Down' : 'Up'),
                "URL: {$this->monitor->url} - Cause: ".ucfirst(str_replace('_', ' ', $this->incident->cause->value)),
                $isDown ? NtfyPublisher::downPriority($settings) : NtfyPublisher::PRIORITY_DEFAULT,
                [$isDown ? 'rotating_light' : 'white_check_mark'],
                config('app.url')."/monitors/{$this->monitor->id}",
            );
        }

        if (! $sent) {
            throw new NotificationNotDeliveredException('ntfy channel has no topic, or its server is blocked.');
        }
    }
}
