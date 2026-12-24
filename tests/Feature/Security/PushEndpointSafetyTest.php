<?php

namespace Tests\Feature\Security;

use App\Enums\ChannelType;
use App\Jobs\Notifications\SendPushNotification;
use App\Jobs\SendIngestNotification;
use App\Models\IngestEvent;
use App\Models\IngestSource;
use App\Models\Monitor;
use App\Models\MonitorIncident;
use App\Models\NotificationChannel;
use App\Models\PushSubscription;
use App\Models\Team;
use App\Models\User;
use App\Support\UrlSafetyValidator;
use App\Support\WebPushFactory;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Minishlink\WebPush\VAPID;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A push endpoint is a URL chosen by the user and called by the server: it must
 * never lead to an internal address, neither directly nor through a redirect.
 */
class PushEndpointSafetyTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private NotificationChannel $channel;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(PreventRequestForgery::class);
        UrlSafetyValidator::setResolver(static fn (string $host, int $type): array => match (true) {
            $type !== DNS_A => [],
            $host === 'internal.example.com' => [['ip' => '10.0.0.5']],
            default => [['ip' => '93.184.216.34']],
        });

        $keys = VAPID::createVapidKeys();
        config([
            'app.url' => 'https://up.example.com',
            'services.webpush.vapid.public_key' => $keys['publicKey'],
            'services.webpush.vapid.private_key' => $keys['privateKey'],
        ]);

        $this->user = User::factory()->create(['team_id' => Team::factory()->create()->id]);
        $this->channel = NotificationChannel::factory()->create([
            'team_id' => $this->user->team_id,
            'type' => ChannelType::PUSH,
            'settings' => [],
        ]);
    }

    protected function tearDown(): void
    {
        UrlSafetyValidator::setResolver(null);
        parent::tearDown();
    }

    private function subscribe(string $endpoint, ?string $p256dh = null): PushSubscription
    {
        return PushSubscription::create([
            'user_id' => $this->user->id,
            'endpoint' => $endpoint,
            'p256dh' => $p256dh ?? VAPID::createVapidKeys()['publicKey'],
            'auth' => rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '='),
        ]);
    }

    /** @param  list<Response>  $responses */
    private function fakePushService(array $responses): MockHandler
    {
        $handler = new MockHandler($responses);
        $this->app->instance(WebPushFactory::class, new WebPushFactory($handler));

        return $handler;
    }

    private function sendIngestEvent(): void
    {
        $source = IngestSource::factory()->create(['team_id' => $this->user->team_id]);
        $event = new IngestEvent(['type' => 'log', 'level' => 'critical', 'message' => 'Disk failure', 'occurred_at' => now()]);

        (new SendIngestNotification($this->channel, $source, $event))->handle();
    }

    private function sendMonitorDown(): void
    {
        $monitor = Monitor::factory()->create(['team_id' => $this->user->team_id, 'url' => 'https://example.com/'.Monitor::count()]);

        (new SendPushNotification($this->channel, 'down', $monitor, MonitorIncident::factory()->for($monitor)->create()))->handle();
    }

    /** @return array<string, array{string}> */
    public static function unsafeEndpoints(): array
    {
        return [
            'plain http' => ['http://push.example.com/subscription-1'],
            'loopback' => ['https://127.0.0.1/subscription-1'],
            'metadata address' => ['https://169.254.169.254/latest'],
            'name resolving to a private address' => ['https://internal.example.com/subscription-1'],
        ];
    }

    #[DataProvider('unsafeEndpoints')]
    public function test_an_unsafe_endpoint_cannot_be_saved(string $endpoint): void
    {
        $payload = ['endpoint' => $endpoint, 'keys' => ['p256dh' => 'example-p256dh', 'auth' => 'example-auth']];

        $this->actingAs($this->user)
            ->postJson(route('push-subscriptions.store'), $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['endpoint']);

        Sanctum::actingAs($this->user, ['*']);
        $this->postJson('/api/push-subscriptions', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['endpoint']);

        $this->assertDatabaseCount('push_subscriptions', 0);
    }

    public function test_an_ingest_event_never_connects_to_a_private_endpoint_already_stored(): void
    {
        $listener = stream_socket_server('tcp://127.0.0.1:0');
        $this->subscribe('http://'.stream_socket_get_name($listener, false).'/subscription-1');

        $this->sendIngestEvent();

        $this->assertFalse(@stream_socket_accept($listener, 0), 'The job connected to a private address.');
    }

    #[DataProvider('senders')]
    public function test_an_unusable_subscription_does_not_stop_the_others(string $sender): void
    {
        $this->subscribe('https://internal.example.com/subscription-1');
        $this->subscribe('https://push.example.com/subscription-2', 'not-a-key');
        $this->subscribe('https://push.example.com/subscription-3');
        $handler = $this->fakePushService([new Response(201)]);

        $this->{$sender}();

        $this->assertSame('https://push.example.com/subscription-3', (string) $handler->getLastRequest()?->getUri());
        $this->assertCount(0, $handler);
        $this->assertDatabaseCount('push_subscriptions', 3);
    }

    /** @return array<string, array{string}> */
    public static function senders(): array
    {
        return ['ingest event' => ['sendIngestEvent'], 'monitor down' => ['sendMonitorDown']];
    }

    public function test_a_subscription_with_unusable_keys_ends_up_removed(): void
    {
        $this->subscribe('https://push.example.com/subscription-1', 'not-a-key');

        $this->sendMonitorDown();
        $this->sendMonitorDown();
        $this->assertDatabaseHas('push_subscriptions', ['failure_count' => 2]);

        $this->sendMonitorDown();
        $this->assertDatabaseCount('push_subscriptions', 0);
    }

    #[DataProvider('senders')]
    public function test_a_push_service_cannot_redirect_the_server(string $sender): void
    {
        $this->subscribe('https://push.example.com/subscription-1');
        $handler = $this->fakePushService([
            new Response(307, ['Location' => 'https://other.example.com/']),
            new Response(201),
        ]);

        $this->{$sender}();

        $this->assertSame('push.example.com', $handler->getLastRequest()?->getUri()->getHost());
        $this->assertCount(1, $handler, 'The redirect was followed.');
    }

    #[DataProvider('senders')]
    public function test_the_connection_is_pinned_to_the_validated_address(string $sender): void
    {
        $this->subscribe('https://push.example.com/subscription-1');
        $handler = $this->fakePushService([new Response(201)]);

        $this->{$sender}();

        $this->assertSame(['push.example.com:443:93.184.216.34'], $handler->getLastOptions()['curl'][CURLOPT_RESOLVE] ?? null);
    }

    #[DataProvider('senders')]
    public function test_an_expired_subscription_is_still_removed(string $sender): void
    {
        $this->subscribe('https://push.example.com/subscription-1');
        $this->fakePushService([new Response(410)]);

        $this->{$sender}();

        $this->assertDatabaseCount('push_subscriptions', 0);
    }
}
