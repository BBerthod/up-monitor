<?php

namespace App\Services;

use App\Enums\KpiSource;
use App\Models\Insight;
use App\Models\KpiSnapshot;
use App\Models\Monitor;
use App\Models\MonitorCheck;
use App\Models\MonitorLighthouseScore;
use App\Models\Team;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Computes a composite health score (0–100) for each monitored site.
 *
 * The score blends three dimensions that describe whether the site WORKS:
 *   - Uptime (40%)  : 7-day uptime percentage from MonitorCheck
 *   - Perf   (20%)  : Median Lighthouse performance over the last N days
 *   - TTFB   (10%)  : Median TTFB p95 over the last N days
 *
 * A dimension with no data is dropped and its weight renormalised across the
 * dimensions that do have data, so the score always describes the site rather
 * than our measurement coverage. `coverage` in the result reports what backed it.
 *
 * plus a fourth that describes whether it still EARNS:
 *   - Monetization (15%) : revenue trend, ad fill rate, and unresolved
 *     revenue-blocking insights — applied only to sites that declare an ad
 *     network or a merchant, and redistributed across the three above otherwise.
 *
 * Search visibility is deliberately NOT in the score. Average position is a
 * poor health signal (it degrades when Google shows a site on new distant
 * queries while visibility grows), so it is reported apart as `seo_trend`, a
 * five-level volume trend computed by SeoTrendService. `trend` follows uptime only.
 *
 * The fourth dimension exists because the first three cannot see the failure that
 * matters most here: a site can be up, fast and well ranked while earning
 * nothing, and has repeatedly scored an untroubled A while doing so.
 *
 * Weights are configurable via config('monitoring.health_score.weights') so
 * operators can tune them per-environment without touching code.
 *
 * IMPORTANT — no auth() dependency: this service is called from both web
 * controllers (auth context present) and queue jobs (no auth context). Models
 * and team/monitor objects are always passed explicitly.
 *
 * N+1 note: scoreForTeam() reads uptime, sites and Lighthouse runs in one
 * or two queries each for the whole team, and the kpi_snapshots dimensions once
 * per (hostname, site) pair, then hands them to scoreForMonitor() as $preloaded.
 * The query count grows with those pairs, not with the monitors. Called with a
 * monitor alone, scoreForMonitor() reads everything itself: both paths must keep
 * giving the same result.
 */
class HealthScoreService
{
    /**
     * Version of the scoring formula, stored in kpi_snapshots.meta.formula.
     * Bump it whenever a change shifts scores on its own (dimension added or
     * removed, weights changed), so HealthDropDetector does not read the step
     * between two formulas as a real regression. Snapshots without the key
     * predate versioning and count as 1.
     */
    public const int FORMULA_VERSION = 3;

    public function __construct(
        private readonly KpiCollector $kpiCollector,
        private readonly SeoTrendService $seoTrend,
    ) {}

    // ──────────────────────────────────────────────────────────
    // Public API
    // ──────────────────────────────────────────────────────────

    /**
     * Compute the health score breakdown for a single monitor.
     *
     * $preloaded carries what scoreForTeam() already read; a missing key is read here.
     *
     * @param  array{
     *   uptime?: array{float, float},
     *   perf?: array{float, bool, ?float},
     *   ttfb?: array{float, bool, ?float},
     *   monetization?: array{float, bool, array<string, mixed>},
     *   seo_trend?: array<string, mixed>
     * }  $preloaded
     * @return array{
     *   monitor_id: int,
     *   site: string,
     *   name: string,
     *   score: int,
     *   grade: string,
     *   trend: string,
     *   seo_trend: array,
     *   breakdown: array
     * }
     */
    public function scoreForMonitor(Monitor $monitor, array $preloaded = []): array
    {
        $weights = config('monitoring.health_score.weights');
        $site = $this->kpiCollector->siteNameFromUrl($monitor->url);

        // The uptime % is already in [0, 100]: it is the score, without normalisation.
        [$uptimeScore, $previousUptime] = $preloaded['uptime'] ?? [$this->currentUptime($monitor), $this->previousUptime($monitor)];
        [$perfScore, $perfAvailable, $perfValue] = $preloaded['perf'] ?? $this->computePerfScore($monitor);
        [$ttfbScore, $ttfbAvailable, $ttfbP95] = $preloaded['ttfb'] ?? $this->computeTtfbScore($site, $monitor->site_id);
        [$moneyScore, $moneyApplies, $moneyDetail] = $preloaded['monetization'] ?? $this->computeMonetizationScore($monitor, $site);

        // A dimension with no data is EXCLUDED, not scored 50 at full weight.
        //
        // Counting an absent signal as a neutral 50 does not leave the score
        // untouched — it drags it toward 50. A site with 98% uptime and no GSC,
        // Lighthouse or TTFB integration scored 69 ("D") purely because three
        // quarters of the weight came from data that was never collected. The
        // grade then described our coverage, not the site.
        //
        // Instead the core weights are renormalised over the dimensions that
        // actually have data, which is the same treatment monetization already
        // received below. When every dimension is available the result is
        // identical to the previous formula.
        $core = [
            'uptime' => ['score' => $uptimeScore, 'weight' => (float) $weights['uptime'], 'available' => true],
            'perf' => ['score' => $perfScore, 'weight' => (float) $weights['perf'], 'available' => $perfAvailable],
            'ttfb' => ['score' => $ttfbScore, 'weight' => (float) $weights['ttfb'], 'available' => $ttfbAvailable],
        ];

        $covered = array_filter($core, static fn (array $d): bool => $d['available'] && $d['weight'] > 0.0);
        $coveredWeight = array_sum(array_column($covered, 'weight'));
        $totalCoreWeight = array_sum(array_column($core, 'weight'));

        // Uptime always has data (it falls back to 100), so $coveredWeight is
        // only zero if uptime itself is configured to weight 0.
        $coreScore = $coveredWeight > 0.0
            ? array_sum(array_map(static fn (array $d): float => $d['score'] * $d['weight'], $covered)) / $coveredWeight
            : 100.0;

        // Monetization is likewise REDISTRIBUTED rather than neutralised when it
        // does not apply. The core dimensions answer "is this site working"; this
        // one answers "is it still earning", which is meaningless on a site that
        // was never monetised.
        $moneyWeight = (float) ($weights['monetization'] ?? 0.0);

        $rawScore = $moneyApplies && $moneyWeight > 0.0
            ? $coreScore * (1.0 - $moneyWeight) + $moneyScore * $moneyWeight
            : $coreScore;

        $score = (int) round(max(0, min(100, $rawScore)));

        // Effective weight actually applied, after renormalisation — an
        // unavailable dimension reports 0 so the UI never shows a weight that
        // contributed nothing.
        $effective = function (string $key) use ($core, $covered, $coveredWeight, $moneyApplies, $moneyWeight): float {
            if (! isset($covered[$key]) || $coveredWeight <= 0.0) {
                return 0.0;
            }

            $share = $core[$key]['weight'] / $coveredWeight;

            return round($moneyApplies && $moneyWeight > 0.0 ? $share * (1.0 - $moneyWeight) : $share, 4);
        };

        return [
            'monitor_id' => $monitor->id,
            // Hostnames are shared by sites; readers match on this id first.
            // Absent from a score cached by the previous release.
            'site_id' => $monitor->site_id,
            'site' => $site,
            'name' => $monitor->name,
            'score' => $score,
            'grade' => $this->grade($score),
            'trend' => $this->computeTrend($uptimeScore, $previousUptime),
            // Reported apart from the score: see the class docblock.
            'seo_trend' => $preloaded['seo_trend'] ?? $this->seoTrend->forSite($site, $monitor->site_id),
            // How much of the intended signal actually backs this score, so the
            // UI can distinguish "healthy" from "we only measured uptime".
            'coverage' => [
                'available' => array_keys($covered),
                'missing' => array_keys(array_diff_key($core, $covered)),
                'ratio' => $totalCoreWeight > 0.0 ? round($coveredWeight / $totalCoreWeight, 4) : 0.0,
            ],
            'breakdown' => [
                'uptime' => [
                    'score' => (int) round($uptimeScore),
                    'weight' => $effective('uptime'),
                    'available' => true,
                    'value' => $uptimeScore,              // uptime % (0–100)
                ],
                'perf' => [
                    'score' => (int) round($perfScore),
                    'weight' => $effective('perf'),
                    'available' => $perfAvailable,
                    'performance' => $perfValue,            // Lighthouse 0–100, null when unavailable
                ],
                'ttfb' => [
                    'score' => (int) round($ttfbScore),
                    'weight' => $effective('ttfb'),
                    'available' => $ttfbAvailable,
                    'p95_ms' => $ttfbP95,               // ms, null when unavailable
                ],
                'monetization' => [
                    'score' => (int) round($moneyScore),
                    // Reported as 0 when it does not apply, so the UI shows the
                    // weight actually used rather than a configured value that
                    // was redistributed away.
                    'weight' => $moneyApplies ? $moneyWeight : 0.0,
                    'applies' => $moneyApplies,
                    'detail' => $moneyDetail,
                ],
            ],
        ];
    }

    /**
     * Compute health scores for all active monitors belonging to a team.
     *
     * Results are sorted ascending by score (worst performers first) because
     * the copilot dashboard surfaces sites that need attention.
     *
     * Cached for 5 minutes per team to absorb repeated calls from the
     * dashboard and the weekly digest job without hammering the DB.
     *
     * @return array{sites: list<array>, computed_at: string}
     */
    public function scoreForTeam(Team $team): array
    {
        return Cache::remember("health:team:{$team->id}", 300, function () use ($team) {
            // Eager-load once; apply the active scope so paused monitors are excluded.
            $monitors = $team->monitors()->active()->with('site')->get();

            $uptimes = $this->uptimesFor($monitors);
            $perfScores = $this->perfScoresFor($monitors);

            // Several monitors can share a site: what depends only on the
            // hostname and the site is read once.
            $bySite = [];

            $sites = $monitors
                ->map(function (Monitor $m) use ($uptimes, $perfScores, &$bySite) {
                    $site = $this->kpiCollector->siteNameFromUrl($m->url);

                    $bySite[$site.'|'.$m->site_id] ??= [
                        'ttfb' => $this->computeTtfbScore($site, $m->site_id),
                        'monetization' => $this->computeMonetizationScore($m, $site),
                        'seo_trend' => $this->seoTrend->forSite($site, $m->site_id),
                    ];

                    return $this->scoreForMonitor($m, [
                        'uptime' => $uptimes[$m->id] ?? [100.0, 100.0],
                        'perf' => $perfScores[$m->id],
                    ] + $bySite[$site.'|'.$m->site_id]);
                })
                ->sortBy('score')               // worst first
                ->values()
                ->all();

            return [
                'sites' => $sites,
                'computed_at' => now()->toIso8601String(),
            ];
        });
    }

    /**
     * Invalidate the team health score cache.
     * Mirror of MetricsService::invalidateCache() — call after any monitor
     * state change (check run, config update) that warrants a fresh score.
     */
    public static function invalidateCache(int $teamId): void
    {
        Cache::forget("health:team:{$teamId}");
    }

    // ──────────────────────────────────────────────────────────
    // Dimension computers
    // ──────────────────────────────────────────────────────────

    /**
     * 7-day uptime percentage.
     *
     * Null result (no checks yet) defaults to 100 — same "benefit of the doubt"
     * convention as MetricsService.
     */
    private function currentUptime(Monitor $monitor): float
    {
        return (float) (MonitorCheck::where('monitor_id', $monitor->id)
            ->where('checked_at', '>=', now()->subDays(7))
            ->selectRaw('COALESCE('.MonitorCheck::uptimeRaw(2).', 100) as uptime')
            ->value('uptime') ?? 100.0);
    }

    /**
     * Previous-week uptime (days -7 → -14) for trend computation.
     */
    private function previousUptime(Monitor $monitor): float
    {
        return (float) (MonitorCheck::where('monitor_id', $monitor->id)
            ->whereBetween('checked_at', [now()->subDays(14), now()->subDays(7)])
            ->selectRaw('COALESCE('.MonitorCheck::uptimeRaw(2).', 100) as uptime')
            ->value('uptime') ?? 100.0);
    }

    /**
     * currentUptime() and previousUptime() of every monitor, in one query.
     *
     * Same bounds as the two methods: a check made exactly 7 days ago counts in
     * both weeks. A monitor without checks in the last 14 days is absent.
     *
     * @param  EloquentCollection<int, Monitor>  $monitors
     * @return array<int, array{float, float}> monitor id => [current, previous]
     */
    private function uptimesFor(EloquentCollection $monitors): array
    {
        $weekAgo = now()->subDays(7);
        $average = "AVG(CASE WHEN status = 'up' THEN 100 ELSE 0 END)";

        return MonitorCheck::whereIn('monitor_id', $monitors->modelKeys())
            ->where('checked_at', '>=', now()->subDays(14))
            ->groupBy('monitor_id')
            ->select('monitor_id')
            ->selectRaw("COALESCE(ROUND({$average} FILTER (WHERE checked_at >= ?), 2), 100) as current_uptime", [$weekAgo])
            ->selectRaw("COALESCE(ROUND({$average} FILTER (WHERE checked_at <= ?), 2), 100) as previous_uptime", [$weekAgo])
            ->get()
            ->mapWithKeys(static fn (MonitorCheck $row): array => [
                $row->monitor_id => [(float) $row->current_uptime, (float) $row->previous_uptime],
            ])
            ->all();
    }

    /**
     * Monetization health: is this site still earning what it should?
     *
     * WHY THIS DIMENSION EXISTS
     * ─────────────────────────
     * Every other dimension answers "is the site working". A site can pass all
     * of them — up, fast, well ranked — while earning nothing, because its
     * consent platform vanished, its ad slots stopped filling, or its affiliate
     * redirects broke. That combination has happened here more than once and
     * scored an untroubled A each time.
     *
     * WHAT IT MEASURES
     * ────────────────
     * Two independent signals, whichever are available:
     *
     *  - REVENUE TREND: current earnings against the trailing 30-day average.
     *    A site earning half its usual amount is the clearest possible symptom,
     *    whatever the cause.
     *  - FILL RATE: served impressions over ad requests. Catches inventory that
     *    is requested but never filled — the "one ad slot and it is empty" case
     *    — which revenue alone can hide on a low-traffic day.
     *
     * Unresolved revenue-blocking insights (missing consent, broken affiliate
     * redirects) apply a penalty on top: they are known causes of the very
     * failure this dimension is meant to catch, and waiting for the revenue
     * series to confirm them costs days.
     *
     * APPLIES ONLY TO MONETISED SITES
     * ───────────────────────────────
     * Returns applies=false when the site declares no ad network and no
     * merchant, so its weight is redistributed rather than counted (see
     * scoreForMonitor). A brochure site is not unhealthy for earning nothing.
     *
     * @return array{float, bool, array<string, mixed>} [score, applies, detail]
     */
    private function computeMonetizationScore(Monitor $monitor, string $site): array
    {
        $siteModel = $monitor->site;

        $runsAds = is_array($siteModel?->ad_networks) && $siteModel->ad_networks !== [];
        $runsAffiliate = is_array($siteModel?->merchant_domains) && $siteModel->merchant_domains !== [];

        if (! $runsAds && ! $runsAffiliate) {
            return [50.0, false, ['reason' => 'not_monetised']];
        }

        $detail = [];
        $components = [];

        // ── Revenue trend ────────────────────────────────────────────────────
        $current = KpiSnapshot::averageOver($site, KpiSource::ADSENSE, 'earnings_28d', 7, $monitor->site_id);
        $baseline = KpiSnapshot::averageOver($site, KpiSource::ADSENSE, 'earnings_28d', 30, $monitor->site_id);

        if ($current !== null && $baseline !== null && $baseline > 0.0) {
            $ratio = $current / $baseline;

            // Ratio 1.0 (holding steady) scores 100; half the usual earnings
            // scores 50; anything at or above the baseline is capped at 100 —
            // earning more than usual is good news, not extra health.
            $components[] = max(0.0, min(100.0, $ratio * 100));

            $detail['revenue_ratio'] = round($ratio, 3);
            $detail['earnings_current'] = round($current, 2);
            $detail['earnings_baseline'] = round($baseline, 2);
        }

        // ── Fill rate ────────────────────────────────────────────────────────
        $fillRate = KpiSnapshot::averageOver($site, KpiSource::ADSENSE, 'ad_fill_rate_28d', 7, $monitor->site_id);

        if ($fillRate !== null) {
            // Already a percentage; a healthy site fills most of what it asks for.
            $components[] = max(0.0, min(100.0, $fillRate));
            $detail['fill_rate'] = round($fillRate, 2);
        }

        // ── Known revenue blockers ───────────────────────────────────────────
        // Types are listed as literals rather than enum cases on purpose: two of
        // them ship on sibling branches, and a dimension that fatals when a
        // detector is absent would be worse than one that simply counts fewer
        // blockers. Unknown values match nothing, which degrades cleanly.
        $blockers = Insight::withoutGlobalScopes()
            ->where('site', $site)
            ->whereIn('type', [
                'cmp_missing',
                'affiliate_redirect_broken',
                'affiliate_leak',
            ])
            ->whereNull('acknowledged_at')
            ->count();

        if ($components === []) {
            // Monetised, but no revenue data yet — normal before the AdSense
            // connector is configured. Stay neutral rather than inventing a
            // verdict, but still let a known blocker pull the score down: a
            // missing consent platform is a fact, not an inference.
            $score = 50.0 - min(30.0, $blockers * 15.0);
            $detail['reason'] = 'no_revenue_data';
            $detail['blockers'] = $blockers;

            return [max(0.0, $score), true, $detail];
        }

        $score = array_sum($components) / count($components);

        // Each unresolved blocker costs 15 points, capped at 30 so a single
        // dimension can never zero out an otherwise healthy site on its own.
        $penalty = min(30.0, $blockers * 15.0);
        $detail['blockers'] = $blockers;

        return [max(0.0, $score - $penalty), true, $detail];
    }

    /**
     * Performance score from the median Lighthouse run over a rolling window.
     *
     * Lighthouse already returns a 0–100 score so no normalisation is needed.
     * The score is a placeholder when no Lighthouse data exists; the
     * `available` flag false makes scoreForMonitor() drop the dimension.
     *
     * Window: the last monitoring.health.perf_window_days days (default 7),
     * capped at 10 runs. A single noisy PSI night therefore cannot collapse
     * the grade. Runs whose benchmark_index is below min_benchmark_ratio ×
     * the median benchmark_index of the window are excluded from the median
     * (same spirit as the previous two-run guard): those drops measure the
     * hardware, not the page. Runs without a benchmark_index stay in the set.
     *
     * When the window is empty the previous behaviour is kept: the latest run,
     * unless its PSI worker is much slower than the one before it, and unless
     * that run is older than monitoring.health.perf_max_age_days (default 30),
     * in which case the dimension is unavailable.
     *
     * @return array{float, bool, ?float} [score, available, performance_value]
     */
    private function computePerfScore(Monitor $monitor): array
    {
        $windowScores = $this->perfWindow($monitor->lighthouseScores())->get();

        return $windowScores->isEmpty()
            ? $this->computePerfScoreFromLatest($this->latestPerfRuns($monitor->lighthouseScores())->get())
            : $this->computePerfScoreFromWindow($windowScores);
    }

    /**
     * computePerfScore() of every monitor, in two queries: the runs of the
     * window, then the latest runs of the monitors that have none in it.
     *
     * @param  EloquentCollection<int, Monitor>  $monitors
     * @return array<int, array{float, bool, ?float}> monitor id => computePerfScore() result
     */
    private function perfScoresFor(EloquentCollection $monitors): array
    {
        // limit() applies per monitor on an eager load.
        $monitors->load(['lighthouseScores' => fn (HasMany $runs) => $this->perfWindow($runs)]);
        [$stale, $recent] = $monitors->partition(static fn (Monitor $m): bool => $m->lighthouseScores->isEmpty());
        $stale->load(['lighthouseScores' => fn (HasMany $runs) => $this->latestPerfRuns($runs)]);

        return $recent->mapWithKeys(fn (Monitor $m): array => [$m->id => $this->computePerfScoreFromWindow($m->lighthouseScores)])
            ->union($stale->mapWithKeys(fn (Monitor $m): array => [$m->id => $this->computePerfScoreFromLatest($m->lighthouseScores)]))
            ->all();
    }

    private function perfWindow(HasMany $runs): HasMany
    {
        $windowDays = max(1, (int) config('monitoring.health.perf_window_days', 7));

        return $runs->select(['monitor_id', 'performance', 'benchmark_index', 'scored_at'])
            ->where('scored_at', '>=', now()->subDays($windowDays))
            ->latest('scored_at')
            ->limit(10);
    }

    private function latestPerfRuns(HasMany $runs): HasMany
    {
        return $runs->select(['monitor_id', 'performance', 'benchmark_index', 'scored_at'])
            ->latest('scored_at')
            ->limit(2);
    }

    /**
     * @param  Collection<int, MonitorLighthouseScore>  $windowScores
     * @return array{float, bool, ?float} [score, available, performance_value]
     */
    private function computePerfScoreFromWindow(Collection $windowScores): array
    {
        $usable = $this->excludeSlowPsiWorkers($windowScores);

        if ($usable->isEmpty()) {
            $usable = $windowScores;
        }

        $median = $this->median($usable->pluck('performance')->all());

        if ($median === null) {
            return [50.0, false, null];
        }

        return [$median, true, $median];
    }

    /**
     * Previous behaviour: the most recent Lighthouse run, keeping the previous
     * score when the latest PSI worker is much slower than the one before it.
     *
     * @param  Collection<int, MonitorLighthouseScore>  $scores  the two latest runs, newest first
     * @return array{float, bool, ?float} [score, available, performance_value]
     */
    private function computePerfScoreFromLatest(Collection $scores): array
    {
        /** @var MonitorLighthouseScore|null $latest */
        $latest = $scores->first();

        if ($latest === null) {
            return [50.0, false, null];
        }

        // A run older than perf_max_age_days no longer describes the page: drop the dimension.
        $maxAgeDays = max(1, (int) config('monitoring.health.perf_max_age_days', 30));

        if ($latest->scored_at->lt(now()->subDays($maxAgeDays))) {
            return [50.0, false, null];
        }

        $previous = $scores->count() === 2 ? $scores->last() : null;
        $minRatio = (float) config('monitoring.perf_regression.min_benchmark_ratio', 0.7);

        if ($previous !== null
            && $minRatio > 0.0
            && $latest->benchmark_index !== null
            && $previous->benchmark_index !== null
            && (float) $previous->benchmark_index > 0.0
            && (float) $latest->benchmark_index / (float) $previous->benchmark_index < $minRatio) {
            $latest = $previous;
        }

        return [(float) $latest->performance, true, (float) $latest->performance];
    }

    /**
     * Drop runs whose PSI worker is slower than min_benchmark_ratio × the
     * median benchmark_index of the window. Runs with a null benchmark_index
     * are kept (historical rows, same as hostsAreComparable()).
     *
     * @param  Collection<int, MonitorLighthouseScore>  $scores
     * @return Collection<int, MonitorLighthouseScore>
     */
    private function excludeSlowPsiWorkers(Collection $scores): Collection
    {
        $minRatio = (float) config('monitoring.perf_regression.min_benchmark_ratio', 0.7);

        if ($minRatio <= 0.0) {
            return $scores;
        }

        $benchmarks = $scores
            ->pluck('benchmark_index')
            ->filter(static fn ($value): bool => $value !== null)
            ->all();

        $medianBenchmark = $this->median($benchmarks);

        if ($medianBenchmark === null || $medianBenchmark <= 0.0) {
            return $scores;
        }

        $threshold = $minRatio * $medianBenchmark;

        return $scores->reject(static function (MonitorLighthouseScore $run) use ($threshold): bool {
            if ($run->benchmark_index === null) {
                return false;
            }

            return (float) $run->benchmark_index < $threshold;
        })->values();
    }

    /**
     * TTFB score derived from the median p95 millisecond reading over a
     * rolling window (monitoring.health.ttfb_window_days, default 7).
     *
     * A single slow night-time capture no longer collapses the grade: the
     * median of the window is used instead of KpiSnapshot::latestFor().
     * When the window is empty the previous behaviour is kept (latest
     * snapshot, else unavailable).
     *
     * ≤200ms → 100 (excellent)
     * 200–800ms → linearly interpolated to 20 (poor)
     * ≥800ms → 20 (floor — bad but not zero, as TTFB alone shouldn't kill a site)
     *
     * Formula: max(20, min(100, 100 - (ttfb - 200) / 6))
     * Examples: 200ms→100, 500ms→50, 800ms→20.
     *
     * The score is a placeholder when no TTFB snapshot exists; the
     * `available` flag false makes scoreForMonitor() drop the dimension.
     *
     * @return array{float, bool, ?float} [score, available, p95_ms]
     */
    private function computeTtfbScore(string $site, ?int $siteId): array
    {
        $days = max(1, (int) config('monitoring.health.ttfb_window_days', 7));
        $ttfb = $this->medianTtfbOver($site, $siteId, $days);

        if ($ttfb === null) {
            $snapshot = KpiSnapshot::latestFor($site, KpiSource::TTFB, 'ttfb_p95_ms', $siteId);

            if ($snapshot === null) {
                return [50.0, false, null];
            }

            $ttfb = (float) $snapshot->value;
        }

        $score = (float) max(20.0, min(100.0, 100.0 - ($ttfb - 200.0) / 6.0));

        return [$score, true, $ttfb];
    }

    /**
     * Median ttfb_p95_ms for a site over the last $days days, in one query.
     */
    private function medianTtfbOver(string $site, ?int $siteId, int $days): ?float
    {
        $values = KpiSnapshot::query()
            ->forSite($site, $siteId)
            ->where('source', KpiSource::TTFB->value)
            ->where('metric', 'ttfb_p95_ms')
            ->where('captured_at', '>=', now()->subDays($days))
            ->pluck('value')
            ->all();

        return $this->median($values);
    }

    // ──────────────────────────────────────────────────────────
    // Trend computation
    // ──────────────────────────────────────────────────────────

    /**
     * Week-over-week trend signal, on availability only.
     *
     * Compares this week's uptime against the previous week's. Perf and TTFB
     * are excluded because they rarely change week-over-week and add noise;
     * search visibility has its own indicator (seo_trend) and is not blended in.
     *
     * delta >= +3 -> 'up'  (measurable improvement)
     * delta <= -3 -> 'down' (measurable degradation)
     * otherwise   -> 'flat'
     *
     * A 3-point dead-band filters out statistical jitter from small check
     * windows so day-to-day noise doesn't flip the trend arrow.
     */
    private function computeTrend(float $currentUptime, float $previousUptime): string
    {
        $delta = $currentUptime - $previousUptime;

        return match (true) {
            $delta >= 3.0 => 'up',
            $delta <= -3.0 => 'down',
            default => 'flat',
        };
    }

    // ──────────────────────────────────────────────────────────
    // Helpers
    // ──────────────────────────────────────────────────────────

    private function grade(int $score): string
    {
        return match (true) {
            $score >= 90 => 'A',
            $score >= 80 => 'B',
            $score >= 70 => 'C',
            $score >= 60 => 'D',
            default => 'F',
        };
    }

    /**
     * Median of the non-null numeric values, or null when there are none.
     *
     * @param  array<int, mixed>  $values
     */
    private function median(array $values): ?float
    {
        $values = array_map(
            static fn ($value): float => (float) $value,
            array_values(array_filter($values, static fn ($value): bool => $value !== null)),
        );

        if ($values === []) {
            return null;
        }

        sort($values);

        $count = count($values);
        $middle = intdiv($count, 2);

        return $count % 2 === 1
            ? $values[$middle]
            : ($values[$middle - 1] + $values[$middle]) / 2;
    }
}
