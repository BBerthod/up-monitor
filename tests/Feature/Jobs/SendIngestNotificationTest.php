<?php

namespace Tests\Feature\Jobs;

use App\Enums\ChannelType;
use App\Jobs\SendIngestNotification;
use App\Models\IngestEvent;
use App\Models\IngestSource;
use App\Models\NotificationChannel;
use App\Models\PushSubscription;
use App\Models\User;
use App\Support\UrlSafetyValidator;
use App\Support\WebPushFactory;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Minishlink\WebPush\Encryption;
use Minishlink\WebPush\VAPID;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Every channel refuses a text over its own limit, and the alert is then lost:
 * whatever an application sends must reach the channel, shortened if needed.
 */
class SendIngestNotificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // No real DNS in tests: every host resolves to a public address.
        UrlSafetyValidator::setResolver(static fn (string $host, int $type): array => $type === DNS_A ? [['ip' => '93.184.216.34']] : []);
        Http::fake();
    }

    protected function tearDown(): void
    {
        UrlSafetyValidator::setResolver(null);
        parent::tearDown();
    }

    /** @return array<string, array{string}> */
    public static function longMessages(): array
    {
        return [
            'ascii' => [str_repeat('x', 10_000)],
            'accents' => [str_repeat('é', 10_000)],
            'emoji' => [str_repeat("\u{1F6A8}", 10_000)],
            'markup' => [str_repeat('<&>"', 2_500)],
        ];
    }

    /** @param  array<string, mixed>|null  $context */
    private function send(NotificationChannel $channel, string $message, ?array $context = null, string $sourceName = 'Shop'): Request
    {
        $this->runJob($channel, $message, $context, $sourceName);

        return Http::recorded()->last()[0];
    }

    /** @param  array<string, mixed>|null  $context */
    private function runJob(NotificationChannel $channel, string $message, ?array $context, string $sourceName): void
    {
        $source = IngestSource::factory()->create(['team_id' => $channel->team_id, 'name' => $sourceName]);
        $event = new IngestEvent([
            'type' => 'log',
            'level' => 'critical',
            'message' => $message,
            'context' => $context,
            'occurred_at' => now(),
        ]);

        (new SendIngestNotification($channel, $source, $event))->handle();
    }

    private function assertFits(int $max, string $text): void
    {
        $this->assertTrue(mb_check_encoding($text, 'UTF-8'));
        $this->assertStringNotContainsString("\u{FFFD}", $text);
        $this->assertLessThanOrEqual($max, $this->utf16Length($text));
    }

    /** Strictest way a channel may count characters: an emoji is worth two. */
    private function utf16Length(string $text): int
    {
        return intdiv(strlen(mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')), 2);
    }

    #[DataProvider('longMessages')]
    public function test_slack_blocks_stay_under_their_limits(string $message): void
    {
        $request = $this->send(
            NotificationChannel::factory()->slack()->create(),
            $message,
            ['sql' => $message, 'nested' => ['deep' => $message]],
            str_repeat('N', 255),
        );

        [$header, $section, $fields] = $request['attachments'][0]['blocks'];
        $this->assertFits(150, $header['text']['text']);
        $this->assertFits(3000, $section['text']['text']);
        $this->assertGreaterThan(2900, $this->utf16Length($section['text']['text']));
        foreach ($fields['fields'] as $field) {
            $this->assertFits(2000, $field['text']);
        }

        // No entity left half cut.
        $this->assertDoesNotMatchRegularExpression('/&(?!amp;|lt;|gt;)/', $section['text']['text'].$fields['fields'][2]['text']);
    }

    public function test_slack_markup_in_the_message_and_context_is_escaped(): void
    {
        $request = $this->send(
            NotificationChannel::factory()->slack()->create(),
            '<!channel> A & B <https://example.com|Sign in>',
            ['input' => 'a` <!here> *b* `c'],
        );

        [, $section, $fields] = $request['attachments'][0]['blocks'];
        $this->assertSame('&lt;!channel&gt; A &amp; B &lt;https://example.com|Sign in&gt;', $section['text']['text']);
        $this->assertSame("*Context:*\n`input: a' &lt;!here&gt; *b* 'c`", $fields['fields'][2]['text']);
    }

    #[DataProvider('longMessages')]
    public function test_discord_embed_stays_under_its_limits(string $message): void
    {
        $request = $this->send(NotificationChannel::factory()->discord()->create(), $message, null, str_repeat('N', 255));

        $embed = $request['embeds'][0];
        $this->assertFits(256, $embed['title']);
        $this->assertFits(4096, $embed['description']);
        $this->assertGreaterThan(4000, $this->utf16Length($embed['description']));
    }

    #[DataProvider('longMessages')]
    public function test_telegram_text_stays_under_its_limit_once_parsed(string $message): void
    {
        $request = $this->send(
            NotificationChannel::factory()->telegram()->create(),
            $message,
            ['dump' => $message],
            str_repeat('N', 255),
        );

        $html = $request['text'];
        $this->assertFits(4096, html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $this->assertDoesNotMatchRegularExpression('/&(?!amp;|lt;|gt;|quot;|#039;)/', $html);
        $this->assertStringEndsWith('</code>', $html);
        $this->assertStringContainsString('<b>Occurred:</b>', $html);
    }

    #[DataProvider('longMessages')]
    public function test_ntfy_message_stays_under_its_byte_limit(string $message): void
    {
        $request = $this->send(NotificationChannel::factory()->ntfy()->create(), $message);

        $this->assertFits(4096, $request['message']);
        $this->assertLessThanOrEqual(4096, strlen($request['message']));
        $this->assertGreaterThan(4000, strlen($request['message']));
    }

    /** @return array<string, array{string}> */
    public static function pushMessages(): array
    {
        return self::longMessages() + ['control characters' => [str_repeat("\"\\\n\x01", 2_500)], 'short' => ['Disk failure']];
    }

    #[DataProvider('pushMessages')]
    public function test_a_push_stays_under_the_length_browsers_can_decrypt(string $message): void
    {
        $vapid = VAPID::createVapidKeys();
        config([
            'app.url' => 'https://up.example.com',
            'services.webpush.vapid.public_key' => $vapid['publicKey'],
            'services.webpush.vapid.private_key' => $vapid['privateKey'],
        ]);
        $handler = new MockHandler([new Response(201)]);
        $this->app->instance(WebPushFactory::class, new WebPushFactory($handler));

        $channel = NotificationChannel::factory()->create(['type' => ChannelType::PUSH, 'settings' => []]);
        PushSubscription::create([
            'user_id' => User::factory()->create(['team_id' => $channel->team_id])->id,
            'endpoint' => 'https://push.example.com/subscription-1',
            'p256dh' => VAPID::createVapidKeys()['publicKey'],
            'auth' => rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '='),
        ]);

        $this->runJob($channel, $message, null, str_repeat("\u{1F6A8}", 200));

        // The library pads every payload to one length (plus a 2-byte header and
        // a 16-byte tag): a longer payload gives a longer body.
        $this->assertSame(
            Encryption::MAX_COMPATIBILITY_PAYLOAD_LENGTH + 2 + 16,
            $handler->getLastRequest()?->getBody()->getSize(),
        );
    }

    public function test_a_short_message_is_sent_untouched(): void
    {
        $request = $this->send(NotificationChannel::factory()->discord()->create(), 'Disk failure');

        $this->assertSame('Disk failure', $request['embeds'][0]['description']);
    }
}
