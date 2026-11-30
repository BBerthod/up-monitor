<?php

namespace App\Services;

use App\Enums\InsightSeverity;
use App\Enums\InsightType;
use App\Models\Insight;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Brings the open insights of a detector in line with its latest findings,
 * without the delete-then-recreate cycle.
 *
 * Recreating a row resets notified_at, so an unchanged WARNING went back to the
 * notification channels on every run. Here an open insight of the same type
 * whose findings identify the same items (same keys) is updated in place and
 * keeps notified_at, snooze and first detection date; it is only re-notified
 * when its severity escalates. Open insights no longer found are deleted, new
 * ones created. All of it runs in one transaction: a crash leaves the previous
 * insights untouched instead of none.
 */
class InsightFindingSynchronizer
{
    /** Lowest first. */
    private const SEVERITY_RANK = [
        InsightSeverity::OPPORTUNITY->value => 0,
        InsightSeverity::INFO->value => 0,
        InsightSeverity::WARNING->value => 1,
        InsightSeverity::CRITICAL->value => 2,
    ];

    /**
     * @param  Builder<Insight>  $open  Unacknowledged insights of the detector, already scoped (team, site, types).
     * @param  list<array{type: InsightType, keys: list<string>, attributes: array<string, mixed>}>  $desired  Latest findings, one entry per insight; `keys` identify the items it reports.
     * @param  callable(Insight): list<string>  $keysOf  Same identification, read from a stored insight.
     * @return int Number of insights now reflecting a finding (created or kept).
     */
    public function sync(Builder $open, array $desired, callable $keysOf): int
    {
        return DB::transaction(function () use ($open, $desired, $keysOf): int {
            $existing = (clone $open)->lockForUpdate()->get()->all();

            foreach ($desired as $finding) {
                $keys = $finding['keys'];
                sort($keys);

                $matchIndex = null;
                foreach ($existing as $index => $insight) {
                    if ($insight->type !== $finding['type']) {
                        continue;
                    }

                    $stored = $keysOf($insight);
                    sort($stored);
                    if ($stored === $keys) {
                        $matchIndex = $index;
                        break;
                    }
                }

                if ($matchIndex === null) {
                    Insight::create($finding['attributes']);

                    continue;
                }

                $insight = $existing[$matchIndex];
                unset($existing[$matchIndex]);

                $attributes = $finding['attributes'];
                // First detection date and notification state belong to the lifecycle.
                unset($attributes['detected_at']);
                if ($this->escalates($insight->severity, $attributes['severity'] ?? $insight->severity)) {
                    $attributes['notified_at'] = null;
                }

                $insight->update($attributes);
            }

            // Findings that are gone, and stray duplicates of a kept one.
            if ($existing !== []) {
                Insight::withoutGlobalScopes()->whereKey(array_map(fn (Insight $insight): int => $insight->id, $existing))->delete();
            }

            return count($desired);
        });
    }

    private function escalates(InsightSeverity|string $from, InsightSeverity|string $to): bool
    {
        $rank = fn (InsightSeverity|string $severity): int => self::SEVERITY_RANK[$severity instanceof InsightSeverity ? $severity->value : $severity] ?? 0;

        return $rank($to) > $rank($from);
    }
}
