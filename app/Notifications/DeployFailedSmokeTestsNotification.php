<?php

namespace App\Notifications;

use App\Models\DeployEvent;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class DeployFailedSmokeTestsNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public DeployEvent $deployEvent)
    {
        // A mail that reports a failure must not wait behind the long jobs of the default queue.
        $this->onQueue('notifications');
    }

    public function via($notifiable): array
    {
        return ['mail'];
    }

    public function toMail($notifiable): MailMessage
    {
        $commit = $this->deployEvent->commit_sha
            ? " (commit: {$this->deployEvent->commit_sha})"
            : '';

        $failedTests = collect($this->deployEvent->smoke_test_results ?? [])
            ->filter(fn ($r) => ! $r['passed'])
            ->values();

        $message = (new MailMessage)
            ->subject("Deploy FAILED smoke tests: {$this->deployEvent->application_name}")
            ->error()
            ->line("Smoke tests FAILED for **{$this->deployEvent->application_name}**{$commit}.")
            ->line('No automatic rollback is performed. Check the deployment in Dokploy and roll back manually if needed.');

        foreach ($failedTests as $test) {
            $message->line("- `{$test['url']}`: {$test['error']}");
        }

        return $message->line("Deployed at: {$this->deployEvent->deployed_at->format('Y-m-d H:i:s')} UTC");
    }
}
