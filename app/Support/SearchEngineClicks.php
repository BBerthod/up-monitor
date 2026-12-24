<?php

namespace App\Support;

use App\Enums\KpiSource;

/**
 * Search clicks of a site, Google + Bing, for a comparison between two periods.
 *
 * An engine is counted only when it has a value on BOTH sides of the comparison.
 * Bing has been collected since June 2026 and only for sites with a bing_url: a
 * total that adds Bing on one side only would read Bing's arrival (or a failed
 * collection) as a traffic move. So when Bing lacks one side, both sides are
 * Google alone; when Google lacks one side and Bing has both, both are Bing alone.
 * The result names the engines counted, so a reader can tell the two cases apart.
 */
final class SearchEngineClicks
{
    /**
     * Where each engine's 28-day clicks live in kpi_snapshots, keyed by engine.
     *
     * @var array<string, array{KpiSource, string}>
     */
    public const SERIES = [
        'google' => [KpiSource::GSC, 'clicks_28d'],
        'bing' => [KpiSource::BING, 'bing_clicks_28d'],
    ];

    /**
     * Sum the engines that have both values, in the order given.
     *
     * Null when no engine has both: there is nothing to compare.
     *
     * @param  array<string, array{previous: ?float, current: ?float}>  $points  engine => values
     * @return array{previous: float, current: float, engines: list<string>}|null
     */
    public static function compare(array $points): ?array
    {
        $previous = 0.0;
        $current = 0.0;
        $engines = [];

        foreach ($points as $engine => $values) {
            if (($values['previous'] ?? null) === null || ($values['current'] ?? null) === null) {
                continue;
            }

            $previous += (float) $values['previous'];
            $current += (float) $values['current'];
            $engines[] = (string) $engine;
        }

        if ($engines === []) {
            return null;
        }

        return ['previous' => $previous, 'current' => $current, 'engines' => $engines];
    }

    /**
     * Display names of the given engines ("google" → "Google").
     *
     * @param  list<string>  $engines
     * @return list<string>
     */
    public static function names(array $engines): array
    {
        return array_map(
            static fn (string $engine): string => match ($engine) {
                'google' => 'Google',
                'bing' => 'Bing',
                default => ucfirst($engine),
            },
            array_values($engines),
        );
    }
}
