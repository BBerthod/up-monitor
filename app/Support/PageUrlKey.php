<?php

namespace App\Support;

/**
 * Canonical form of a page URL, for comparing pages across sources.
 *
 * Search Console, Bing and sitemaps disagree about trailing slashes and www
 * without either meaning a different page; treating those as distinct would
 * report every page of a site as unseen.
 */
final class PageUrlKey
{
    public static function normalise(string $url): string
    {
        $parts = parse_url($url);

        if ($parts === false || empty($parts['host'])) {
            return rtrim(strtolower($url), '/');
        }

        $host = strtolower($parts['host']);

        // str_starts_with + substr rather than ltrim: ltrim strips a character
        // SET, so ltrim($host, 'www.') turns "wexample.com" into "example.com".
        if (str_starts_with($host, 'www.')) {
            $host = substr($host, 4);
        }

        $path = rtrim($parts['path'] ?? '/', '/');

        return $host.($path === '' ? '' : $path);
    }

    /** Fixed-length key of the normalised URL, for unique indexes. */
    public static function hash(string $url): string
    {
        return hash('sha256', self::normalise($url));
    }
}
