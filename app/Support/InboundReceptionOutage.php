<?php

namespace App\Support;

use App\Models\Insight;
use App\Models\Server;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Tells a silent server or cron from an Up that cannot be reached.
 *
 * On 14/12 the reverse proxy in front of Up broke: 40 sites went down, and Up also declared
 * its 2 servers and a cron dead, because their pings could not get in. Silence proves
 * nothing while a large shared outage is open AND every server went quiet with it. One
 * server silent while another still reports is the opposite case: it may be the cause.
 */
class InboundReceptionOutage
{
    /** Same as the `--stale-minutes` default of servers:heartbeat-check. */
    private const STALE_MINUTES = 15;

    /**
     * An alert is put off for at most this long after it became due, then raised whatever
     * the state of the outage: a real failure must not hide behind it for hours.
     */
    private const MAX_DEFERRAL_MINUTES = 60;

    /**
     * Whether a silence alert due since $dueAt must wait for the next run. Nothing is
     * recorded: once the shared outage closes, that run judges the silence as usual.
     */
    public function shouldDefer(int $teamId, CarbonInterface $dueAt, int $staleMinutes = self::STALE_MINUTES): bool
    {
        if ($dueAt->lte(now()->subMinutes(self::MAX_DEFERRAL_MINUTES))) {
            return false;
        }

        $outageStart = $this->sharedOutageStart($teamId);

        return $outageStart !== null && $this->allServersWentSilent($teamId, $outageStart, $staleMinutes);
    }

    /** Earliest start of the team's open outages shared by enough monitors, or null. */
    private function sharedOutageStart(int $teamId): ?CarbonImmutable
    {
        // Never below 2: a single site down says nothing about Up itself.
        $threshold = max(2, (int) config('monitoring.server_correlation_storm_threshold', 3));

        return UptimeInsightGroup::query()
            ->where('team_id', $teamId)
            ->whereNull('acknowledged_at')
            ->get()
            ->filter(fn (Insight $insight): bool => count(UptimeInsightGroup::monitorIds($insight)) >= $threshold)
            ->flatMap(fn (Insight $insight): array => array_column(UptimeInsightGroup::incidents($insight), 'started_at'))
            ->map(fn (string $startedAt): CarbonImmutable => CarbonImmutable::parse($startedAt))
            ->min();
    }

    private function allServersWentSilent(int $teamId, CarbonImmutable $outageStart, int $staleMinutes): bool
    {
        // Servers that stopped reporting well before the outage are not witnesses: one
        // dead for weeks would make a lone failing server look like a reception problem.
        $lastSeen = Server::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->where('is_active', true)
            ->get()
            ->filter(fn (Server $server): bool => $server->hasMonitoringConfigured())
            ->map(fn (Server $server): ?CarbonInterface => $server->latestMetric()?->captured_at)
            ->filter(fn (?CarbonInterface $at): bool => $at !== null
                && $at->gte($outageStart->subMinutes(self::MAX_DEFERRAL_MINUTES)));

        return $lastSeen->count() >= 2
            && $lastSeen->every(fn (CarbonInterface $at): bool => $at->lt($outageStart)
                || $at->lte(now()->subMinutes($staleMinutes)));
    }
}
