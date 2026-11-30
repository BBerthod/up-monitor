<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\DeployEvent;
use App\Support\SecretRedactor;
use Illuminate\Console\Command;

class RedactDeployEventSecretsCommand extends Command
{
    protected $signature = 'deploy-events:redact-secrets
                            {--force : Write the redacted results (default is a dry run)}';

    protected $description = 'Mask credentials (git clone tokens, Bearer tokens, JWTs) already stored in '
        .'deploy_events.smoke_test_results. Dry run by default: it lists the affected ids, never the secret. '
        .'Idempotent.';

    public function handle(): int
    {
        $force = (bool) $this->option('force');
        $ids = [];

        DeployEvent::query()
            ->whereNotNull('smoke_test_results')
            ->select(['id', 'smoke_test_results'])
            ->chunkById(200, function ($events) use ($force, &$ids): void {
                foreach ($events as $event) {
                    $results = $event->smoke_test_results;

                    if (! is_array($results)) {
                        continue;
                    }

                    $redacted = SecretRedactor::redactArray($results);

                    if ($redacted === $results) {
                        continue;
                    }

                    $ids[] = $event->id;

                    if ($force) {
                        // Query-level update: leaves updated_at alone, the content is not a business change.
                        DeployEvent::query()
                            ->whereKey($event->id)
                            ->update(['smoke_test_results' => json_encode($redacted)]);
                    }
                }
            });

        if ($ids === []) {
            $this->info('No deploy event contains a secret.');

            return self::SUCCESS;
        }

        $this->line(count($ids).' deploy event(s) '.($force ? 'redacted' : 'to redact').': '.implode(', ', $ids));

        if (! $force) {
            $this->warn('Dry run: nothing was written. Re-run with --force to redact.');
        }

        return self::SUCCESS;
    }
}
