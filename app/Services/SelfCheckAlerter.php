<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\ChannelType;
use App\Enums\UserRole;
use App\Mail\SelfCheckAlertMail;
use App\Models\NotificationChannel;
use App\Models\User;
use App\Support\NtfyPublisher;
use App\Support\SafeHttp;
use App\Support\SecretRedactor;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Throwable;

/**
 * Tells the instance operators that Up itself is ill. Everything is sent within the
 * calling process: the queue workers may be the very thing that is broken.
 *
 * Recipients: the active channels of the super-admins' teams, else their own mailbox.
 */
class SelfCheckAlerter
{
    private const REPEAT_AFTER_MINUTES = 60;

    private const DIRECT_CHANNELS = [
        ChannelType::EMAIL->value,
        ChannelType::NTFY->value,
        ChannelType::SLACK->value,
        ChannelType::DISCORD->value,
        ChannelType::WEBHOOK->value,
    ];

    /**
     * @param  list<array{key: string, message: string}>  $problems
     */
    public function alert(array $problems): void
    {
        $due = array_values(array_filter(
            $problems,
            fn (array $problem): bool => Cache::add($this->sentKey($problem['key']), true, now()->addMinutes(self::REPEAT_AFTER_MINUTES)),
        ));

        if ($due === []) {
            return;
        }

        $accepted = false;

        try {
            $accepted = $this->send(SecretRedactor::redact(implode("\n", array_column($due, 'message'))));
        } finally {
            if (! $accepted) {
                // Nobody was told: the next run must try again.
                foreach ($due as $problem) {
                    Cache::forget($this->sentKey($problem['key']));
                }

                Log::critical('SelfCheckAlerter: no recipient accepted the alert', [
                    'problems' => array_column($due, 'key'),
                ]);
            }
        }
    }

    private function send(string $body): bool
    {
        $title = '[Up] Self-check failed on '.parse_url((string) config('app.url'), PHP_URL_HOST);
        $operators = User::query()->where('role', UserRole::SUPER_ADMIN->value)->get();

        $channels = NotificationChannel::withoutGlobalScopes()
            ->whereIn('team_id', $operators->pluck('team_id')->filter()->unique())
            ->where('is_active', true)
            ->whereIn('type', self::DIRECT_CHANNELS)
            ->get();

        $accepted = 0;
        foreach ($channels as $channel) {
            $accepted += (int) $this->attempt(
                fn () => $this->sendTo($channel, $title, $body),
                ['channel_id' => $channel->id],
            );
        }

        if ($accepted === 0) {
            foreach ($operators as $operator) {
                $accepted += (int) $this->attempt(
                    fn () => Mail::to($operator->email)->send(new SelfCheckAlertMail($title, $body)),
                    ['user_id' => $operator->id],
                );
            }
        }

        return $accepted > 0;
    }

    /**
     * One failing recipient must not keep the others from being told.
     *
     * @param  array<string, int>  $context
     */
    private function attempt(callable $send, array $context): bool
    {
        try {
            $send();

            return true;
        } catch (Throwable $e) {
            Log::error('SelfCheckAlerter: recipient not reached', [
                ...$context,
                'error' => SecretRedactor::redact($e->getMessage()),
            ]);

            return false;
        }
    }

    private function sendTo(NotificationChannel $channel, string $title, string $body): void
    {
        $settings = $channel->settings ?? [];

        match ($channel->type) {
            ChannelType::EMAIL => Mail::to($this->recipients($settings))->send(new SelfCheckAlertMail($title, $body)),
            ChannelType::NTFY => NtfyPublisher::publishConfirmed($settings, $title, $body, NtfyPublisher::downPriority($settings), ['rotating_light']),
            ChannelType::SLACK => $this->post($settings['webhook_url'] ?? null, ['text' => "*{$title}*\n{$body}"]),
            ChannelType::DISCORD => $this->post($settings['webhook_url'] ?? null, ['content' => mb_substr("**{$title}**\n{$body}", 0, 2000)]),
            ChannelType::WEBHOOK => $this->post(
                $settings['url'] ?? null,
                ['event' => 'up.self_check_failed', 'title' => $title, 'message' => $body],
                $settings['secret'] ?? null,
            ),
        };
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return non-empty-list<string>
     */
    private function recipients(array $settings): array
    {
        $recipients = $settings['recipients'] ?? [];
        $recipients = is_string($recipients) ? explode(',', $recipients) : (array) $recipients;
        $recipients = array_values(array_filter(array_map('trim', $recipients)));

        return $recipients !== [] ? $recipients : throw new RuntimeException('Email channel has no recipient.');
    }

    /**
     * @param  array<string, string>  $payload
     */
    private function post(?string $url, array $payload, ?string $secret = null): void
    {
        if (blank($url)) {
            throw new RuntimeException('Channel has no URL.');
        }

        $body = json_encode($payload, JSON_THROW_ON_ERROR);
        $headers = filled($secret) ? ['X-Up-Signature' => 'sha256='.hash_hmac('sha256', $body, $secret)] : [];

        SafeHttp::client()->timeout(10)
            ->withHeaders($headers)
            ->withBody($body, 'application/json')
            ->post($url)
            ->throw();
    }

    private function sentKey(string $problem): string
    {
        return "self-check-alert:{$problem}";
    }
}
