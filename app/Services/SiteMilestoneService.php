<?php

namespace App\Services;

use App\Enums\MilestoneCategory;
use App\Enums\MilestoneOrigin;
use App\Enums\MilestoneStatus;
use App\Models\DeployEvent;
use App\Models\Site;
use App\Models\SiteMilestone;
use App\Support\SecretRedactor;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Writes of the site intervention log. Every write names its team explicitly:
 * the team scope never sets team_id, and the import runs without a user.
 */
class SiteMilestoneService
{
    /** Columns a caller may set; anything else in the payload is ignored. */
    private const FIELDS = [
        'occurred_on', 'ended_on', 'category', 'title', 'detail', 'expected_metric',
        'source', 'confidence', 'origin', 'status',
    ];

    /**
     * Milestone of a site, or a team-wide marker when $data['global'] is true
     * (the site then only tells which team writes).
     *
     * @param  array<string, mixed>  $data
     */
    public function create(Site $site, array $data): SiteMilestone
    {
        return SiteMilestone::create($this->attributes($site->team_id, $site->id, $data));
    }

    /**
     * Create-or-update by import_key within the team: the same key twice updates
     * the row. Returns the milestone and whether it was created.
     *
     * @param  array<string, mixed>  $data
     * @return array{0: SiteMilestone, 1: bool}
     */
    public function upsertByImportKey(int $teamId, ?int $siteId, string $importKey, array $data): array
    {
        $attributes = $this->attributes($teamId, $siteId, $data);

        $existing = SiteMilestone::withoutGlobalScopes()
            ->where('team_id', $teamId)
            ->where('import_key', $importKey)
            ->first();

        if ($existing !== null) {
            $existing->update($attributes);

            return [$existing, false];
        }

        return [SiteMilestone::create($attributes + ['import_key' => $importKey]), true];
    }

    /**
     * Each item may carry an import_key: an existing key is updated, not duplicated.
     *
     * @param  list<array<string, mixed>>  $items
     * @return array{created: int, updated: int}
     */
    public function batch(Site $site, array $items): array
    {
        $created = 0;
        $updated = 0;

        DB::transaction(function () use ($site, $items, &$created, &$updated): void {
            foreach ($items as $item) {
                $key = $item['import_key'] ?? null;

                if ($key === null || $key === '') {
                    $this->create($site, $item);
                    $created++;

                    continue;
                }

                [, $wasCreated] = $this->upsertByImportKey($site->team_id, $site->id, (string) $key, $item);
                $wasCreated ? $created++ : $updated++;
            }
        });

        return ['created' => $created, 'updated' => $updated];
    }

    /**
     * Proposed milestone for a successful deployment, once per deployment.
     *
     * The site is found the way the deploy webhook finds it: sites.dokploy_app_id
     * = the deployment's application_id, within the deployment's team when known.
     * Zero or several matching sites give nothing: a deployment never picks a site
     * by guess. A failed deployment leaves the previous version running, so it
     * proposes nothing either.
     */
    public function proposeFromDeploy(DeployEvent $event): ?SiteMilestone
    {
        if ($event->hasFailed() || $event->application_id === '') {
            return null;
        }

        $sites = Site::withoutGlobalScopes()
            ->where('dokploy_app_id', $event->application_id)
            ->when($event->team_id !== null, fn ($q) => $q->where('team_id', $event->team_id))
            ->limit(2)
            ->get(['id', 'team_id']);

        if ($sites->count() !== 1) {
            return null;
        }

        $site = $sites->first();
        $label = $event->application_name !== '' ? $event->application_name : $event->application_id;
        $sha = $event->commit_sha !== null ? Str::substr($event->commit_sha, 0, 7) : null;
        $title = 'Deploy '.$label.($sha !== null ? ' ('.$sha.')' : '');

        return SiteMilestone::withoutGlobalScopes()->firstOrCreate(
            ['deploy_event_id' => $event->id],
            [
                'team_id' => $site->team_id,
                'site_id' => $site->id,
                'occurred_on' => $event->deployed_at->toDateString(),
                'category' => MilestoneCategory::TECHNICAL,
                'title' => Str::limit(SecretRedactor::redact($title), 255, ''),
                'source' => $event->commit_sha ?? $event->application_id,
                'origin' => MilestoneOrigin::DEPLOY,
                'status' => MilestoneStatus::PROPOSED,
            ],
        );
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function attributes(int $teamId, ?int $siteId, array $data): array
    {
        return array_merge(Arr::only($data, self::FIELDS), [
            'team_id' => $teamId,
            'site_id' => ! empty($data['global']) ? null : $siteId,
        ]);
    }
}
