<?php

namespace App\Services;

use App\Models\Insight;
use App\Models\Team;
use App\Models\VikunjaTaskLink;
use Illuminate\Support\Facades\Log;

/**
 * Phase 1 of every board sync — observe — shared by the Vikunja and Tascinx
 * services, which read and write the same link table.
 *
 * Every live insight refreshes (or opens) its link. This is the only place
 * first_seen_at is set, and the only reason the link table exists: insights
 * are deleted and recreated on every detector run, so they cannot remember
 * their own age.
 *
 * Only one board sync runs for a given team (SyncVikunjaTasks skips a team
 * Tascinx is enabled for), so the two callers never interleave on a team.
 */
class TaskLinkObserver
{
    /**
     * Refresh the link table from the team's live insights.
     *
     * Acknowledged and snoozed insights are excluded: they have been dealt with
     * inside Up, and a card would just re-raise something a human already
     * dismissed.
     *
     * @param  string  $board  Board name, for the log line only.
     * @return int Number of links touched.
     */
    public function observe(Team $team, int $reopenCooldownHours, string $board): int
    {
        $insights = Insight::withoutGlobalScopes()
            ->where('team_id', $team->id)
            ->whereNull('acknowledged_at')
            ->notSnoozed()
            ->get();

        $touched = 0;

        foreach ($insights as $insight) {
            try {
                $this->observeOne($team, $insight, $reopenCooldownHours);
                $touched++;
            } catch (\Throwable $e) {
                Log::error("{$board} observe failed for insight", [
                    'insight_id' => $insight->id,
                    'error' => $e->getMessage(),
                ]);
                // Continue — one bad insight must not abort the sweep.
            }
        }

        return $touched;
    }

    public function observeOne(Team $team, Insight $insight, int $reopenCooldownHours): void
    {
        $key = VikunjaTaskLink::scopeKeyFor($insight);
        $now = now();

        $link = VikunjaTaskLink::withoutGlobalScopes()
            ->where('team_id', $team->id)
            ->where('scope_key', $key)
            ->first();

        $attributes = [
            'insight_type' => $insight->type,
            'site_id' => $insight->site_id,
            'server_id' => $insight->server_id,
            'monitor_id' => $insight->monitor_id,
            'insight_id' => $insight->id,
            'title' => mb_substr((string) $insight->title, 0, 500),
            'severity' => $insight->severity,
            'last_seen_at' => $now,
        ];

        if ($link === null) {
            VikunjaTaskLink::withoutGlobalScopes()->create($attributes + [
                'team_id' => $team->id,
                'scope_key' => $key,
                'first_seen_at' => $now,
            ]);

            return;
        }

        // A closed link means this problem already had its card. Coming back is a
        // RECURRENCE, and it starts a fresh observation window — but only after a
        // cooldown, otherwise a card closed this morning is recreated this
        // afternoon and the board flaps.
        if ($link->closed_at !== null) {
            if ($link->closed_at->addHours($reopenCooldownHours)->isFuture()) {
                $link->update(['last_seen_at' => $now]);

                return;
            }

            // Both boards' cards belong to the closed window: the recurrence earns
            // a fresh card on whichever board is active.
            $link->update($attributes + [
                'first_seen_at' => $now,
                'vikunja_task_id' => null,
                'vikunja_project_id' => null,
                'tascinx_item_id' => null,
                'promoted_at' => null,
                'closed_at' => null,
                'close_reason' => null,
            ]);

            return;
        }

        // Still open: refresh what we know, but never touch first_seen_at — that
        // timestamp is the whole point of this table.
        $link->update($attributes);
    }
}
