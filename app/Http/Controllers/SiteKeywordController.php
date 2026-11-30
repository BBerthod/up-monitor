<?php

namespace App\Http\Controllers;

use App\Models\Site;
use App\Models\TrackedKeyword;
use App\Models\UrlBacklinkSnapshot;
use App\Models\UrlCruxSnapshot;
use App\Models\UrlIndexState;
use App\Services\Seo\TrackedPages;
use App\Services\Serp\AiOverviewPresenceReport;
use App\Services\Serp\SerpBudgetGuard;
use App\Services\Serp\SerpCompetitorReport;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class SiteKeywordController extends Controller
{
    public function index(Request $request, Site $site, SerpBudgetGuard $guard, TrackedPages $pages, SerpCompetitorReport $competitors, AiOverviewPresenceReport $overviews): Response
    {
        $this->authorize('view', $site);

        $filters = $request->validate([
            'market' => ['nullable', 'string', Rule::in(array_keys(config('monitoring.keyword_serp.markets', [])))],
            'tier' => ['nullable', Rule::in(['daily', 'weekly', 'monthly', 'paused'])],
            'search' => ['nullable', 'string', 'max:255'],
            'targets' => ['nullable', 'boolean'],
        ]);
        $daily = DB::table('tracked_keyword_daily')->select('tracked_keyword_id')
            ->selectRaw('AVG(position) as gsc_position')
            ->whereIn('tracked_keyword_id', $site->trackedKeywords()->select('id'))
            ->whereBetween('day', [today()->subDays(7)->toDateString(), today()->subDay()->toDateString()])
            ->groupBy('tracked_keyword_id');
        $keywords = $site->trackedKeywords()->with('latestSnapshot')
            ->leftJoinSub($daily, 'gsc', 'gsc.tracked_keyword_id', '=', 'tracked_keywords.id')
            ->select('tracked_keywords.*', 'gsc.gsc_position')
            ->when($filters['market'] ?? null, fn ($q, $v) => $q->where('market', $v))
            ->when($filters['tier'] ?? null, fn ($q, $v) => $q->where('tier', $v))
            ->when($filters['targets'] ?? false, fn ($q) => $q->where('is_target', true))
            ->when(filled($filters['search'] ?? null), function ($q) use ($filters): void {
                $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $filters['search']);
                $q->whereRaw("keyword LIKE ? ESCAPE '!'", ['%'.$escaped.'%']);
            })
            ->orderByRaw('last_position IS NULL')->orderBy('last_position')->orderBy('tracked_keywords.id')
            ->paginate(50)->withQueryString();

        $urls = $pages->forSite($site)->take(100)->values();
        $hashes = $urls->map(fn (string $url): string => hash('sha256', $url));
        $index = UrlIndexState::query()->where('site_id', $site->id)->whereIn('url_hash', $hashes)->latestPerUrl('inspected_at')->get()->keyBy('url_hash');
        $crux = UrlCruxSnapshot::query()->where('site_id', $site->id)->whereIn('url_hash', $hashes)->latestPerUrl('captured_at')->get()->keyBy('url_hash');
        $links = UrlBacklinkSnapshot::query()->where('site_id', $site->id)->whereIn('url_hash', $hashes)->latestPerUrl('captured_at')->get()->keyBy('url_hash');
        // The budget belongs to the site's team; displaying it must not log a decision.
        $decision = $guard->decide($site->team_id, log: false);

        return Inertia::render('Sites/Keywords', [
            'site' => $site->only('id', 'alias', 'primary_domain'),
            'canUpdate' => $request->user()->can('update', $site),
            'keywords' => $keywords,
            'filters' => $filters,
            'markets' => array_keys(config('monitoring.keyword_serp.markets', [])),
            'googleEnabled' => filled(config('services.dataforseo.login')),
            'budget' => [...(array) $decision, 'monthlyUsd' => $decision->budgetUsd],
            'pages' => $urls->map(function (string $url) use ($index, $crux, $links): array {
                $hash = hash('sha256', $url);

                return ['url' => $url, 'index' => $index->get($hash), 'crux' => $crux->get($hash), 'backlinks' => $links->get($hash)];
            }),
            'competitors' => $competitors->forSite($site, 28, 10),
            'aiOverviews' => $overviews->forSite($site),
            'brief' => $site->seoBrief,
        ]);
    }

    public function update(Request $request, Site $site, TrackedKeyword $trackedKeyword): RedirectResponse
    {
        abort_unless($trackedKeyword->site_id === $site->id, 404);
        $this->authorize('update', $site);

        $unexpected = array_diff(array_keys($request->all()), ['tier', '_token', '_method']);
        if ($unexpected !== []) {
            throw ValidationException::withMessages(array_fill_keys($unexpected, 'Only the frequency can be changed.'));
        }

        DB::transaction(function () use ($request, $site, $trackedKeyword): void {
            $keyword = $site->trackedKeywords()->whereKey($trackedKeyword->id)->lockForUpdate()->firstOrFail();
            $data = $request->validate([
                'tier' => ['required', 'string', Rule::in([$keyword->tier === 'paused' ? 'weekly' : 'paused'])],
            ]);
            $keyword->update(['tier' => $data['tier'], 'tier_changed_at' => now(), 'tier_locked' => true]);
        });

        return back()->with('success', 'Keyword frequency saved.');
    }
}
