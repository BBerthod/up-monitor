<?php

namespace App\Jobs;

use App\Enums\ChannelType;
use App\Jobs\Middleware\MaskChannelSecrets;
use App\Models\IngestEvent;
use App\Models\IngestSource;
use App\Models\NotificationChannel;
use App\Models\PushSubscription;
use App\Support\NtfyPublisher;
use App\Support\SafeHttp;
use App\Support\TextLimit;
use App\Support\WebPushFactory;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Minishlink\WebPush\Encryption;
use Minishlink\WebPush\Subscription;
use Throwable;

class SendIngestNotification implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public array $backoff = [30, 60, 120];

    public function __construct(
        public NotificationChannel $channel,
        public IngestSource $source,
        public IngestEvent $event
    ) {
        $this->onQueue('notifications');
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new MaskChannelSecrets($this->channel)];
    }

    public function handle(): void
    {
        match ($this->channel->type) {
            ChannelType::EMAIL => $this->sendEmail(),
            ChannelType::WEBHOOK => $this->sendWebhook(),
            ChannelType::SLACK => $this->sendSlack(),
            ChannelType::DISCORD => $this->sendDiscord(),
            ChannelType::PUSH => $this->sendPush(),
            ChannelType::TELEGRAM => $this->sendTelegram(),
            ChannelType::NTFY => $this->sendNtfy(),
            ChannelType::CLAUDE => Log::debug('Ingest notification skipped — Claude channels do not receive ingest events', [
                'channel_id' => $this->channel->id,
            ]),
        };
    }

    public function failed(Throwable $e): void
    {
        Log::error('Ingest notification delivery failed', [
            'channel_id' => $this->channel->id,
            'channel_type' => $this->channel->type->value,
            'source_id' => $this->source->id,
            'event_id' => $this->event->id,
            'level' => $this->event->level->value,
            'error' => $this->channel->maskSecrets($e->getMessage()),
        ]);
    }

    private function buildPayload(): array
    {
        return [
            'source' => [
                'id' => $this->source->id,
                'name' => $this->source->name,
            ],
            'event' => [
                'id' => $this->event->id,
                'type' => $this->event->type->value,
                'level' => $this->event->level->value,
                'message' => $this->event->message,
                'context' => $this->event->context,
                'occurred_at' => $this->event->occurred_at->toIso8601String(),
            ],
        ];
    }

    private function levelEmoji(): string
    {
        return match ($this->event->level->value) {
            'emergency' => "\u{1F6A8}",
            'critical' => "\u{1F534}",
            'error' => "\u{274C}",
            'warning' => "\u{26A0}\u{FE0F}",
            default => "\u{2139}\u{FE0F}",
        };
    }

    private function levelColor(): string
    {
        return match ($this->event->level->value) {
            'emergency', 'critical' => '#7F1D1D',
            'error' => '#DC2626',
            'warning' => '#D97706',
            default => '#2563EB',
        };
    }

    private function sendEmail(): void
    {
        $subject = sprintf(
            '[Up] %s — %s: %s',
            $this->source->name,
            strtoupper($this->event->level->value),
            $this->event->type->label()
        );

        $body = $this->buildEmailBody();

        Mail::raw($body, function ($message) use ($subject): void {
            $message->to($this->channel->settings['recipients'])
                ->subject($subject);
        });
    }

    private function buildEmailBody(): string
    {
        $body = sprintf(
            "Source: %s\nLevel: %s\nType: %s\nMessage: %s\nOccurred at: %s",
            $this->source->name,
            strtoupper($this->event->level->value),
            $this->event->type->label(),
            $this->event->message,
            $this->event->occurred_at->toIso8601String()
        );

        if ($this->event->context) {
            $body .= "\n\nContext:\n".json_encode($this->event->context, JSON_PRETTY_PRINT);
        }

        return $body;
    }

    private function sendWebhook(): void
    {
        SafeHttp::client()->timeout(10)->post($this->channel->settings['url'], $this->buildPayload())->throw();
    }

    private function sendSlack(): void
    {
        $emoji = $this->levelEmoji();
        $color = $this->levelColor();
        $title = "{$emoji} [{$this->source->name}] {$this->event->level->label()}: {$this->event->type->label()}";

        $fields = [
            ['type' => 'mrkdwn', 'text' => "*Level:*\n{$this->event->level->label()}"],
            ['type' => 'mrkdwn', 'text' => "*Type:*\n{$this->event->type->label()}"],
        ];

        if ($this->event->context) {
            $contextSummary = implode(', ', array_map(
                fn ($k, $v) => "{$k}: ".(is_string($v) ? $v : json_encode($v)),
                array_keys(array_slice($this->event->context, 0, 3)),
                array_slice($this->event->context, 0, 3)
            ));
            // A backtick would close the code span early.
            $contextSummary = $this->slackText(str_replace('`', "'", $contextSummary), 1950);
            $fields[] = ['type' => 'mrkdwn', 'text' => "*Context:*\n`{$contextSummary}`"];
        }

        SafeHttp::client()->timeout(10)->post($this->channel->settings['webhook_url'], [
            'attachments' => [[
                'color' => $color,
                'blocks' => [
                    [
                        'type' => 'header',
                        'text' => ['type' => 'plain_text', 'text' => TextLimit::characters($title, 150), 'emoji' => true],
                    ],
                    [
                        'type' => 'section',
                        'text' => ['type' => 'mrkdwn', 'text' => $this->slackText($this->event->message, 3000)],
                    ],
                    [
                        'type' => 'section',
                        'fields' => $fields,
                    ],
                ],
            ]],
        ])->throw();
    }

    /** External text for a mrkdwn field: no mention or link can come out of it. */
    private function slackText(string $text, int $max): string
    {
        $escaped = str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $text);

        // The cut may leave half an entity before the ellipsis.
        return preg_replace('/&[a-z]*…$/u', '…', TextLimit::characters($escaped, $max));
    }

    private function sendDiscord(): void
    {
        $colorInt = match ($this->event->level->value) {
            'emergency', 'critical' => 8323072,
            'error' => 15158332,
            'warning' => 16750592,
            default => 2461868,
        };

        SafeHttp::client()->timeout(10)->post($this->channel->settings['webhook_url'], [
            'embeds' => [[
                'title' => TextLimit::characters("[{$this->source->name}] {$this->event->level->label()}: {$this->event->type->label()}", 256),
                'description' => TextLimit::characters($this->event->message, 4096),
                'color' => $colorInt,
                'fields' => [
                    ['name' => 'Source', 'value' => $this->source->name, 'inline' => true],
                    ['name' => 'Level', 'value' => $this->event->level->label(), 'inline' => true],
                    ['name' => 'Type', 'value' => $this->event->type->label(), 'inline' => true],
                ],
                'timestamp' => $this->event->occurred_at->toIso8601String(),
                'footer' => ['text' => config('app.name')],
            ]],
        ])->throw();
    }

    private function sendPush(): void
    {
        try {
            $webPush = app(WebPushFactory::class)->make();
        } catch (\Exception $e) {
            Log::error('WebPush initialization failed', ['error' => $e->getMessage()]);

            return;
        }

        $payload = $this->pushPayload();

        $userIds = $this->channel->team->users()->pluck('id');
        $subscriptions = PushSubscription::whereIn('user_id', $userIds)->get();

        foreach ($subscriptions as $dbSubscription) {
            try {
                $report = $webPush->sendOneNotification(Subscription::create([
                    'endpoint' => $dbSubscription->endpoint,
                    'publicKey' => $dbSubscription->p256dh,
                    'authToken' => $dbSubscription->auth,
                ]), $payload);
            } catch (Throwable $e) {
                // Unusable keys: the other subscriptions must still be served.
                Log::error('Push notification failed', [
                    'endpoint' => $dbSubscription->endpoint,
                    'reason' => $e->getMessage(),
                ]);

                continue;
            }

            if ($report->isSubscriptionExpired()) {
                $dbSubscription->delete();
            } elseif (! $report->isSuccess()) {
                Log::error('Push notification failed', [
                    'endpoint' => $dbSubscription->endpoint,
                    'reason' => $report->getReason(),
                ]);
            }
        }
    }

    /**
     * Kept under the length the library pads every payload to: past it, the
     * padding size it writes is negative and the browser cannot decrypt the push.
     */
    private function pushPayload(): string
    {
        $bodyBytes = 2400;

        do {
            $payload = json_encode([
                'title' => TextLimit::bytes("[Up] {$this->source->name} — {$this->event->level->label()}", 200),
                'body' => TextLimit::bytes($this->event->message, $bodyBytes),
                'data' => ['url' => config('app.url').'/events'],
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            // JSON escapes can make the body up to six times longer.
            $bodyBytes = intdiv($bodyBytes, 2);
        } while (strlen($payload) > Encryption::MAX_COMPATIBILITY_PAYLOAD_LENGTH && $bodyBytes > 100);

        return $payload;
    }

    private function sendNtfy(): void
    {
        $urgent = in_array($this->event->level->value, ['critical', 'emergency'], true);

        NtfyPublisher::publish(
            $this->channel->settings ?? [],
            "[{$this->source->name}] {$this->event->level->label()}: {$this->event->type->label()}",
            TextLimit::bytes($this->event->message, 4096),
            $urgent ? NtfyPublisher::PRIORITY_HIGH : NtfyPublisher::PRIORITY_DEFAULT,
        );
    }

    private function sendTelegram(): void
    {
        $botToken = $this->channel->settings['bot_token'] ?? null;
        $chatId = $this->channel->settings['chat_id'] ?? null;

        if (! $botToken || ! $chatId) {
            \Log::warning('Telegram channel missing settings', ['channel_id' => $this->channel->id]);

            return;
        }

        $emoji = $this->levelEmoji();
        // Telegram accepts 4096 characters once the HTML is parsed: the three
        // external parts share them, cut before escaping so no entity is broken.
        $sourceName = htmlspecialchars(TextLimit::characters($this->source->name, 100), ENT_QUOTES, 'UTF-8');
        $eventMessage = htmlspecialchars(TextLimit::characters($this->event->message, 2800), ENT_QUOTES, 'UTF-8');

        $text = "<b>{$emoji} [{$sourceName}] {$this->event->level->label()}</b>\n\n"
            ."<b>Type:</b> {$this->event->type->label()}\n"
            ."<b>Message:</b> {$eventMessage}\n"
            ."<b>Occurred:</b> {$this->event->occurred_at->toIso8601String()}";

        if ($this->event->context) {
            $contextJson = htmlspecialchars(TextLimit::characters(json_encode(array_slice($this->event->context, 0, 5), JSON_PRETTY_PRINT), 900), ENT_QUOTES, 'UTF-8');
            $text .= "\n\n<b>Context:</b>\n<code>{$contextJson}</code>";
        }

        $response = Http::timeout(10)->post(
            "https://api.telegram.org/bot{$botToken}/sendMessage",
            [
                'chat_id' => $chatId,
                'text' => $text,
                'parse_mode' => 'HTML',
                'disable_web_page_preview' => true,
            ]
        );

        if ($response->failed()) {
            Log::error('Telegram API error for ingest notification', [
                'status' => $response->status(),
                'body' => $response->json(),
            ]);
        }

        $response->throw();
    }
}
