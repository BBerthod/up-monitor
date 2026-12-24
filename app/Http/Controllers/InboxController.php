<?php

namespace App\Http\Controllers;

use App\Enums\InsightDomain;
use App\Enums\InsightSeverity;
use App\Enums\InsightType;
use App\Http\Presenters\InsightTriagePresenter;
use App\Models\Insight;
use App\Models\Monitor;
use App\Models\Site;
use App\Services\TriageService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class InboxController extends Controller
{
    /**
     * Valid severity values accepted by the filter.
     *
     * INFO and OPPORTUNITY are merged into a single 'info' bucket for the
     * filter parameter so the URL stays clean.  Both are mapped to the two
     * enum values on the query side.
     */
    private const SEVERITY_FILTER_MAP = [
        'critical' => [InsightSeverity::CRITICAL->value],
        'warning' => [InsightSeverity::WARNING->value],
        'info' => [InsightSeverity::INFO->value, InsightSeverity::OPPORTUNITY->value],
    ];

    public function index(Request $request, TriageService $triage): Response
    {
        $team = auth()->user()->team;

        if (! $team) {
            return Inertia::render('Inbox', [
                'items' => ['data' => [], 'links' => [], 'meta' => []],
                'counts' => ['total' => 0, 'critical' => 0, 'domains' => []],
                'filters' => [],
                'severityCounts' => ['critical' => 0, 'warning' => 0, 'info' => 0],
                'suggestions' => null,
                'selected' => null,
                'siteOptions' => [],
            ]);
        }

        // ── 1. Validate filters ────────────────────────────────────────────────

        $validated = $request->validate([
            'severity' => ['nullable', 'string', 'in:critical,warning,info'],
            'domain' => ['nullable', 'string', 'in:'.implode(',', array_column(InsightDomain::cases(), 'value'))],
            'site' => ['nullable', 'integer'],
            'alert' => ['nullable', 'integer'],
        ]);

        $filterSeverity = $validated['severity'] ?? null;
        $filterDomain = $validated['domain'] ?? null;
        $filterSite = isset($validated['site']) ? (int) $validated['site'] : null;
        $selectedAlertId = isset($validated['alert']) ? (int) $validated['alert'] : null;

        // ── 2. Base open query (unacknowledged, not snoozed) ──────────────────

        $baseQuery = Insight::withoutGlobalScopes()
            ->where('team_id', $team->id)
            ->whereNull('acknowledged_at')
            ->where(fn ($q) => $q->whereNull('snoozed_until')->orWhere('snoozed_until', '<=', now()));

        // ── 3. Apply composable filters ───────────────────────────────────────

        if ($filterSeverity !== null) {
            $severityValues = self::SEVERITY_FILTER_MAP[$filterSeverity];
            $baseQuery->whereIn('severity', $severityValues);
        }

        if ($filterDomain !== null) {
            $domain = InsightDomain::from($filterDomain);
            $types = InsightDomain::typesForDomain($domain);
            $baseQuery->whereIn('type', $types);
        }

        if ($filterSite !== null) {
            $triage->forSite($baseQuery, $filterSite);
        }

        // ── 4. Paginated list ─────────────────────────────────────────────────

        $paginator = (clone $baseQuery)
            ->orderBySeverity()
            ->orderByDesc('impact_score')
            ->with(['linkedSite', 'server', 'monitor'])
            ->paginate(25)
            ->withQueryString();

        $paginator->through(fn (Insight $i) => InsightTriagePresenter::present($i));

        // ── 5. severityCounts over the FULL open set ──────────────────────────

        $severityCounts = $this->buildSeverityCounts($team->id);

        // ── 6. Active filters array ───────────────────────────────────────────

        $activeFilters = array_filter([
            'severity' => $filterSeverity,
            'domain' => $filterDomain,
            'site' => $filterSite,
        ], fn ($v) => $v !== null);

        // ── 7. Suggestions (only when inbox is completely empty) ──────────────

        $suggestions = null;

        // Count ALL open insights for this team (no filters applied).
        $totalOpen = Insight::withoutGlobalScopes()
            ->where('team_id', $team->id)
            ->whereNull('acknowledged_at')
            ->where(fn ($q) => $q->whereNull('snoozed_until')->orWhere('snoozed_until', '<=', now()))
            ->count();

        if ($totalOpen === 0) {
            $suggestions = $this->buildSuggestions($team->id);
        }

        return Inertia::render('Inbox', [
            'items' => $paginator,
            'counts' => $triage->counts($team),
            'filters' => $activeFilters,
            'severityCounts' => $severityCounts,
            'suggestions' => $suggestions,
            'selected' => fn () => $selectedAlertId !== null
                ? $this->findOpenSelected($team->id, $selectedAlertId)
                : null,
            'siteOptions' => fn () => $this->buildSiteOptions($team->id),
        ]);
    }

    // ──────────────────────────────────────────────────────────────────────────
    // Private helpers
    // ──────────────────────────────────────────────────────────────────────────

    /**
     * Present the open insight identified by ?alert=<id> for the current team,
     * or null when absent, closed, snoozed, or belonging to another team.
     */
    private function findOpenSelected(int $teamId, int $alertId): ?array
    {
        $insight = Insight::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->where('id', $alertId)
            ->whereNull('acknowledged_at')
            ->where(fn ($q) => $q->whereNull('snoozed_until')->orWhere('snoozed_until', '<=', now()))
            ->with(['linkedSite', 'server', 'monitor'])
            ->first();

        return $insight ? InsightTriagePresenter::present($insight) : null;
    }

    /**
     * Build site filter options over all open insights for this team.
     *
     * One grouped query on insights plus one site lookup, no N+1.
     *
     * @return list<array{id: int, name: string, count: int}>
     */
    private function buildSiteOptions(int $teamId): array
    {
        $rows = Insight::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->whereNull('acknowledged_at')
            ->where(fn ($q) => $q->whereNull('snoozed_until')->orWhere('snoozed_until', '<=', now()))
            ->whereNotNull('site_id')
            ->selectRaw('site_id, COUNT(*) as cnt')
            ->groupBy('site_id')
            ->toBase()
            ->get();

        if ($rows->isEmpty()) {
            return [];
        }

        $siteIds = $rows->pluck('site_id')->map(fn ($id) => (int) $id)->unique()->values()->all();

        $sitesById = Site::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->whereIn('id', $siteIds)
            ->get(['id', 'alias'])
            ->keyBy('id');

        $options = [];
        foreach ($rows as $row) {
            $siteId = (int) $row->site_id;
            $site = $sitesById->get($siteId);
            if (! $site) {
                continue;
            }
            $options[] = [
                'id' => $siteId,
                'name' => (string) $site->name,
                'count' => (int) $row->cnt,
            ];
        }

        usort($options, fn (array $a, array $b) => strcasecmp($a['name'], $b['name']) ?: strcmp($a['name'], $b['name']));

        return $options;
    }

    /**
     * Build severityCounts over the full open set for this team.
     *
     * severityCounts shape: {critical: N, warning: N, info: N}
     *   • info merges InsightSeverity::INFO and InsightSeverity::OPPORTUNITY so
     *     the frontend never needs to know about the internal OPPORTUNITY value.
     *
     * @return array{critical: int, warning: int, info: int}
     */
    private function buildSeverityCounts(int $teamId): array
    {
        $sevRows = Insight::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->whereNull('acknowledged_at')
            ->where(fn ($q) => $q->whereNull('snoozed_until')->orWhere('snoozed_until', '<=', now()))
            ->selectRaw('severity, COUNT(*) as cnt')
            ->groupBy('severity')
            ->toBase()
            ->get();

        $severityCounts = ['critical' => 0, 'warning' => 0, 'info' => 0];
        foreach ($sevRows as $row) {
            $sev = $row->severity;
            if ($sev === InsightSeverity::CRITICAL->value) {
                $severityCounts['critical'] += (int) $row->cnt;
            } elseif ($sev === InsightSeverity::WARNING->value) {
                $severityCounts['warning'] += (int) $row->cnt;
            } elseif (
                $sev === InsightSeverity::INFO->value
                || $sev === InsightSeverity::OPPORTUNITY->value
            ) {
                // INFO and OPPORTUNITY both map to the 'info' filter bucket.
                $severityCounts['info'] += (int) $row->cnt;
            }
        }

        return $severityCounts;
    }

    /**
     * Build proactive suggestions shown when the inbox is entirely empty.
     *
     * Three quick signals (max 3 DB queries total):
     *   (a) quick_wins   — open STRIKING_DISTANCE insights (INFO/OPPORTUNITY)
     *   (b) digest       — DigestService has no persistent rows; always null
     *   (c) stale_lh     — monitors whose last Lighthouse score is > 7 days old
     *
     * Returns an array usable directly as the 'suggestions' Inertia prop.
     */
    private function buildSuggestions(int $teamId): array
    {
        // (a) Quick wins: STRIKING_DISTANCE insights regardless of severity.
        $quickWinsCount = Insight::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->whereNull('acknowledged_at')
            ->where(fn ($q) => $q->whereNull('snoozed_until')->orWhere('snoozed_until', '<=', now()))
            ->where('type', InsightType::STRIKING_DISTANCE->value)
            ->count();

        // (b) Digest: DigestService has no persistent model/table — nothing to
        // suggest until digests are stored.

        // (c) Monitors with stale Lighthouse scores (last scored > 7 days ago).
        $staleLhCount = Monitor::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->where('is_active', true)
            ->whereDoesntHave('lighthouseScores', fn ($q) => $q->where('scored_at', '>=', now()->subDays(7)))
            ->count();

        // Shape matters: the page renders `v-for="s in suggestions"` over
        // {label, url, count} objects. The previous associative map
        // {quick_wins: {...}, last_digest: null, ...} serialised to a JSON
        // object whose values had neither label nor url, so the "Next steps"
        // block rendered empty rows (or nothing) whenever the inbox was clear.
        $suggestions = [];

        if ($quickWinsCount > 0) {
            $suggestions[] = [
                'label' => 'Review quick wins (striking distance)',
                'url' => route('inbox.index', ['severity' => 'info']),
                'count' => $quickWinsCount,
            ];
        }

        if ($staleLhCount > 0) {
            $suggestions[] = [
                'label' => 'Re-run stale Lighthouse audits',
                'url' => route('monitors.index'),
                'count' => $staleLhCount,
            ];
        }

        return $suggestions;
    }
}
