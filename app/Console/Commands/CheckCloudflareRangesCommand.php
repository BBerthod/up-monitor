<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\IpUtils;
use Throwable;

/**
 * Compares the Cloudflare ranges frozen in config/trustedproxy.php with the lists
 * Cloudflare publishes. Reports only: the configuration is never rewritten, since
 * trusting a range is a security decision a human must make.
 */
class CheckCloudflareRangesCommand extends Command
{
    protected $signature = 'proxies:check-cloudflare-ranges';

    protected $description = 'Compare the configured Cloudflare ranges with the ones Cloudflare publishes';

    private const SOURCES = [
        'https://www.cloudflare.com/ips-v4',
        'https://www.cloudflare.com/ips-v6',
    ];

    public function handle(): int
    {
        if (! config('trustedproxy.cloudflare.enabled')) {
            $this->info('Cloudflare trust is disabled: nothing to check.');

            return self::SUCCESS;
        }

        $published = [];

        foreach (self::SOURCES as $url) {
            $ranges = $this->fetch($url);

            if ($ranges === null) {
                return self::FAILURE;
            }

            $published = [...$published, ...$ranges];
        }

        $configured = array_values(array_unique(config('trustedproxy.cloudflare.ranges', [])));
        $published = array_values(array_unique($published));

        $missing = array_values(array_diff($published, $configured));
        $extra = array_values(array_diff($configured, $published));

        if ($missing === [] && $extra === []) {
            $this->info('Cloudflare ranges are up to date.');

            return self::SUCCESS;
        }

        sort($missing);
        sort($extra);

        $this->error('Cloudflare ranges differ from config/trustedproxy.php.');
        $this->line('Missing from the configuration: '.($missing === [] ? 'none' : implode(', ', $missing)));
        $this->line('In the configuration but no longer published: '.($extra === [] ? 'none' : implode(', ', $extra)));

        Log::warning('Cloudflare ranges differ from config/trustedproxy.php', [
            'missing' => $missing,
            'extra' => $extra,
        ]);

        return self::FAILURE;
    }

    /**
     * @return list<string>|null Null when the list could not be fetched or is not a list of CIDR ranges.
     */
    private function fetch(string $url): ?array
    {
        try {
            $response = Http::timeout(10)->retry(2, 500, throw: false)->get($url);
        } catch (Throwable $e) {
            return $this->unusable($url, 'request failed: '.$e->getMessage());
        }

        if (! $response->successful()) {
            return $this->unusable($url, 'HTTP '.$response->status());
        }

        $lines = array_values(array_filter(
            array_map('trim', preg_split('/\R/', $response->body()) ?: []),
            static fn (string $line): bool => $line !== '',
        ));

        if ($lines === []) {
            return $this->unusable($url, 'empty response');
        }

        foreach ($lines as $line) {
            if (! $this->isCidr($line)) {
                return $this->unusable($url, 'invalid range line');
            }
        }

        return $lines;
    }

    private function isCidr(string $value): bool
    {
        if (substr_count($value, '/') !== 1) {
            return false;
        }

        [$ip, $prefix] = explode('/', $value);

        if (! ctype_digit($prefix) || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        return IpUtils::checkIp($ip, $value) && (int) $prefix <= (str_contains($ip, ':') ? 128 : 32);
    }

    private function unusable(string $url, string $reason): null
    {
        $this->error("Could not read {$url} ({$reason}); no conclusion on the ranges.");

        Log::warning('Cloudflare ranges check failed', ['url' => $url, 'reason' => $reason]);

        return null;
    }
}
