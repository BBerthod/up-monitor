<?php

namespace Database\Factories\Concerns;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Dates for tables that hold one row per parent and period: a random date may be drawn
 * twice for the same parent, so each new row goes one period further back instead.
 */
trait PicksFreeDates
{
    /** @var array<string, string> Last date given to each parent. */
    private static array $lastDates = [];

    private static function freeDate(string $parent, CarbonInterface $first, int $stepInDays = 1): string
    {
        $last = self::$lastDates[$parent] ?? null;
        $date = $last === null ? $first : CarbonImmutable::parse($last)->subDays($stepInDays);

        return self::$lastDates[$parent] = $date->toDateString();
    }
}
