<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\CspReportJournal;
use Illuminate\Console\Command;

class CspSummaryCommand extends Command
{
    protected $signature = 'csp:summary
                            {--extensions : Also list what browser extensions injected}
                            {--clear : Forget the reports once they are shown, to start a new observation}';

    protected $description = 'Summarise what the content security policy blocks, or would block while it is only observed';

    public function handle(CspReportJournal $journal): int
    {
        ['groups' => $groups, 'extensions' => $extensions, 'ignored' => $ignored] = $journal->summary();

        $this->line('Mode: '.(config('csp.enforce') ? 'blocking' : 'observation, nothing is blocked'));

        $rows = $this->option('extensions') ? [...$groups, ...$extensions] : $groups;

        if ($rows === []) {
            $this->info('No violation reported.');
        } else {
            $this->table(
                ['Directive', 'Blocked', 'Reports', 'First seen', 'Last seen', 'Pages'],
                array_map(fn (array $group) => [
                    $group['directive'],
                    $group['blocked'],
                    $group['count'],
                    $group['first_seen'],
                    $group['last_seen'],
                    implode("\n", $group['pages']),
                ], $rows),
            );
        }

        if ($extensions !== [] && ! $this->option('extensions')) {
            $this->line(array_sum(array_column($extensions, 'count')).' reports from browser extensions left out (--extensions lists them).');
        }

        if ($ignored > 0) {
            $this->warn("{$ignored} reports not recorded: the journal is full. Read it, then run again with --clear.");
        }

        if ($this->option('clear')) {
            $journal->clear();
            $this->info('Reports forgotten.');
        }

        return self::SUCCESS;
    }
}
