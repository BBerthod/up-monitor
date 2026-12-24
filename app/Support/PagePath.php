<?php

namespace App\Support;

/**
 * The one page path form shared by GA4 landing pages and AdSense PAGE_URL
 * values, so revenue from both sources joins on the same key.
 *
 * GA4 reports "/charades" where AdSense reports "https://site/charades/":
 * matching them requires dropping the host, query string, fragment and
 * trailing slash on both sides. Percent-escapes are decoded so an encoded and
 * a decoded spelling of the same path also meet; a decoding that would not be
 * valid UTF-8 keeps the original spelling.
 */
final class PagePath
{
    public static function normalize(string $urlOrPath): string
    {
        $path = str_starts_with($urlOrPath, '/')
            ? $urlOrPath
            : (str_contains($urlOrPath, '://') ? parse_url($urlOrPath, PHP_URL_PATH) : $urlOrPath);

        if (! is_string($path) || $path === '') {
            return '/';
        }

        $path = explode('?', explode('#', $path, 2)[0], 2)[0];
        $decoded = rawurldecode($path);
        if (mb_check_encoding($decoded, 'UTF-8')) {
            $path = $decoded;
        }

        return rtrim($path, '/') ?: '/';
    }
}
