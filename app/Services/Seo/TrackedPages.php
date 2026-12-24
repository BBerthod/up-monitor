<?php

namespace App\Services\Seo;

use App\Models\SerpSnapshot;
use App\Models\Site;
use Illuminate\Support\Collection;

class TrackedPages
{
    /** @return Collection<int, string> */
    public function forSite(Site $site, ?string $tier = null): Collection
    {
        $keywords = $site->trackedKeywords()->where('active', true)->where('tier', '!=', 'paused')
            ->when($tier !== null, fn ($query) => $query->where('tier', $tier));
        $targets = (clone $keywords)->whereNotNull('target_url')->distinct()->pluck('target_url');
        $dailyIds = (clone $keywords)->where('tier', 'daily')->select('id');
        // Select the latest snapshot before filtering null URLs; never revive an older result.
        $snapshots = SerpSnapshot::query()->whereIn('tracked_keyword_id', $dailyIds)
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')->from('serp_snapshots as newer')
                    ->whereColumn('newer.tracked_keyword_id', 'serp_snapshots.tracked_keyword_id')
                    ->where(function ($query): void {
                        $query->whereColumn('newer.checked_at', '>', 'serp_snapshots.checked_at')
                            ->orWhere(fn ($query) => $query->whereColumn('newer.checked_at', 'serp_snapshots.checked_at')
                                ->whereColumn('newer.id', '>', 'serp_snapshots.id'));
                    });
            })->whereNotNull('our_url')->pluck('our_url');

        return $targets->concat($snapshots)->map(fn (string $url): ?string => self::normalize($url))
            ->filter()->unique()->sort()->values();
    }

    public static function normalize(string $url): ?string
    {
        $parts = parse_url(trim($url));
        if ($parts === false || empty($parts['host']) || ! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)) {
            return null;
        }

        $port = isset($parts['port']) ? ':'.$parts['port'] : '';

        return 'https://'.strtolower($parts['host']).$port.($parts['path'] ?? '/')
            .(isset($parts['query']) ? '?'.$parts['query'] : '');
    }
}
