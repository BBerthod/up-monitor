<?php

namespace App\Services;

use App\Models\Site;
use App\Models\Team;

/**
 * Which team owns a Dokploy deployment.
 *
 * The webhook carries no team: use the instance's only team, otherwise match sites
 * by dokploy_app_id first, falling back to alias only when no id matches.
 * Each lookup must identify exactly one team; ambiguity or no match gives null.
 * The deploy_events.team_id backfill migration used matching without this priority.
 */
class DeployTeamResolver
{
    public function resolve(string $applicationId, ?string $applicationName = null): ?int
    {
        $teamIds = Team::query()->orderBy('id')->limit(2)->pluck('id');

        if ($teamIds->count() === 1) {
            return (int) $teamIds->first();
        }

        if ($teamIds->isEmpty()) {
            return null;
        }

        $keys = array_values(array_unique(array_filter(
            [$applicationId, $applicationName],
            fn (?string $key): bool => $key !== null && $key !== '',
        )));

        if ($keys === []) {
            return null;
        }

        // No authenticated user here (webhook, jobs): the team scope must not apply.
        $owners = Site::withoutGlobalScopes()
            ->whereIn('dokploy_app_id', $keys)
            ->distinct()
            ->limit(2)
            ->pluck('team_id');

        if ($owners->isNotEmpty()) {
            return $owners->count() === 1 ? (int) $owners->first() : null;
        }

        $owners = Site::withoutGlobalScopes()
            ->whereIn('alias', $keys)
            ->distinct()
            ->limit(2)
            ->pluck('team_id');

        return $owners->count() === 1 ? (int) $owners->first() : null;
    }
}
