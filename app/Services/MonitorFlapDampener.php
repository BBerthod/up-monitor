<?php

namespace App\Services;

use App\Models\Monitor;
use App\Models\MonitorIncident;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Notification-only flap dampening.
 *
 * A monitor is flapping when it opened at least min_incidents incidents inside
 * window_minutes. While muted, down/up alerts are suppressed (one "flapping"
 * notice on entry, one "stable" notice after it stays up with no new incident
 * for stable_minutes). A muted monitor that stays DOWN for stable_minutes is a
 * sustained outage: mute is lifted and one normal down alert is sent. Incident
 * rows, checks, SLA and the inbox are untouched.
 *
 * Mute state lives in cache keyed by monitor id (`flapping`, `flap-released`,
 * `flap-stable-at`); the incident table is the source of truth for counts
 * and the stable-window timestamps.
 */
class MonitorFlapDampener
{
    public const CACHE_TTL_DAYS = 7;

    public function isEnabled(): bool
    {
        return $this->minIncidents() > 0;
    }

    public function minIncidents(): int
    {
        return (int) config('monitoring.flapping.min_incidents', 4);
    }

    public function windowMinutes(): int
    {
        return max(1, (int) config('monitoring.flapping.window_minutes', 120));
    }

    public function stableMinutes(): int
    {
        return max(1, (int) config('monitoring.flapping.stable_minutes', 30));
    }

    public function cacheKey(Monitor $monitor): string
    {
        return "monitor:{$monitor->id}:flapping";
    }

    public function releaseCacheKey(Monitor $monitor): string
    {
        return "monitor:{$monitor->id}:flap-released";
    }

    public function stableAtCacheKey(Monitor $monitor): string
    {
        return "monitor:{$monitor->id}:flap-stable-at";
    }

    public function incidentCountInWindow(Monitor $monitor): int
    {
        $since = now()->subMinutes($this->windowMinutes());

        $stableAt = Cache::get($this->stableAtCacheKey($monitor));
        if (is_string($stableAt) && $stableAt !== '') {
            $parsed = Carbon::parse($stableAt);
            if ($parsed->gt($since)) {
                $since = $parsed;
            }
        }

        return $monitor->incidents()
            ->availability()
            ->where('started_at', '>=', $since)
            ->count();
    }

    /**
     * True when down/up notifications for this monitor must be suppressed:
     * already muted, or the incident count just reached the threshold.
     */
    public function shouldMute(Monitor $monitor): bool
    {
        if (! $this->isEnabled()) {
            return false;
        }

        // Sustained-outage release just dropped the mute key; skip remuting so
        // that one down alert can still pass through notifyDown's existing guards.
        if (Cache::has($this->releaseCacheKey($monitor))) {
            return false;
        }

        if (Cache::has($this->cacheKey($monitor))) {
            return true;
        }

        return $this->incidentCountInWindow($monitor) >= $this->minIncidents();
    }

    /**
     * Record that the monitor is muted. Returns true the first time so the
     * caller can send the single "flapping" notice.
     */
    public function markMuted(Monitor $monitor, MonitorIncident $incident): bool
    {
        return Cache::add(
            $this->cacheKey($monitor),
            [
                'started_at' => ($incident->started_at ?? now())->toIso8601String(),
                'incident_id' => $incident->id,
            ],
            now()->addDays(self::CACHE_TTL_DAYS),
        );
    }

    /**
     * If the monitor is muted, currently up, has no open incident, and the
     * latest incident has been quiet for stable_minutes, clear the mute.
     *
     * @return array{incident: MonitorIncident, incident_count: int}|null
     */
    public function recoverIfStable(Monitor $monitor, bool $isCurrentlyUp): ?array
    {
        $key = $this->cacheKey($monitor);

        if (! $this->isEnabled()) {
            Cache::forget($key);

            return null;
        }

        $state = Cache::get($key);

        if (! is_array($state)) {
            return null;
        }

        if (! $isCurrentlyUp) {
            return null;
        }

        if ($monitor->incidents()->availability()->whereNull('resolved_at')->exists()) {
            return null;
        }

        $latest = $monitor->incidents()->availability()->latest('started_at')->first();

        if ($latest === null) {
            Cache::forget($key);

            return null;
        }

        $lastActivity = $latest->resolved_at ?? $latest->started_at;

        if ($lastActivity->gt(now()->subMinutes($this->stableMinutes()))) {
            return null;
        }

        $mutedSince = Carbon::parse($state['started_at'] ?? $lastActivity);
        $incidentCount = $monitor->incidents()
            ->availability()
            ->where('started_at', '>=', $mutedSince)
            ->count();

        Cache::forget($key);
        Cache::put(
            $this->stableAtCacheKey($monitor),
            now()->toIso8601String(),
            now()->addMinutes($this->windowMinutes()),
        );

        return [
            'incident' => $latest,
            'incident_count' => max(1, $incidentCount),
        ];
    }

    /**
     * If muted, currently down, and the open incident has lasted stable_minutes,
     * this is a real outage rather than oscillation: lift the mute and return
     * that incident so the caller can send one normal down alert.
     */
    public function releaseIfSustainedOutage(Monitor $monitor, bool $isCurrentlyUp): ?MonitorIncident
    {
        if (! $this->isEnabled() || $isCurrentlyUp) {
            return null;
        }

        $key = $this->cacheKey($monitor);

        if (! Cache::has($key)) {
            return null;
        }

        $incident = $monitor->incidents()
            ->availability()
            ->whereNull('resolved_at')
            ->latest('started_at')
            ->first();

        if ($incident === null || $incident->started_at->gt(now()->subMinutes($this->stableMinutes()))) {
            return null;
        }

        Cache::put(
            $this->releaseCacheKey($monitor),
            true,
            now()->addMinutes($this->windowMinutes()),
        );
        Cache::forget($key);

        return $incident;
    }

    public static function formatMinutes(int $minutes): string
    {
        if ($minutes > 0 && $minutes % 60 === 0) {
            return ($minutes / 60).' h';
        }

        return $minutes.' min';
    }
}
