<?php

namespace App\Console\Commands;

use App\Enums\KpiSource;
use App\Models\KpiSnapshot;
use Illuminate\Console\Command;

class RecomputeGscPositionCommand extends Command
{
    protected $signature = 'kpis:recompute-gsc-position {--apply : Write the changes (default: dry run)}';

    protected $description = 'Restore the GSC site position in position_28d snapshots stored from a filtered query pool, keeping the old value as position_clean_28d.';

    /**
     * Snapshots captured before the fix hold a mean over a filtered query pool. That
     * value is the cleaned position: it is kept as a position_clean_28d snapshot taken
     * at the same instant (once; a rerun finds it), then the site position GSC returned
     * for the window, kept in meta.raw_row.position, is copied back into value. No call
     * to Google.
     */
    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $changed = 0;
        $skipped = 0;

        KpiSnapshot::query()
            ->where('source', KpiSource::GSC->value)
            ->where('metric', 'position_28d')
            ->chunkById(500, function ($snapshots) use ($apply, &$changed, &$skipped): void {
                foreach ($snapshots as $snapshot) {
                    $meta = $snapshot->meta ?? [];
                    $raw = $meta['raw_row'] ?? null;

                    if (($meta['position_source'] ?? null) === 'gsc_aggregate') {
                        continue;
                    }

                    if (! is_array($raw) || ! isset($raw['position']) || (float) ($raw['impressions'] ?? 0) <= 0.0) {
                        $skipped++;

                        continue;
                    }

                    $position = round((float) $raw['position'], 2);

                    if (abs($position - (float) $snapshot->value) > 0.0001) {
                        $changed++;
                    }

                    if ($apply) {
                        $alreadyKept = KpiSnapshot::forSite($snapshot->site, $snapshot->site_id)
                            ->where('source', KpiSource::GSC->value)
                            ->where('metric', 'position_clean_28d')
                            ->where('captured_at', $snapshot->captured_at)
                            ->exists();

                        if (! $alreadyKept) {
                            KpiSnapshot::create([
                                'site' => $snapshot->site,
                                'site_id' => $snapshot->site_id,
                                'source' => KpiSource::GSC->value,
                                'metric' => 'position_clean_28d',
                                'value' => $snapshot->value,
                                'period_days' => $snapshot->period_days,
                                'captured_at' => $snapshot->captured_at,
                                'meta' => $meta,
                            ]);
                        }

                        unset($meta['queries_considered']);
                        $snapshot->update([
                            'value' => $position,
                            'meta' => array_merge($meta, [
                                'position_source' => 'gsc_aggregate',
                                'impressions_considered' => (float) $raw['impressions'],
                            ]),
                        ]);
                    }
                }
            });

        $this->line(($apply ? 'Updated' : 'Would update')." {$changed} snapshot(s); {$skipped} without a usable raw row left as is.");

        return self::SUCCESS;
    }
}
