<?php

namespace App\Support;

use App\Enums\InsightType;
use App\Models\Insight;
use App\Models\MonitorIncident;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;

/**
 * Reads and locks UPTIME_INCIDENT insights that cover several monitors.
 *
 * One outage shared by N monitors is one insight. Its `monitor_id` column and its flat
 * payload keys describe the first monitor; `payload.incidents` lists every monitor as
 * {monitor_id, incident_id, hostname, started_at}. Functional insights, and rows written
 * before grouping existed, have no such list and concern their `monitor_id` only.
 */
final class UptimeInsightGroup
{
    /**
     * Serialise every write to a team's uptime insights: the listeners run on several
     * workers, and joining, creating and closing a group are all read-then-write.
     *
     * @throws \Illuminate\Contracts\Cache\LockTimeoutException so a queued caller is retried.
     */
    public static function locked(int $teamId, Closure $callback): mixed
    {
        return Cache::lock("uptime-insight:team:{$teamId}", 30)->block(10, $callback);
    }

    /** @return list<array{monitor_id: int, incident_id: int, hostname: string, started_at: string}> */
    public static function incidents(Insight $insight): array
    {
        $incidents = $insight->payload['incidents'] ?? null;

        // The ingestion API accepts any payload for this type.
        return is_array($incidents)
            ? array_values(array_filter($incidents, fn ($i): bool => is_array($i) && isset($i['monitor_id'], $i['incident_id'], $i['started_at'])))
            : [];
    }

    /** @return list<int> */
    public static function monitorIds(Insight $insight): array
    {
        return array_values(array_unique(array_map(intval(...), array_column(self::incidents($insight), 'monitor_id'))))
            ?: array_filter([$insight->monitor_id]);
    }

    /** The team's uptime insights, open or not, that already mirror this incident. */
    public static function mirroring(MonitorIncident $incident, int $teamId): Builder
    {
        return self::query()->where('team_id', $teamId)->where(fn (Builder $q) => $q
            ->where('payload->incident_id', $incident->id)
            ->orWhereJsonContains('payload->incidents', [['incident_id' => $incident->id]]));
    }

    /** Open uptime insights that name this monitor. */
    public static function openNaming(int $monitorId): Builder
    {
        return self::query()
            ->whereNull('acknowledged_at')
            ->where(fn (Builder $q) => $q
                ->where('monitor_id', $monitorId)
                ->orWhereJsonContains('payload->incidents', [['monitor_id' => $monitorId]]));
    }

    /**
     * Extend an insight query to the groups naming a monitor that is still down, so its
     * page and its site's page show the outage they share with others.
     *
     * @param  Builder  $downIncidents  Incidents of the monitors concerned.
     */
    public static function orCovering(Builder $query, Builder $downIncidents): Builder
    {
        $monitorIds = $downIncidents->availability()->whereNull('resolved_at')->distinct()->pluck('monitor_id');

        foreach ($monitorIds as $monitorId) {
            $query->orWhereJsonContains('payload->incidents', [['monitor_id' => $monitorId]]);
        }

        return $query;
    }

    public static function query(): Builder
    {
        return Insight::withoutGlobalScopes()->where('type', InsightType::UPTIME_INCIDENT->value);
    }
}
