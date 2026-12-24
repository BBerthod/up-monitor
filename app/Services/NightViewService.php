<?php

namespace App\Services;

use App\Enums\IncidentSeverity;
use App\Enums\InsightSeverity;
use App\Enums\InsightType;
use App\Models\Insight;
use App\Models\Monitor;
use App\Models\MonitorIncident;
use App\Models\Team;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Data of the night view: what is down, where to start, and whether anything
 * else is urgent. The states come from DashboardOverviewService, so the count
 * is always the one the Overview shows.
 */
class NightViewService
{
    /** Outages sent to the page, the first one included; the page links to the rest. */
    public const MAX_OUTAGES = 9;

    /** Other critical alerts named on the page. */
    public const MAX_ALERTS = 3;

    private const SEVERITY_RANK = [
        IncidentSeverity::CRITICAL->value => 0,
        IncidentSeverity::MAJOR->value => 1,
        IncidentSeverity::MINOR->value => 2,
        IncidentSeverity::WARNING->value => 3,
    ];

    public function __construct(
        private readonly DashboardOverviewService $overview,
        private readonly TriageService $triage,
    ) {}

    /** @return array<string, mixed> */
    public function board(?Team $team): array
    {
        if (! $team) {
            return [
                'monitors' => ['total' => 0, 'up' => 0, 'down' => 0, 'pending' => 0],
                'outages' => [],
                'alerts' => ['critical' => 0, 'warnings' => 0, 'items' => []],
                'checks' => ['last_at' => null, 'stalled' => false],
                'generated_at' => now()->toIso8601String(),
            ];
        }

        $states = collect($this->overview->monitorStates($team));
        $down = $states->where('status', 'down');
        $pending = $states->where('status', 'pending')->count();

        return [
            'monitors' => [
                'total' => $states->count(),
                'up' => $states->count() - $down->count() - $pending,
                'down' => $down->count(),
                'pending' => $pending,
            ],
            'outages' => $this->outages($down),
            'alerts' => $this->otherAlerts($team, $down->keys()->all()),
            'checks' => $this->checks($team),
            'generated_at' => now()->toIso8601String(),
        ];
    }

    /**
     * The monitors that are down, the one to start with first: the most severe,
     * then the priority monitors, then the most recent. Acknowledging an alert
     * never moves an outage.
     *
     * @param  Collection<int, array<string, mixed>>  $down
     * @return list<array<string, mixed>>
     */
    private function outages(Collection $down): array
    {
        if ($down->isEmpty()) {
            return [];
        }

        $ids = $down->keys()->all();
        $priorities = Monitor::withoutGlobalScopes()->whereIn('id', $ids)->pluck('is_priority', 'id');

        // The outage itself, not a functional check that was already failing on the same monitor.
        $incidents = MonitorIncident::withoutGlobalScopes()
            ->whereIn('monitor_id', $ids)
            ->availability()
            ->active()
            ->orderBy('started_at')
            ->get(['id', 'monitor_id', 'cause', 'severity', 'started_at'])
            ->groupBy('monitor_id')
            ->map->first();

        $rows = $down->map(function (array $state) use ($incidents, $priorities): array {
            $incident = $incidents->get($state['id']);

            return [
                'monitor_id' => $state['id'],
                'name' => $state['name'],
                'incident_id' => $incident?->id,
                'cause' => $incident?->cause->label(),
                'severity' => $incident?->severity?->value,
                'since' => $incident?->started_at->toIso8601String(),
                'is_priority' => (bool) $priorities->get($state['id']),
            ];
        })->sort(fn (array $a, array $b): int => [
            self::SEVERITY_RANK[$a['severity']] ?? 4, ! $a['is_priority'], $b['since'] ?? '',
        ] <=> [
            self::SEVERITY_RANK[$b['severity']] ?? 4, ! $b['is_priority'], $a['since'] ?? '',
        ])->take(self::MAX_OUTAGES)->values();

        $alerts = $this->outageAlerts($rows);

        return $rows->map(fn (array $row): array => [...$row, 'alert' => $alerts[$row['monitor_id']] ?? null])->all();
    }

    /**
     * The inbox alert of each outage: the open one, or the one acknowledged since
     * the outage began. An alert closed before that belongs to an earlier outage.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return array<int, array{id: int, acknowledged_at: ?string, snoozed_until: ?string}>
     */
    private function outageAlerts(Collection $rows): array
    {
        $since = $rows->pluck('since', 'monitor_id')->filter()->map(fn (string $at): Carbon => Carbon::parse($at));

        if ($since->isEmpty()) {
            return [];
        }

        return Insight::withoutGlobalScopes()
            ->ofType(InsightType::UPTIME_INCIDENT)
            ->whereIn('monitor_id', $since->keys())
            ->where(fn ($q) => $q->whereNull('acknowledged_at')->orWhere('acknowledged_at', '>=', $since->min()))
            ->orderByRaw('acknowledged_at IS NULL DESC')
            ->orderByDesc('acknowledged_at')
            ->get(['id', 'monitor_id', 'acknowledged_at', 'snoozed_until'])
            ->filter(fn (Insight $alert): bool => $alert->acknowledged_at === null || $alert->acknowledged_at->gte($since[$alert->monitor_id]))
            ->unique('monitor_id')
            ->mapWithKeys(fn (Insight $alert): array => [$alert->monitor_id => [
                'id' => $alert->id,
                'acknowledged_at' => $alert->acknowledged_at?->toIso8601String(),
                'snoozed_until' => $alert->snoozed_until?->isFuture() ? $alert->snoozed_until->toIso8601String() : null,
            ]])
            ->all();
    }

    /**
     * Open alerts that are not the outages listed above. "Everything else can
     * wait" is only true when none of them is critical.
     *
     * @param  list<int>  $downMonitorIds
     * @return array{critical: int, warnings: int, items: list<array{id: int, title: string, detected_at: ?string}>}
     */
    private function otherAlerts(Team $team, array $downMonitorIds): array
    {
        $critical = $this->triage->open($team)
            ->where('severity', InsightSeverity::CRITICAL->value)
            ->whereNot(fn ($q) => $q
                ->where('type', InsightType::UPTIME_INCIDENT->value)
                ->whereIn('monitor_id', $downMonitorIds));

        $items = (clone $critical)->limit(self::MAX_ALERTS)->get(['id', 'title', 'detected_at']);

        return [
            'critical' => $items->count() < self::MAX_ALERTS ? $items->count() : (clone $critical)->reorder()->count(),
            'warnings' => $this->triage->open($team)->where('severity', InsightSeverity::WARNING->value)->reorder()->count(),
            'items' => $items->map(fn (Insight $alert): array => [
                'id' => $alert->id,
                'title' => $alert->title,
                'detected_at' => $alert->detected_at?->toIso8601String(),
            ])->all(),
        ];
    }

    /**
     * When the last check ran, and whether checks have stopped: "all clear" means
     * nothing once they have. Same threshold as /api/health, on the team's monitors.
     *
     * @return array{last_at: ?string, stalled: bool}
     */
    private function checks(Team $team): array
    {
        $active = Monitor::withoutGlobalScopes()->where('team_id', $team->id)->active()
            ->toBase()
            ->selectRaw('MAX(last_checked_at) AS last_at, MAX("interval") AS max_interval')
            ->first();

        if ($active?->last_at === null) {
            return ['last_at' => null, 'stalled' => false];
        }

        $last = Carbon::parse($active->last_at);
        $threshold = max(10, 2 * (int) $active->max_interval);

        return ['last_at' => $last->toIso8601String(), 'stalled' => $last->lt(now()->subMinutes($threshold))];
    }
}
