<?php

namespace App\Services\Keywords;

use App\Models\PageRevenueDaily;
use App\Models\Site;
use App\Models\TrackedKeyword;
use App\Support\PagePath;

class KeywordRevenueAttributor
{
    public function attribute(Site $site): int
    {
        $keywords = TrackedKeyword::where('site_id', $site->id)->where('active', true)
            ->with('latestSnapshot')->get();

        // Nothing to attribute: a large site without keywords must not read all its pages.
        if ($keywords->isEmpty()) {
            return 0;
        }

        $pages = PageRevenueDaily::query()->where('site_id', $site->id)
            ->whereBetween('day', [now()->subDays(30)->toDateString(), now()->subDay()->toDateString()])
            ->select('page_path')->selectRaw('SUM(total_revenue + ad_revenue) AS revenue')
            // Plain rows: one Eloquent model per page exhausted the worker's memory.
            ->groupBy('page_path')->toBase()->get();
        $revenue = [];
        foreach ($pages as $page) {
            $path = PagePath::normalize($page->page_path);
            $revenue[$path] = ($revenue[$path] ?? 0) + (float) $page->revenue;
        }

        $updates = [];
        foreach ($keywords as $keyword) {
            $url = $keyword->target_url ?: $keyword->latestSnapshot?->our_url;
            // Shared page revenue is a priority signal for each keyword, not accounting.
            $amount = $url ? ($revenue[PagePath::normalize($url)] ?? 0) : null;
            $updates[] = array_replace($keyword->getAttributes(), [
                'monthly_revenue' => $amount === null ? null : number_format($amount, 2, '.', ''),
                'updated_at' => now(),
            ]);
        }
        foreach (array_chunk($updates, 500) as $chunk) {
            TrackedKeyword::upsert($chunk, ['id'], ['monthly_revenue', 'updated_at']);
        }

        return count($updates);
    }
}
