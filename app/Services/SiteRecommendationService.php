<?php

namespace App\Services;

use App\Enums\RecommendationKind;
use App\Enums\RecommendationStatus;
use App\Http\Resources\SiteRecommendationResource;
use App\Models\Site;
use App\Models\SiteRecommendation;
use App\Models\Team;
use App\Services\Tascinx\TascinxTaskService;
use App\Services\Vikunja\VikunjaClient;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Weekly recommendations of a site: what an external analysis found, kept from one
 * run to the next. Every write names its team explicitly (the team scope never sets
 * team_id).
 *
 * The central rule: a recommendation is identified by (site, kind, normalised title),
 * and a later run never reopens or duplicates one that a human closed.
 */
class SiteRecommendationService
{
    /** A recommendation counts as "recent" while its last sighting is at most this many days old. */
    private const RECENT_DAYS = 7;

    /** Rows listed per kind in the week summary. */
    private const SUMMARY_LIMIT = 5;

    /**
     * Lowercase, accent-free, letters and digits only, single spaces, 255 chars max:
     * titles that differ by case, punctuation or accents share one key.
     */
    public static function normalizeTitle(string $title): string
    {
        $ascii = Str::lower(Str::ascii($title));
        $words = trim((string) preg_replace('/[^a-z0-9]+/', ' ', $ascii));

        return rtrim(Str::limit($words, 255, ''));
    }

    /**
     * Record the items of one analysis run for a site.
     *
     * Known recommendation (same kind and normalised title): its content and
     * last_seen_on (never moved backwards) are refreshed; its status and
     * first_seen_on are left alone, so a done or dismissed one stays closed even
     * when the analysis rewords it. Unknown: created open. Items sharing a key in
     * the batch collapse into the last one. An item whose title has no letter or
     * digit has no key and is skipped.
     *
     * An optional field missing from an item is stored as null: a run describes a
     * recommendation completely.
     *
     * Counters: created (new rows), updated (known rows still open), kept_closed
     * (known rows left done or dismissed; their content is refreshed too).
     *
     * @param  list<array<string, mixed>>  $items
     * @return array{created: int, updated: int, kept_closed: int}
     */
    public function sync(Site $site, array $items, ?string $runId, CarbonInterface $seenOn, bool $preserveMissing = false): array
    {
        $byKey = [];

        foreach ($items as $item) {
            $key = self::normalizeTitle((string) ($item['title'] ?? ''));

            if ($key === '' || ! isset($item['kind'])) {
                continue;
            }

            $kind = $item['kind'] instanceof RecommendationKind ? $item['kind']->value : (string) $item['kind'];
            $byKey[$kind."\0".$key] = [$kind, $key, $item];
        }

        $counts = ['created' => 0, 'updated' => 0, 'kept_closed' => 0];
        $seen = $seenOn->toDateString();

        DB::transaction(function () use ($site, $byKey, $runId, $seen, $preserveMissing, &$counts): void {
            foreach ($byKey as [$kind, $key, $item]) {
                $content = [
                    'title' => (string) $item['title'],
                    'facet' => $item['facet'] ?? null,
                    'detail' => $item['detail'] ?? null,
                    'evidence' => $item['evidence'] ?? null,
                    'impact' => $this->levelValue($item['impact'] ?? null),
                    'effort' => $this->levelValue($item['effort'] ?? null),
                    'source_run_id' => $runId,
                ];

                $existing = SiteRecommendation::withoutGlobalScopes()
                    ->where('site_id', $site->id)
                    ->where('kind', $kind)
                    ->where('title_key', $key)
                    ->first();

                if ($existing === null) {
                    SiteRecommendation::create($content + [
                        'team_id' => $site->team_id,
                        'site_id' => $site->id,
                        'kind' => $kind,
                        'title_key' => $key,
                        'status' => RecommendationStatus::OPEN->value,
                        'first_seen_on' => $seen,
                        'last_seen_on' => $seen,
                    ]);
                    $counts['created']++;

                    continue;
                }

                if ($preserveMissing) {
                    $content = array_intersect_key($content, $item + (array_key_exists('run_id', $item) ? ['source_run_id' => true] : []));
                }

                $existing->update($content + [
                    'last_seen_on' => max($existing->last_seen_on->toDateString(), $seen),
                ]);

                in_array($existing->status, [RecommendationStatus::OPEN, RecommendationStatus::MEASURING], true) ? $counts['updated']++ : $counts['kept_closed']++;
            }
        });

        return $counts;
    }

    /**
     * Board a recommendation card goes to for this team: Tascinx when it is
     * enabled for the team, Vikunja when it is configured, else null. Same rule
     * as the insight card (InsightController::toVikunja).
     *
     * @return 'tascinx'|'vikunja'|null
     */
    public function cardProvider(Team|int|null $team): ?string
    {
        if (app(TascinxTaskService::class)->isEnabledFor($team)) {
            return 'tascinx';
        }

        return app(VikunjaClient::class)->isConfigured($team) ? 'vikunja' : null;
    }

    /** Change the status; nothing is written when it is already the one asked. */
    public function setStatus(SiteRecommendation $recommendation, RecommendationStatus $status): void
    {
        if ($recommendation->status === $status) {
            return;
        }

        $recommendation->update(['status' => $status, 'status_changed_at' => now()]);
    }

    /**
     * What the week page and the weekly mail show: open recommendations seen in the
     * last 8 days (today and the 7 before), on tracked sites only. Each site also
     * lists all its open recent recommendations (problems, then actions, then
     * opportunities, each ranked), unlike the capped top lists.
     *
     * @return array{
     *     problems: list<array<string, mixed>>,
     *     actions: list<array<string, mixed>>,
     *     counts: array{open_problems: int, open_actions: int, open_opportunities: int, done_last_7_days: int},
     *     sites: list<array{id: int, name: string, problems: int, actions: int, opportunities: int, recommendations: list<array<string, mixed>>}>,
     *     last_run: array{run_id: string, seen_on: string}|null
     * }
     */
    public function weekSummary(Team|int $team, ?CarbonInterface $today = null): array
    {
        $teamId = $team instanceof Team ? $team->id : $team;
        $today ??= now();
        $since = $today->copy()->subDays(self::RECENT_DAYS)->toDateString();

        $trackedSiteIds = Site::withoutGlobalScopes()->where('team_id', $teamId)->tracked()->select('id');

        $recent = fn () => SiteRecommendation::withoutGlobalScopes()
            ->forTeam($teamId)
            ->whereIn('site_id', $trackedSiteIds)
            ->open()
            ->where('last_seen_on', '>=', $since);

        $top = fn (RecommendationKind $kind) => SiteRecommendationResource::collection(
            $recent()->where('kind', $kind->value)->ranked()->with('site')->limit(self::SUMMARY_LIMIT)->get()
        )->resolve();

        /** @var Collection<int, Collection<int, object>> $perSite */
        $perSite = $recent()
            ->select('site_id', 'kind', DB::raw('count(*) as total'))
            ->groupBy('site_id', 'kind')
            ->get()
            ->groupBy('site_id');

        $names = Site::withoutGlobalScopes()->whereIn('id', $perSite->keys())->get()
            ->mapWithKeys(fn (Site $site) => [$site->id => (string) ($site->alias ?: $site->primary_domain)]);

        $count = fn (Collection $rows, RecommendationKind $kind): int => (int) ($rows->firstWhere('kind', $kind)?->total ?? 0);

        // One query for every recommendation, grouped by site in PHP.
        $bySite = $recent()
            ->with('site')
            ->orderByRaw("CASE site_recommendations.kind WHEN 'problem' THEN 0 WHEN 'action' THEN 1 WHEN 'opportunity' THEN 2 ELSE 3 END")
            ->ranked()
            ->get()
            ->groupBy('site_id');

        $sites = $perSite->map(fn (Collection $rows, int $siteId) => [
            'id' => $siteId,
            'name' => $names[$siteId] ?? '',
            'problems' => $count($rows, RecommendationKind::PROBLEM),
            'actions' => $count($rows, RecommendationKind::ACTION),
            'opportunities' => $count($rows, RecommendationKind::OPPORTUNITY),
            'recommendations' => SiteRecommendationResource::collection($bySite->get($siteId, collect()))->resolve(),
        ])->sortBy([
            fn (array $a, array $b) => ($b['problems'] + $b['actions'] + $b['opportunities']) <=> ($a['problems'] + $a['actions'] + $a['opportunities']),
            fn (array $a, array $b) => strcmp($a['name'], $b['name']),
        ])->values()->all();

        $lastRun = SiteRecommendation::withoutGlobalScopes()
            ->forTeam($teamId)
            ->whereNotNull('source_run_id')
            ->orderByDesc('last_seen_on')
            ->orderByDesc('id')
            ->first(['source_run_id', 'last_seen_on']);

        return [
            'problems' => $top(RecommendationKind::PROBLEM),
            'actions' => $top(RecommendationKind::ACTION),
            'counts' => [
                'open_problems' => array_sum(array_column($sites, 'problems')),
                'open_actions' => array_sum(array_column($sites, 'actions')),
                'open_opportunities' => array_sum(array_column($sites, 'opportunities')),
                'done_last_7_days' => SiteRecommendation::withoutGlobalScopes()
                    ->forTeam($teamId)
                    ->whereIn('site_id', $trackedSiteIds)
                    ->where('status', RecommendationStatus::DONE->value)
                    ->where('status_changed_at', '>=', $today->copy()->subDays(self::RECENT_DAYS))
                    ->count(),
            ],
            'sites' => $sites,
            'last_run' => $lastRun === null ? null : [
                'run_id' => $lastRun->source_run_id,
                'seen_on' => $lastRun->last_seen_on->toDateString(),
            ],
        ];
    }

    private function levelValue(mixed $level): ?string
    {
        return $level instanceof \BackedEnum ? (string) $level->value : ($level === null ? null : (string) $level);
    }
}
