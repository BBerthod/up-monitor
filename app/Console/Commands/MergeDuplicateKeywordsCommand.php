<?php

namespace App\Console\Commands;

use App\Models\TrackedKeyword;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

class MergeDuplicateKeywordsCommand extends Command
{
    protected $signature = 'keywords:merge-duplicates {--dry-run : Preview without writing}';

    protected $description = 'Deactivate active tracked keywords that only differ by case, accents, quotes, dashes or blanks.';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        /** @var array<string, Collection<int, TrackedKeyword>> $groups */
        $groups = [];

        foreach (TrackedKeyword::query()->where('active', true)->orderBy('id')->lazyById() as $keyword) {
            $key = $keyword->site_id.'|'.$keyword->market.'|'.TrackedKeyword::matchKey($keyword->keyword);
            $groups[$key] ??= new Collection;
            $groups[$key]->push($keyword);
        }

        foreach ($groups as $group) {
            if ($group->count() < 2) {
                continue;
            }

            $rank = fn (TrackedKeyword $k): array => [
                (int) ! $k->is_target, (int) ($k->source === 'gsc'), -(int) $k->gsc_impressions_28d, $k->id,
            ];
            $sorted = $group->sort(fn (TrackedKeyword $a, TrackedKeyword $b): int => $rank($a) <=> $rank($b))->values();
            $kept = $sorted->first();

            foreach ($sorted->slice(1) as $duplicate) {
                if (! $dryRun) {
                    $duplicate->update(['active' => false]);
                }

                $this->line("{$duplicate->site_id}\t{$duplicate->market}\t{$kept->id}\t{$duplicate->id}\t{$kept->keyword}\t{$duplicate->keyword}");
            }
        }

        return self::SUCCESS;
    }
}
