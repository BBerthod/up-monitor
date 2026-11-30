<?php

namespace App\Http\Controllers;

use App\Enums\ChannelType;
use App\Models\NotificationChannel;
use App\Services\NotificationService;
use App\Services\Telegram\TelegramValidator;
use App\Support\SecretRedactor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class NotificationChannelController extends Controller
{
    public function __construct(
        private TelegramValidator $telegramValidator,
        private NotificationService $notificationService,
    ) {}

    public function index(): Response
    {
        $channels = NotificationChannel::query()
            ->latest()
            ->get()
            ->map(fn ($channel) => [
                'id' => $channel->id,
                'name' => $channel->name,
                'type' => $channel->type->value,
                'is_active' => $channel->is_active,
                'summary' => $this->getSettingsSummary($channel->type, $channel->settings),
            ]);

        return Inertia::render('NotificationChannels/Index', [
            'channels' => $channels,
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('NotificationChannels/Create');
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $this->validateChannel($request);

        if ($validated['type'] === 'telegram') {
            $validation = $this->telegramValidator->validateChat(
                $validated['settings']['bot_token'],
                $validated['settings']['chat_id']
            );

            if (! $validation['ok']) {
                return back()->withInput()->withErrors(['settings.chat_id' => $validation['error']]);
            }
        }

        if ($validated['type'] === 'claude') {
            $validated['settings'] = NotificationChannel::prepareClaudeSettings($validated['settings']);
        }

        NotificationChannel::create(array_merge($validated, [
            'team_id' => $request->user()->team_id,
        ]));

        return to_route('channels.index')->with('success', 'Notification channel created.');
    }

    public function edit(NotificationChannel $channel): Response
    {
        $this->authorize('view', $channel);

        return Inertia::render('NotificationChannels/Edit', [
            'channel' => [
                'id' => $channel->id,
                'name' => $channel->name,
                'type' => $channel->type->value,
                'is_active' => $channel->is_active,
                'settings' => $channel->type === ChannelType::CLAUDE
                    ? Arr::except($channel->settings ?? [], ['token'])
                    : $channel->settings,
            ],
        ]);
    }

    public function update(Request $request, NotificationChannel $channel): RedirectResponse
    {
        $this->authorize('update', $channel);

        $validated = $this->validateChannel($request, $channel);

        if ($validated['type'] === 'telegram') {
            $validation = $this->telegramValidator->validateChat(
                $validated['settings']['bot_token'],
                $validated['settings']['chat_id']
            );

            if (! $validation['ok']) {
                return back()->withInput()->withErrors(['settings.chat_id' => $validation['error']]);
            }
        }

        if ($validated['type'] === 'claude') {
            $validated['settings'] = NotificationChannel::prepareClaudeSettings(
                $validated['settings'],
                $channel->type === ChannelType::CLAUDE ? $channel->settings : null,
            );
        }

        $channel->update($validated);

        return to_route('channels.index')->with('success', 'Notification channel updated.');
    }

    public function destroy(NotificationChannel $channel): RedirectResponse
    {
        $this->authorize('delete', $channel);

        $channel->delete();

        return to_route('channels.index')->with('success', 'Notification channel deleted.');
    }

    public function test(NotificationChannel $channel): RedirectResponse
    {
        $this->authorize('test', $channel);

        try {
            $this->notificationService->sendTestNotification($channel);

            return back()->with('success', "Test notification sent to {$channel->name}.");
        } catch (\Throwable $e) {
            // The raw message can carry part of the target's response body: log it, do not show it.
            // It can also carry the target URL and its credentials: redact before logging.
            Log::warning('Channel test notification failed', ['channel_id' => $channel->id, 'error' => SecretRedactor::redact($e->getMessage())]);

            return back()->with('error', 'Test notification failed. Check the channel settings and that the target is reachable.');
        }
    }

    private function getSettingsSummary(ChannelType $type, array $settings): string
    {
        return match ($type) {
            ChannelType::EMAIL => sprintf(
                '%d recipient%s',
                $this->countRecipients($settings['recipients'] ?? ''),
                $this->countRecipients($settings['recipients'] ?? '') !== 1 ? 's' : ''
            ),
            ChannelType::WEBHOOK,
            ChannelType::SLACK,
            ChannelType::DISCORD,
            ChannelType::TELEGRAM,
            ChannelType::NTFY,
            ChannelType::CLAUDE,
            ChannelType::PUSH => 'Configured',
        };
    }

    private function countRecipients(mixed $recipients): int
    {
        if (is_array($recipients)) {
            return count(array_filter($recipients));
        }

        return count(array_filter(array_map('trim', explode(',', (string) $recipients))));
    }

    /**
     * @param  NotificationChannel|null  $existing  the channel being updated, null on creation
     */
    private function validateChannel(Request $request, ?NotificationChannel $existing = null): array
    {
        $isUpdate = $existing !== null;
        $keepsToken = $existing?->canKeepClaudeToken($request->input('settings.routine_id')) ?? false;
        $messages = $existing?->hasReadableClaudeToken() && ! $keepsToken
            ? ['settings.token.required' => 'A new token is required when the routine changes.']
            : [];

        $rules = [
            'name' => ['required', 'string', 'max:255'],
            'type' => ['required', Rule::in(array_column(ChannelType::cases(), 'value'))],
            'settings' => ['present', 'array'],
            'is_active' => ['boolean'],
        ];

        $rules = array_merge($rules, match ($request->input('type')) {
            'email' => ['settings.recipients' => ['required', 'string', 'max:1000', 'regex:/^[\w.+\-]+@[\w\-]+\.[\w.]+(\s*,\s*[\w.+\-]+@[\w\-]+\.[\w.]+)*$/']],
            'webhook' => [
                'settings.url' => ['required', 'url', 'regex:#^https?://#i', 'max:2000'],
                'settings.secret' => ['nullable', 'string', 'max:255'],
            ],
            'slack' => ['settings.webhook_url' => ['required', 'url', 'regex:#^https?://#i', 'max:2000']],
            'discord' => ['settings.webhook_url' => ['required', 'url', 'regex:#^https?://#i', 'max:2000']],
            'telegram' => [
                'settings.bot_token' => ['required', 'string', 'max:255'],
                'settings.chat_id' => ['required', 'string', 'max:255'],
            ],
            'ntfy' => [
                'settings.topic' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9_-]+$/'],
                'settings.server' => ['nullable', 'url', 'regex:#^https?://#i', 'max:2000'],
                'settings.token' => ['nullable', 'string', 'max:255'],
                'settings.oncall' => ['nullable', 'boolean'],
            ],
            'claude' => [
                'settings.routine_id' => ['required', 'string', 'regex:/^trig_[A-Za-z0-9]+$/', 'max:64'],
                'settings.token' => [$isUpdate && $keepsToken ? 'nullable' : 'required', 'string', 'max:512'],
                'settings.max_per_hour' => ['nullable', 'integer', 'min:1', 'max:25'],
            ],
            default => [],
        });

        return $request->validate($rules, $messages);
    }
}
