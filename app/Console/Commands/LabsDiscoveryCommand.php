<?php

namespace App\Console\Commands;

use App\Models\LabsSnapshot;
use App\Models\Site;
use App\Services\DataForSeo\DataForSeoBudgetExceeded;
use App\Services\DataForSeo\DataForSeoClient;
use App\Services\Labs\LabsDiscovery;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class LabsDiscoveryCommand extends Command
{
    protected $signature = 'seo:labs-discovery
        {--site= : Only this site ID}
        {--kind=* : ranked_keywords, competitors (default: both)}
        {--force : Call again even if this month already has a snapshot}
        {--dry-run : List the calls and their highest cost without sending anything}';

    protected $description = 'Store this month\'s DataForSEO Labs ranked keywords and competing domains of each active site.';

    public function handle(LabsDiscovery $discovery, DataForSeoClient $client): int
    {
        $kinds = $this->option('kind') ?: LabsSnapshot::KINDS;
        if (array_diff($kinds, LabsSnapshot::KINDS) !== []) {
            $this->error('Unknown --kind; expected: '.implode(', ', LabsSnapshot::KINDS));

            return self::INVALID;
        }
        if (! $this->option('dry-run') && ! $client->isConfigured()) {
            $this->warn('DataForSEO is not configured; nothing sent.');

            return self::SUCCESS;
        }

        $sites = Site::withoutGlobalScopes()->active()->orderBy('id')
            ->when($this->option('site'), fn ($query, $id) => $query->whereKey((int) $id))->get();
        if ($this->option('site') && $sites->isEmpty()) {
            $this->error('No active site with this ID.');

            return self::FAILURE;
        }

        $monthStart = now()->utc()->startOfMonth();
        $exhaustedTeams = [];
        foreach ($sites as $site) {
            $market = $discovery->marketFor($site);
            if ($market === null) {
                $this->line("site {$site->id}: no market (primary locale or tracked keywords), skipped");

                continue;
            }
            foreach ($kinds as $kind) {
                $label = "site {$site->id} {$kind} ({$market}, {$discovery->targetFor($site)})";
                if (! $this->option('force') && LabsSnapshot::query()->where('site_id', $site->id)
                    ->where('kind', $kind)->where('fetched_at', '>=', $monthStart)->exists()) {
                    $this->line("{$label}: already collected this month");

                    continue;
                }
                if ($this->option('dry-run')) {
                    $this->line(sprintf('%s: up to %d rows, at most $%.4f', $label, $discovery->limit($kind), $discovery->estimateUsd($kind)));

                    continue;
                }
                if (isset($exhaustedTeams[$site->team_id])) {
                    continue;
                }

                try {
                    $snapshot = $discovery->discover($site, $kind, $market);
                    $this->info("{$label}: {$snapshot->items_count} rows");
                } catch (DataForSeoBudgetExceeded $e) {
                    $exhaustedTeams[$site->team_id] = true;
                    $this->warn("{$label}: monthly research budget reached, remaining calls of team {$site->team_id} skipped");
                } catch (Throwable $e) {
                    Log::channel('serp')->warning('Labs discovery failed', ['site_id' => $site->id, 'kind' => $kind, 'error' => $e->getMessage()]);
                    $this->warn("{$label}: failed ({$e->getMessage()})");
                }
            }
        }

        return self::SUCCESS;
    }
}
