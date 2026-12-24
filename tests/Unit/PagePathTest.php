<?php

namespace Tests\Unit;

use App\Support\PagePath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PagePathTest extends TestCase
{
    public static function paths(): array
    {
        return [
            'GA4 path without slash' => ['/charades', '/charades'],
            'AdSense URL with trailing slash' => ['https://www.site.test/charades/', '/charades'],
            'path with trailing slash' => ['/calendrier-de-l-avent/', '/calendrier-de-l-avent'],
            'several trailing slashes' => ['/a//', '/a'],
            'root path' => ['/', '/'],
            'root URL with slash' => ['https://site.test/', '/'],
            'root URL without path' => ['https://site.test', '/'],
            'query string on a URL' => ['https://site.test/article/?utm_source=x', '/article'],
            'query string on a path' => ['/article?utm_source=x', '/article'],
            'fragment' => ['https://site.test/article/#top', '/article'],
            'root with query string' => ['/?gclid=1', '/'],
            'percent-encoded accents' => ['https://site.test/%C3%A9t%C3%A9/', '/été'],
            'already decoded accents' => ['/été', '/été'],
            'plus stays literal' => ['/a+b', '/a+b'],
            'invalid UTF-8 escape kept' => ['/%FF', '/%FF'],
            'GA4 placeholder untouched' => ['(not set)', '(not set)'],
            'empty value' => ['', '/'],
        ];
    }

    #[DataProvider('paths')]
    public function test_it_normalizes_paths_from_both_sources(string $input, string $expected): void
    {
        $this->assertSame($expected, PagePath::normalize($input));
    }
}
