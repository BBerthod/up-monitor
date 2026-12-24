<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Connection
    |--------------------------------------------------------------------------
    |
    | Base URL is the bare origin of the Tascinx server: the client appends
    | /svc/whoami and /mcp itself.
    |
    | The service key is a secret: it is only ever sent as a Bearer header and
    | never written to a log, an exception message or a command output.
    |
    | The integration is OFF by default: without an explicit TASCINX_ENABLED=true
    | nothing is published, so a fresh install or a test run never talks to a
    | real board. Run `php artisan tascinx:doctor` to check the wiring.
    |
    */

    'enabled' => env('TASCINX_ENABLED', false),

    'base_url' => env('TASCINX_BASE_URL'),

    'service_key' => env('TASCINX_SERVICE_KEY'),

    // The one board Up publishes to. A service key can open several boards;
    // this pins which of them receives the cards.
    'board_id' => env('TASCINX_BOARD_ID'),

    'timeout' => (int) env('TASCINX_TIMEOUT', 10),

    /*
    |--------------------------------------------------------------------------
    | Promotion policy — which insights become cards
    |--------------------------------------------------------------------------
    |
    | Same rule as the Vikunja integration, same defaults: Up stays the inbox,
    | the board receives WORK. A problem earns a card by PERSISTING, measured
    | from vikunja_task_links.first_seen_at (shared by both boards), never from
    | insights.detected_at, which every detector run resets.
    |
    */

    'promotion' => [

        // Only these severities are ever promoted automatically. WARNING stays
        // manual — the board button on the triage card.
        'severities' => ['critical'],

        'persistence_hours' => (int) env('TASCINX_PERSISTENCE_HOURS', 6),

        // A real deadline, no self-resolution: waiting would only shorten the
        // runway to act. See config/vikunja.php for the reasoning per type.
        'immediate_types' => [
            'ssl_expiry',
            'domain_expiry',
            'outdated_cms',
            'warming_disabled',
            'deploy_rollback_failed',
        ],

        // Resolve on their own most of the time: a card only once they have
        // clearly outlived a blip.
        'transient_types' => [
            'uptime_incident',
            'server_health',
            'heartbeat_missed',
            'heartbeat_failed',
        ],

        'transient_persistence_hours' => (int) env('TASCINX_TRANSIENT_PERSISTENCE_HOURS', 24),

        // Never promoted automatically, whatever their severity or age. A site
        // without a Vikunja project says nothing about work for Tascinx.
        'never_types' => [
            'vikunja_unmapped_site',
            // /monitor findings live in the /monitor report: acknowledged or
            // snoozed in Up, never turned into cards.
            'monitor_finding',
        ],

        // Flood guard: a dead server or an expired wildcard certificate must
        // not create thirty cards in one sweep. The overflow follows next time.
        'max_per_run' => (int) env('TASCINX_MAX_PER_RUN', 5),
    ],

    /*
    |--------------------------------------------------------------------------
    | Send to an agent
    |--------------------------------------------------------------------------
    |
    | "Send to Claude" / "Send to Codex" on an insight or a recommendation:
    | Up creates a card in the to-do column of the @claude board and labels it
    | `projet: …`, `sphère: …` and `orca: <agent>-<host>`. A relay on the user's
    | Mac reads that column and starts the agent in Orca; Up expects no answer.
    |
    | The feature is on only when the integration is enabled, claude_board_id and
    | sphere are filled, and the team's own Tascinx switch is on.
    |
    */

    'agent' => [

        // The @claude board (list_boards shows its id).
        'claude_board_id' => env('TASCINX_CLAUDE_BOARD_ID'),

        // Where the relay starts the agent: `mac` or `serveur`.
        'host' => env('TASCINX_AGENT_HOST', 'mac'),

        // Value of the `sphère: …` label. No default: an empty value switches the feature off.
        'sphere' => env('TASCINX_AGENT_SPHERE'),

        // Site alias => name of the Orca project (the `projet: …` label). A site
        // missing from this map uses its own alias as project name, so list here
        // only the sites whose Orca project is named differently, e.g.
        //   'shop-fr' => 'shop',
        'projects' => [],

        // Project of an insight without a site (server, monitor…).
        'fallback_project' => 'up',
    ],

    /*
    |--------------------------------------------------------------------------
    | Reconciliation
    |--------------------------------------------------------------------------
    */

    'reconcile' => [
        // A problem not seen for this long is resolved, and its card is moved
        // to the done column. Generous on purpose: detectors delete their
        // insights before re-inserting them, and no detector leaves a two-hour hole.
        'resolved_after_hours' => (int) env('TASCINX_RESOLVED_AFTER_HOURS', 2),

        // Grace period before a recurring problem earns a NEW card, so a card
        // closed in the morning is not recreated the same afternoon.
        'reopen_cooldown_hours' => (int) env('TASCINX_REOPEN_COOLDOWN_HOURS', 24),
    ],

];
