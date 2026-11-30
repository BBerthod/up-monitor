<?php

namespace App\Http\Controllers\Api;

use App\Enums\ChannelType;
use App\Http\Controllers\Controller;
use App\Http\Resources\NotificationChannelResource;
use App\Models\NotificationChannel;
use App\Services\Telegram\TelegramValidator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

class NotificationChannelApiController extends Controller
{
    public function __construct(private TelegramValidator $telegramValidator) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $channels = NotificationChannel::query()
            ->when($request->filled('type'), fn ($q) => $q->where('type', $request->type))
            ->latest()
            ->paginate($request->integer('per_page', 15));

        return NotificationChannelResource::collection($channels);
    }

    public function show(NotificationChannel $notificationChannel): NotificationChannelResource
    {
        return new NotificationChannelResource($notificationChannel);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $this->validateChannel($request);

        if (($validated['type'] ?? null) === 'telegram') {
            $result = $this->telegramValidator->validateChat(
                $validated['settings']['bot_token'],
                $validated['settings']['chat_id']
            );
            if (! $result['ok']) {
                abort(422, $result['error']);
            }
        }

        if (($validated['type'] ?? null) === 'claude') {
            $validated['settings'] = NotificationChannel::prepareClaudeSettings($validated['settings']);
        }

        $channel = NotificationChannel::create(array_merge($validated, [
            'team_id' => $request->user()->team_id,
        ]));

        return (new NotificationChannelResource($channel))->response()->setStatusCode(201);
    }

    public function update(Request $request, NotificationChannel $notificationChannel): NotificationChannelResource
    {
        $validated = $this->validateChannel($request, $notificationChannel);

        // The type is usually absent from an update: check new Telegram settings against the stored type too.
        $effectiveType = $validated['type'] ?? $notificationChannel->type->value;

        if ($effectiveType === 'telegram' && isset($validated['settings']['chat_id'])) {
            $result = $this->telegramValidator->validateChat(
                $validated['settings']['bot_token'],
                $validated['settings']['chat_id']
            );
            if (! $result['ok']) {
                abort(422, $result['error']);
            }
        }

        if (isset($validated['settings']) && ($validated['type'] ?? $notificationChannel->type->value) === 'claude') {
            $validated['settings'] = NotificationChannel::prepareClaudeSettings(
                $validated['settings'],
                $notificationChannel->type === ChannelType::CLAUDE ? $notificationChannel->settings : null,
            );
        }

        $notificationChannel->update($validated);

        return new NotificationChannelResource($notificationChannel);
    }

    public function destroy(NotificationChannel $notificationChannel): Response
    {
        $notificationChannel->delete();

        return response()->noContent();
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
            'name' => [($isUpdate ? 'sometimes' : 'required'), 'string', 'max:255'],
            'type' => [($isUpdate ? 'sometimes' : 'required'), Rule::in(array_column(ChannelType::cases(), 'value'))],
            'settings' => [($isUpdate ? 'sometimes' : 'present'), 'array'],
            'is_active' => ['boolean'],
        ];

        // An update that sends settings without a type is validated against the stored type,
        // so that settings can never bypass the per-type rules by omitting it.
        $type = $request->input('type')
            ?? ($request->has('settings') ? $existing?->type->value : null);

        // Changing the type replaces the settings: the new type's settings are required.
        $typeChanged = $isUpdate && $request->filled('type') && $request->input('type') !== $existing->type->value;
        if ($typeChanged) {
            $rules['settings'] = ['required', 'array'];
        }

        $typeRules = [];
        if ($type && (! $isUpdate || $request->has('settings'))) {
            $typeRules = match ($type) {
                'email' => ['settings.recipients' => ['required', 'string', 'max:1000']],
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
            };
            $rules = array_merge($rules, $typeRules);
        }

        $validated = $request->validate($rules, $messages);

        // Keep only the keys the type defines: nothing else is stored.
        if (isset($validated['settings']) && $typeRules !== []) {
            $allowed = array_map(fn (string $key): string => substr($key, strlen('settings.')), array_keys($typeRules));
            $validated['settings'] = array_intersect_key($validated['settings'], array_flip($allowed));
        }

        return $validated;
    }
}
