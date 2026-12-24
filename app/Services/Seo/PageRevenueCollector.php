<?php

namespace App\Services\Seo;

use App\Models\PageRevenueDaily;
use App\Models\Site;
use App\Support\PagePath;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class PageRevenueCollector
{
    public function __construct(private readonly Ga4ReportClient $reports) {}

    public function collect(Site $site, CarbonInterface $from, CarbonInterface $to): int
    {
        if (empty($site->ga4_property)) {
            return 0;
        }

        $written = 0;
        $withAds = true;
        $end = CarbonImmutable::instance($to)->startOfDay();
        for ($day = CarbonImmutable::instance($from)->startOfDay(); $day->lte($end); $day = $day->addDay()) {
            $body = [
                'dateRanges' => [['startDate' => $day->toDateString(), 'endDate' => $day->toDateString()]],
                'dimensions' => [['name' => 'date'], ['name' => 'landingPage']],
                'metrics' => [['name' => 'sessions'], ['name' => 'keyEvents'], ['name' => 'totalRevenue']],
                'metricFilter' => ['filter' => ['fieldName' => 'sessions', 'numericFilter' => [
                    'operation' => 'GREATER_THAN', 'value' => ['int64Value' => '0'],
                ]]],
                'orderBys' => [['metric' => ['metricName' => 'sessions'], 'desc' => true], ['dimension' => ['dimensionName' => 'landingPage']]],
            ];
            if ($withAds) {
                $body['metrics'][] = ['name' => 'totalAdRevenue'];
            }
            try {
                $report = $this->reports->report($site, $body, 5000);
            } catch (RequestException $e) {
                // Only an unsupported ad metric permits retrying without it.
                if (! $withAds || $e->response->status() !== 400 || ! str_contains($e->response->body(), 'totalAdRevenue')) {
                    throw $e;
                }
                $withAds = false;
                array_pop($body['metrics']);
                $report = $this->reports->report($site, $body, 5000);
            }
            if ($report === null) {
                return $written;
            }

            $currency = $report['metadata']['currencyCode'] ?? null;
            $rows = [];
            foreach ($report['rows'] as $row) {
                if (($row['dimensionValues'][0]['value'] ?? null) !== $day->format('Ymd')) {
                    throw new RuntimeException('GA4 date outside the requested range.');
                }
                $sessions = max(0, (int) round((float) ($row['metricValues'][0]['value'] ?? 0)));
                if ($sessions === 0) {
                    continue;
                }
                $raw = (string) ($row['dimensionValues'][1]['value'] ?? '');
                if ($raw === '') {
                    continue;
                }
                $path = PagePath::normalize($raw);
                if (mb_strlen($path) > 1024) {
                    continue;
                }
                $keyEvents = max(0, (int) round((float) ($row['metricValues'][1]['value'] ?? 0)));
                $totalRevenue = (float) ($row['metricValues'][2]['value'] ?? 0);
                $adRevenue = $withAds ? (float) ($row['metricValues'][3]['value'] ?? 0) : 0.0;
                // "/a" and "/a/" become one path: their totals add up.
                if (isset($rows[$path])) {
                    $rows[$path]['sessions'] += $sessions;
                    $rows[$path]['key_events'] += $keyEvents;
                    $rows[$path]['total_revenue'] += $totalRevenue;
                    $rows[$path]['ad_revenue'] += $adRevenue;

                    continue;
                }
                $rows[$path] = [
                    'site_id' => $site->id, 'day' => $day->toDateString(),
                    'page_path' => $path, 'path_hash' => hash('sha256', $path),
                    'sessions' => $sessions,
                    'key_events' => $keyEvents,
                    'total_revenue' => $totalRevenue,
                    'ad_revenue' => $adRevenue,
                    'currency' => is_string($currency) && preg_match('/^[A-Z]{3}$/', $currency) ? $currency : null,
                    'created_at' => now(), 'updated_at' => now(),
                ];
            }
            $rows = array_values(array_map(fn (array $row): array => array_replace($row, [
                'total_revenue' => number_format($row['total_revenue'], 6, '.', ''),
                'ad_revenue' => number_format($row['ad_revenue'], 6, '.', ''),
            ]), $rows));

            DB::transaction(function () use ($site, $day, $rows): void {
                // Remove pages omitted by a revised report, including those outside its new top 5000.
                PageRevenueDaily::where('site_id', $site->id)->whereDate('day', $day->toDateString())
                    ->whereNotIn('path_hash', array_column($rows, 'path_hash'))->delete();
                foreach (array_chunk($rows, 500) as $chunk) {
                    PageRevenueDaily::upsert($chunk, ['site_id', 'day', 'path_hash'], [
                        'page_path', 'sessions', 'key_events', 'total_revenue', 'ad_revenue', 'currency', 'updated_at',
                    ]);
                }
            });
            $written += count($rows);
        }

        return $written;
    }
}
