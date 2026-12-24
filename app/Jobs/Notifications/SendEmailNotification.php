<?php

namespace App\Jobs\Notifications;

use App\Exceptions\NotificationNotDeliveredException;
use App\Mail\MonitorAlertMail;
use Illuminate\Support\Facades\Mail;

class SendEmailNotification extends BaseNotificationJob
{
    protected function send(): void
    {
        $payload = $this->buildPayload();

        // The channel form stores a comma-separated list.
        $recipients = $this->channel->settings['recipients'] ?? [];
        $recipients = array_values(array_filter(array_map(
            'trim',
            is_array($recipients) ? $recipients : explode(',', (string) $recipients),
        )));

        if ($recipients === []) {
            throw new NotificationNotDeliveredException('Email channel has no recipient.');
        }

        Mail::to($recipients)
            ->send(new MonitorAlertMail($this->event, $payload));
    }
}
