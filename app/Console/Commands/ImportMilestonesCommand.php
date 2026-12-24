<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\MilestoneCategory;
use App\Enums\MilestoneConfidence;
use App\Enums\MilestoneMetric;
use App\Enums\MilestoneOrigin;
use App\Enums\MilestoneStatus;
use App\Models\Site;
use App\Models\SiteMilestone;
use App\Models\Team;
use App\Services\SiteMilestoneService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use JsonException;

class ImportMilestonesCommand extends Command
{
    protected $signature = 'milestones:import
                            {file : Path to a JSON file (kept outside the repository)}
                            {--team= : Team ID (required when there is more than one team)}
                            {--dry-run : Write nothing, only show the counts}';

    protected $description = 'Import site milestones from a JSON file; re-running updates instead of duplicating.';

    /** French label (lowercase) => category. Unknown labels fall back to "other". */
    private const CATEGORIES = [
        'contenu' => MilestoneCategory::CONTENT,
        'technique' => MilestoneCategory::TECHNICAL,
        'maillage' => MilestoneCategory::LINKING,
        'structure' => MilestoneCategory::STRUCTURE,
        'performance' => MilestoneCategory::PERFORMANCE,
        'monétisation' => MilestoneCategory::MONETIZATION,
        'monetisation' => MilestoneCategory::MONETIZATION,
        'migration' => MilestoneCategory::MIGRATION,
        'google' => MilestoneCategory::GOOGLE,
        'constat' => MilestoneCategory::OBSERVATION,
    ];

    /** French label (lowercase) => metric. Unknown labels become null. */
    private const METRICS = [
        'clics' => MilestoneMetric::CLICKS,
        'impressions' => MilestoneMetric::IMPRESSIONS,
        'ctr' => MilestoneMetric::CTR,
        'position' => MilestoneMetric::POSITION,
        'indexation' => MilestoneMetric::INDEXING,
        'revenu' => MilestoneMetric::REVENUE,
        'revenus' => MilestoneMetric::REVENUE,
    ];

    private const CONFIDENCES = [
        'haute' => MilestoneConfidence::HIGH,
        'moyenne' => MilestoneConfidence::MEDIUM,
        'basse' => MilestoneConfidence::LOW,
    ];

    public function handle(SiteMilestoneService $service): int
    {
        $teamId = $this->resolveTeamId();
        if ($teamId === null) {
            return self::FAILURE;
        }

        $rows = $this->readRows((string) $this->argument('file'));
        if ($rows === null) {
            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        $created = 0;
        $updated = 0;
        $invalid = 0;
        $unresolvedRows = 0;
        $unresolved = [];
        $siteIds = [];

        foreach ($rows as $row) {
            $domain = is_array($row) && is_string($row['site'] ?? null) ? $this->normalizeDomain($row['site']) : '';
            $title = is_array($row) && is_string($row['titre'] ?? null) ? trim($row['titre']) : '';

            if ($domain === '' || $title === '' || ! $this->isDate($row['date'] ?? null) || ! $this->isOptionalDate($row['date_fin'] ?? null)) {
                $invalid++;

                continue;
            }

            $siteId = null;
            if ($domain !== '*') {
                $siteIds[$domain] ??= Site::findByHostname($domain, $teamId)?->id;
                $siteId = $siteIds[$domain];

                if ($siteId === null) {
                    $unresolved[$domain] = true;
                    $unresolvedRows++;

                    continue;
                }
            }

            $importKey = sha1($domain.'|'.$row['date'].'|'.$title);
            $data = $this->mapRow($row, $title);

            if ($dryRun) {
                $exists = SiteMilestone::withoutGlobalScopes()
                    ->where('team_id', $teamId)->where('import_key', $importKey)->exists();
                $exists ? $updated++ : $created++;

                continue;
            }

            [, $wasCreated] = $service->upsertByImportKey($teamId, $siteId, $importKey, $data);
            $wasCreated ? $created++ : $updated++;
        }

        $ignored = $invalid + $unresolvedRows;

        $this->line(($dryRun ? '[dry-run] ' : '')."created: {$created}, updated: {$updated}, ignored: {$ignored}");

        if ($invalid > 0) {
            $this->warn("{$invalid} invalid row(s) ignored (missing site/title or bad date).");
        }

        if ($unresolved !== []) {
            $this->warn('Unresolved domains: '.implode(', ', array_keys($unresolved)));
        }

        return self::SUCCESS;
    }

    private function resolveTeamId(): ?int
    {
        $option = $this->option('team');

        if ($option !== null && $option !== '') {
            $team = Team::query()->find((int) $option);
            if ($team === null) {
                $this->error("Team {$option} not found.");

                return null;
            }

            return $team->id;
        }

        $ids = Team::query()->orderBy('id')->limit(2)->pluck('id');

        if ($ids->count() !== 1) {
            $this->error($ids->isEmpty() ? 'No team exists.' : 'Several teams exist: pass --team=<id>.');

            return null;
        }

        return (int) $ids->first();
    }

    /** @return list<mixed>|null */
    private function readRows(string $file): ?array
    {
        if (! is_file($file) || ! is_readable($file)) {
            $this->error("File not found or unreadable: {$file}");

            return null;
        }

        try {
            $rows = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            $this->error('Invalid JSON: '.$e->getMessage());

            return null;
        }

        if (! is_array($rows) || ! array_is_list($rows)) {
            $this->error('Invalid JSON structure: expected an array of objects.');

            return null;
        }

        return $rows;
    }

    /** Lowercase, without "www."; "*" stays as is. */
    private function normalizeDomain(string $domain): string
    {
        $domain = mb_strtolower(trim($domain));

        return $domain === '*' ? $domain : (string) preg_replace('/^www\./', '', $domain);
    }

    private function isDate(mixed $value): bool
    {
        return is_string($value)
            && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1
            && Carbon::createFromFormat('!Y-m-d', $value)?->format('Y-m-d') === $value;
    }

    private function isOptionalDate(mixed $value): bool
    {
        return $value === null || $value === '' || $this->isDate($value);
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function mapRow(array $row, string $title): array
    {
        $label = fn (string $key): string => is_string($row[$key] ?? null) ? mb_strtolower(trim($row[$key])) : '';
        $text = fn (string $key, int $max): ?string => is_string($row[$key] ?? null) && trim($row[$key]) !== ''
            ? mb_substr(trim($row[$key]), 0, $max)
            : null;

        $endedOn = is_string($row['date_fin'] ?? null) && $row['date_fin'] !== '' ? $row['date_fin'] : null;
        // A range that ends before it starts is a typo: keep it as a single day.
        if ($endedOn !== null && $endedOn < $row['date']) {
            $endedOn = null;
        }

        return [
            'occurred_on' => $row['date'],
            'ended_on' => $endedOn,
            'category' => (self::CATEGORIES[$label('categorie')] ?? MilestoneCategory::OTHER)->value,
            'title' => mb_substr($title, 0, 255),
            'detail' => $text('detail', 20000),
            'expected_metric' => (self::METRICS[$label('effet_attendu')] ?? null)?->value,
            'source' => $text('source', 255),
            'confidence' => (self::CONFIDENCES[$label('confiance')] ?? null)?->value,
            'origin' => MilestoneOrigin::IMPORT->value,
            'status' => MilestoneStatus::CONFIRMED->value,
        ];
    }
}
