<?php

namespace Tests\Feature\Jobs;

use App\Jobs\Notifications\BaseNotificationJob;
use App\Jobs\Notifications\SendDiscordNotification;
use App\Jobs\Notifications\SendNtfyNotification;
use App\Jobs\Notifications\SendSlackNotification;
use App\Jobs\Notifications\SendTelegramNotification;
use App\Jobs\Notifications\SendWebhookNotification;
use App\Models\Monitor;
use App\Models\MonitorIncident;
use App\Models\NotificationChannel;
use App\Models\NotificationLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class NotificationFailureRedactionTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  class-string<BaseNotificationJob>  $job
     * @param  array<string, mixed>  $settings
     * @param  list<string>  $secrets
     */
    #[DataProvider('channelProvider')]
    public function test_channel_secrets_reach_neither_the_log_nor_the_history(string $job, string $type, array $settings, string $url, array $secrets, string $host): void
    {
        $error = $this->failAndReadError($job, $type, $settings, "cURL error 28: Operation timed out for {$url}");

        foreach ($secrets as $secret) {
            $this->assertStringNotContainsString($secret, $error);
        }
        $this->assertStringContainsString('cURL error 28: Operation timed out', $error);
        $this->assertStringContainsString($host, $error);
    }

    public static function channelProvider(): array
    {
        return [
            'generic webhook, secret in the path' => [
                SendWebhookNotification::class, 'webhook',
                ['url' => 'https://hooks.example.com/in/fakePathSecret', 'secret' => 'fake-signing-secret'],
                'https://hooks.example.com/in/fakePathSecret with fake-signing-secret',
                ['fakePathSecret', 'fake-signing-secret'], 'hooks.example.com',
            ],
            'generic webhook, url normalized by the http client' => [
                SendWebhookNotification::class, 'webhook',
                ['url' => 'https://Hooks.example.com/in/fake|Päth'],
                'https://hooks.example.com/in/fake%7CP%C3%A4th',
                ['fake%7CP'], 'hooks.example.com',
            ],
            'slack' => [
                SendSlackNotification::class, 'slack',
                ['webhook_url' => 'https://hooks.slack.com/services/T0/B0/fakeSlackSecret'],
                'https://hooks.slack.com/services/T0/B0/fakeSlackSecret',
                ['fakeSlackSecret'], 'hooks.slack.com',
            ],
            'discord' => [
                SendDiscordNotification::class, 'discord',
                ['webhook_url' => 'https://discord.com/api/webhooks/1/fakeDiscordSecret'],
                'https://discord.com/api/webhooks/1/fakeDiscordSecret',
                ['fakeDiscordSecret'], 'discord.com',
            ],
            'telegram' => [
                SendTelegramNotification::class, 'telegram',
                ['bot_token' => '123456:fakeTelegramToken', 'chat_id' => '-1'],
                'https://api.telegram.org/bot123456:fakeTelegramToken/sendMessage (123456%3AfakeTelegramToken)',
                ['fakeTelegramToken'], 'api.telegram.org',
            ],
            'ntfy' => [
                SendNtfyNotification::class, 'ntfy',
                ['server' => 'https://ntfy.example.com', 'topic' => 'fake-topic-1', 'token' => 'tk_fakeNtfyToken'],
                'https://ntfy.example.com/fake-topic-1 (topic fake-topic-1, tk_fakeNtfyToken)',
                ['fake-topic-1', 'tk_fakeNtfyToken'], 'ntfy.example.com',
            ],
        ];
    }

    public function test_the_message_is_masked_before_it_is_truncated(): void
    {
        // The secret straddles the 1000-character limit: cutting first would leave its first half readable.
        $error = $this->failAndReadError(
            SendTelegramNotification::class, 'telegram',
            ['bot_token' => '123456:fakeTelegramToken', 'chat_id' => '-1'],
            str_repeat('x', 985).' 123456:fakeTelegramToken',
        );

        $this->assertStringNotContainsString('123456:', $error);
        $this->assertStringEndsWith('x ***', $error);
    }

    public function test_the_cut_keeps_valid_utf8(): void
    {
        $monitor = Monitor::factory()->create();
        $incident = MonitorIncident::factory()->create(['monitor_id' => $monitor->id]);
        $channel = NotificationChannel::factory()->create(['team_id' => $monitor->team_id, 'type' => 'slack', 'settings' => ['webhook_url' => 'https://example.com/hook']]);

        (new SendSlackNotification($channel, 'down', $monitor, $incident))->failed(new ConnectionException(str_repeat('x', 999).'é'));

        $this->assertSame(str_repeat('x', 999), NotificationLog::withoutGlobalScopes()->sole()->error_message);
    }

    /** Runs failed() and returns the stored error, after checking the logged one is the same. */
    private function failAndReadError(string $job, string $type, array $settings, string $message): string
    {
        $monitor = Monitor::factory()->create();
        $incident = MonitorIncident::factory()->create(['monitor_id' => $monitor->id]);
        $channel = NotificationChannel::factory()->create(['team_id' => $monitor->team_id, 'type' => $type, 'settings' => $settings]);
        Log::spy();

        (new $job($channel, 'down', $monitor, $incident))->failed(new ConnectionException($message));

        $stored = NotificationLog::withoutGlobalScopes()->sole()->error_message;
        Log::shouldHaveReceived('error')->once()->withArgs(
            fn (string $title, array $context): bool => $title === 'Notification delivery failed' && $context['error'] === $stored,
        );

        return $stored;
    }
}
