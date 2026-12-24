<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Exceptions\TascinxException;
use App\Services\Tascinx\TascinxClient;
use Illuminate\Console\Command;

/**
 * Checks the Tascinx integration against the live server.
 *
 * WHY THIS EXISTS
 * ───────────────
 * The key, its boards and the target board's columns all live in Tascinx, and
 * none of them can be validated by the test suite. A key without the board, a
 * read-only board or a board without a "done" column fails silently at publish
 * time — `tascinx:doctor` answers "is this actually wired up?" before that.
 *
 * It never prints the service key nor the base URL: its output ends up in
 * terminals, CI logs and chat transcripts.
 */
class TascinxDoctorCommand extends Command
{
    protected $signature = 'tascinx:doctor';

    protected $description = 'Check the Tascinx service key and the target board';

    /** Config key → environment variable, to name what is missing without echoing values. */
    private const REQUIRED = [
        'tascinx.enabled' => 'TASCINX_ENABLED',
        'tascinx.base_url' => 'TASCINX_BASE_URL',
        'tascinx.service_key' => 'TASCINX_SERVICE_KEY',
        'tascinx.board_id' => 'TASCINX_BOARD_ID',
    ];

    /** Column role Tascinx gives to its "done" column (ColumnRole in the Tascinx domain). */
    private const DONE_ROLE = 'done';

    public function handle(TascinxClient $client): int
    {
        if (! $client->isConfigured()) {
            $missing = array_values(array_filter(
                self::REQUIRED,
                fn (string $env, string $key): bool => ! config($key),
                ARRAY_FILTER_USE_BOTH,
            ));

            $this->error('Tascinx is disabled or incomplete.');
            $this->line('Set in the environment: '.implode(', ', $missing).'.');

            return self::FAILURE;
        }

        try {
            $whoami = $client->whoami();
            $boards = $client->boards();
        } catch (TascinxException $e) {
            $this->error('Cannot reach Tascinx: '.$e->getMessage());

            return self::FAILURE;
        }

        $boardId = (string) config('tascinx.board_id');

        $this->line('  actor  : '.($whoami['actor'] ?? '?'));
        $this->line('  scope  : '.($whoami['scope'] ?? '?'));
        $this->line('  boards : '.count($whoami['boards'] ?? []).' on this key');
        $this->newLine();

        $board = collect($boards)->first(fn (array $b): bool => strcasecmp((string) ($b['id'] ?? ''), $boardId) === 0);

        if ($board === null) {
            // list_boards only shows boards visible to the connector, while whoami
            // lists every board of the key: a board in the second but not the
            // first is hidden from the connector, and creating items there fails.
            $this->error(in_array(strtolower($boardId), array_map('strtolower', $whoami['boards'] ?? []), true)
                ? "Board {$boardId} is on this key but hidden from the connector."
                : "Board {$boardId} is not on this key.");

            return self::FAILURE;
        }

        $roles = array_map(fn (array $c): string => ($c['name'] ?? '?').' ('.($c['role'] ?? '?').')', $board['columns'] ?? []);

        $this->line('<comment>Board « '.($board['name'] ?? $boardId).' »</comment>');
        $this->line('  writable : '.(($board['writable'] ?? false) === true ? 'yes' : 'no'));
        $this->line('  columns  : '.($roles === [] ? 'none' : implode(', ', $roles)));
        $this->newLine();

        if (($board['writable'] ?? false) !== true) {
            $this->error('The key can read this board but not write to it.');

            return self::FAILURE;
        }

        if (! collect($board['columns'] ?? [])->contains('role', self::DONE_ROLE)) {
            $this->error('The board has no column with role « '.self::DONE_ROLE.' »: resolved cards would have nowhere to go.');

            return self::FAILURE;
        }

        $this->info('Tascinx is ready.');

        return self::SUCCESS;
    }
}
