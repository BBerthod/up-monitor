<?php

namespace App\Services;

use App\Enums\InsightSeverity;
use App\Enums\InsightType;
use App\Models\Insight;
use App\Models\Site;
use App\Support\CircuitBreaker;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Checks domain registration expiry via RDAP and persists DOMAIN_EXPIRY insights.
 *
 * RDAP PROTOCOL
 * ─────────────
 * GET {authoritative base URL}domain/{domain}
 * The authoritative server is looked up in the IANA bootstrap file
 * (https://data.iana.org/rdap/dns.json, RFC 9224), cached one day as a TLD → base URL
 * table. rdap.org (https://rdap.org/domain/{domain}) is only the fallback, used when
 * the bootstrap cannot be read or does not list the TLD: it rate-limits (429) bursts
 * of lookups, which the daily job used to trigger. Laravel's Http client follows
 * redirects transparently.
 *
 * The JSON response contains an "events" array. We look for the entry whose
 * "eventAction" is "expiration" and parse "eventDate" (ISO 8601).
 *
 * NOT ALL TLDs EXPOSE EXPIRY
 * ──────────────────────────
 * Some registries (notably AFNIC for .fr, some ccTLD operators) either omit the
 * expiration event entirely or return a non-standard date format. When the
 * expiration event is absent, checkDomain() returns null and the site's
 * domain_expires_at is left as-is (domain_expiry_checked_at is still updated
 * so we do not re-probe too soon).
 *
 * DOMAIN EXTRACTION
 * ─────────────────
 * We extract the registrable domain from primary_domain by stripping a leading
 * "www." prefix. More complex subdomains (e.g. fr.example.com → example.com) are
 * NOT handled: we assume Radiank sites use flat domains (wexample.fr, jokes.com).
 * A proper Public Suffix List implementation would be needed for arbitrary subdomain
 * depths — out of scope here.
 *
 * IDEMPOTENCE
 * ───────────
 * One open DOMAIN_EXPIRY insight per site, keyed by its threshold (warning_30d,
 * critical_7d, expired): within a threshold it is updated in place and keeps
 * notified_at, so a deadline is alerted once per threshold, not every day.
 *
 * CIRCUIT BREAKER
 * ───────────────
 * The RDAP servers are external dependencies. We wrap each call with CircuitBreaker
 * (key "rdap_{domain}") so a failing TLD endpoint does not hammer the service.
 */
class DomainExpiryService
{
    private const BOOTSTRAP_URL = 'https://data.iana.org/rdap/dns.json';

    private const BOOTSTRAP_CACHE_KEY = 'rdap:bootstrap:dns';

    private const BOOTSTRAP_TTL_SECONDS = 86400;

    /** @var array<string, string>|null TLD → RDAP base URL, memoised per instance. */
    private ?array $bootstrapMap = null;

    public function __construct(
        private readonly InsightFindingSynchronizer $synchronizer = new InsightFindingSynchronizer,
    ) {}

    /**
     * Look up the expiration date for a registrable domain via RDAP.
     *
     * Returns a Carbon instance (UTC) when the expiration event is present in the
     * RDAP response, or null when:
     *   - the circuit breaker is open for this domain
     *   - the HTTP request fails or times out
     *   - the registry does not include an expiration event
     *   - the date string cannot be parsed
     */
    public function checkDomain(string $domain): ?Carbon
    {
        $cbKey = "rdap_{$domain}";

        if (CircuitBreaker::isOpen($cbKey)) {
            Log::warning('DomainExpiryService: circuit open, skipping RDAP lookup', [
                'domain' => $domain,
            ]);

            return null;
        }

        try {
            $response = Http::timeout(10)
                ->get($this->rdapUrlFor($domain));

            if (! $response->successful()) {
                Log::warning('DomainExpiryService: RDAP non-2xx response', [
                    'domain' => $domain,
                    'status' => $response->status(),
                ]);

                CircuitBreaker::recordFailure($cbKey);

                return null;
            }

            CircuitBreaker::recordSuccess($cbKey);

            $data = $response->json();
            $events = $data['events'] ?? [];

            foreach ($events as $event) {
                if (($event['eventAction'] ?? '') === 'expiration') {
                    $dateStr = $event['eventDate'] ?? null;

                    if ($dateStr === null) {
                        return null;
                    }

                    return Carbon::parse($dateStr)->utc();
                }
            }

            // Registry responded successfully but did not include an expiration
            // event — this is normal for certain TLDs (e.g. .fr via AFNIC).
            Log::info('DomainExpiryService: no expiration event in RDAP response', [
                'domain' => $domain,
            ]);

            return null;
        } catch (\Throwable $e) {
            Log::warning('DomainExpiryService: RDAP request failed', [
                'domain' => $domain,
                'error' => $e->getMessage(),
            ]);

            CircuitBreaker::recordFailure($cbKey);

            return null;
        }
    }

    /**
     * Run expiry detection for a single site.
     *
     * Steps:
     *   1. Extract the registrable domain from primary_domain.
     *   2. Query RDAP for the expiry date and persist it on the site.
     *   3. Auto-renewed site (domain_auto_renew): never create an insight, delete the
     *      unacknowledged ones (also when RDAP failed), and stop there.
     *   4. Calculate days remaining (negative = already expired).
     *   5. Create or clear DOMAIN_EXPIRY insights based on thresholds.
     *
     * Thresholds:
     *   - ≤ 7 days OR already expired  → CRITICAL
     *   - ≤ 30 days                    → WARNING
     *   - > 30 days (healthy)          → delete any prior unacknowledged insight
     *
     * Returns 1 when an insight reflects the deadline, 0 otherwise.
     */
    public function detectForSite(Site $site): int
    {
        $domain = $this->extractRegistrableDomain($site->primary_domain ?? '');

        if ($domain === '') {
            Log::warning('DomainExpiryService: cannot extract domain from site', [
                'site_id' => $site->id,
                'primary_domain' => $site->primary_domain,
            ]);

            return 0;
        }

        $expiresAt = $this->checkDomain($domain);

        // Always stamp the check time so the scheduler knows this site was visited,
        // even when the RDAP lookup returned null.
        $site->domain_expiry_checked_at = now();

        if ($expiresAt !== null) {
            $site->domain_expires_at = $expiresAt;
        }

        $site->save();

        // Registrar auto-renews this domain: never raise an alert, whatever the RDAP
        // date says (the registry may show a past or same-day expiry for hours before
        // the renewal lands), and drop any stale unacknowledged insight — even when the
        // RDAP lookup failed or returned no date. Acknowledged insights are untouched.
        if ($site->domain_auto_renew) {
            Insight::withoutGlobalScopes()
                ->where('site_id', $site->id)
                ->where('type', InsightType::DOMAIN_EXPIRY->value)
                ->whereNull('acknowledged_at')
                ->delete();

            return 0;
        }

        // No expiry data available from RDAP — cannot make an insight decision.
        if ($expiresAt === null) {
            return 0;
        }

        // Use startOfDay() on both sides to get a clean integer day count.
        // Carbon::diffInDays() returns an unsigned integer, so we derive the sign
        // manually: negative means the expiry is in the past (already expired).
        $today = now()->startOfDay();
        $expiryDay = $expiresAt->copy()->startOfDay();
        $daysRemaining = $today->lte($expiryDay)
            ? (int) $today->diffInDays($expiryDay)
            : -(int) $expiryDay->diffInDays($today);

        $severity = $this->resolveSeverity($daysRemaining);

        if ($severity === null) {
            // Domain is healthy (> 30 days away) — remove any stale insight.
            Insight::withoutGlobalScopes()
                ->where('site_id', $site->id)
                ->where('type', InsightType::DOMAIN_EXPIRY->value)
                ->whereNull('acknowledged_at')
                ->delete();

            return 0;
        }

        // On the day itself the domain is only expired once the instant has passed.
        $expired = $expiresAt->isPast();
        $threshold = match (true) {
            $expired => 'expired',
            $daysRemaining <= 7 => 'critical_7d',
            default => 'warning_30d',
        };
        $title = match (true) {
            $expired => "Domain {$domain} has EXPIRED",
            $daysRemaining === 0 => "Domain {$domain} expires today",
            default => "Domain {$domain} expires in {$daysRemaining} day".($daysRemaining === 1 ? '' : 's'),
        };

        // impact_score rises as the deadline approaches:
        //   - 100 days out  → ~70
        //   - 30 days out   → ~91
        //   - 7 days out    → ~97.9
        //   - 0 (expired)   → 100
        // Formula: min(100, max(0, 100 - days_remaining * 0.3))
        $impactScore = min(100, max(0, 100 - max($daysRemaining, 0) * 0.3));

        $open = Insight::openUnacknowledgedOfType(InsightType::DOMAIN_EXPIRY, fn ($query) => $query->where('site_id', $site->id))
            ->oldest('detected_at');

        $attributes = [
            'team_id' => $site->team_id,
            'site' => $domain,
            'site_id' => $site->id,
            'server_id' => null,
            'monitor_id' => null,
            'type' => InsightType::DOMAIN_EXPIRY->value,
            'severity' => $severity->value,
            'title' => $title,
            'payload' => [
                'domain' => $domain,
                'expires_at' => $expiresAt->toIso8601String(),
                'days_remaining' => $daysRemaining,
                'threshold' => $threshold,
            ],
            'impact_score' => $impactScore,
            // Kept when a new threshold replaces the previous row.
            'detected_at' => (clone $open)->first()?->detected_at ?? now(),
        ];

        $this->synchronizer->sync(
            $open,
            [['type' => InsightType::DOMAIN_EXPIRY, 'keys' => [$threshold], 'attributes' => $attributes]],
            fn (Insight $insight): array => [$insight->payload['threshold'] ?? ''],
        );

        Log::info('DomainExpiryService: insight synchronised', [
            'site_id' => $site->id,
            'domain' => $domain,
            'days_remaining' => $daysRemaining,
            'severity' => $severity->value,
        ]);

        return 1;
    }

    // -------------------------------------------------------------------------
    // Private helpers
    // -------------------------------------------------------------------------

    /**
     * RDAP lookup URL for a domain: the authoritative server from the IANA bootstrap,
     * or the rdap.org fallback when the TLD is unknown or the bootstrap is unavailable.
     */
    private function rdapUrlFor(string $domain): string
    {
        $tld = strtolower((string) substr((string) strrchr($domain, '.'), 1));
        $base = $tld === '' ? null : ($this->bootstrapMap()[$tld] ?? null);

        return $base !== null
            ? "{$base}domain/{$domain}"
            : "https://rdap.org/domain/{$domain}";
    }

    /**
     * TLD → RDAP base URL (trailing slash) table from the IANA bootstrap file.
     *
     * Cached one day. Never throws: on any failure it logs and returns an empty map, so
     * every lookup falls back to rdap.org. A failed read is memoised for the lifetime of
     * the instance so one run does not retry the bootstrap for every site.
     *
     * @return array<string, string>
     */
    private function bootstrapMap(): array
    {
        if ($this->bootstrapMap !== null) {
            return $this->bootstrapMap;
        }

        try {
            $this->bootstrapMap = Cache::remember(
                self::BOOTSTRAP_CACHE_KEY,
                self::BOOTSTRAP_TTL_SECONDS,
                function (): array {
                    $response = Http::timeout(3)->get(self::BOOTSTRAP_URL);

                    if (! $response->successful()) {
                        throw new \RuntimeException('bootstrap HTTP '.$response->status());
                    }

                    $map = [];

                    foreach ((array) $response->json('services', []) as $service) {
                        $tlds = $service[0] ?? [];
                        $urls = $service[1] ?? [];

                        if (! is_array($tlds) || ! is_array($urls) || $urls === []) {
                            continue;
                        }

                        $https = array_values(array_filter($urls, fn ($u) => is_string($u) && str_starts_with($u, 'https://')));
                        $url = $https[0] ?? (is_string($urls[0]) ? $urls[0] : null);

                        if ($url === null) {
                            continue;
                        }

                        $url = rtrim($url, '/').'/';

                        foreach ($tlds as $tld) {
                            $map[strtolower((string) $tld)] = $url;
                        }
                    }

                    // An empty table would be cached for a day and silently disable the
                    // authoritative lookup: treat it as a failure instead.
                    if ($map === []) {
                        throw new \RuntimeException('bootstrap has no usable service');
                    }

                    return $map;
                }
            );
        } catch (\Throwable $e) {
            Log::warning('DomainExpiryService: RDAP bootstrap unavailable, falling back to rdap.org', [
                'error' => $e->getMessage(),
            ]);

            $this->bootstrapMap = [];
        }

        return $this->bootstrapMap;
    }

    /**
     * Extract the registrable domain from a raw domain string.
     *
     * Strips a leading "www." prefix and returns the remainder lowercased.
     *
     * LIMITATION: This does NOT implement a Public Suffix List (PSL).
     * For Radiank's flat-domain sites (example.fr, wexample.com) this is
     * sufficient.  Nested subdomains (fr.example.co.uk) are left as-is, which
     * means the RDAP lookup will target the full subdomain — RDAP servers
     * typically respond with the parent domain's record anyway, but this is
     * not guaranteed for all registries.
     */
    private function extractRegistrableDomain(string $rawDomain): string
    {
        $domain = trim(strtolower($rawDomain));

        // Strip scheme and path if a full URL was accidentally stored.
        if (str_contains($domain, '://')) {
            $parsed = parse_url($domain);
            $domain = $parsed['host'] ?? $domain;
        }

        // Strip leading www.
        $domain = preg_replace('/^www\./i', '', $domain) ?? $domain;

        return $domain;
    }

    /**
     * Resolve the insight severity based on days remaining until expiry.
     *
     * Returns null when the domain is healthy (> 30 days).
     */
    private function resolveSeverity(int $daysRemaining): ?InsightSeverity
    {
        if ($daysRemaining <= 7) {
            return InsightSeverity::CRITICAL;
        }

        if ($daysRemaining <= 30) {
            return InsightSeverity::WARNING;
        }

        return null;
    }
}
