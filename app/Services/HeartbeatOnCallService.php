<?php

namespace App\Services;

use App\Enums\ChannelType;
use App\Enums\InsightType;
use App\Models\Heartbeat;
use App\Models\HeartbeatOnCallDelivery;
use App\Models\Insight;
use App\Models\NotificationChannel;
use App\Support\CircuitBreaker;
use App\Support\NtfyPublisher;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Explicit dedicated binding, independent of generic insight.notified_at queue stamps. */
class HeartbeatOnCallService
{
    public function dispatch(): int
    {
        $heartbeatId = (int) config('monitoring.cervyn_oncall.heartbeat_id', 0);
        $channelId = (int) config('monitoring.cervyn_oncall.channel_id', 0);
        if ($heartbeatId < 1 || $channelId < 1) {
            return 0;
        }

        $claim = DB::transaction(function () use ($heartbeatId, $channelId): ?array {
            $heartbeat = Heartbeat::withoutGlobalScopes()->lockForUpdate()->find($heartbeatId);
            $channel = NotificationChannel::withoutGlobalScopes()->find($channelId);
            if (! $heartbeat || ! $channel || ! $heartbeat->is_active || ! $channel->is_active
                || $channel->type !== ChannelType::NTFY || $channel->team_id !== $heartbeat->team_id
                || ! filter_var($channel->settings['oncall'] ?? false, FILTER_VALIDATE_BOOLEAN)
                || ! is_string($channel->settings['topic'] ?? null) || $channel->settings['topic'] === ''
                || ! str_starts_with(strtolower($channel->settings['server'] ?? NtfyPublisher::DEFAULT_SERVER), 'https://')) {
                return null;
            }

            $deliveries = HeartbeatOnCallDelivery::where('heartbeat_id', $heartbeat->id)
                ->where('notification_channel_id', $channel->id);
            (clone $deliveries)->where('status', 'sending')->where('started_at', '<', now()->subMinutes(2))
                ->update(['status' => 'uncertain', 'error_code' => 'interrupted']);
            $resolved = Insight::withoutGlobalScopes()->select('id')->where('team_id', $heartbeat->team_id)
                ->where(function ($query) use ($heartbeat): void {
                    $query->whereNotNull('acknowledged_at');
                    if ($heartbeat->last_ping_at) {
                        $query->orWhere('detected_at', '<', $heartbeat->last_ping_at);
                    }
                });
            (clone $deliveries)->where('status', 'pending')->whereIn('insight_id', $resolved)
                ->update(['status' => 'cancelled', 'completed_at' => now()]);

            $insight = Insight::withoutGlobalScopes()->where('team_id', $heartbeat->team_id)
                ->where('type', InsightType::HEARTBEAT_MISSED->value)
                ->where('payload->heartbeat_id', $heartbeat->id)->whereNull('acknowledged_at')
                ->orderByDesc('id')->first();
            if (! $insight) {
                return null;
            }
            $delivery = HeartbeatOnCallDelivery::firstOrCreate([
                'insight_id' => $insight->id, 'notification_channel_id' => $channel->id,
            ], ['team_id' => $heartbeat->team_id, 'heartbeat_id' => $heartbeat->id]);

            if (! $heartbeat->alerted_at || ($heartbeat->last_ping_at && ! $heartbeat->isOverdue())
                || ($heartbeat->last_ping_at && $insight->detected_at->lessThan($heartbeat->last_ping_at))) {
                if ($delivery->status === 'pending') {
                    $delivery->update(['status' => 'cancelled', 'completed_at' => now()]);
                }

                return null;
            }
            // A process lost after claim may already have published. Never replay it blindly.
            if ($delivery->status === 'sending') {
                if ($delivery->started_at?->lessThan(now()->subMinutes(2))) {
                    $delivery->update(['status' => 'uncertain', 'error_code' => 'interrupted']);
                }

                return null;
            }
            if ($delivery->status !== 'pending' || $delivery->next_attempt_at?->isFuture()) {
                return null;
            }
            if (CircuitBreaker::isOpen("notification:{$channel->id}")) {
                $delivery->update(['next_attempt_at' => now()->addMinute(), 'error_code' => 'circuit_open']);

                return null;
            }
            $delivery->update(['status' => 'sending', 'attempts' => $delivery->attempts + 1,
                'started_at' => now(), 'next_attempt_at' => null, 'error_code' => null]);

            return [$delivery->id, $channel->id, $channel->settings];
        });
        if ($claim === null) {
            return 0;
        }
        [$deliveryId, $channelId, $settings] = $claim;
        try {
            $receipt = NtfyPublisher::publishConfirmed($settings, 'Cervyn injoignable',
                'Le battement attendu de Cervyn n’est plus reçu.', NtfyPublisher::PRIORITY_URGENT, ['rotating_light']);
            HeartbeatOnCallDelivery::whereKey($deliveryId)->where('status', 'sending')->update([
                'status' => 'sent', 'remote_message_id' => $receipt, 'completed_at' => now(),
            ]);
            CircuitBreaker::recordSuccess("notification:{$channelId}");

            return 1;
        } catch (Throwable $error) {
            // Explicit rejection can be retried. Timeout/5xx/ambiguous acknowledgement cannot.
            $rejected = $error instanceof RequestException && $error->response->status() >= 400 && $error->response->status() < 500;
            HeartbeatOnCallDelivery::whereKey($deliveryId)->where('status', 'sending')->update([
                'status' => $rejected ? 'pending' : 'uncertain',
                'next_attempt_at' => $rejected ? now()->addMinute() : null,
                'error_code' => $rejected ? 'http_rejected' : 'outcome_unknown',
            ]);
            CircuitBreaker::recordFailure("notification:{$channelId}");

            return 0;
        }
    }
}
