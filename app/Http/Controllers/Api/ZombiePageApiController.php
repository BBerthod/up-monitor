<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ListZombiePagesRequest;
use App\Models\Site;
use App\Services\ZombiePageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;

class ZombiePageApiController extends Controller
{
    private const CACHE_MINUTES = 10;

    public function __invoke(ListZombiePagesRequest $request, Site $site, ZombiePageService $service): JsonResponse
    {
        $result = $this->selection($site, $service);

        $page = $request->integer('page', 1);
        $perPage = $request->integer('per_page', 100);

        $rows = array_map(fn (string $url): array => [
            'url' => $url,
            'lastmod' => $result['lastmods'][$url] ?? null,
            // Zero by definition: one Google impression in the window and the
            // page would not be in this list. Bing likewise when it was checked.
            'impressions' => 0,
            'clicks' => 0,
            'bing_clicks' => 0,
            'bing_impressions' => 0,
            'from' => $result['from'],
            'to' => $result['to'],
        ], array_slice($result['urls'], ($page - 1) * $perPage, $perPage));

        $paginator = new LengthAwarePaginator($rows, count($result['urls']), $perPage, $page, [
            'path' => $request->url(),
            'query' => $request->query(),
        ]);

        return response()->json($paginator->toArray() + [
            'status' => $result['status'],
            'published_count' => $result['published_count'],
            'zombie_count' => $result['zombie_count'],
            'meets_insight_thresholds' => $result['meets_insight_thresholds'],
            'window_days' => $result['window_days'],
            // `bing` only when Up holds Bing per-page weeks for the site in the
            // window; empty when the site cannot be judged.
            'engines_checked' => $result['engines_checked'],
        ]);
    }

    /**
     * Selecting means downloading the site's sitemaps, so a successful result is
     * kept briefly: walking the pages then reads one consistent list. A failure
     * is not kept, so a retry sees the sitemap as soon as it is back.
     *
     * @return array<string, mixed>
     */
    private function selection(Site $site, ZombiePageService $service): array
    {
        $key = "zombie-pages:v4:{$site->id}";

        if (is_array($cached = Cache::get($key))) {
            return $cached;
        }

        $selection = $service->select($site);
        $urls = array_values(array_unique($selection['zombies']));
        sort($urls, SORT_STRING);

        $result = [
            'status' => $selection['status'],
            'urls' => $urls,
            'lastmods' => $selection['lastmods'] ?? [],
            'published_count' => count($selection['published']),
            // Counted as the insight counts it, so the two figures compare.
            'zombie_count' => count($selection['zombies']),
            'meets_insight_thresholds' => $service->meetsReportingFloors(
                count($selection['zombies']),
                count($selection['published']),
            ),
            'window_days' => $selection['window_days'],
            'engines_checked' => $selection['engines_checked'],
            'from' => now()->subDays($selection['window_days'])->toDateString(),
            'to' => now()->toDateString(),
        ];

        if ($selection['status'] === 'ok') {
            Cache::put($key, $result, now()->addMinutes(self::CACHE_MINUTES));
        }

        return $result;
    }
}
