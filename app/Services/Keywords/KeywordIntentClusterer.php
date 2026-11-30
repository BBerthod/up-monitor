<?php

namespace App\Services\Keywords;

use App\Models\Site;
use App\Models\TrackedKeyword;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * Groups a site's checked keywords that share an intent, without writing anything.
 * A group is built around a pivot only: two keywords linked through a third stay apart.
 */
class KeywordIntentClusterer
{
    private const STOP_WORDS = [
        'de', 'du', 'des', 'la', 'le', 'les', 'a', 'à', 'avec', 'et', 'pour', 'en', 'un', 'une',
        'the', 'of', 'for', 'with', 'and', 'to',
    ];

    private const MIN_SIGNATURE_URLS = 3;

    /**
     * Groups with at least one member, pivots in representative order.
     *
     * @return list<array{market: string, pivot: TrackedKeyword, members: list<array{keyword: TrackedKeyword, reason: 'lexical'|'serp', shared: int}>}>
     */
    public function clusters(Site $site): array
    {
        $minShared = (int) config('monitoring.keyword_serp.cluster_min_shared_urls', 3);
        $hasTierLock = Schema::hasColumn('tracked_keywords', 'tier_locked');
        $keywords = $site->trackedKeywords()->where('active', true)->where('tier', '!=', 'paused')
            ->with(['latestSnapshot.results' => fn ($query) => $query->where('type', 'organic')->where('rank_group', '<=', 10)])
            ->get();

        $clusters = [];
        foreach ($keywords->groupBy('market')->sortKeys() as $market => $group) {
            $sorted = $this->sortByRepresentative($group, $hasTierLock);
            $lexical = $sorted->map(fn (TrackedKeyword $k): ?string => $this->lexicalKey($k->keyword))->all();
            $signatures = $sorted->map(fn (TrackedKeyword $k): ?array => $this->signature($k))->all();
            $placed = [];

            foreach ($sorted as $i => $pivot) {
                if (isset($placed[$i])) {
                    continue;
                }

                $members = [];
                foreach ($sorted as $j => $candidate) {
                    if ($j <= $i || isset($placed[$j])) {
                        continue;
                    }

                    $shared = $signatures[$i] !== null && $signatures[$j] !== null
                        ? count(array_intersect_key($signatures[$i], $signatures[$j])) : 0;
                    $reason = match (true) {
                        $lexical[$i] !== null && $lexical[$i] === $lexical[$j] => 'lexical',
                        $signatures[$i] !== null && $signatures[$j] !== null && $shared >= $minShared => 'serp',
                        default => null,
                    };
                    if ($reason === null) {
                        continue;
                    }

                    $placed[$j] = true;
                    $members[] = ['keyword' => $candidate, 'reason' => $reason, 'shared' => $shared];
                }

                if ($members !== []) {
                    $clusters[] = ['market' => (string) $market, 'pivot' => $pivot, 'members' => $members];
                }
            }
        }

        return $clusters;
    }

    /**
     * @param  Collection<int, TrackedKeyword>  $keywords
     * @return Collection<int, TrackedKeyword>
     */
    private function sortByRepresentative(Collection $keywords, bool $hasTierLock): Collection
    {
        $rank = fn (TrackedKeyword $k): array => [
            (int) ! $k->is_target,
            $hasTierLock ? (int) ! $k->tier_locked : 0,
            (int) ($k->source === 'gsc'),
            -(float) ($k->monthly_revenue ?? 0),
            -(int) $k->gsc_impressions_28d,
            $k->id,
        ];

        return $keywords->sort(fn (TrackedKeyword $a, TrackedKeyword $b): int => $rank($a) <=> $rank($b))->values();
    }

    /** Sorted set of meaningful words, plurals folded; null when no word is left. */
    private function lexicalKey(string $keyword): ?string
    {
        $words = [];
        foreach (explode(' ', TrackedKeyword::matchKey($keyword)) as $word) {
            if (in_array($word, self::STOP_WORDS, true)) {
                continue;
            }

            $word = preg_replace('/[sx]$/', '', $word) ?? $word;
            if ($word !== '') {
                $words[$word] = true;
            }
        }

        if ($words === []) {
            return null;
        }

        ksort($words);

        return implode(' ', array_keys($words));
    }

    /** @return array<string, true>|null Normalized organic top-10 URLs of the latest snapshot. */
    private function signature(TrackedKeyword $keyword): ?array
    {
        $urls = [];
        foreach ($keyword->latestSnapshot?->results ?? [] as $result) {
            $url = $this->normalizeUrl((string) $result->url);
            if ($url !== null) {
                $urls[$url] = true;
            }
        }

        return count($urls) >= self::MIN_SIGNATURE_URLS ? $urls : null;
    }

    private function normalizeUrl(string $url): ?string
    {
        $host = parse_url(trim($url), PHP_URL_HOST);
        if (! is_string($host) || $host === '') {
            return null;
        }

        $host = mb_strtolower($host, 'UTF-8');
        $host = str_starts_with($host, 'www.') ? substr($host, 4) : $host;
        if ($host === 'google.com') {
            return null;
        }

        $path = parse_url(trim($url), PHP_URL_PATH);

        return $host.rtrim(is_string($path) ? $path : '', '/');
    }
}
