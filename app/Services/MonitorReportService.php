<?php

namespace App\Services;

use App\Models\MonitorReport;
use App\Models\Site;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class MonitorReportService
{
    private const COUNT_KEYS = ['crit', 'high', 'warn', 'info'];

    /**
     * Create or update the report of one /monitor run for a team.
     *
     * The key is (team_id, run_id): the skill may resend a run and the row is
     * overwritten rather than duplicated. team_id always comes from the caller,
     * never from the request body.
     *
     * @param  array<string, mixed>  $data  validated StoreMonitorReportRequest data
     * @return array{0: MonitorReport, 1: bool} the report and whether it was created
     */
    public function upsert(int $teamId, array $data): array
    {
        try {
            return $this->write($teamId, $data);
        } catch (UniqueConstraintViolationException) {
            // Two first sends of the same run_id raced: the row now exists, update it once.
            return $this->write($teamId, $data);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{0: MonitorReport, 1: bool}
     */
    protected function write(int $teamId, array $data): array
    {
        $sites = array_map(function (array $site): array {
            $site['counts'] = $this->normalizeCounts($site['counts'] ?? null);
            $site['metrics'] = $site['metrics'] ?? null;

            return $site;
        }, array_values($data['sites'] ?? []));

        $report = MonitorReport::withoutGlobalScopes()->firstOrNew([
            'team_id' => $teamId,
            'run_id' => $data['run_id'],
        ]);

        $created = ! $report->exists;

        $report->fill([
            'run_at' => $data['run_at'],
            'scope' => $data['scope'],
            'organization' => $data['organization'] ?? null,
            'verdict' => $data['verdict'] ?? null,
            'counts' => $this->normalizeCounts($data['counts'] ?? null),
            'artifact_url' => $data['artifact_url'] ?? null,
            'site_aliases' => array_values(array_unique(array_column($sites, 'alias'))),
            'payload' => [
                'todo' => array_values($data['todo'] ?? []),
                'sites' => $sites,
            ],
        ]);

        $this->persist($report);

        return [$report, $created];
    }

    /**
     * Saved inside its own transaction so a unique violation only unwinds this
     * insert (a savepoint when already nested) and the retry can still query.
     */
    protected function persist(MonitorReport $report): void
    {
        DB::transaction(fn () => $report->save());
    }

    /**
     * The latest reports that mention a site, with that site's own entry
     * (status and counts) lifted out of the payload.
     *
     * @return list<array<string, mixed>>
     */
    public function recentForSite(Site $site, int $limit = 10): array
    {
        return MonitorReport::query()
            ->where('team_id', $site->team_id)
            ->whereJsonContains('site_aliases', $site->alias)
            ->orderByDesc('run_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(function (MonitorReport $report) use ($site): array {
                $entry = collect($report->payload['sites'] ?? [])->firstWhere('alias', $site->alias);

                return [
                    'id' => $report->id,
                    'run_at' => $report->run_at?->toIso8601String(),
                    'scope' => $report->scope,
                    'verdict' => $report->verdict,
                    'counts' => $report->counts,
                    'artifact_url' => $report->artifact_url,
                    'site_status' => $entry['status'] ?? null,
                    'site_counts' => $entry['counts'] ?? null,
                    'site_metrics' => is_array($entry['metrics'] ?? null) ? $entry['metrics'] : null,
                ];
            })
            ->all();
    }

    /**
     * @param  array<string, mixed>|null  $counts
     * @return array{crit: int, high: int, warn: int, info: int}
     */
    private function normalizeCounts(?array $counts): array
    {
        $normalized = [];

        foreach (self::COUNT_KEYS as $key) {
            $normalized[$key] = (int) ($counts[$key] ?? 0);
        }

        return $normalized;
    }
}
