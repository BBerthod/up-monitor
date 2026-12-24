<?php

return [
    'url_inspection' => [
        'daily_budget_per_site' => 200,
        'min_interval_days' => 7,
    ],
    'search_updates' => [
        'google_feed_url' => 'https://status.search.google.com/incidents.json',
    ],
    'ai_referrals' => [
        // AI referral domains evolve; maintain the list here.
        'sources' => [
            'chatgpt.com', 'chat.openai.com', 'perplexity.ai', 'www.perplexity.ai',
            'gemini.google.com', 'copilot.microsoft.com', 'claude.ai', 'you.com',
            'phind.com', 'chat.mistral.ai', 'deepseek.com', 'chat.deepseek.com',
            'meta.ai', 'grok.com',
        ],
    ],
    'keyword_serp' => [
        // Ignore stale captures when producing actionable SERP insights.
        'insight_max_snapshot_age_days' => 35,
        // Surface Google blocks only where our organic result is competitive.
        'feature_outrank_max_position' => 5,
        // Bound monthly provider spending of each team before dispatching paid checks.
        'budget_monthly_usd' => (float) env('KEYWORD_SERP_BUDGET_USD', 7),
        // Slow lower-priority tiers before suspending daily checks.
        'stretch_steps' => ['monthly' => [30, 45, 60], 'weekly' => [7, 10, 14]],
        // Base price per page; SERP estimates also include one fixed verification page per task.
        'cost_per_serp_page_usd' => 0.0006,
        // Brand queries rank first without effort: keep at most this many weekly checks per site, pause the rest.
        'brand_weekly_max' => 2,
        // Reserve frequent checks for each site's highest-priority eligible keywords.
        'daily_slots_per_site' => 10,
        // Daily checks go to keywords whose last known position is in this window: nothing to gain at 1 or 2, or beyond 30.
        'daily_position_window' => [3, 30],
        // Keep recently visible keywords eligible even when impressions disappear.
        'eligibility_weeks' => 8,
        // Recalculate due dates consistently when a keyword changes tier.
        'intervals_days' => ['daily' => 1, 'weekly' => 7, 'monthly' => 30],
        'providers' => [
            'daily' => 'dataforseo',
            'weekly' => 'dataforseo',
            'monthly' => 'dataforseo',
        ],
        'depth_short_max_position' => 7,
        'depth_default' => 20,
        'retention_days' => [
            // Bound detailed result growth while keeping six months of competitor history.
            'serp_results' => (int) env('SERP_RESULTS_RETENTION_DAYS', 180),
            // Keep over a year of positions and features for seasonal comparisons.
            'serp_snapshots' => 400,
            // Preserve the spending ledger beyond a year for budget reconciliation.
            'serp_tasks' => 400,
            // Keep daily Search Console positions for year-on-year comparisons.
            'tracked_keyword_daily' => 400,
        ],
        // Ignore low-volume queries when building the initial tracking list.
        'seed_min_impressions' => (int) env('KEYWORD_SEED_MIN_IMPRESSIONS', 10),
        // SERP health ignores keywords below this many Search Console impressions over its
        // seven-day window: a few impressions often come from a local pack or a mobile result
        // that a national desktop capture cannot show.
        'health_min_impressions' => 20,
        // Seed queries ranking up to this position: 21 to 50 are the ones worth pushing up.
        'seed_max_position' => 50,
        // Third-party brand terms (whole words) never worth tracking when seeding.
        'seed_blocked_terms' => [],
        // Bound automatic seeding so each site keeps a manageable active list.
        'weekly_cap_per_site' => 100,
        // Treat keywords as one intent only when Google ranks enough of the same pages for both.
        'cluster_min_shared_urls' => 5,
        // Bound Search Console pagination and the duration of a daily run.
        'gsc_daily_max_rows' => 100000,
        // Re-read recent days because Search Console revises its figures.
        'gsc_daily_refresh_days' => 10,
        // Keep path routing and provider country/language identifiers in one place.
        'markets' => [
            'en' => ['location_code' => 2840, 'language_code' => 'en', 'gsc_country' => 'usa', 'path_prefix' => '', 'path_aliases' => ['en']],
            'de' => ['location_code' => 2276, 'language_code' => 'de', 'gsc_country' => 'deu', 'path_prefix' => 'de'],
            'fr' => ['location_code' => 2250, 'language_code' => 'fr', 'gsc_country' => 'fra', 'path_prefix' => 'fr'],
            'es' => ['location_code' => 2724, 'language_code' => 'es', 'gsc_country' => 'esp', 'path_prefix' => 'es'],
            'it' => ['location_code' => 2380, 'language_code' => 'it', 'gsc_country' => 'ita', 'path_prefix' => 'it'],
            'nl' => ['location_code' => 2528, 'language_code' => 'nl', 'gsc_country' => 'nld', 'path_prefix' => 'nl'],
            'pt' => ['location_code' => 2076, 'language_code' => 'pt', 'gsc_country' => 'bra', 'path_prefix' => 'pt'],
            'en-CA' => ['location_code' => 2124, 'language_code' => 'en', 'gsc_country' => 'can', 'path_prefix' => 'ca'],
            'en-GB' => ['location_code' => 2826, 'language_code' => 'en', 'gsc_country' => 'gbr', 'path_prefix' => 'uk'],
        ],
    ],

    // DataForSEO calls outside rank tracking (Labs, keyword metrics, on-demand SERP). They have
    // their own ledger (dataforseo_spends) and monthly cap per team, so research never slows down
    // the rank checks guarded by keyword_serp.budget_monthly_usd.
    'dataforseo' => [
        'research_budget_monthly_usd' => (float) env('DATAFORSEO_RESEARCH_BUDGET_USD', 15),
        'labs' => [
            // Rows requested per call; DataForSEO bills each returned row.
            'ranked_keywords_limit' => (int) env('DATAFORSEO_LABS_RANKED_KEYWORDS_LIMIT', 500),
            'competitors_limit' => (int) env('DATAFORSEO_LABS_COMPETITORS_LIMIT', 50),
            // Public price checked on 2026-12-08, used for the pre-call budget estimate only.
            'cost_per_task_usd' => 0.012,
            'cost_per_row_usd' => 0.00012,
        ],
        // Highest cost per call, checked against the budget before sending (public prices,
        // 2026-12-08): Google Ads search volume is billed per task of up to 1,000 keywords,
        // Labs keyword difficulty per task plus per keyword.
        'keyword_metrics' => [
            'search_volume_cost_per_task_usd' => 0.075,
            'difficulty_cost_per_task_usd' => 0.01,
            'difficulty_cost_per_keyword_usd' => 0.0001,
        ],
        // POST /api/serp/overlap: a side reuses a tracked keyword's snapshot or a stored on-demand
        // check younger than max_age_days; otherwise one live top 10 check, about $0.004 with
        // resolve_poisoned_results (public price 2026-12-08), checked at estimate_usd.
        'serp_overlap' => [
            'max_age_days' => (int) env('DATAFORSEO_SERP_OVERLAP_MAX_AGE_DAYS', 30),
            'estimate_usd' => 0.005,
        ],
        // POST /api/keywords/research: Labs keyword_ideas (seeds, match broad or phrase),
        // keyword_suggestions (seeds, match contains, one task per seed) or keywords_for_site
        // (domain), estimated with labs.cost_per_task_usd and labs.cost_per_row_usd (public price
        // checked 2026-12-18: $0.012 per task + $0.00012 per returned keyword). An identical research
        // younger than cache_days is served from the database; an identical research in flight
        // is waited for at most lock_wait_seconds, then refused with 409.
        'keyword_research' => [
            'cache_days' => 30,
            'lock_wait_seconds' => 30,
        ],
    ],

    // Dedicated Cervyn dead-man route; both explicit IDs are required. No CLI profile or topic lives here.
    'cervyn_oncall' => [
        'heartbeat_id' => env('CERVYN_HEARTBEAT_ID'),
        'channel_id' => env('CERVYN_HEARTBEAT_NTFY_CHANNEL_ID'),
    ],

    // How long monitors are silenced after a Dokploy deploy event (in minutes).
    'deploy_silence_minutes' => (int) env('DEPLOY_SILENCE_MINUTES', 10),

    // LOT4.2 server correlation — window (seconds) during which monitor-down alerts for
    // the same server are collapsed: the first deliverable alert fires immediately,
    // subsequent alerts extend the window and are deferred for open, unnotified incidents.
    'server_correlation_window_seconds' => (int) env('SERVER_ALERT_CORRELATION_WINDOW', 120),

    // Count open availability incidents on active monitors of a server, excluding TIMEOUT
    // (latency), including incidents awaiting an alert rather than only those notified.
    // At or above this threshold, discard deferred alerts only if a site down alert was
    // dispatched within max(correlation window, heartbeat max age), or an unacknowledged
    // server heartbeat insight has notified_at set. Otherwise retry to avoid a silent outage.
    'server_correlation_storm_threshold' => (int) env('SERVER_ALERT_STORM_THRESHOLD', 3),

    // Only a recent, unacknowledged lost heartbeat can suppress site alerts.
    'server_heartbeat_correlation_max_age_seconds' => (int) env('SERVER_HEARTBEAT_CORRELATION_MAX_AGE_SECONDS', 900),

    // How long server metric rows are kept before PruneServerMetrics deletes them.
    'server_metrics_retention_days' => (int) env('SERVER_METRICS_RETENTION_DAYS', 30),

    // Ingest issues (events grouped by fingerprint): minimum delay between two notifications for the
    // same issue, and days without occurrence before an open issue is resolved automatically.
    'ingest_issue_renotify_minutes' => (int) env('INGEST_ISSUE_RENOTIFY_MINUTES', 60),
    'ingest_issue_auto_resolve_days' => (int) env('INGEST_ISSUE_AUTO_RESOLVE_DAYS', 7),

    // How long container metrics, events, and removed services are kept before PruneContainerData deletes them.
    'container_metrics_retention_days' => (int) env('CONTAINER_METRICS_RETENTION_DAYS', 30),
    'container_events_retention_days' => (int) env('CONTAINER_EVENTS_RETENTION_DAYS', 90),
    'container_removed_retention_days' => (int) env('CONTAINER_REMOVED_RETENTION_DAYS', 7),

    // How long /monitor run reports (monitor_reports) are kept before PruneMonitorReports deletes them.
    'monitor_reports' => [
        'retention_days' => (int) env('MONITOR_REPORTS_RETENTION_DAYS', 400),
    ],

    // KPI snapshot retention. Deliberately the widest window in this file:
    // the table holds the daily health_score that trends are narrated from,
    // and the 28-day series that year-on-year comparison reads. Several sites
    // here have a seasonal shape, and a shorter window would hide last year's
    // peak exactly when it is being compared against. 400 days keeps a full
    // year plus a month of margin.
    'kpi_snapshots' => [
        'retention_days' => (int) env('KPI_SNAPSHOTS_RETENTION_DAYS', 400),
    ],

    // Search-visibility trend (SeoTrendService). Compares two 28-day GSC
    // snapshots; clicks are preferred, impressions are the fallback, below both
    // minimums the site has too little volume to read a trend from.
    'seo_trend' => [
        'min_clicks' => (int) env('SEO_TREND_MIN_CLICKS', 30),
        'min_impressions' => (int) env('SEO_TREND_MIN_IMPRESSIONS', 100),
        'previous_days' => (int) env('SEO_TREND_PREVIOUS_DAYS', 28),
        'previous_tolerance_days' => (int) env('SEO_TREND_PREVIOUS_TOLERANCE_DAYS', 3),
        // Oldest "current" snapshot still usable; beyond it the metric is skipped.
        'current_max_age_days' => (int) env('SEO_TREND_CURRENT_MAX_AGE_DAYS', 7),
        'yoy_days' => (int) env('SEO_TREND_YOY_DAYS', 364),
        'level_small_pct' => (float) env('SEO_TREND_LEVEL_SMALL_PCT', 10),
        'level_strong_pct' => (float) env('SEO_TREND_LEVEL_STRONG_PCT', 25),
    ],

    // Domain expiry (RDAP) job: pause in milliseconds between two sites, so the daily run
    // does not trip the RDAP servers' rate limits (rdap.org answered 429 to a 3-second burst).
    'domain_expiry' => [
        'delay_ms' => (int) env('DOMAIN_EXPIRY_DELAY_MS', 1000),
    ],

    // Timeout (seconds) of the TLS handshake HttpChecker opens to read the certificate expiry.
    'ssl_probe_timeout_seconds' => (int) env('SSL_PROBE_TIMEOUT_SECONDS', 10),

    'notification_cooldown_minutes' => env('NOTIFICATION_COOLDOWN_MINUTES', 5),

    // Anti-flapping: when a new failure occurs within this many minutes after an
    // incident was resolved, the resolved incident is REOPENED instead of creating
    // a new one. This collapses rapid down/up oscillations into a single incident
    // and prevents notification spam. Set to 0 to disable (every failure = new incident).
    'flap_window_minutes' => (int) env('FLAP_WINDOW_MINUTES', 10),

    // Availability failure confirmation (HTTP monitors only). When a check fails
    // while the monitor has no open availability incident, RunCheck re-checks it
    // `retries` times, `delay_seconds` apart, before recording the failure: one
    // successful re-check records the monitor UP (no incident, no alert). Each
    // re-check is a delayed RunCheck job, so no worker sleeps in between.
    // alert_after_failures still applies after the incident is opened. 0 retries
    // disables the confirmation.
    'availability_confirmation' => [
        'retries' => (int) env('MONITOR_CONFIRMATION_RETRIES', 2),
        'delay_seconds' => (int) env('MONITOR_CONFIRMATION_DELAY_SECONDS', 10),
    ],

    // Inbox grouping of a shared outage: a confirmed incident joins the team's open uptime
    // insight of the same cause when it started less than this many minutes from the first
    // or latest incident of that insight, instead of creating its own. Sites are checked
    // every 1 to 5 minutes and a cache (Cloudflare) hides the failure of some for a while:
    // on 14/12 the widest gap between two consecutive starts was 15 min. 0 disables grouping.
    'uptime_insight' => [
        'group_window_minutes' => (int) env('UPTIME_INSIGHT_GROUP_WINDOW_MINUTES', 20),
    ],

    // Notification flap dampening. Distinct from flap_window_minutes above, which
    // collapses incident *rows*. This only mutes down/up *alerts* when a monitor
    // opens many incidents in a longer window (e.g. timeout → recover → timeout
    // every 10–30 min all night). Incidents, checks, SLA and the inbox are unchanged.
    // min_incidents 0 disables the feature.
    'flapping' => [
        'min_incidents' => (int) env('MONITOR_FLAP_MIN_INCIDENTS', 4),
        'window_minutes' => (int) env('MONITOR_FLAP_WINDOW_MINUTES', 120),
        'stable_minutes' => (int) env('MONITOR_FLAP_STABLE_MINUTES', 30),
    ],

    // Minimum reference-period volume for SEO variation alerts (WhatChangedService
    // traffic/position/CTR insights and KpiRegressionDetector incidents). Below it a
    // percentage swing is noise (wexample.fr going 1 -> 10 impressions/day raised
    // "position 8.6 -> 26.4" and "-35 % users"): no variation alert is raised.
    // Impressions: GSC impressions_28d of the reference (previous) period; GA4 users:
    // users_28d of the reference period. 0 disables the gate.
    'seo_alert_min_impressions' => (float) env('SEO_ALERT_MIN_IMPRESSIONS', 100),
    'seo_alert_min_users' => (float) env('SEO_ALERT_MIN_USERS', 200),

    // Business KPI regression thresholds (percentage, negative = decrease).
    // Minor: -10% over 7 days; Major: -25% over 7 days OR -40% over 30 days.
    'kpi_regression_minor_7d' => (float) env('KPI_REGRESSION_MINOR_7D', -10),
    'kpi_regression_major_7d' => (float) env('KPI_REGRESSION_MAJOR_7D', -25),
    'kpi_regression_major_30d' => (float) env('KPI_REGRESSION_MAJOR_30D', -40),

    // Position dilution: a worse average position is not a ranking loss when
    // Google simply started showing the site on many new distant queries.
    // A position_28d incident is suppressed when clicks_28d has not dropped by
    // more than this percentage versus its comparison baseline AND impressions_28d
    // has increased. An already-open incident still resolves when the metric
    // itself recovers.
    'kpi' => [
        'position_dilution_max_clicks_drop_pct' => (float) env('KPI_POSITION_DILUTION_MAX_CLICKS_DROP_PCT', 10),

        // TTFB regressions. The nightly median TTFB swings by more than 30 % with
        // no outage behind it on sites answering in 30-200 ms, so the percentage
        // thresholds above are not enough on their own. A ttfb_p50_ms rise is a
        // regression only when it ALSO clears, over its baseline:
        //  - this many milliseconds, per severity (a +150 % rise of +90 ms is no
        //    regression at all; a +130 ms rise is minor at most);
        //  - and holds over this many consecutive collections (1 = alert on the
        //    first one, like the other KPIs).
        'ttfb_min_increase_ms' => [
            'minor' => (float) env('KPI_TTFB_MINOR_MIN_INCREASE_MS', 100),
            'major' => (float) env('KPI_TTFB_MAJOR_MIN_INCREASE_MS', 150),
        ],
        'ttfb_confirmations' => (int) env('KPI_TTFB_CONFIRMATIONS', 2),

        // A webhook channel usually wakes an agent on the other side, one run per
        // alert. Minor KPI regressions reach the other channels only.
        'minor_alerts_to_webhooks' => (bool) env('KPI_MINOR_ALERTS_TO_WEBHOOKS', false),
    ],

    // Composite health-score dimension weights. Search position is not a
    // dimension any more (see SeoTrendService); the three below are relative
    // and are renormalised over the dimensions that have data.
    // Override via env to tune per-environment without touching code.
    'health_score' => [
        'weights' => [
            'uptime' => (float) env('HEALTH_WEIGHT_UPTIME', 0.40),
            'perf' => (float) env('HEALTH_WEIGHT_PERF', 0.20),
            'ttfb' => (float) env('HEALTH_WEIGHT_TTFB', 0.10),

            // Monetization — only applied to sites that declare an ad network or
            // a merchant. On every other site this weight is REDISTRIBUTED across
            // the three dimensions above rather than counted as neutral, so a
            // brochure site is not marked down for earning nothing.
            //
            // 0.15 is deliberately below uptime: revenue is the outcome that matters
            // most, but it is also the noisiest signal and the one most often
            // missing, so it informs the grade without dominating it.
            'monetization' => (float) env('HEALTH_WEIGHT_MONETIZATION', 0.15),
        ],

        // SEO data quality settings used during KPI collection.
        'seo' => [
            // Minimum impressions for a GSC query row to be included in the
            // cleaned position (position_clean_28d) computed inside KpiCollector::collectGsc().
            // Filters out phantom / spam queries (typically position 60-98, 0 clicks)
            // that drag the average position to 60+ (wexample.com), a defect that gave an unjustified health grade of F.
            // Set to 0 to disable filtering and revert to the raw aggregate position. position_28d itself is the raw GSC site position.
            'position_min_query_impressions' => (int) env('HEALTH_SEO_POSITION_MIN_IMPRESSIONS', 10),
        ],
    ],

    // Rolling windows used by HealthScoreService so a single noisy night
    // (slow TTFB at 03:00, one weak PSI worker) cannot collapse the grade.
    'health' => [
        'ttfb_window_days' => (int) env('HEALTH_TTFB_WINDOW_DAYS', 7),
        'perf_window_days' => (int) env('HEALTH_PERF_WINDOW_DAYS', 7),
        // Newest Lighthouse run older than this (days) is ignored when the window is empty:
        // the perf dimension is then dropped instead of scoring a stale measurement.
        'perf_max_age_days' => (int) env('HEALTH_PERF_MAX_AGE_DAYS', 30),
        // Age of the scheduler heartbeat (cache key scheduler:last_tick_at, written every
        // minute) above which /api/health reports the scheduler as stopped.
        'scheduler_tick_threshold_seconds' => (int) env('HEALTH_SCHEDULER_TICK_THRESHOLD', 300),
    ],

    // Striking-distance SEO opportunity detection thresholds.
    // Queries in position min_position..max_position with at least min_impressions
    // impressions over 28 days are scored; the top_n are surfaced as Insights.
    // min_impressions is an absolute threshold per query+page: 100 was only reached by the biggest site.
    'striking_distance' => [
        'min_position' => (int) env('STRIKING_MIN_POSITION', 11),
        'max_position' => (int) env('STRIKING_MAX_POSITION', 20),
        'min_impressions' => (int) env('STRIKING_MIN_IMPRESSIONS', 20),
        'top_n' => (int) env('STRIKING_TOP_N', 20),
    ],

    // WhatChangedService — week-over-week KPI diff settings.
    'what_changed' => [
        // Relative change threshold (%) below which a delta is considered noise.
        'significance_pct' => (float) env('WHAT_CHANGED_SIGNIFICANCE_PCT', 10),
        // Fraction of sites that must move in position the same week to flag a probable Google core update.
        'core_update_site_fraction' => (float) env('CORE_UPDATE_SITE_FRACTION', 0.5),
        // Minimum sites required before core-update detection is meaningful.
        'core_update_min_sites' => (int) env('CORE_UPDATE_MIN_SITES', 4),

        // TRAFFIC_CHANGE declines on GSC clicks and GA4 users must reach this relative
        // drop (%). GSC impressions declines never fire (Google's count drifts freely).
        'traffic_change' => [
            'min_decline_pct' => (float) env('WHAT_CHANGED_TRAFFIC_MIN_DECLINE_PCT', 30),

            // A GA4 users decline that exceeds the decline of engaged sessions (sessions x
            // engagement rate) by at least this many points is diluted by robots leaving
            // the reference window: flagged likely non-human, WARNING only if the engaged
            // sessions themselves fell by min_decline_pct.
            'non_human_gap_pts' => (float) env('WHAT_CHANGED_TRAFFIC_NON_HUMAN_GAP_PTS', 20),

            // A GA4 users decline whose lost sessions viewed at most this fraction of the
            // pages per session of the sessions kept is likely non-human (INFO). 0 disables.
            'non_human_pages_ratio' => (float) env('WHAT_CHANGED_TRAFFIC_NON_HUMAN_PAGES_RATIO', 0.5),
        ],

        // A clicks or position decline is re-judged against the site's typical day: the
        // median of the daily GSC series over lookback_days (from the site's first day of
        // data, up to the end of the reference week). A reference inflated by a few days
        // of burst then gives no WARNING. Needs min_baseline_days of history.
        'spike_reference' => [
            'lookback_days' => (int) env('WHAT_CHANGED_SPIKE_LOOKBACK_DAYS', 90),
            'min_baseline_days' => (int) env('WHAT_CHANGED_SPIKE_MIN_BASELINE_DAYS', 14),
        ],

        // Absolute volume floor per metric — a delta is ignored unless max(current, previous)
        // reaches this value. Kills noise from near-zero-traffic sites where a move from 3→2
        // clicks (-33%) fires a WARNING that carries no actionable signal.
        //
        // For position_28d and ctr_28d these metrics have no "volume" of their own;
        // the floor is checked against the site's GSC impressions (the proxy that best
        // indicates whether the ranking signal is statistically meaningful).
        'min_volume' => [
            'clicks_28d' => (float) env('WHAT_CHANGED_MIN_CLICKS', 10),
            'impressions_28d' => (float) env('WHAT_CHANGED_MIN_IMPRESSIONS', 100),
            'users_28d' => (float) env('WHAT_CHANGED_MIN_USERS', 50),
            // 30 impressions over 28 days was far too low for an average position: a
            // site at ~146 impressions / 28 days (0 clicks) fired "Avg position declined
            // 8.6 -> 26.4" because 2 to 7 impressions a day make the mean swing with every
            // single ranked query. Same reasoning and value as ctr_28d below: 1000
            // impressions over the window (≈ 36/day) before a position move means anything.
            'position_28d' => (float) env('WHAT_CHANGED_MIN_POSITION_IMPRESSIONS', 1000),

            // 100 impressions over 28 days (≈ 3/day) proved an order of magnitude too
            // low: plants-example.fr fired "CTR -90.9% (0.5% -> 0.0%)" off a SINGLE
            // lost click (255 impressions / 28 days ≈ 9/day, 0 clicks all month), and
            // toolsexample.com fired "CTR -43.2% (0.0% -> 0.0%)" — a percentage change
            // between two values that both display as zero. 1000 impressions over the
            // window (≈ 36/day) is the point where one click stops moving CTR by tens
            // of percent. See also min_clicks below, which is the real gate.
            'ctr_28d' => (float) env('WHAT_CHANGED_MIN_CTR_IMPRESSIONS', 1000),
        ],

        // Additional gate for position_28d only: the site position is averaged over a pool
        // of queries, and min_volume.position_28d looks at the site's TOTAL impressions
        // while the pool can be a handful of them (seen: 4.5 -> 38.5 on 1 to 5 impressions
        // behind the number). No POSITION_CHANGE when, in either week, the mean of the
        // impressions the position was computed over (kpi snapshot meta
        // impressions_considered) is below this value, over 28 days. Snapshots captured
        // before that field existed are not gated by it.
        'position_min_considered_impressions' => (float) env('WHAT_CHANGED_MIN_POSITION_CONSIDERED_IMPRESSIONS', 100),

        // Additional gate for ctr_28d only: a click-through RATE is uninterpretable
        // without clicks to rate. Impressions alone let a 1 -> 0 click move register as
        // a -100% CTR collapse. Requiring a real click baseline is what actually kills
        // this class of false positive; the impression floor above only bounds it.
        'min_ctr_clicks' => (float) env('WHAT_CHANGED_MIN_CTR_CLICKS', 10),

        // A CTR decline measured against fewer reference-week clicks (clicks_28d) than
        // this is filed INFO, not WARNING. Unknown reference clicks keep the WARNING.
        'ctr_warning_min_reference_clicks' => 20,

        // A CTR decline is filed INFO when impressions rose and the current clicks are at
        // least this fraction of the reference week's: the rate is diluted, clicks are
        // stable. 0.95 is half of the default 10 % significance threshold: with at most 5 %
        // of the clicks gone, a 10 % CTR drop needs impressions up by 5.5 % or more, so
        // the impressions always explain at least half of the drop.
        'ctr_dilution_min_clicks_ratio' => 0.95,

        // IMPLAUSIBLE TRAFFIC SURGE
        // A jump in GA4 users is only good news if search demand moved with it. When
        // users explode while GSC clicks stay flat or fall, the extra sessions did not
        // come from search — the usual explanation is bot traffic, and filing that as a
        // cheerful INFO actively misleads the operator.
        //
        // Measured in production on wexample.com: users +359% (1669 -> 7662) while GSC
        // clicks went -14% (5 -> 4.3) and impressions barely moved (+3.6%). The detector
        // reported "Users +416%" as INFO.
        //
        // A surge at or above surge_pct whose corroborating GSC clicks fail to rise by at
        // least corroboration_pct is re-filed as WARNING — to be investigated, not
        // celebrated. Set surge_pct to 0 to disable.
        'implausible_surge' => [
            'surge_pct' => (float) env('WHAT_CHANGED_SURGE_PCT', 100),
            'corroboration_pct' => (float) env('WHAT_CHANGED_SURGE_CORROBORATION_PCT', 10),
        ],

        // LOW ENGAGEMENT = PROBABLY NOT HUMAN
        // GA4 engagement rate (ga4.engagement_rate_28d) is a PERCENTAGE from 0 to 100.
        // Below this value, a rise in GA4 users is not growth: the insight is kept but
        // flagged likely_non_human, and no longer counts as a gain. Same rule as the
        // Users card in the UI (LOW_ENGAGEMENT_RATE in resources/js/Types/kpiHistory.ts):
        // the rate rounded to one decimal, strictly below this value. Set to 0 to disable.
        'low_engagement_rate' => (float) env('WHAT_CHANGED_LOW_ENGAGEMENT_RATE', 10),
    ],

    // SEO alerts — push WARNING/CRITICAL insights to notification channels.
    'seo_alerts' => [
        // Max SEO alerts dispatched per team per run (anti-spam). CRITICAL prioritised.
        'max_per_run' => (int) env('SEO_ALERTS_MAX_PER_RUN', 10),

        // Insight types allowed to reach an EMAIL channel. Only one channel type is
        // active in production today, and every other insight category (SEO, revenue,
        // affiliation, warming...) already has an independent visibility path via the
        // Vikunja inbox projection, notified_at or not. Restricting to the genuinely
        // time-critical categories (a server in distress, a site down, or a critical
        // scheduled task no longer running) keeps email as an interrupt channel instead
        // of a daily digest nobody reads.
        // Non-email channel types (Slack, webhook, ...) are not restricted by this list.
        'email_alertable_types' => [
            \App\Enums\InsightType::SERVER_HEALTH->value,
            \App\Enums\InsightType::UPTIME_INCIDENT->value,
            \App\Enums\InsightType::HEARTBEAT_MISSED->value,
            \App\Enums\InsightType::HEARTBEAT_FAILED->value,
        ],
    ],

    // Content decay detection — identifies pages losing organic traffic over time.
    // Decay is measured by comparing the AVERAGE of the last comparison_period_days
    // of snapshots ("current") against the average of the older snapshots within
    // the look-back window ("baseline") — a rolling 4-week-vs-4-week style
    // comparison, not two single points. See ContentDecayService docblock.
    'content_decay' => [
        // Minimum impressions (per collection run) required to track a page.
        // Pages below this threshold produce unreliable decay signals.
        'min_impressions' => (int) env('DECAY_MIN_IMPRESSIONS', 50),

        // How far back (days) to look for the baseline snapshots (12 weeks default).
        'window_days' => (int) env('DECAY_WINDOW_DAYS', 84),

        // Length (days) of each averaging window compared against the other —
        // "current" is the last N days, "baseline" is everything older than
        // that within window_days. Mirrors GSC's own 4-week comparison view.
        'comparison_period_days' => (int) env('DECAY_COMPARISON_PERIOD_DAYS', 28),

        // Minimum age gap (days) between the oldest baseline and newest current
        // snapshot before raising a decay signal — prevents false positives
        // during bootstrap.
        'min_history_days' => (int) env('DECAY_MIN_HISTORY_DAYS', 14),

        // Click decline percentage (relative) required to flag a page as decayed.
        // Must coincide with an absolute impressions drop to filter CTR-only shifts.
        'threshold_pct' => (float) env('DECAY_THRESHOLD_PCT', 30),

        // Minimum average baseline clicks required before a decline is even
        // considered. Below this, losing a single click reads as "-100 %"
        // without being a meaningful content-decay signal (e.g. 1 → 0 clicks).
        'min_click_volume' => (float) env('DECAY_MIN_CLICK_VOLUME', 5),

        // Baseline clicks per WEEK required (page_metrics rows are 28-day aggregates,
        // so the baseline average is divided by comparison_period_days / 7).
        'min_weekly_clicks' => (float) env('DECAY_MIN_WEEKLY_CLICKS', 10),

        // The page must lose at least this many percentage points MORE than the whole
        // site's GSC clicks lost over the same windows (kpi_snapshots clicks_28d).
        // A page at -74 % while the site is at -80 % is seasonality, not decay.
        // Ignored when the site has no usable history.
        'site_relative_margin' => (float) env('DECAY_SITE_RELATIVE_MARGIN', 20),
    ],

    // Lighthouse performance regression detection.
    //
    // The score thresholds are hardcoded in PerfRegressionDetector (10 pts = WARNING,
    // 20 pts = CRITICAL); what lives here is the NOISE FLOOR for the Core Web Vitals.
    //
    // Without a floor, any upward tick of a metric already sitting above Google's
    // "poor" threshold fires an insight — production produced titles such as
    // "LCP worsened (4953 → 4953)" (delta 0 ms) and "(4080 → 4082)" (2 ms), which
    // drowned the real signals. A vital must now worsen by BOTH a relative and an
    // absolute amount to count: relative alone flags 2 ms moves on fast pages,
    // absolute alone flags irrelevant 300 ms moves on a 12 s page.
    'perf_regression' => [
        // BASELINE. The latest audits are judged against the MEDIAN of the baseline_runs
        // audits that precede them (at least min_baseline_runs, otherwise the delta rules
        // stay silent), and the score / LCP / CLS must be degraded past the thresholds
        // below in ALL of the last consecutive_runs audits. A single noisy PSI run is
        // neither a baseline nor a verdict. The absolute LCP level alert needs no
        // baseline but must also be breached in all of the last consecutive_runs audits.
        'baseline_runs' => (int) env('PERF_BASELINE_RUNS', 5),
        'min_baseline_runs' => (int) env('PERF_MIN_BASELINE_RUNS', 3),
        'consecutive_runs' => (int) env('PERF_CONSECUTIVE_RUNS', 2),

        // Two audits closer than this count as ONE pass (a retry or a manual re-run on
        // the same page state is not a confirmation). Audits run once a day. 0 disables.
        'min_run_spacing_hours' => (float) env('PERF_MIN_RUN_SPACING_HOURS', 6),

        // LCP must worsen by at least this share of the previous value (%) AND by
        // at least min_delta_lcp_ms in absolute terms.
        'min_delta_pct' => (float) env('PERF_MIN_DELTA_PCT', 10),
        'min_delta_lcp_ms' => (float) env('PERF_MIN_DELTA_LCP_MS', 300),

        // CLS is unitless and small; 0.02 is the smallest shift a user can perceive.
        'min_delta_cls' => (float) env('PERF_MIN_DELTA_CLS', 0.02),

        // The composite score must worsen by at least min_delta_pct (points, shared
        // with the WARNING threshold constant of 10) AND by at least this share of
        // the previous score (%). Deliberately HIGHER than min_delta_pct above: the
        // score is bounded to [0, 100], so a relative floor expressed in the same
        // percentage as an absolute-points threshold of 10 could never bind (10% of
        // a ≤100 score is at most 10 points, i.e. never stricter than the absolute
        // gate). A distinct, higher default is what actually filters the PSI mobile
        // score's run-to-run lab jitter on already-good sites (e.g. 92 → 82, a
        // "real-looking" 10-point WARNING that is only 10.9% of its base).
        'min_delta_score_pct' => (float) env('PERF_MIN_DELTA_SCORE_PCT', 15),

        // ABSOLUTE LEVEL ALERT (independent of any delta).
        //
        // A delta-only detector is blind to a page that is catastrophically slow but
        // stable: garden-example.fr sits at ~16 s LCP and jokes-example.com at ~12 s, and
        // neither ever alerted — while 2 ms "regressions" filled the inbox. Level and
        // trend are different questions and both deserve an answer.
        //
        // Set to 0 to disable. 8000 ms is 2x Google's "poor" threshold: deliberately
        // conservative so this fires on the genuinely broken, not the merely slow.
        'critical_lcp_ms' => (float) env('PERF_CRITICAL_LCP_MS', 8000),

        // The LCP above is a SIMULATED lab value: on an underpowered PSI worker it can
        // read 12 s for a page the same run actually painted in 1.5 s. The CRITICAL is
        // only raised when the run's observed LCP confirms it (rows without an observed
        // value keep the old behaviour).
        'critical_lcp_observed_ms' => (float) env('PERF_CRITICAL_LCP_OBSERVED_MS', 4000),

        // Same idea for the LCP *regression* (WARNING): suppress it when every
        // recent run that recorded an observed LCP painted faster than this.
        // Runs without lcp_observed keep the simulated-LCP behaviour. 2500 ms is
        // Google's "good" LCP threshold.
        'regression_lcp_observed_ms' => (float) env('PERF_REGRESSION_LCP_OBSERVED_MS', 2500),

        // CONSENT DIALOG AS LCP. PSI audits a first visit, so the Funding Choices
        // consent dialog is painted on every run and Lighthouse can pick it as the
        // LCP element: the score then measures the dialog, not the page, and the
        // two-run confirmation cannot filter it out since it comes back each time.
        // When a recent run's lcp_element matches one of these regexes, the
        // perf_regression insight is downgraded to INFO and flagged as distorted.
        'consent_lcp_element_patterns' => [
            '/fc-dialog/i',
            '/fc-consent-root/i',
            '/\.fc-[\w-]+/i',
        ],

        // HOST COMPARABILITY. PSI runs land on workers of very different CPU power
        // (lighthouseResult.environment.benchmarkIndex): the same unchanged page scored
        // LCP 4.1 s on a 1352 worker and 12.2 s on a 402 one. Delta rules (score, LCP)
        // are skipped when the current worker is slower than this share of the previous
        // one — the two runs measure the hardware, not the page. 0 disables the guard.
        'min_benchmark_ratio' => (float) env('PERF_MIN_BENCHMARK_RATIO', 0.7),
    ],

    // Lighthouse block of the operations API (/api/lighthouse, /api/overview).
    // Audits run every 6 h, so a score older than this belongs to a monitor that is
    // no longer audited and must not keep counting as "performance below threshold".
    'lighthouse_report' => [
        'max_age_days' => (int) env('LIGHTHOUSE_REPORT_MAX_AGE_DAYS', 7),
    ],

    // Health-grade drop detection (HealthDropDetector).
    'health_drop' => [
        // Minimum score delta required before a grade change is reported.
        // Grade boundaries are hard cut-offs every 10 points, so a 1-point move can
        // straddle one (91 → 89 = "A -> B") and fire a WARNING that carries no
        // information. This hysteresis suppresses boundary jitter while leaving real
        // degradations untouched.
        'min_score_delta' => (float) env('HEALTH_DROP_MIN_SCORE_DELTA', 3),
    ],

    // SEASONALITY
    // Shared by the detectors that compare a decline with the same period last year
    // (KEYWORD_DROP and TRAFFIC_CHANGE). A decline that repeats last year's pattern is
    // downgraded to INFO. Inert while no data that old exists, except for KEYWORD_DROP,
    // which then reads last year from Search Console.
    'seasonality' => [
        // Shift back to the same period last year. 364 days = 52 weeks, same weekday.
        'offset_days' => (int) env('SEASONALITY_OFFSET_DAYS', 364),
        // A decline is seasonal when it does not exceed last year's decline by more
        // than this many percentage points.
        'tolerance_pts' => (float) env('SEASONALITY_TOLERANCE_PTS', 15),
    ],

    // Per-keyword rank tracking, built on keyword_metrics.
    //
    // The GSC query rows behind this were already being fetched on every run and
    // thrown away after aggregation, so a site's average position was knowable
    // but "which keyword did we lose, and when" was not.
    'keyword_tracking' => [
        // Impressions below which a keyword row is not even stored. Deliberately
        // far lower than the page-level filter: a keyword row is one point in a
        // series rather than a signal on its own, and long-tail queries are what
        // a rank tracker exists to follow. This only drops single-impression
        // noise that would otherwise inflate the table for nothing.
        'min_impressions' => (float) env('KEYWORD_MIN_IMPRESSIONS', 3),

        // Same rolling-window shape as content decay: recent 28-day captures
        // versus the older captures available in an 84-day look-back.
        'window_days' => (int) env('KEYWORD_WINDOW_DAYS', 84),
        'comparison_period_days' => (int) env('KEYWORD_COMPARISON_PERIOD_DAYS', 28),

        // Minimum average baseline impressions per capture before a drop is
        // worth reporting: the question is whether the keyword used to matter.
        // Unit: average impressions per capture (one capture covers 28 GSC days,
        // so 100 is about 3.6 per day).
        'drop_min_impressions' => (float) env('KEYWORD_DROP_MIN_IMPRESSIONS', 100),

        // Minimum average impressions per capture in the CURRENT period, same unit.
        // Below it the current position is averaged over a handful of impressions
        // and is noise (seen: a seasonal campsite keyword read 3.0 -> 10.0 on 4
        // impressions while its baseline held about 1,500). A keyword that really
        // vanished is caught at site level by TRAFFIC_CHANGE.
        'drop_min_current_impressions' => (float) env('KEYWORD_DROP_MIN_CURRENT_IMPRESSIONS', 100),

        // Minimum positions lost before reporting. Below ~5 the move is mostly
        // GSC averaging noise across a 28-day window.
        'drop_min_positions' => (float) env('KEYWORD_DROP_MIN_POSITIONS', 5),

        // A page-one exit is CRITICAL only when average clicks also fell by
        // this percentage; rank volatility without traffic loss stays WARNING.
        'drop_critical_click_decline_pct' => (float) env('KEYWORD_DROP_CRITICAL_CLICK_DECLINE_PCT', 30),

        // CRITICAL also needs an absolute loss: at least this many average clicks
        // lost per 28-day capture. A percentage alone is meaningless on tiny
        // volumes (-80 % of 12 clicks); below this the drop stays WARNING.
        'drop_critical_min_clicks_lost' => (float) env('KEYWORD_DROP_CRITICAL_MIN_CLICKS_LOST', 50),

        // A drop is only reported when the keyword stood at or above this position
        // BEFORE the fall, and the loss is significant: at least drop_min_clicks_lost
        // average clicks lost, or baseline impressions >= drop_significant_impressions.
        'drop_max_from_position' => (float) env('KEYWORD_DROP_MAX_FROM_POSITION', 20),
        'drop_min_clicks_lost' => (float) env('KEYWORD_DROP_MIN_CLICKS_LOST', 5),
        'drop_significant_impressions' => (float) env('KEYWORD_DROP_SIGNIFICANT_IMPRESSIONS', 500),

        // Keywords listed in a single drop insight, worst first.
        'drop_top_n' => (int) env('KEYWORD_DROP_TOP_N', 10),

        // Combined impressions required before flagging cannibalisation. Two
        // pages splitting a query nobody searches for is not a problem.
        'cannibal_min_impressions' => (float) env('KEYWORD_CANNIBAL_MIN_IMPRESSIONS', 100),
        'cannibal_top_n' => (int) env('KEYWORD_CANNIBAL_TOP_N', 10),

        // A page counts as a competitor for a query only when its average position is
        // at or above cannibal_page_max_position AND it carries at least
        // cannibal_page_min_share of the query's impressions; a query needs two such
        // pages. Seen in production: a local query "on 7 pages" with one page at 20.7
        // and six pages beyond position 30 holding a few impressions each.
        'cannibal_page_max_position' => (float) env('KEYWORD_CANNIBAL_PAGE_MAX_POSITION', 30),
        'cannibal_page_min_share' => (float) env('KEYWORD_CANNIBAL_PAGE_MIN_SHARE', 0.1),

        // Queries whose best position is at or above this rank are ignored: the
        // site already holds the top of the results (brand queries, language variants).
        'cannibal_ignore_best_position' => (float) env('KEYWORD_CANNIBAL_IGNORE_BEST_POSITION', 3),

        // A query is not cannibalised when one page clearly wins it: the best page ranks
        // at or above cannibal_dominant_max_position AND either carries at least
        // cannibal_dominant_share of the query's impressions, or every other page ranks
        // beyond cannibal_others_min_position. Seen in production: a brand query with the
        // home page at ~95 % of impressions (position 3.7) and 7 old redirected URLs in
        // positions 11-97, and a local query with the right page at 3.9 and six unrelated
        // pages in positions 27-66. Two comparable pages both stuck around 19-28 stay flagged.
        'cannibal_dominant_max_position' => (float) env('KEYWORD_CANNIBAL_DOMINANT_MAX_POSITION', 10),
        'cannibal_dominant_share' => (float) env('KEYWORD_CANNIBAL_DOMINANT_SHARE', 0.8),
        'cannibal_others_min_position' => (float) env('KEYWORD_CANNIBAL_OTHERS_MIN_POSITION', 20),

        // A query is not cannibalised when the best page leads the second best by at
        // least this many positions, wherever it ranks: Google has already chosen a
        // page and the other one is only a leftover. Seen in production: 28.3 vs 49.0
        // with almost equal impressions. Two close pages (19 vs 28) stay flagged.
        'cannibal_leader_min_position_gap' => (float) env('KEYWORD_CANNIBAL_LEADER_MIN_POSITION_GAP', 15),

        // A page handover is not cannibalisation. Each capture aggregates the trailing 28
        // days, so when Google replaces one page by another (an intent page created on
        // purpose) the window holds both for ~4 weeks although one page is served per day.
        // A query is skipped when its current leading page gained at least
        // cannibal_handover_min_share_gain of the query's impressions share compared with
        // the latest capture taken cannibal_handover_lookback_days ago or earlier (no such
        // capture: nothing skipped). Seen in production: old page ~98 % of impressions two
        // weeks ago, new page ~49 % today (position 5.4 vs 9.1). A stable split stays flagged.
        'cannibal_handover_lookback_days' => (int) env('KEYWORD_CANNIBAL_HANDOVER_LOOKBACK_DAYS', 14),
        'cannibal_handover_min_share_gain' => (float) env('KEYWORD_CANNIBAL_HANDOVER_MIN_SHARE_GAIN', 0.25),

        // Retention. The year-on-year comparison reaches back window_days +
        // seasonality.offset_days (448 days): anything shorter truncates last year.
        'retention_days' => (int) env('KEYWORD_RETENTION_DAYS', 450),
    ],

    // Zombie pages — published but never seen in search.
    //
    // ContentDecayService skips anything whose baseline is zero, so a page that
    // NEVER had traffic is invisible to it by construction. The pages that get
    // attention are the ones that used to work; the ones that never worked at
    // all are the ones nobody hears about.
    'bing_page_stats' => [
        // Minutes between two sites of the same day in the GetPageStats pass
        // (each site is collected once a week, on day id % 7). The Bing account
        // is shared with other tools, so the calls are spread out.
        'spacing_minutes' => (int) env('BING_PAGE_STATS_SPACING_MINUTES', 10),
    ],

    'zombie_pages' => [
        // Tracking history required before judging. A site whose collection
        // started last week cannot tell a zombie from a page that has not had
        // time to rank.
        'min_history_days' => (int) env('ZOMBIE_MIN_HISTORY_DAYS', 30),

        // Both floors must be cleared before reporting. Ratio alone fires on a
        // three-page site with one quiet page; count alone fires on a large site
        // where the same absolute number is a rounding error.
        'min_ratio' => (float) env('ZOMBIE_MIN_RATIO', 0.5),
        'min_count' => (int) env('ZOMBIE_MIN_COUNT', 5),

        // Sites publishing more pages than this are programmatic catalogues, where
        // de-indexation is a known state rather than a per-site finding. Skipped.
        'max_published' => (int) env('ZOMBIE_MAX_PUBLISHED', 1000),

        // URLs listed in the insight payload. The count above conveys the scale;
        // the sample is there to start looking.
        'sample_size' => (int) env('ZOMBIE_SAMPLE_SIZE', 10),

        // Shared traversal ceiling. Wexample.de already exposes 227 child
        // sitemaps, so 1,000 covers the current portfolio in full while still
        // preventing an accidental or malicious unbounded crawl.
        'max_child_sitemaps' => (int) env('ZOMBIE_MAX_CHILD_SITEMAPS', 1000),
    ],

    // Broken-page detection — cross-references high-traffic GSC pages with their
    // real HTTP status to surface "revenue at risk" when an earner is broken.
    'broken_pages' => [
        // Minimum monthly clicks required before a page is worth probing.
        // Pages below this threshold have negligible traffic impact.
        'min_clicks' => (int) env('BROKEN_MIN_CLICKS', 5),

        // Maximum pages tested per monitor per run — caps outbound HTTP requests
        // so a monitor with thousands of pages doesn't overwhelm the queue worker.
        'max_pages_per_monitor' => (int) env('BROKEN_MAX_PAGES', 30),

        // Click threshold above which a broken page triggers CRITICAL severity.
        // Below this threshold the insight is WARNING.
        'high_traffic_clicks' => (int) env('BROKEN_HIGH_TRAFFIC_CLICKS', 50),
    ],

    // Affiliate redirect health — walks the outbound /go/{ASIN} hop itself.
    //
    // This is the blind spot that let 100% of affiliate links 404 for days in
    // production: uptime checks the site root (200), BrokenPageService only
    // probes pages GSC knows about (a redirect endpoint has no impressions), and
    // AffiliateAuditService filters to amazon.* hosts (a /go/ link is internal).
    'affiliate_redirects' => [
        // How a redirect endpoint is recognised in page markup. Kept configurable
        // because the path prefix is a site convention, not a standard.
        'path_pattern' => (string) env('AFFILIATE_REDIRECT_PATTERN', '#/go/[A-Za-z0-9]+#i'),

        // Pages scanned per run to harvest redirect links. Small on purpose: a
        // handful of top pages yields plenty of links, and one broken rewrite
        // rule breaks them all — no need to crawl wide to find it.
        'max_pages_per_monitor' => (int) env('AFFILIATE_REDIRECT_MAX_PAGES', 10),

        // Hard cap on redirects probed per run, bounding outbound requests.
        'max_links_per_run' => (int) env('AFFILIATE_REDIRECT_MAX_LINKS', 25),

        // Minimum number of conclusive probes required before opening or
        // resolving an alert. Smaller samples are treated as indeterminate.
        'min_sample' => (int) env('AFFILIATE_REDIRECT_MIN_SAMPLE', 3),

        // Optional shared secret understood by monitored /go/ endpoints. When
        // present, it bypasses browser proof and returns the redirect directly.
        'monitor_token' => env('AFFILIATE_MONITOR_TOKEN'),

        // Failure share at or above which the break is treated as systemic
        // (CRITICAL) rather than a few stale ASINs (WARNING). Half of a sample
        // failing cannot be explained by individual dead products.
        'systemic_failure_ratio' => (float) env('AFFILIATE_REDIRECT_SYSTEMIC_RATIO', 0.5),
    ],

    // Sitemap health — freshness and canonical-status audit.
    //
    // Both thresholds come from real breakages in this fleet: a sitemap served
    // with lastmod frozen at 2023 for two and a half years (cached file committed
    // to the repo and restored on every deploy), and one where 83% of URLs
    // answered 301 after a slug migration was never followed by a regeneration.
    'sitemap_health' => [
        // URLs probed per audit. The signal is a ratio, so a few dozen samples
        // answer it — fetching thousands would only cost time.
        'sample_size' => (int) env('SITEMAP_SAMPLE_SIZE', 40),

        // Age of the NEWEST lastmod above which the file is considered stale.
        // A year: a lastmod can be perfectly accurate on a site whose content has
        // not changed, so age alone is only ever an INFO hint, and only past this
        // threshold. WARNING/CRITICAL need a real signal (redirects/broken URLs).
        'max_lastmod_age_days' => (int) env('SITEMAP_MAX_LASTMOD_AGE_DAYS', 365),

        // Age above which staleness COMBINED with an unhealthy URL sample is
        // CRITICAL rather than WARNING.
        'critical_age_days' => (int) env('SITEMAP_CRITICAL_AGE_DAYS', 180),

        // Share of sampled URLs allowed to answer 3xx. A sitemap is a statement
        // of canonical URLs: a redirect in it hands the crawler an address the
        // site itself says is wrong. A few are normal churn; a fifth is not.
        'max_redirect_ratio' => (float) env('SITEMAP_MAX_REDIRECT_RATIO', 0.2),

        // Share allowed to answer 4xx/5xx. Much stricter — these lead nowhere.
        'max_broken_ratio' => (float) env('SITEMAP_MAX_BROKEN_RATIO', 0.05),

        // Total child sitemaps visited across the whole index tree. This covers
        // the current large portfolio indexes (Wexample.de: 227 children) while
        // retaining a hard network budget. Above the cap, files are selected
        // evenly across the index instead of taking a permanently biased prefix.
        'max_child_sitemaps' => (int) env('SITEMAP_MAX_CHILDREN', 1000),

        // Wall-clock budget (seconds) for one site's audit, covering child sitemap
        // fetches and URL probes. Must stay well under DetectSitemapHealth::$timeout
        // (180 s), which kills the worker outright: leave room for the request that
        // is in flight when the budget runs out (30 s fetch + 10 s probe).
        'time_budget_seconds' => (int) env('SITEMAP_TIME_BUDGET_SECONDS', 120),
    ],

    // Affiliate commission leak detection — crawls product pages, extracts Amazon
    // associate tags from dp/ links, and flags leaks (wrong tag) or losses (no tag).
    'affiliate' => [
        // Minimum monthly impressions before a page is audited for affiliate leaks.
        // Impressions (not clicks) are used: an indexed page already exposes its
        // affiliate links, so a wrong/missing tag should be caught before it earns
        // clicks. Low-impression pages are skipped to save queue budget.
        'min_impressions' => (int) env('AFFILIATE_MIN_IMPRESSIONS', 10),

        // Maximum pages audited per monitor per run — caps outbound HTTP requests
        // so a monitor with thousands of pages doesn't overwhelm the queue worker.
        'max_pages_per_monitor' => (int) env('AFFILIATE_MAX_PAGES', 30),

        // Click threshold above which an affiliate leak triggers CRITICAL severity.
        // Below this threshold the insight is WARNING.
        'high_traffic_clicks' => (int) env('AFFILIATE_HIGH_TRAFFIC_CLICKS', 50),
    ],

    'server_alerts' => [
        // Repeat open CRITICAL server/heartbeat alerts. 0 disables reminders.
        'reminder_hours' => (int) env('SERVER_ALERT_REMINDER_HOURS', 6),
    ],

    // Container health thresholds, shared by snapshot ingestion and detection.
    'container_health' => [
        'down_minutes' => (int) env('CONTAINER_DOWN_MINUTES', 2),
        'partial_minutes' => (int) env('CONTAINER_PARTIAL_MINUTES', 5),
        'deploy_grace_minutes' => (int) env('CONTAINER_DEPLOY_GRACE_MINUTES', 2),
        'crash_loop_count' => (int) env('CONTAINER_CRASH_LOOP_COUNT', 3),
        'crash_loop_minutes' => (int) env('CONTAINER_CRASH_LOOP_MINUTES', 15),
        'oom_window_hours' => (int) env('CONTAINER_OOM_WINDOW_HOURS', 24),
        'oom_repeat_hour_count' => (int) env('CONTAINER_OOM_REPEAT_HOUR_COUNT', 2),
        'oom_repeat_week_count' => (int) env('CONTAINER_OOM_REPEAT_WEEK_COUNT', 3),
        'unhealthy_streak' => (int) env('CONTAINER_UNHEALTHY_STREAK', 2),
        'memory_high_percent' => (int) env('CONTAINER_MEMORY_HIGH_PERCENT', 90),
        'memory_high_minutes' => (int) env('CONTAINER_MEMORY_HIGH_MINUTES', 10),
        'memory_unbounded_host_percent' => (int) env('CONTAINER_MEMORY_UNBOUNDED_HOST_PERCENT', 10),
        'memory_unbounded_resolve_percent' => (int) env('CONTAINER_MEMORY_UNBOUNDED_RESOLVE_PERCENT', 8),
        'cpu_sustained_host_percent' => (int) env('CONTAINER_CPU_SUSTAINED_HOST_PERCENT', 50),
        'cpu_sustained_resolve_percent' => (int) env('CONTAINER_CPU_SUSTAINED_RESOLVE_PERCENT', 40),
        'cpu_sustained_minutes' => (int) env('CONTAINER_CPU_SUSTAINED_MINUTES', 15),
        'memory_badge_percent' => (int) env('CONTAINER_MEMORY_BADGE_PERCENT', 80),
        'stale_minutes' => (int) env('CONTAINER_STALE_MINUTES', 3),
    ],

    // Server resource thresholds — used by ServerHealthDetector to create SERVER_HEALTH
    // Insights when a server metric crosses a warning or critical boundary.
    // These Insights are then picked up automatically by SeoAlertService.
    'server_health' => [
        // Disk usage thresholds (% used). CRITICAL when nearly full.
        'disk_warning' => (float) env('SERVER_DISK_WARNING', 85),
        'disk_critical' => (float) env('SERVER_DISK_CRITICAL', 92),

        // RAM usage thresholds (% used).
        'ram_warning' => (float) env('SERVER_RAM_WARNING', 88),
        'ram_critical' => (float) env('SERVER_RAM_CRITICAL', 95),

        // CPU thresholds (% used). Requires sustained breach to avoid spike noise.
        'cpu_warning' => (float) env('SERVER_CPU_WARNING', 90),
        'cpu_critical' => (float) env('SERVER_CPU_CRITICAL', 97),

        // Number of consecutive recent metrics that must ALL breach the CPU threshold
        // before alerting (filters out momentary spikes). Disk/RAM alert immediately.
        'cpu_sustained_points' => (int) env('SERVER_CPU_SUSTAINED_POINTS', 3),
        'load_warning' => (float) env('SERVER_LOAD_WARNING', 0.85),
        'load_critical' => (float) env('SERVER_LOAD_CRITICAL', 1.0),
        'load_cores_default' => (int) env('SERVER_LOAD_CORES_DEFAULT', 0),
    ],

    // Heartbeats: pings reported by scheduled tasks and backups.
    'heartbeats' => [
        // A backup smaller than this fraction of the median of its last five
        // successful runs is flagged: the run "succeeded" but produced almost
        // nothing, which is how an empty dump slips through unnoticed.
        'backup_size_drop_ratio' => (float) env('HEARTBEAT_BACKUP_SIZE_DROP_RATIO', 0.5),

        // Ping history is kept this many days (heartbeats:prune-pings).
        'ping_retention_days' => (int) env('HEARTBEAT_PING_RETENTION_DAYS', 90),
    ],

    // CMP detector — extra paths to try when the homepage does not load any
    // ad script. A site that serves ads only on some pages (never on its
    // marketing home) makes a "no CMP" verdict on `/` unfounded. Set
    // CMP_PROBE_PATHS to a JSON map of domain => paths, e.g.
    // {"brand-example.com":["/tools/"]}. Empty or invalid JSON means no extra paths.
    'cmp' => [
        'probe_paths' => (function (): array {
            $decoded = json_decode((string) env('CMP_PROBE_PATHS', ''), true);

            return is_array($decoded) ? $decoded : [];
        })(),
    ],
];
