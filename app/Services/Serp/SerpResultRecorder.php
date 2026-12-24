<?php

namespace App\Services\Serp;

use App\Models\SerpSnapshot;
use App\Models\SerpTask;
use App\Models\Site;
use App\Models\TrackedKeyword;
use Illuminate\Support\Facades\DB;
use LogicException;

class SerpResultRecorder
{
    public function record(SerpTask $task, NormalizedSerp $serp): SerpSnapshot
    {
        return DB::transaction(function () use ($task, $serp): SerpSnapshot {
            // Serialize duplicate deliveries before creating a snapshot or updating keyword state.
            $task = SerpTask::query()->lockForUpdate()->findOrFail($task->id);
            if ($task->status === SerpTask::STATUS_DONE) {
                return SerpSnapshot::query()->where('serp_task_id', $task->id)->firstOrFail();
            }
            if ($task->status !== SerpTask::STATUS_POSTED) {
                throw new LogicException('Only posted SERP tasks can be recorded.');
            }
            $keyword = TrackedKeyword::query()->lockForUpdate()->findOrFail($task->tracked_keyword_id);
            $site = $keyword->site;
            $domains = array_map($this->normalizeDomain(...), array_merge([$site->primary_domain], $site->domains ?? []));
            $names = $this->siteNames($site);
            $items = [];
            $best = null;
            $features = [];
            $localPackPosition = null;
            $knowledgePanelOurs = null;
            foreach ($serp->items as $item) {
                // serp_results has no column for the displayed name: it only serves detection.
                $name = $item['name'] ?? null;
                unset($item['name']);
                $item = $this->fitColumns($item);
                $item['is_ours'] = $this->isOurs($item['domain'], $domains)
                    || ($item['type'] === 'local_pack' && $this->matchesSiteName($name, $names));
                $items[] = $item;
                if ($item['type'] === 'local_pack' && $item['is_ours'] && $item['rank_group'] > 0
                    && ($localPackPosition === null || $item['rank_group'] < $localPackPosition)) {
                    $localPackPosition = $item['rank_group'];
                }
                if ($item['type'] === 'knowledge_graph') {
                    $knowledgePanelOurs = $knowledgePanelOurs === true || $item['is_ours'];
                }
                if ($item['type'] !== 'organic') {
                    $features[] = $item['type'];
                } elseif ($item['is_ours'] && $item['rank_group'] > 0
                    && ($best === null || $item['rank_group'] < $best['rank_group'])) {
                    $best = $item;
                }
            }
            $features = array_values(array_unique($features));
            $hasAiOverview = in_array('ai_overview', $features, true);
            $citesUs = false;
            foreach ($serp->aiOverviewReferences as $reference) {
                if ($this->isOurs($reference['domain'], $domains)) {
                    $citesUs = true;
                    break;
                }
            }

            $snapshot = SerpSnapshot::create([
                'tracked_keyword_id' => $keyword->id,
                'serp_task_id' => $task->id,
                'checked_at' => $serp->checkedAt,
                'depth' => $task->depth,
                'provider_metadata' => $serp->providerMetadata,
                'serp_details' => $serp->details,
                'position' => $best['rank_group'] ?? null,
                'our_url' => $best['url'] ?? null,
                // Unranked (or no usable URL of ours) is not a wrong page: nothing to compare.
                'target_matched' => $keyword->target_url === null || $best === null || $best['url'] === null ? null
                    : $this->normalizeUrl($keyword->target_url) === $this->normalizeUrl($best['url']),
                'features' => $features,
                'has_ai_overview' => $hasAiOverview,
                'ai_overview_cites_us' => $hasAiOverview ? $citesUs : null,
                'local_pack_position' => $localPackPosition,
                'knowledge_panel_ours' => $knowledgePanelOurs,
            ]);
            $snapshot->results()->createMany($items);
            $task->update(['status' => SerpTask::STATUS_DONE, 'completed_at' => now(), 'error' => null]);

            // Results can arrive out of order; keep the latest observation on the keyword.
            if ($keyword->last_checked_at === null || $keyword->last_checked_at->lte($serp->checkedAt)) {
                $keyword->last_position = $snapshot->position;
                $keyword->last_checked_at = $serp->checkedAt;
            }
            if ($snapshot->position !== null && $snapshot->position <= 20
                && ($keyword->last_seen_top20_at === null || $keyword->last_seen_top20_at->lt($serp->checkedAt))) {
                $keyword->last_seen_top20_at = $serp->checkedAt;
            }
            $keyword->save();

            return $snapshot;
        });
    }

    /**
     * Cut provider text to the serp_results column sizes: an oversized title or URL must not
     * fail a paid result. The same URL limit fits serp_snapshots.our_url.
     *
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function fitColumns(array $item): array
    {
        foreach (['type' => 255, 'domain' => 255, 'url' => 2048, 'title' => 255] as $column => $length) {
            if (is_string($item[$column] ?? null)) {
                $item[$column] = mb_substr($item[$column], 0, $length);
            }
        }

        return $item;
    }

    private function normalizeDomain(?string $domain): string
    {
        return preg_replace('/^www\./', '', strtolower(trim($domain ?? ''))) ?? '';
    }

    /** @param list<string> $domains */
    private function isOurs(string $domain, array $domains): bool
    {
        $domain = $this->normalizeDomain($domain);
        foreach ($domains as $ours) {
            if ($ours !== '' && ($domain === $ours || str_ends_with($domain, '.'.$ours))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Business name and brand terms of the site SEO brief, as match keys. Keys shorter than
     * three characters are dropped: they would match too many places.
     *
     * @return list<string>
     */
    private function siteNames(Site $site): array
    {
        $brief = $site->seoBrief()->first();
        if ($brief === null) {
            return [];
        }
        $names = [];
        foreach ([$brief->business_name, ...($brief->brand_terms ?? [])] as $name) {
            if (is_string($name) && strlen($key = TrackedKeyword::matchKey($name)) >= 3) {
                $names[] = $key;
            }
        }

        return array_values(array_unique($names));
    }

    /** @param list<string> $names */
    private function matchesSiteName(?string $name, array $names): bool
    {
        if ($name === null || $names === []) {
            return false;
        }

        return TrackedKeyword::containsWholeKey(TrackedKeyword::matchKey($name), $names);
    }

    private function normalizeUrl(string $url): string
    {
        $parts = parse_url($url);
        if ($parts === false || empty($parts['host'])) {
            return $url;
        }

        return $this->normalizeDomain($parts['host'])
            .(isset($parts['port']) ? ':'.$parts['port'] : '')
            .rtrim($parts['path'] ?? '', '/')
            .(isset($parts['query']) ? '?'.$parts['query'] : '')
            .(isset($parts['fragment']) ? '#'.$parts['fragment'] : '');
    }
}
