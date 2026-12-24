<?php

namespace App\Services\Seo;

use App\Models\AdSensePageRevenueDaily;
use App\Models\PageRevenueDaily;
use App\Models\Site;
use App\Support\PagePath;
use Carbon\CarbonInterface;

/**
 * GA4 and AdSense revenue per landing page over a window.
 *
 * The two sources are joined in PHP on PagePath::normalize(), the same
 * function the collectors apply when storing: rows stored before the
 * normalization existed ("/charades/" from AdSense, "/charades" from GA4)
 * still meet on one key, without rewriting history.
 */
class PageRevenueReport
{
    /**
     * @return list<array{page_path: string, sessions: int, key_events: int, total_revenue: float, ad_revenue: float, currency: ?string, adsense_revenue: ?float, adsense_currency: ?string}>
     */
    public function rows(Site $site, CarbonInterface $from, CarbonInterface $to): array
    {
        $window = [$from->toDateString(), $to->toDateString()];
        $pages = [];

        $ga4 = PageRevenueDaily::query()->where('site_id', $site->id)->whereBetween('day', $window)
            ->select('page_path', 'currency')
            ->selectRaw('SUM(sessions) AS sessions, SUM(key_events) AS key_events, SUM(total_revenue) AS total_revenue, SUM(ad_revenue) AS ad_revenue')
            ->groupBy('page_path', 'currency')->toBase()->get();
        foreach ($ga4 as $row) {
            $page = &$this->page($pages, $row->page_path);
            $page['sessions'] += (int) $row->sessions;
            $page['key_events'] += (int) $row->key_events;
            $page['total_revenue'] += (float) $row->total_revenue;
            $page['ad_revenue'] += (float) $row->ad_revenue;
            if ($row->currency !== null) {
                $page['currencies'][$row->currency] = true;
            }
            unset($page);
        }

        $adsense = AdSensePageRevenueDaily::query()->where('site_id', $site->id)->whereBetween('day', $window)
            ->select('page_path', 'currency')->selectRaw('SUM(estimated_earnings) AS earnings')
            ->groupBy('page_path', 'currency')->toBase()->get();
        foreach ($adsense as $row) {
            $page = &$this->page($pages, $row->page_path);
            $page['adsense_revenue'] = ($page['adsense_revenue'] ?? 0.0) + (float) $row->earnings;
            if ($row->currency !== null) {
                $page['adsense_currencies'][$row->currency] = true;
            }
            unset($page);
        }

        $rows = array_map(fn (array $page): array => [
            'page_path' => $page['page_path'],
            'sessions' => $page['sessions'],
            'key_events' => $page['key_events'],
            'total_revenue' => $page['total_revenue'],
            'ad_revenue' => $page['ad_revenue'],
            'currency' => $this->singleCurrency($page['currencies']),
            'adsense_revenue' => $page['adsense_revenue'],
            'adsense_currency' => $this->singleCurrency($page['adsense_currencies']),
        ], array_values($pages));

        // Revenue first, whichever source reports it: the larger of GA4 revenue
        // and AdSense earnings, never their sum (a linked AdSense account also
        // feeds GA4 ad revenue). An AdSense-only page ranks among paying pages
        // instead of after every page GA4 credits with a cent.
        usort($rows, fn (array $a, array $b): int => $this->rank($b) <=> $this->rank($a)
            ?: $b['sessions'] <=> $a['sessions']
            ?: strcmp($a['page_path'], $b['page_path']));

        return $rows;
    }

    /** @param array<string, mixed> $row */
    private function rank(array $row): float
    {
        return max($row['total_revenue'] + $row['ad_revenue'], $row['adsense_revenue'] ?? 0.0);
    }

    /** @param array<string, array<string, mixed>> $pages */
    private function &page(array &$pages, string $rawPath): array
    {
        $path = PagePath::normalize($rawPath);
        $pages[$path] ??= [
            'page_path' => $path, 'sessions' => 0, 'key_events' => 0, 'total_revenue' => 0.0, 'ad_revenue' => 0.0,
            'currencies' => [], 'adsense_revenue' => null, 'adsense_currencies' => [],
        ];

        return $pages[$path];
    }

    /**
     * The currency when every known one agrees; null when none is known or
     * they differ (amounts are never converted).
     *
     * @param  array<string, true>  $currencies
     */
    private function singleCurrency(array $currencies): ?string
    {
        return count($currencies) === 1 ? (string) array_key_first($currencies) : null;
    }
}
