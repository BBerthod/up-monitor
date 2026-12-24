<?php

namespace App\Services;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Throwable;

/**
 * Groups the content security policy reports by directive and blocked origin.
 *
 * The totals live in the cache, because the log files are lost with the container on each
 * deploy; the `csp` log channel gets one line per group and per day. Neither ever holds a URL:
 * reports come from anyone and quote addresses that carry tokens (/reset-password/<token>), so
 * a blocked URL is cut to its origin and a page is named by its route pattern.
 *
 * @phpstan-type Group array{directive: string, blocked: string, count: int, first_seen: string, last_seen: string, pages: list<string>}
 */
class CspReportJournal
{
    private const CACHE_KEY = 'csp:reports';

    /** Reports can be forged: past this many groups, new ones are only counted. */
    private const MAX_GROUPS = 200;

    private const MAX_PAGES = 8;

    private const DIRECTIVES = [
        'default-src', 'script-src', 'script-src-elem', 'script-src-attr', 'style-src', 'style-src-elem',
        'style-src-attr', 'img-src', 'font-src', 'connect-src', 'media-src', 'object-src', 'frame-src',
        'child-src', 'worker-src', 'manifest-src', 'base-uri', 'form-action', 'frame-ancestors',
    ];

    private const EXTENSION_SCHEMES = [
        'chrome', 'chrome-extension', 'moz-extension', 'ms-browser-extension', 'resource',
        'safari-extension', 'safari-web-extension', 'webkit-masked-url',
    ];

    /** Antivirus products that inject their script in every page, through an extension or a local proxy. */
    private const EXTENSION_HOSTS = ['kaspersky-labs.com'];

    /**
     * @param  array<mixed>  $report  the `csp-report` object sent by the browser
     */
    public function record(array $report): void
    {
        $directive = $this->directive($report);

        if ($directive === null) {
            return;
        }

        $blocked = $this->origin($report['blocked-uri'] ?? null);
        $source = $this->origin($report['source-file'] ?? null);

        // An inline script added by an extension is blocked as `inline`; only its source tells it apart.
        if ($this->isExtension($source)) {
            $blocked = $source;
        }

        $page = $this->page($report['document-uri'] ?? null);

        try {
            Cache::lock(self::CACHE_KEY.':lock', 5)->block(1, fn () => $this->add($directive, $blocked, $page));
        } catch (LockTimeoutException) {
            // One report lost under load changes nothing: the same gap is reported on every page view.
        }
    }

    /**
     * @return array{groups: list<Group>, extensions: list<Group>, ignored: int}
     */
    public function summary(): array
    {
        $journal = $this->read();

        [$extensions, $groups] = collect($journal['groups'])
            ->sortByDesc('count')
            ->partition(fn (array $group) => $this->isExtension($group['blocked']));

        return [
            'groups' => $groups->values()->all(),
            'extensions' => $extensions->values()->all(),
            'ignored' => $journal['ignored'],
        ];
    }

    public function clear(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    private function add(string $directive, string $blocked, string $page): void
    {
        $journal = $this->read();
        $key = "{$directive}|{$blocked}";
        $now = now();
        $group = $journal['groups'][$key] ?? null;

        if ($group === null && count($journal['groups']) >= self::MAX_GROUPS) {
            $journal['ignored']++;
            Cache::forever(self::CACHE_KEY, $journal);

            return;
        }

        $firstToday = $group === null || ! $now->isSameDay($group['last_seen']);

        $group ??= [
            'directive' => $directive,
            'blocked' => $blocked,
            'count' => 0,
            'first_seen' => $now->toIso8601String(),
            'pages' => [],
        ];
        $group['count']++;
        $group['last_seen'] = $now->toIso8601String();

        if (! in_array($page, $group['pages'], true) && count($group['pages']) < self::MAX_PAGES) {
            $group['pages'][] = $page;
        }

        $journal['groups'][$key] = $group;
        Cache::forever(self::CACHE_KEY, $journal);

        if ($firstToday) {
            Log::channel('csp')->info('CSP violation', $group);
        }
    }

    /**
     * @return array{groups: array<string, Group>, ignored: int}
     */
    private function read(): array
    {
        return Cache::get(self::CACHE_KEY, ['groups' => [], 'ignored' => 0]);
    }

    /**
     * @param  array<mixed>  $report
     */
    private function directive(array $report): ?string
    {
        // Older browsers only send violated-directive, followed by its sources.
        $value = $report['effective-directive'] ?? $report['violated-directive'] ?? null;
        $name = is_string($value) ? strtok($value, ' ') : null;

        return in_array($name, self::DIRECTIVES, true) ? $name : null;
    }

    /**
     * `https://cdn.example.com` for a URL, the scheme alone for the others (`data`,
     * `chrome-extension`), and the keyword itself when the browser sends one (`inline`, `eval`).
     */
    private function origin(mixed $value): string
    {
        if (! is_string($value)) {
            return 'unknown';
        }

        $value = strtolower($value);

        if (preg_match('#^(https?|wss?)://(?:[^/?\#@]*@)?([a-z0-9._-]{1,253}|\[[0-9a-f:.]{2,45}\])(:\d{1,5})?(?:[/?\#]|$)#', $value, $url)) {
            return "{$url[1]}://{$url[2]}".($url[3] ?? '');
        }

        return preg_match('/^([a-z][a-z-]{1,29})(?::|$)/', $value, $scheme) ? $scheme[1] : 'unknown';
    }

    private function isExtension(string $origin): bool
    {
        if (in_array($origin, self::EXTENSION_SCHEMES, true)) {
            return true;
        }

        $host = (string) parse_url($origin, PHP_URL_HOST);

        return collect(self::EXTENSION_HOSTS)
            ->contains(fn (string $known) => $host === $known || str_ends_with($host, ".{$known}"));
    }

    /**
     * The route pattern of a page address: `/reset-password/{token}`, never the address itself.
     */
    private function page(mixed $url): string
    {
        try {
            $path = is_string($url) ? (string) parse_url($url, PHP_URL_PATH) : '';
            $uri = Route::getRoutes()->match(Request::create('/'.ltrim($path, '/')))->uri();

            return '/'.ltrim($uri, '/');
        } catch (Throwable) {
            return 'unknown';
        }
    }
}
