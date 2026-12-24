<?php

namespace Tests\Feature\Services;

use App\DTOs\ClaudeRoutineFireResult;
use App\Enums\ChannelType;
use App\Jobs\Notifications\SendPushNotification;
use App\Mail\MonitorAlertMail;
use App\Models\Monitor;
use App\Models\MonitorIncident;
use App\Models\NotificationChannel;
use App\Models\NotificationLog;
use App\Models\PushSubscription;
use App\Models\Team;
use App\Models\User;
use App\Services\Claude\ClaudeRoutineClient;
use App\Services\NotificationService;
use App\Support\CircuitBreaker;
use App\Support\UrlSafetyValidator;
use App\Support\WebPushFactory;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Minishlink\WebPush\VAPID;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** The "test" button of a channel sends a real message, or says that it did not. */
class ChannelTestButtonTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Mail::fake();
        Http::preventStrayRequests();
        UrlSafetyValidator::setResolver(static fn (string $host, int $type): array => $type === DNS_A
            ? [['ip' => '93.184.216.34']]
            : []);
        $this->user = User::factory()->create(['team_id' => Team::factory()->create()->id]);
    }

    protected function tearDown(): void
    {
        UrlSafetyValidator::setResolver(null);
        parent::tearDown();
    }

    public function test_email_channel_sends_to_every_recipient_of_the_list(): void
    {
        $this->press($this->channel(ChannelType::EMAIL, ['recipients' => 'a@example.com, b@example.com']))
            ->assertSessionHas('success');

        Mail::assertSent(MonitorAlertMail::class, 1);
        Mail::assertSent(MonitorAlertMail::class, fn (MonitorAlertMail $mail): bool => $mail->hasTo('a@example.com') && $mail->hasTo('b@example.com'));
    }

    #[DataProvider('httpChannels')]
    public function test_http_channel_posts_a_message(ChannelType $type, array $settings, string $url): void
    {
        Http::fake(['*' => Http::response(['id' => '1'])]);

        $this->press($this->channel($type, $settings))->assertSessionHas('success');

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->url() === $url && str_contains($request->body(), 'Test Monitor'));
    }

    #[DataProvider('httpChannels')]
    public function test_http_channel_refused_by_its_target_reports_a_failure(ChannelType $type, array $settings, string $url): void
    {
        Http::fake([$url => Http::response('no', 500)]);
        $channel = $this->channel($type, $settings);

        $this->press($channel)->assertSessionHas('error')->assertSessionMissing('success');

        for ($i = 0; $i < 5; $i++) {
            rescue(fn () => app(NotificationService::class)->sendTestNotification($channel), report: false);
        }

        $this->assertFalse(CircuitBreaker::isOpen("notification:{$channel->id}"), 'Failed tests must not cut real alerts.');
    }

    public static function httpChannels(): array
    {
        return [
            'webhook' => [ChannelType::WEBHOOK, ['url' => 'https://hooks.example.com/up'], 'https://hooks.example.com/up'],
            'slack' => [ChannelType::SLACK, ['webhook_url' => 'https://slack.example.com/up'], 'https://slack.example.com/up'],
            'discord' => [ChannelType::DISCORD, ['webhook_url' => 'https://discord.example.com/up'], 'https://discord.example.com/up'],
            'ntfy' => [ChannelType::NTFY, ['topic' => 'up-test'], 'https://ntfy.sh/'],
        ];
    }

    public function test_push_channel_sends_to_the_subscribed_device(): void
    {
        $this->subscribeDevice();
        $pushService = $this->fakePushService(new Response(201));

        $this->press($this->channel(ChannelType::PUSH))->assertSessionHas('success');

        $this->assertCount(0, $pushService);
    }

    public function test_each_device_receives_a_push_only_once(): void
    {
        $this->subscribeDevice('https://push.example.com/device-1');
        $this->subscribeDevice('https://push.example.com/device-2');
        // One answer more per device than expected: a second push would consume it.
        $pushService = $this->fakePushService(...array_fill(0, 4, new Response(201)));

        $this->press($this->channel(ChannelType::PUSH))->assertSessionHas('success');

        $this->assertCount(2, $pushService, 'A device received the same push twice.');
    }

    public function test_push_channel_refused_by_every_device_reports_a_failure(): void
    {
        $this->subscribeDevice();
        $this->fakePushService(new Response(500));

        $this->press($this->channel(ChannelType::PUSH))->assertSessionHas('error')->assertSessionMissing('success');
    }

    public function test_claude_channel_fires_its_routine(): void
    {
        $this->mock(ClaudeRoutineClient::class)->shouldReceive('fire')->once()
            ->andReturn(new ClaudeRoutineFireResult(ok: true, status: 200, sessionUrl: 'https://example.com/s1'));
        $channel = $this->channel(ChannelType::CLAUDE, ['routine_id' => 'trig_test', 'token' => Crypt::encryptString('example-token')]);

        $this->press($channel)->assertSessionHas('success');
    }

    #[DataProvider('channelsWithoutRecipient')]
    public function test_channel_without_any_recipient_reports_a_failure(ChannelType $type, array $settings): void
    {
        Http::fake();
        $this->fakePushService();

        $this->press($this->channel($type, $settings))->assertSessionHas('error')->assertSessionMissing('success');

        Http::assertNothingSent();
        Mail::assertNothingSent();
    }

    public static function channelsWithoutRecipient(): array
    {
        return [
            'email without recipient' => [ChannelType::EMAIL, ['recipients' => ' , ']],
            'webhook without url' => [ChannelType::WEBHOOK, []],
            'webhook to a private address' => [ChannelType::WEBHOOK, ['url' => 'http://127.0.0.1/x']],
            'slack without url' => [ChannelType::SLACK, []],
            'slack to a private address' => [ChannelType::SLACK, ['webhook_url' => 'http://127.0.0.1/x']],
            'discord without url' => [ChannelType::DISCORD, []],
            'discord to a private address' => [ChannelType::DISCORD, ['webhook_url' => 'http://127.0.0.1/x']],
            'ntfy without topic' => [ChannelType::NTFY, []],
            'ntfy on a private server' => [ChannelType::NTFY, ['topic' => 'up-test', 'server' => 'http://127.0.0.1']],
            'push without device' => [ChannelType::PUSH, []],
        ];
    }

    public function test_successful_test_reopens_a_cut_channel(): void
    {
        Http::fake(['*' => Http::response()]);
        $channel = $this->channel(ChannelType::NTFY, ['topic' => 'up-test']);
        for ($i = 0; $i < 5; $i++) {
            CircuitBreaker::recordFailure("notification:{$channel->id}");
        }

        $this->press($channel)->assertSessionHas('success');

        $this->assertFalse(CircuitBreaker::isOpen("notification:{$channel->id}"));
    }

    public function test_real_alert_without_recipient_is_recorded_as_failed_not_sent(): void
    {
        $monitor = Monitor::factory()->create(['team_id' => $this->user->team_id]);
        $incident = MonitorIncident::factory()->for($monitor)->create();

        $this->fakePushService();

        SendPushNotification::dispatch($this->channel(ChannelType::PUSH), 'down', $monitor, $incident);

        $log = NotificationLog::withoutGlobalScopes()->sole();
        $this->assertSame('failed', $log->status);
        $this->assertStringContainsString('No subscribed device', $log->error_message);
    }

    private function press(NotificationChannel $channel): \Illuminate\Testing\TestResponse
    {
        $this->app['session']->flush();

        return $this->actingAs($this->user)->post("/channels/{$channel->id}/test");
    }

    private function channel(ChannelType $type, array $settings = []): NotificationChannel
    {
        return NotificationChannel::factory()->create([
            'team_id' => $this->user->team_id,
            'type' => $type,
            'settings' => $settings,
        ]);
    }

    private function subscribeDevice(string $endpoint = 'https://push.example.com/device'): void
    {
        PushSubscription::create([
            'user_id' => $this->user->id,
            'endpoint' => $endpoint,
            'p256dh' => VAPID::createVapidKeys()['publicKey'],
            'auth' => rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '='),
        ]);
    }

    /** Answers of the push service, one per expected request: a request too many fails. */
    private function fakePushService(Response ...$responses): MockHandler
    {
        $keys = VAPID::createVapidKeys();
        config([
            'app.url' => 'https://up.example.com',
            'services.webpush.vapid.public_key' => $keys['publicKey'],
            'services.webpush.vapid.private_key' => $keys['privateKey'],
        ]);
        $handler = new MockHandler($responses);
        $this->app->instance(WebPushFactory::class, new WebPushFactory($handler));

        return $handler;
    }
}
