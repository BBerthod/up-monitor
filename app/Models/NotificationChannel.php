<?php

namespace App\Models;

use App\Enums\ChannelType;
use App\Models\Traits\BelongsToTeam;
use App\Support\SecretRedactor;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Crypt;

class NotificationChannel extends Model
{
    use BelongsToTeam, HasFactory;

    protected $fillable = [
        'team_id',
        'name',
        'type',
        'settings',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'type' => ChannelType::class,
            'settings' => 'array',
            'is_active' => 'boolean',
        ];
    }

    public function monitors(): BelongsToMany
    {
        return $this->belongsToMany(Monitor::class, 'monitor_notification_channel');
    }

    /**
     * Decrypted routine token of a `claude` channel, or null when it is missing or unreadable
     * (APP_KEY rotated, or a plain value pasted straight into the database).
     */
    public function claudeToken(): ?string
    {
        $token = $this->settings['token'] ?? null;

        if (! is_string($token) || $token === '') {
            return null;
        }

        try {
            return Crypt::decryptString($token);
        } catch (DecryptException) {
            return null;
        }
    }

    /**
     * True when this channel is already a `claude` channel holding a readable token, i.e. when
     * an update may leave the token empty to keep it.
     */
    public function hasReadableClaudeToken(): bool
    {
        return $this->type === ChannelType::CLAUDE && $this->claudeToken() !== null;
    }

    /**
     * Whether an update targeting `$routineId` may leave the token empty to keep the stored one.
     * A token is bound to its routine: pointing the channel at another routine means a new token,
     * otherwise the stored token would be sent to a routine it was never issued for.
     */
    public function canKeepClaudeToken(mixed $routineId): bool
    {
        return $this->hasReadableClaudeToken()
            && $routineId === ($this->settings['routine_id'] ?? null);
    }

    /**
     * Settings of a `claude` channel ready to be stored: the token is encrypted, an empty token
     * keeps the one already stored, and `max_per_hour` defaults to 6.
     *
     * @param  array<string, mixed>  $incoming  validated settings
     * @param  array<string, mixed>|null  $existing  settings currently stored for this channel
     * @return array<string, mixed>
     */
    public static function prepareClaudeSettings(array $incoming, ?array $existing = null): array
    {
        $token = $incoming['token'] ?? null;

        if (is_string($token) && $token !== '') {
            $token = Crypt::encryptString($token);
        } else {
            $token = $existing['token'] ?? null;
        }

        $settings = [
            'routine_id' => $incoming['routine_id'] ?? null,
            'max_per_hour' => (int) ($incoming['max_per_hour'] ?? 6) ?: 6,
        ];

        if ($token !== null) {
            $settings['token'] = $token;
        }

        return $settings;
    }

    /**
     * Settings with sensitive keys redacted for safe API exposure.
     * Public API responses must never include raw secrets (bot tokens, webhook URLs, VAPID keys).
     */
    public function safeSettings(): array
    {
        $settings = $this->settings ?? [];
        $sensitiveKeys = [
            'bot_token', 'token', 'api_key', 'secret', 'password',
            'webhook_url', 'url', 'endpoint',
            'vapid_private_key', 'vapid_public_key', 'p256dh', 'auth',
        ];

        foreach ($sensitiveKeys as $key) {
            if (array_key_exists($key, $settings)) {
                $settings[$key] = $this->redact($settings[$key]);
            }
        }

        return $settings;
    }

    /**
     * Masks the secrets of this channel in an error message, which often quotes the target URL.
     * A generic webhook has its secret in the path, where no pattern can recognize it: the
     * channel's own values are masked literally.
     */
    public function maskSecrets(string $text): string
    {
        $settings = array_filter($this->settings ?? [], is_string(...));

        return SecretRedactor::redactKnown(
            $text,
            secrets: array_values(Arr::only($settings, ['bot_token', 'token', 'secret', 'topic'])),
            urls: array_values(Arr::only($settings, ['url', 'webhook_url', 'server'])),
        );
    }

    private function redact(mixed $value): string
    {
        if (! is_string($value) || strlen($value) <= 8) {
            return '[redacted]';
        }

        return substr($value, 0, 4).str_repeat('*', max(4, strlen($value) - 8)).substr($value, -4);
    }
}
