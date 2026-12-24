<?php

namespace App\Services;

use App\Enums\KpiSource;
use App\Models\AdSensePageRevenueDaily;
use App\Models\KpiSnapshot;
use App\Models\Site;
use App\Support\CircuitBreaker;
use App\Support\PagePath;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use RuntimeException;

/**
 * Pulls real AdSense earnings per site and stores them as KPI snapshots.
 *
 * WHY THIS EXISTS
 * ───────────────
 * Until this service, no monetary figure entered Up at all. Every
 * "revenue at risk" signal was a proxy built from GSC clicks, which cannot
 * distinguish a page that earns well from one that earns nothing, and cannot
 * see a revenue collapse that leaves traffic untouched — the exact shape of the
 * consent-platform outage that cost this fleet months of personalised ads.
 *
 * WHAT IT READS
 * ─────────────
 * accounts.reports:generate on the AdSense Management API v2, filtered to one
 * domain, over the same 28-day window every other collector uses so the numbers
 * line up in the trends view.
 *
 * Four metrics, chosen because each answers a different question:
 *  - ESTIMATED_EARNINGS  — what the site made.
 *  - IMPRESSIONS         — how much inventory was actually served.
 *  - AD_REQUESTS         — how much was asked for. The gap between requests and
 *                          impressions is unfilled inventory: a site can look
 *                          healthy on earnings while quietly failing to fill.
 *  - IMPRESSIONS_RPM     — revenue per thousand impressions, the one number that
 *                          exposes a consent problem: RPM collapses while
 *                          traffic and impressions stay flat.
 *
 * QUOTAS
 * ──────
 * 100 requests/minute and 10,000/day per project. One request per site per day
 * against a fleet of a dozen sites is far inside that, so no throttling logic
 * is warranted here.
 *
 * AUTH
 * ────
 * Prefers the OAuth connection of the site's team (AdSenseOAuthService): the
 * Management API v2 does not accept service accounts. Without an active
 * connection it keeps the service-account JWT flow used for GSC and GA4, with
 * the adsense.readonly scope, so nothing changes for a team that never
 * connected.
 */
class AdSenseCollector
{
    private const API_BASE = 'https://adsense.googleapis.com/v2';

    private const SCOPE = 'https://www.googleapis.com/auth/adsense.readonly';

    /** Same 28-day window as the GSC/GA4/Bing collectors. */
    private const PERIOD_DAYS = 28;

    public function __construct(
        private readonly KpiCollector $kpiCollector,
        private readonly AdSenseOAuthService $oauth,
    ) {}

    /**
     * Collect AdSense metrics for one site and persist them as KpiSnapshots.
     *
     * @return int Number of snapshots written (0 when the site is not on
     *             AdSense, or credentials/API are unavailable).
     */
    public function collectForSite(Site $site): int
    {
        if (! $this->runsAdSense($site)) {
            return 0;
        }

        $accountId = $site->adsense_account_id
            ?: config('services.adsense.account_id');

        if (empty($accountId)) {
            Log::info('AdSenseCollector: no AdSense account configured', [
                'site_id' => $site->id,
            ]);

            return 0;
        }

        $token = $this->accessToken($site);

        if ($token === null) {
            return 0;
        }

        $domain = $site->adsense_domain ?: $site->resolvedPrimaryDomain();

        if ($domain === '') {
            return 0;
        }

        // Strip a leading www.: the DOMAIN_NAME dimension reports the bare host,
        // so filtering on "www.example.com" silently matches nothing and looks
        // exactly like a site that earned zero.
        $domain = preg_replace('/^www\./i', '', $domain);

        $endDate = now()->subDay();
        $startDate = now()->subDays(self::PERIOD_DAYS + 1);

        try {
            $response = Http::timeout(30)
                ->withToken($token)
                ->get(self::API_BASE."/accounts/{$accountId}/reports:generate", [
                    'startDate.year' => (int) $startDate->format('Y'),
                    'startDate.month' => (int) $startDate->format('n'),
                    'startDate.day' => (int) $startDate->format('j'),
                    'endDate.year' => (int) $endDate->format('Y'),
                    'endDate.month' => (int) $endDate->format('n'),
                    'endDate.day' => (int) $endDate->format('j'),
                    'metrics' => [
                        'ESTIMATED_EARNINGS',
                        'IMPRESSIONS',
                        'AD_REQUESTS',
                        'IMPRESSIONS_RPM',
                    ],
                    'dimensions' => ['DOMAIN_NAME'],
                    'filters' => ["DOMAIN_NAME=={$domain}"],
                ]);

            if (! $response->successful()) {
                Log::warning('AdSenseCollector: API error', [
                    'site_id' => $site->id,
                    'status' => $response->status(),
                    'body' => $response->body(),
                ]);

                return 0;
            }

            $metrics = $this->extractMetrics($response->json());
        } catch (\Throwable $e) {
            Log::warning('AdSenseCollector: collection failed', [
                'site_id' => $site->id,
                'error' => $e->getMessage(),
            ]);

            return 0;
        }

        if ($metrics === []) {
            // A site that served nothing returns no rows. That is a real and
            // interesting state, so record explicit zeroes rather than silence:
            // "no data" and "earned nothing" must not look the same downstream.
            $metrics = [
                'earnings_28d' => 0.0,
                'ad_impressions_28d' => 0.0,
                'ad_requests_28d' => 0.0,
                'rpm_28d' => 0.0,
            ];
        }

        // Fill rate is derived rather than requested: it is the ratio the API
        // does not return directly, and the one that exposes empty inventory.
        if (($metrics['ad_requests_28d'] ?? 0.0) > 0) {
            $metrics['ad_fill_rate_28d'] = round(
                $metrics['ad_impressions_28d'] / $metrics['ad_requests_28d'] * 100,
                2,
            );
        }

        $capturedAt = now();
        $written = 0;

        foreach ($metrics as $metric => $value) {
            KpiSnapshot::create([
                'site' => $site->primary_domain,
                'site_id' => $site->id,
                'source' => KpiSource::ADSENSE->value,
                'metric' => $metric,
                'value' => $value,
                'period_days' => self::PERIOD_DAYS,
                'captured_at' => $capturedAt,
                'meta' => ['domain' => $domain],
            ]);

            $written++;
        }

        Log::info('AdSenseCollector: persisted snapshots', [
            'site_id' => $site->id,
            'domain' => $domain,
            'metrics' => $written,
            'earnings' => $metrics['earnings_28d'] ?? null,
        ]);

        return $written;
    }

    public function collectPageRevenue(Site $site, CarbonInterface $from, CarbonInterface $to): ?int
    {
        if (! $this->runsAdSense($site)) {
            return 0;
        }

        $from = CarbonImmutable::instance($from)->startOfDay();
        $to = CarbonImmutable::instance($to)->startOfDay();
        $this->validatePageWindow($from, $to);
        $written = 0;
        for ($start = $from; $start->lte($to); $start = $end->addDay()) {
            $end = $start->addDays(6)->min($to);
            $rows = $this->pageRevenueReport($site, $start, $end);
            if ($rows === null) {
                return null;
            }
            $written += $this->persistPageRevenue($site, $start, $end, $rows);
        }

        return $written;
    }

    private function persistPageRevenue(Site $site, CarbonImmutable $from, CarbonImmutable $to, array $rows): int
    {
        // Multiple canonical URLs and query strings can resolve to the same path.
        $grouped = [];
        foreach ($rows as $row) {
            $key = $row['day'].'|'.$row['page_path'];
            if (! isset($grouped[$key])) {
                $grouped[$key] = [
                    'site_id' => $site->id, 'day' => $row['day'], 'page_path' => $row['page_path'],
                    'path_hash' => hash('sha256', $row['page_path']), 'estimated_earnings' => 0,
                    'currency' => $row['currency'], 'created_at' => now(), 'updated_at' => now(),
                ];
            }
            $grouped[$key]['estimated_earnings'] += (float) $row['earnings'];
        }
        DB::transaction(function () use ($site, $from, $to, $grouped): void {
            foreach (array_chunk(array_values($grouped), 500) as $chunk) {
                AdSensePageRevenueDaily::upsert($chunk, ['site_id', 'day', 'path_hash'], [
                    'page_path', 'estimated_earnings', 'currency', 'updated_at',
                ]);
            }
            for ($day = $from; $day->lte($to); $day = $day->addDay()) {
                $hashes = array_column(array_filter($grouped, fn ($row) => $row['day'] === $day->toDateString()), 'path_hash');
                AdSensePageRevenueDaily::where('site_id', $site->id)->whereDate('day', $day->toDateString())
                    ->whereNotIn('path_hash', $hashes)->delete();
            }
        });

        return count($grouped);
    }

    /**
     * Read eligible page earnings without writing them. Null means unavailable;
     * an empty array means a successful report with no eligible pages.
     * PAGE_URL is available only for the last 30 days, unlike domain reports.
     *
     * @return list<array{day: string, page_path: string, earnings: string, currency: ?string}>|null
     */
    public function pageRevenueReport(Site $site, CarbonInterface $from, CarbonInterface $to): ?array
    {
        $from = CarbonImmutable::instance($from)->startOfDay();
        $to = CarbonImmutable::instance($to)->startOfDay();
        $this->validatePageWindow($from, $to);

        $accountId = $site->adsense_account_id ?: config('services.adsense.account_id');
        // Template entries such as "{locale}.example.com" are not real hosts.
        $declared = array_filter($site->domains ?? [], fn ($domain) => is_string($domain) && ! str_contains($domain, '{'));
        $hosts = array_values(array_unique(array_filter(array_map(fn ($host) => $this->pageHost($host), [
            $site->resolvedPrimaryDomain(), ...$declared,
        ]))));
        $circuit = 'adsense-page:'.$accountId;
        if (! $this->runsAdSense($site) || empty($accountId) || $hosts === [] || CircuitBreaker::isOpen($circuit)) {
            return null;
        }

        try {
            $token = $this->accessToken($site);
            if ($token === null) {
                return null;
            }
            // Repeated query parameters must be encoded without PHP array indexes.
            $query = http_build_query([
                'dateRange' => 'CUSTOM',
                'reportingTimeZone' => 'ACCOUNT_TIME_ZONE',
                'startDate.year' => $from->year, 'startDate.month' => $from->month, 'startDate.day' => $from->day,
                'endDate.year' => $to->year, 'endDate.month' => $to->month, 'endDate.day' => $to->day,
                'limit' => 100000,
            ]);
            $query .= '&dimensions=DATE&dimensions=PAGE_URL&metrics=ESTIMATED_EARNINGS';
            // Filter server-side so each site does not download the whole account
            // report. A comma inside one filter is an OR; DOMAIN_NAME is the
            // serving host, sent with and without www. The exact PAGE_URL host
            // check below stays as a second barrier.
            $query .= '&filters='.rawurlencode(implode(',', array_map(
                fn (string $host) => "DOMAIN_NAME=={$host},DOMAIN_NAME==www.{$host}",
                $hosts,
            )));
            $response = Http::timeout(30)->withToken($token)
                ->get(self::API_BASE."/accounts/{$accountId}/reports:generate?".$query)->throw();
            $json = $response->json();
            $headers = array_column($json['headers'] ?? [], 'name');
            foreach (['DATE', 'PAGE_URL', 'ESTIMATED_EARNINGS'] as $required) {
                if (! in_array($required, $headers, true)) {
                    throw new RuntimeException('AdSense page report is missing required headers.');
                }
            }
            $reportRows = $json['rows'] ?? [];
            if ((int) ($json['totalMatchedRows'] ?? count($reportRows)) > count($reportRows)) {
                throw new RuntimeException('AdSense page report was truncated.');
            }
            $currency = $json['headers'][array_search('ESTIMATED_EARNINGS', $headers, true)]['currencyCode'] ?? null;
            $rows = [];
            foreach ($reportRows as $row) {
                $cells = [];
                foreach ($headers as $index => $header) {
                    $cells[$header] = $row['cells'][$index]['value'] ?? null;
                }
                $url = $cells['PAGE_URL'];
                if (! is_string($url) || $url === '') {
                    continue;
                }
                $host = $this->pageHost($url);
                if (! in_array($host, $hosts, true)) {
                    continue;
                }
                $cells['ESTIMATED_EARNINGS'] ??= '0';
                $day = $cells['DATE'];
                if (! is_string($day) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) || $day < $from->toDateString() || $day > $to->toDateString() || ! is_numeric($cells['ESTIMATED_EARNINGS'])) {
                    throw new RuntimeException('Invalid AdSense page report date or earnings.');
                }
                $path = PagePath::normalize($url);
                if (mb_strlen($path) > 1024) {
                    continue;
                }
                $rows[] = ['day' => $day, 'page_path' => $path, 'earnings' => $cells['ESTIMATED_EARNINGS'], 'currency' => $currency];
            }
            if ($reportRows !== [] && $rows === []) {
                Log::warning('AdSenseCollector: all page report rows were ignored', ['site_id' => $site->id]);

                return null;
            }
            CircuitBreaker::recordSuccess($circuit);

            return $rows;
        } catch (\Throwable $e) {
            if ($e instanceof ConnectionException || ($e instanceof RequestException && ($e->response->serverError() || $e->response->status() === 429))) {
                CircuitBreaker::recordFailure($circuit);
            }
            Log::warning('AdSenseCollector: page report failed', ['site_id' => $site->id, 'error' => $e->getMessage()]);

            return null;
        }
    }

    private function validatePageWindow(CarbonImmutable $from, CarbonImmutable $to): void
    {
        if ($from->lt(CarbonImmutable::today()->subDays(30)) || $to->gte(CarbonImmutable::today()) || $from->gt($to)) {
            throw new InvalidArgumentException('AdSense PAGE_URL requires completed days within the last 30 days.');
        }
    }

    private function pageHost(mixed $url): string
    {
        if (! is_string($url) || $url === '') {
            return '';
        }

        $host = parse_url(str_contains($url, '://') ? $url : 'https://'.$url, PHP_URL_HOST);

        return strtolower(preg_replace('/^www\./i', '', (string) $host));
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Private helpers
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * The team's OAuth token when it has an active connection, otherwise the
     * service-account token.
     */
    private function accessToken(Site $site): ?string
    {
        return $this->oauth->accessTokenForTeam($site->team_id)
            ?? $this->kpiCollector->googleAccessTokenFor([self::SCOPE]);
    }

    /**
     * True when this site declares AdSense among its ad networks.
     */
    private function runsAdSense(Site $site): bool
    {
        $networks = $site->ad_networks;

        if (! is_array($networks)) {
            return false;
        }

        foreach ($networks as $network) {
            if (str_contains(strtolower((string) $network), 'adsense')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Map an AdSense report response onto metric names.
     *
     * The API returns headers and rows separately, with every cell as a string,
     * so values are matched by header position rather than assumed order.
     *
     * @param  array<string, mixed>|null  $json
     * @return array<string, float>
     */
    private function extractMetrics(?array $json): array
    {
        $rows = $json['rows'] ?? [];

        if ($rows === []) {
            return [];
        }

        $headers = array_map(
            static fn (array $header): string => $header['name'] ?? '',
            $json['headers'] ?? [],
        );

        $cells = $rows[0]['cells'] ?? [];

        $map = [
            'ESTIMATED_EARNINGS' => 'earnings_28d',
            'IMPRESSIONS' => 'ad_impressions_28d',
            'AD_REQUESTS' => 'ad_requests_28d',
            'IMPRESSIONS_RPM' => 'rpm_28d',
        ];

        $metrics = [];

        foreach ($headers as $index => $header) {
            if (! isset($map[$header])) {
                continue;
            }

            $value = $cells[$index]['value'] ?? '0';
            $metrics[$map[$header]] = round((float) $value, 4);
        }

        return $metrics;
    }
}
