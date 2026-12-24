<?php

namespace App\Services;

use App\Models\Monitor;
use App\Models\MonitorCheck;
use App\Models\MonitorIncident;
use App\Models\NotificationChannel;
use App\Models\Server;
use App\Models\ServerMetric;
use App\Models\Team;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Time series and small aggregates that feed the Overview charts: hourly response
 * time, hourly CPU of the busiest server, daily incident counts, the channel types
 * of the team, and the previous month's availability.
 *
 * Everything is scoped to the team. Every method takes an optional `$now` so tests
 * can pin the clock; hours and days follow the application timezone.
 */
class OverviewSeriesService
{
    /** Hourly points of the 24 h series. */
    public const HOURS = 24;

    /** Days of the incident series, today included. */
    public const DAYS = 7;

    /**
     * @return array{response_time_24h: list<array{hour: string, avg_ms: int|null}>, server_cpu_24h: list<array{hour: string, avg: float|null}>, incidents_7d: list<array{date: string, count: int}>, channel_types: list<string>}
     */
    public function series(Team $team, ?int $serverId, ?CarbonInterface $now = null): array
    {
        return [
            'response_time_24h' => $this->responseTime24h($team, $now),
            'server_cpu_24h' => $serverId === null ? [] : $this->serverCpu24h($team, $serverId, $now),
            'incidents_7d' => $this->incidents7d($team, $now),
            'channel_types' => $this->channelTypes($team),
        ];
    }

    /** The value of `series()` for a user without a team. */
    public function emptySeries(): array
    {
        return ['response_time_24h' => [], 'server_cpu_24h' => [], 'incidents_7d' => [], 'channel_types' => []];
    }

    /**
     * Hourly average of the response time (non-null values) over the active monitors.
     *
     * @return list<array{hour: string, avg_ms: int|null}>
     */
    public function responseTime24h(Team $team, ?CarbonInterface $now = null): array
    {
        $hours = $this->hourSlots($now);

        $monitorIds = Monitor::withoutGlobalScopes()
            ->where('team_id', $team->id)->active()->pluck('id');

        $rows = $monitorIds->isEmpty() ? [] : MonitorCheck::query()
            ->whereIn('monitor_id', $monitorIds)
            ->where('checked_at', '>=', $hours[0])
            ->whereNotNull('response_time_ms')
            ->selectRaw("date_trunc('hour', checked_at) as hour, AVG(response_time_ms) as avg_value")
            ->groupBy('hour')
            ->toBase()
            ->get();

        $averages = $this->indexByHour($rows);

        return array_map(static fn (CarbonInterface $hour): array => [
            'hour' => $hour->toIso8601String(),
            'avg_ms' => isset($averages[$hour->getTimestamp()]) ? (int) round($averages[$hour->getTimestamp()]) : null,
        ], $hours);
    }

    /**
     * Hourly average CPU of one server of the team (empty when it is not the team's).
     *
     * @return list<array{hour: string, avg: float|null}>
     */
    public function serverCpu24h(Team $team, int $serverId, ?CarbonInterface $now = null): array
    {
        $owned = Server::withoutGlobalScopes()
            ->where('team_id', $team->id)->where('is_active', true)->whereKey($serverId)->exists();

        if (! $owned) {
            return [];
        }

        $hours = $this->hourSlots($now);

        $rows = ServerMetric::query()
            ->where('server_id', $serverId)
            ->where('captured_at', '>=', $hours[0])
            ->whereNotNull('cpu_percent')
            ->selectRaw("date_trunc('hour', captured_at) as hour, AVG(cpu_percent) as avg_value")
            ->groupBy('hour')
            ->toBase()
            ->get();

        $averages = $this->indexByHour($rows);

        return array_map(static fn (CarbonInterface $hour): array => [
            'hour' => $hour->toIso8601String(),
            'avg' => isset($averages[$hour->getTimestamp()]) ? round($averages[$hour->getTimestamp()], 1) : null,
        ], $hours);
    }

    /**
     * Incidents started per day over the last seven days, today included, zeros filled.
     *
     * @return list<array{date: string, count: int}>
     */
    public function incidents7d(Team $team, ?CarbonInterface $now = null): array
    {
        $today = Carbon::instance($now ?? now())->startOfDay();
        $first = $today->copy()->subDays(self::DAYS - 1);

        $counts = MonitorIncident::withoutGlobalScopes()
            ->whereHas('monitor', fn ($q) => $q->where('team_id', $team->id))
            ->where('started_at', '>=', $first)
            ->where('started_at', '<', $today->copy()->addDay())
            ->pluck('started_at')
            ->countBy(fn ($startedAt): string => Carbon::parse($startedAt)->format('Y-m-d'));

        $days = [];
        for ($day = $first->copy(); $day <= $today; $day->addDay()) {
            $date = $day->format('Y-m-d');
            $days[] = ['date' => $date, 'count' => (int) ($counts[$date] ?? 0)];
        }

        return $days;
    }

    /**
     * Distinct types of the active notification channels, sorted.
     *
     * @return list<string>
     */
    public function channelTypes(Team $team): array
    {
        return NotificationChannel::withoutGlobalScopes()
            ->where('team_id', $team->id)->where('is_active', true)
            ->pluck('type')
            ->map(fn ($type): string => $type instanceof \BackedEnum ? (string) $type->value : (string) $type)
            ->unique()->sort()->values()->all();
    }

    /**
     * Uptime of the team's monitors between two instants, rounded to two decimals, or null
     * when no check falls in the window. Same formula as the SLA of the dashboard.
     */
    public function uptimeBetween(Team $team, CarbonInterface $from, ?CarbonInterface $until = null): ?float
    {
        $monitorIds = Monitor::withoutGlobalScopes()->where('team_id', $team->id)->pluck('id');

        if ($monitorIds->isEmpty()) {
            return null;
        }

        $query = MonitorCheck::whereIn('monitor_id', $monitorIds)->where('checked_at', '>=', $from);

        if ($until !== null) {
            $query->where('checked_at', '<', $until);
        }

        $value = $query->selectRaw(MonitorCheck::uptimeRaw(2).' as uptime')->value('uptime');

        return $value === null ? null : (float) $value;
    }

    /** Availability of the previous calendar month, null when no check was recorded then. */
    public function slaPrevious(Team $team, ?CarbonInterface $now = null): ?float
    {
        $thisMonth = Carbon::instance($now ?? now())->startOfMonth();

        return $this->uptimeBetween($team, $thisMonth->copy()->subMonth(), $thisMonth);
    }

    /** The 24 hour starts, oldest first, the last one being the current hour. @return list<Carbon> */
    private function hourSlots(?CarbonInterface $now): array
    {
        $current = Carbon::instance($now ?? now())->startOfHour();

        return array_map(
            static fn (int $back): Carbon => $current->copy()->subHours($back),
            range(self::HOURS - 1, 0),
        );
    }

    /** @return array<int, float> average per hour start timestamp */
    private function indexByHour(iterable $rows): array
    {
        $byHour = [];
        foreach ($rows as $row) {
            $byHour[Carbon::parse($row->hour)->getTimestamp()] = (float) $row->avg_value;
        }

        return $byHour;
    }
}
