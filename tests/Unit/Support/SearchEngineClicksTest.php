<?php

namespace Tests\Unit\Support;

use App\Support\SearchEngineClicks;
use Tests\TestCase;

/**
 * The shared rule: an engine counts only with a value on both sides of the
 * comparison, and the result names the engines counted.
 */
class SearchEngineClicksTest extends TestCase
{
    public function test_both_engines_on_both_sides_are_summed(): void
    {
        $result = SearchEngineClicks::compare([
            'google' => ['previous' => 100.0, 'current' => 80.0],
            'bing' => ['previous' => 20.0, 'current' => 40.0],
        ]);

        $this->assertSame(['previous' => 120.0, 'current' => 120.0, 'engines' => ['google', 'bing']], $result);
    }

    public function test_bing_on_one_side_only_is_ignored_on_both_sides(): void
    {
        $currentOnly = SearchEngineClicks::compare([
            'google' => ['previous' => 100.0, 'current' => 80.0],
            'bing' => ['previous' => null, 'current' => 40.0],
        ]);
        $previousOnly = SearchEngineClicks::compare([
            'google' => ['previous' => 100.0, 'current' => 80.0],
            'bing' => ['previous' => 40.0, 'current' => null],
        ]);

        $expected = ['previous' => 100.0, 'current' => 80.0, 'engines' => ['google']];
        $this->assertSame($expected, $currentOnly);
        $this->assertSame($expected, $previousOnly);
    }

    public function test_bing_alone_when_google_has_no_data(): void
    {
        $result = SearchEngineClicks::compare([
            'google' => ['previous' => null, 'current' => null],
            'bing' => ['previous' => 30.0, 'current' => 45.0],
        ]);

        $this->assertSame(['previous' => 30.0, 'current' => 45.0, 'engines' => ['bing']], $result);
    }

    public function test_bing_alone_when_google_has_one_side_only(): void
    {
        $result = SearchEngineClicks::compare([
            'google' => ['previous' => null, 'current' => 500.0],
            'bing' => ['previous' => 30.0, 'current' => 45.0],
        ]);

        $this->assertSame(['previous' => 30.0, 'current' => 45.0, 'engines' => ['bing']], $result);
    }

    public function test_no_engine_with_both_sides_gives_null(): void
    {
        $this->assertNull(SearchEngineClicks::compare([
            'google' => ['previous' => null, 'current' => 80.0],
            'bing' => ['previous' => 20.0, 'current' => null],
        ]));
        $this->assertNull(SearchEngineClicks::compare([]));
    }

    public function test_zero_is_a_value(): void
    {
        $result = SearchEngineClicks::compare([
            'google' => ['previous' => 0.0, 'current' => 10.0],
            'bing' => ['previous' => 0.0, 'current' => 0.0],
        ]);

        $this->assertSame(['previous' => 0.0, 'current' => 10.0, 'engines' => ['google', 'bing']], $result);
    }

    public function test_names(): void
    {
        $this->assertSame(['Google', 'Bing'], SearchEngineClicks::names(['google', 'bing']));
        $this->assertSame([], SearchEngineClicks::names([]));
    }
}
