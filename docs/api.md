# Up API Reference

Base URL: `http://localhost:8000/api`

All authenticated endpoints require a Bearer token:
```
Authorization: Bearer <your-api-token>
```

Create tokens in **Settings > API Tokens**.

---

## Health Check

```
GET /health
```

No authentication required.

**Response:**
```json
{ "status": "ok", "timestamp": "2026-02-15T12:00:00Z" }
```

---

## Monitors

### List Monitors

```
GET /monitors
```

### Create Monitor

```
POST /monitors
```

| Field | Type | Required | Description |
|-------|------|----------|-------------|
| `name` | string | yes | Monitor display name |
| `url` | string | yes | URL to monitor |
| `method` | string | yes | `GET`, `POST`, or `HEAD` |
| `expected_status_code` | integer | yes | Expected HTTP status (e.g. 200) |
| `interval` | integer | yes | Check interval in minutes (1-60) |
| `keyword` | string | no | Expected keyword in response body |
| `warning_threshold_ms` | integer | no | Warning response time threshold |
| `critical_threshold_ms` | integer | no | Critical response time threshold |
| `notification_channels` | array | no | Array of notification channel IDs |

### Get Monitor

```
GET /monitors/{id}
```

### Update Monitor

```
PUT /monitors/{id}
```

### Delete Monitor

```
DELETE /monitors/{id}
```

### Pause / Resume

```
POST /monitors/{id}/pause
POST /monitors/{id}/resume
```

### Get Monitor Checks

```
GET /monitors/{id}/checks?from=2026-02-01&to=2026-02-15
```

---

## Notification Channels

### List Channels

```
GET /notification-channels
```

### Create Channel

```
POST /notification-channels
```

| Field | Type | Required | Description |
|-------|------|----------|-------------|
| `name` | string | yes | Channel display name |
| `type` | string | yes | `email`, `webhook`, `slack`, `discord`, `push` |
| `settings` | object | yes | Type-specific settings |
| `is_active` | boolean | no | Enable/disable (default: true) |

**Settings by type:**
- Email: `{ "email": "user@example.com" }`
- Webhook: `{ "url": "https://..." }`
- Slack: `{ "webhook_url": "https://hooks.slack.com/..." }`
- Discord: `{ "webhook_url": "https://discord.com/api/webhooks/..." }`

### Update / Delete Channel

```
PUT /notification-channels/{id}
DELETE /notification-channels/{id}
```

---

## Status Pages

### CRUD

```
GET    /status-pages
POST   /status-pages
GET    /status-pages/{id}
PUT    /status-pages/{id}
DELETE /status-pages/{id}
```

### Public Status Page (No Auth)

```
GET /status-pages/public/{slug}
```

---

## Push Subscriptions

```
POST   /push-subscriptions    # Subscribe
DELETE /push-subscriptions    # Unsubscribe (body: { endpoint })
```

---

## Sites

A Site is a managed website with its SEO/audit configuration (GSC, Bing, GA4,
locales, affiliation, ad networks) and zero or more uptime monitors. Team-scoped.

### CRUD

```
GET    /sites
POST   /sites
GET    /sites/{id}
PUT    /sites/{id}
DELETE /sites/{id}
```

### Create / Update fields

| Field | Type | Required | Description |
|-------|------|----------|-------------|
| `alias` | string | yes | Unique identifier per team (e.g. `shopexample`) |
| `organization` | string | no | Owning organization (e.g. `Radiank`) |
| `primary_domain` | string | yes | Canonical host (e.g. `shopexample.com`) |
| `domains` | array | yes | Domains, supports `{locale}` template |
| `locales` | array | no | Locale codes (e.g. `["fr","us"]`) |
| `primary_locale` | string | no | Substituted into `{locale}` domains |
| `type` | string | yes | `laravel`, `wordpress`, `static`, `compose` |
| `gsc_property` | string | no | `sc-domain:example.com` or `https://example.com/` |
| `bing_url` | string | no | Bing Webmaster URL |
| `ga4_property` | string | no | GA4 property ID (`p123456789`) |
| `sitemap_path` | string | no | e.g. `/sitemap.xml` |
| `key_pages` | array | no | Important paths to audit |
| `ad_networks` | array | no | e.g. `["adsense"]` |
| `merchant_domains` | array | no | e.g. `["amazon"]` |
| `dokploy_app_id` | string | no | Dokploy application id |
| `is_active` | boolean | no | Default: true |
| `tracking_status` | string | no | `tracked` (default), `paused` or `dropped`; anything else is `422` |
| `tracking_reason` | string | no | Max 255 characters; recorded with a `tracking_status` change, ignored on its own |

A domain, or a `gsc_property`, `bing_url` or `ga4_property`, already tracked by a site of another team is
refused with a `422`, subdomains included: those sources are read with one account for the whole instance.
Super admins are not limited.

### Tracking status

A `paused` or `dropped` site is set aside, not deleted: it leaves data collection, detectors,
alerts and reports, but stays in `GET /sites` and in the interface. Leaving `tracked` pauses the
site's active monitors (marking them) and acknowledges its open insights; going back to `tracked`
resumes only the monitors that this change paused, never one paused by hand; heartbeats follow the same rule as monitors. A request that does
not change the status has no effect on monitors or insights.

`GET /sites?tracking=tracked|paused|dropped` keeps only the sites with that status (without the
parameter every site is listed; an unknown value is `422`). Each site response carries
`tracking_status`, `tracking_reason` and `tracking_changed_at` (ISO 8601, null until the first
change).

Each site response includes a `kpis` block with the latest collected metrics:
`gsc_clicks_28d`, `gsc_impressions_28d`, `gsc_ctr_28d`, `gsc_position_28d`,
`bing_clicks_28d`, `bing_impressions_28d`, `bing_ctr_28d`,
`ga4_users_28d`, `ttfb_p95_ms` (null when not yet collected).

Two positions are collected, and they do not answer the same question:

- `gsc_position_28d` (`gsc.position_28d` in the history) is the position **Search Console reports** for the
  whole site over the 28-day window: the mean of each query's position weighted by its impressions, days
  without impressions not counted. It is the number you find in Search Console. A window without impressions
  stores no position: the field stays `null` (or keeps the last earlier value), never 0.
- `gsc_position_clean_28d` (`gsc.position_clean_28d`) is the **cleaned** position, kept for the case where
  thousands of phantom queries (positions 60-98, no clicks) drag the site position to 60 or more while the
  queries that matter rank well. It is the same weighted mean, over the top 1000 queries that have a click or
  at least `HEALTH_SEO_POSITION_MIN_IMPRESSIONS` (10) impressions, so on a low-volume site it can rest on
  a handful of queries and sit far from Search Console's figure (513 impressions: 8.19 cleaned against 22.06).
  Use it as a rough "where do the real queries rank" signal, never as the site position.

Before 2026-12 `position_28d` held the cleaned value. Alerts and `position_change` insights only compare
`position_28d` values of the same method.

### Site KPI history

```
GET /sites/{id}/kpis?days=90&metrics=gsc.clicks_28d,ga4.users_28d
```

Daily history of the collected KPI snapshots of one site (team scoped; another team's site is `404`).

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `days` | integer 1-400 | 90 | Calendar days back from today, today included |
| `metrics` | string | all series of the site | Comma-separated `source.metric` keys (`[a-z0-9_]+\.[a-z0-9_]+`, max 30) |

If a site of another team declares the same hostname, ownership of the snapshots is
ambiguous and `series` is empty. One point per day and per series (the most recent capture of that day). The `*_28d`
values (and `earnings_30d` for Amazon) are **rolling aggregates** over `period_days`,
not daily figures: do not add the points together.

```json
{
  "data": {
    "days": 90,
    "series": [
      {
        "key": "adsense.earnings_28d",
        "source": "adsense",
        "metric": "earnings_28d",
        "period_days": 28,
        "currency": "EUR",
        "points": [{ "date": "2026-11-08", "value": 41.2 }, { "date": "2026-11-09", "value": 42.7 }]
      },
      {
        "key": "gsc.clicks_28d",
        "source": "gsc",
        "metric": "clicks_28d",
        "period_days": 28,
        "currency": null,
        "points": [{ "date": "2026-11-09", "value": 1520 }]
      }
    ]
  }
}
```

---

## Milestones

An intervention log per site: what was done and when, to plot it on the SEO curves and measure its
effect. All routes are team scoped (another team's site or milestone is `404`).

```
GET    /sites/{id}/milestones
POST   /sites/{id}/milestones
POST   /sites/{id}/milestones/batch
PATCH  /milestones/{id}
DELETE /milestones/{id}
```

### Fields

| Field | Type | Required | Description |
|-------|------|----------|-------------|
| `occurred_on` | date `Y-m-d` | yes | Day of the intervention |
| `ended_on` | date `Y-m-d` | no | End of a ranged intervention, `>= occurred_on` |
| `category` | enum | yes | `content`, `technical`, `linking`, `structure`, `performance`, `monetization`, `migration`, `google`, `observation`, `other` |
| `title` | string | yes | Max 255 |
| `detail` | string | no | Free text |
| `expected_metric` | enum | no | `clicks`, `impressions`, `ctr`, `position`, `indexing`, `revenue` |
| `source` | string | no | PR, commit, note (max 255) |
| `confidence` | enum | no | `high`, `medium`, `low` |
| `origin` | enum | no | `manual` (default), `deploy`, `monitor`, `import` |
| `status` | enum | no | `confirmed` (default), `proposed` |
| `global` | boolean | no | Create or update the milestone as a marker shared by every site of the team |
| `import_key` | string | no | Batch only, see below |

A milestone is returned as `id`, `site_id`, `is_global`, `occurred_on`, `ended_on`, `category`, `title`,
`detail`, `expected_metric`, `source`, `confidence`, `origin`, `status`, `deploy_event_id`, `import_key`,
`created_at`, `updated_at`, `impact`.

### Measured effect

`impact` is `null` until the daily measurement (`php artisan milestones:measure {--site=}`, 04:30) has
computed one, then `{metric, before, after, delta_pct, verdict, computed_at}`. It is read-only: no write
route accepts it.

The measure applies to confirmed milestones of a site (not shared ones) dated at least 35 days ago. It
compares the Google daily series over the 28 days **before** the milestone (`occurred_on - 28` to
`occurred_on - 1`) with the 28 days **after** it, a week later (`occurred_on + 7` to `occurred_on + 34`).
`metric` is the `expected_metric` when it is `clicks`, `impressions`, `ctr` or `position`, otherwise
`clicks`. `before` and `after` are the sums over the window (`ctr`: clicks over impressions, a 0-1 ratio;
`position`: mean weighted by impressions), `delta_pct` is the signed change in percent.

| `verdict` | Meaning |
|-----------|---------|
| `clear` | `delta_pct` of 20 or more in absolute value |
| `weak` | 5 or more, below 20 |
| `none` | below 5 |
| `unreadable` | too little data (a window under 21 days, under 10 clicks or 100 impressions before, ...): `delta_pct` is `null` |

A verdict tells how much the metric moved, not whether that is good: a clear effect can be a drop.

### Shared milestones

A milestone with `site_id: null` (`is_global: true`) applies to every site of the team, for instance a
Google update. Send `"global": true` to create one: the site in the URL then only tells which team writes.
The list of a site contains its own milestones and, unless `include_global=0`, the shared ones.

### List

`GET /sites/{id}/milestones`, sorted by `occurred_on` descending (paginated, `per_page` 1-500, default 100).

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `from`, `to` | date `Y-m-d` | open | Keeps the milestones overlapping the window (a ranged one stays while any day of it falls inside) |
| `status` | enum | all | `confirmed` or `proposed` |
| `include_global` | boolean | `true` | Include the team-wide milestones |

### Batch and idempotence

`POST /sites/{id}/milestones/batch` takes `{"milestones": [...]}` (1 to 200 items, same fields as above,
validated as a whole: one invalid item stores nothing). An item carrying an `import_key` that already exists
in the team **updates** that milestone instead of creating another one; an item without a key is always
created. Response: `{"created": 2, "updated": 1}`.

### Update

`PATCH /milestones/{id}` takes any of `occurred_on`, `ended_on`, `category`, `title`, `detail`,
`expected_metric`, `source`, `confidence`, `status`. Send `"status": "confirmed"` to validate a proposed
milestone.

### Automatic proposals and import

Each successful deployment received by the Dokploy webhook proposes a milestone (`origin: deploy`,
`status: proposed`, `category: technical`, title "Deploy &lt;application&gt; (&lt;sha&gt;)"), once per
deployment, on the site whose `dokploy_app_id` matches the application. No site, several sites, or a failed
build: nothing is proposed.

`php artisan milestones:import {file} {--team=} {--dry-run}` reads a JSON file kept outside the repository: an
array of `{site, date, date_fin, categorie, titre, detail, effet_attendu, source, confiance}` (`site` is a
domain, `www.` ignored, or `*` for a shared milestone). Re-running it updates instead of duplicating.

---

## Recommendations

Weekly recommendations of a site (problems, actions, opportunities) pushed by an external analysis and kept
from one week to the next with their status. All routes are team scoped (another team's site or
recommendation is `404`).

```
GET    /sites/{id}/recommendations
POST   /sites/{id}/recommendations/batch
PATCH  /recommendations/{id}
GET    /recommendations
```

### Batch and identity

`POST /sites/{id}/recommendations/batch` takes:

```json
{
  "run_id": "2026-w46",
  "seen_on": "2026-11-09",
  "recommendations": [
    {"kind": "problem", "title": "Category pages are too thin", "facet": "content",
     "detail": "...", "evidence": "...", "impact": "high", "effort": "low"}
  ]
}
```

| Field | Type | Required | Description |
|-------|------|----------|-------------|
| `run_id` | string | yes | Identifier of the analysis run (max 64), kept as `source_run_id` |
| `seen_on` | date `Y-m-d` | no | Day the analysis saw it; defaults to today, never in the future |
| `recommendations` | array | yes | 1 to 100 items, validated as a whole: one invalid item stores nothing |
| `kind` | enum | yes | `problem`, `action`, `opportunity` |
| `title` | string | yes | Max 255, must hold a letter or a digit |
| `facet` | string | no | Free label, max 40 (`technical`, `content`, ...) |
| `detail`, `evidence` | string | no | Max 20000 |
| `impact` | enum | no | `high`, `medium`, `low` |
| `effort` | enum | no | `low`, `medium`, `high` |

A recommendation is identified by its site, its `kind` and its **normalised title**: lowercase, accents
removed, everything that is not a letter or a digit replaced by a space, spaces collapsed. Two titles that
differ only by case, punctuation or accents are the same recommendation.

- Unknown: created `open`, with `first_seen_on` and `last_seen_on` set to `seen_on`.
- Known: `title`, `facet`, `detail`, `evidence`, `impact`, `effort` and `source_run_id` are replaced (an
  omitted optional field becomes `null`) and `last_seen_on` is moved forward (never back). **`status` and
  `first_seen_on` never change**: a recommendation marked `done` or `dismissed` stays so when a later run
  sends it again, and is not duplicated. There is no automatic reopening.
- Two items of one batch with the same key collapse into the last one.

The response is `{"created": n, "updated": n, "kept_closed": n}`: new rows, known rows still open, known
rows left `done` or `dismissed`.

### Status

`PATCH /recommendations/{id}` takes `{"status": "open|done|dismissed"}` and nothing else: the content belongs
to the analysis. `status_changed_at` is set when the status really changes.

### Lists

`GET /sites/{id}/recommendations` and `GET /recommendations` (every recommendation of the team) are
paginated (`per_page` 1-500, default 100), best first: impact `high` > `medium` > `low` > none, then effort
`low` > `medium` > `high` > none, then the most recently seen.

| Parameter | Type | Description |
|-----------|------|-------------|
| `status` | enum | `open`, `done` or `dismissed` |
| `kind` | enum | `problem`, `action` or `opportunity` |
| `site_id` | integer | Team list only |

A recommendation is returned as `id`, `site_id`, `site_alias`, `kind`, `facet`, `title`, `detail`,
`evidence`, `impact`, `effort`, `status`, `status_changed_at`, `first_seen_on`, `last_seen_on`,
`source_run_id`, `vikunja_task_id`, `tascinx_item_id`, `card`, `kanban_url`, `created_at`, `updated_at`.

`card` is `null` while the recommendation has no Kanban card, else
`{"provider": "tascinx" | "vikunja", "id": ..., "url": ...}` (`id` is the Tascinx item id or the
Vikunja task id; `url` is `null` when Up cannot build a link to the card). `tascinx_item_id` is the
Tascinx item id, `null` when there is none.

---

## Daily search series

The per-day Search Console (`google`) and Bing (`bing`) figures of a site, collected by the daily KPI run
(`php artisan seo:collect-daily {--site=} {--days=}` replays it by hand; the first run of a site reads
480 days of Google history, the next ones re-read the last 10 days). Team scoped: another team's site is `404`.

```
GET /sites/{id}/seo-daily
```

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `engine` | enum | both | `google` or `bing` |
| `from`, `to` | date `Y-m-d` | the last 90 days | Bounds included; `to` must not precede `from`; the window may not exceed 500 days |

```json
{
  "data": [
    { "day": "2026-11-01", "engine": "google", "clicks": 120, "impressions": 4800, "ctr": 0.025, "position": 14.37 },
    { "day": "2026-11-01", "engine": "bing", "clicks": 9, "impressions": 310, "ctr": 0.029, "position": null }
  ]
}
```

Sorted by day. `ctr` is a ratio between 0 and 1 (`null` without impressions). `position` is the average
position, `null` for Bing, which does not report one.

---

## Monitor reports

History of the runs of the external `/monitor` skill. Team scoped; `team_id` is the
token owner's team and is never read from the body.

### Push a report

```
POST /monitor-reports
```

Idempotent on `(team, run_id)`: the first call returns `201`, resending the same
`run_id` overwrites the report and returns `200`.

| Field | Type | Required | Description |
|-------|------|----------|-------------|
| `run_id` | string | yes | Max 64 chars, `[A-Za-z0-9._-]` |
| `run_at` | date | yes | When the run happened |
| `scope` | string | yes | Max 190 |
| `organization` | string | no | Max 190 |
| `verdict` | string | no | Max 32 (e.g. `ok`, `warning`, `critical`) |
| `counts` | object | no | `{crit, high, warn, info}`, integers >= 0, each defaults to 0 |
| `artifact_url` | string | no | `https` URL, max 2048 |
| `todo` | array | no | Max 200 of `{site, severity (CRIT\|HIGH), code?, title, status?}` |
| `sites` | array | no | Max 200 of `{alias, status, counts?, metrics?}`; `metrics` is a flat object (max 40 keys, scalar or null values) |

```json
{
  "run_id": "2026-11-10T06-00-00Z",
  "run_at": "2026-11-10T06:00:00Z",
  "scope": "all",
  "verdict": "warning",
  "counts": { "crit": 1, "high": 2, "warn": 3, "info": 4 },
  "artifact_url": "https://example.com/reports/run-1.html",
  "todo": [
    { "site": "example", "severity": "CRIT", "code": "ssl_expiry", "title": "Certificate expires soon", "status": "open" }
  ],
  "sites": [
    { "alias": "example", "status": "critical", "counts": { "crit": 1, "high": 0, "warn": 0, "info": 0 }, "metrics": { "ttfb_ms": 420 } }
  ]
}
```

Limits: `run_at` must be after 2020-01-01 and at most one day in the future; the keys of
`sites[].metrics` must match `[a-z0-9_]{1,64}` and string values are capped at 255
characters (numbers, booleans and `null` are accepted); the whole validated body may not
exceed 256 KB once JSON-encoded (`422` otherwise).

Response (`{ "data": … }`, the stored report with its `payload` = `{todo, sites}` and `site_aliases`).

### List and read

```
GET /monitor-reports?limit=20&site=12&since=2026-11-01
GET /monitor-reports/{id}
```

The list is newest first (`run_at` desc) and omits `payload`. `limit` is 1-100 (default 20);
`site` is the numeric id of one of your sites and keeps only the reports that mention its
alias (a site of another team or an unknown id is `404`); `since` is a date. The detail
endpoint returns the `payload`; a report of another team is `404`.

Reports are pruned after `MONITOR_REPORTS_RETENTION_DAYS` days (default 400); a value below 1 deletes nothing.

---

## KPI Collection

Trigger an on-demand KPI collection run (TTFB + GSC + GA4 per site) instead of
waiting for the scheduled 03:00 UTC run. Returns `202 Accepted`; the job is queued.

```
POST /kpi/collect
```

> **Cloudflare note:** the production host (`up.example.com`) sits behind a
> Cloudflare WAF that rejects requests with `Python-urllib`/default User-Agents
> (error 1010). Always send a browser-like `User-Agent` header from scripts.
> `curl` works out of the box.

---

## Heartbeats

A heartbeat is a dead-man switch for a cron job or a backup running outside Up. Create it in the UI (`/heartbeats`); the token is shown once. The job then pings it when it finishes.

```bash
curl -fsS --max-time 10 https://up.example.com/api/heartbeat/<your-token>
```

`GET` or `POST` on `/api/heartbeat/{token}`, or on `/api/heartbeat` with `Authorization: Bearer <your-token>`. No other authentication, 60 requests per minute.

A ping without parameter is a success. Optional parameters, in the query string or a JSON body:

| Parameter | Values | Meaning |
|-----------|--------|---------|
| `status` | `success` (default), `fail`, `start` | `start` only records the run begin: the deadline and alerts do not move. `success` re-arms the deadline and closes open alerts. `fail` re-arms the deadline and raises a critical `heartbeat_failed` insight (one per heartbeat, closed by the next success). |
| `duration_seconds` | integer, 0 to 604800 | Run duration |
| `size_bytes` | integer, 0 to 2^53 | Output size. For a heartbeat of type `backup`, a success below `HEARTBEAT_BACKUP_SIZE_DROP_RATIO` (default 0.5) of the median of the last five successful sizes (at least three needed) raises a warning `heartbeat_failed` insight (`reason: size_drop`), closed by the next normal-size success |
| `exit_code` | integer, 0 to 255 | Exit code of the failed job |
| `message` | string, up to 255 characters | Free text |

```bash
# Backup: report a success with its size and duration
curl -fsS --max-time 10 "https://up.example.com/api/heartbeat/<your-token>?status=success&size_bytes=1234567&duration_seconds=95"
```

Responses: `200` with `status`, `name`, `recovered` (true when the ping ended a late, missed or failed state) and `next_due_at`; `401` for a missing, unknown or paused token; `422` with `errors` when a parameter is invalid (nothing is recorded). Ping history is kept 90 days (`HEARTBEAT_PING_RETENTION_DAYS`).

## Operations (read-only)

Everything needed to build a daily health report. All endpoints are `GET`, Bearer (Sanctum), team scoped.

| Endpoint | Description |
|----------|-------------|
| `/overview` | One-call aggregate of everything below, plus `verdict` (`ok`, `warning`, `critical`) and a severity-sorted `attention` list. A failed deployment counts only when it is the latest of its application in the 72 h window, and appears once per application; earlier failures followed by a healthy deployment are listed in `deployments.recovered_failures` (same row shape as `deployments.data`) and do not affect `verdict` or `attention` |
| `/incidents?status=open\|resolved\|all&hours=24&limit=100` | Incidents with duration, cause, severity |
| `/insights?status=open\|acknowledged\|snoozed\|all&severity=&type=&limit=100` | Copilot insights, critical first, with counts by severity and type |
| `/failed-jobs?hours=24` | Failed queue jobs, newest first: id, uuid, queue, job class, `failed_at` and `exception`, the first line of the exception (300 characters max, credentials masked). Never the payload nor the stack trace. The queue is shared by the whole instance, not team scoped, so `exception` is `null` unless the token belongs to a super admin |
| `/servers` | Latest CPU/RAM/disk per server, derived `state` (`ok`, `warning`, `critical`, `silent`, `not_configured`, `inactive`) and threshold alerts |
| `/servers/{id}/metrics?hours=24` | Avg/max summary and latest points for one server |
| `/warm-sites` | Cache warming sites with latest run, hit ratio and `overdue` flag |
| `/warm-sites/{id}/runs?limit=20` | Warm run history |
| `/deployments?status=pending\|passed\|failed&hours=72&limit=100` | Deploy events with smoke test status and rollback flag |
| `/heartbeats` | Heartbeats with `overdue` and `never_pinged` |
| `/lighthouse?below=60&limit=50` | Latest Lighthouse scores below a performance threshold |

`perf_regression` insights (`payload` of `/insights`): raised only when the same metric is degraded on two
distinct Lighthouse passes in a row (two audits less than 6 h apart count as one pass). `payload.current` and
`payload.previous` (median of the audits before the two confirming passes, else the previous pass) carry, besides
`performance`, `lcp`, `cls` and `scored_at`, `layout_shifts`: the elements of the Lighthouse `layout-shifts` audit,
at most 5, as `[{ "selector": "div.fc-dialog-container", "score": 0.21 }]`, or `null` when the audit listed none
(audits stored before 2026-12-19 have none). `current` also has `lcp_element`.


---

## Snooze an Insight

```
POST /insights/{insight}/snooze
POST /insights/{insight}/unsnooze
```

Requires a Bearer token with `insights:write` (a full-access token has it) and an
insight of the user's team.

`snooze` takes `until`, an ISO 8601 date (`2027-01-31`, midnight UTC) or date-time
with its offset (`2027-01-31T08:00:00+01:00`), in the future and at most 180 days
ahead. `unsnooze` takes no body. Both return the updated insight, shaped like the
rows of `GET /insights`.

Errors: 401 without authentication, 403 without the ability, 404 for an unknown
insight or another team's, 422 for an invalid `until`.

No token preset in the settings carries `insights:write`. To add it to an existing
restricted token, in `php artisan tinker`:

```php
$token = Laravel\Sanctum\PersonalAccessToken::findOrFail($id);
$token->abilities = array_values(array_unique([...$token->abilities, 'insights:write']));
$token->save();
```

---

## Import Tracked Keywords

```
POST /sites/{site}/tracked-keywords/import
```

Requires a Bearer token with `keywords:write` and a site belonging to the user's team.

| Field | Type | Required | Description |
|-------|------|----------|-------------|
| `source` | string | yes | `seedr` or `manual` |
| `keywords` | array | yes | 1–1,000 entries |
| `keywords.*.keyword` | string | yes | Up to 255 characters; lowercased with whitespace collapsed |
| `keywords.*.market` | string | yes | `en`, `de`, `fr`, `es`, `it`, `pt`, `en-CA`, `en-GB` |
| `keywords.*.target_url` | string/null | no | HTTPS URL on the primary domain or one of the site's domains; up to 2,048 characters |
| `keywords.*.is_target` | boolean | no | Whether this is a target keyword; defaults to false for new keywords |

**Request:**
```json
{"source":"seedr","keywords":[{"keyword":"SEO monitoring","market":"en","target_url":"https://example.com/seo","is_target":true}]}
```

**Response (200):**
```json
{"created":1,"updated":0,"total":1}
```

Identity is `(site, market, normalized keyword)`. Repeating this request returns
`created: 0, updated: 1, total: 1`. Counts describe submitted entries, including
unchanged existing entries. New keywords use the weekly tier and take `source` from
the request. Updates only change any supplied `target_url` / `is_target`; omitted
optional fields are preserved. Source (`gsc`, `seedr`, `manual`), tier, positions and
active state are preserved.

Errors: 401 without authentication, 403 without the capability or for another team's
site, 404 for a missing site, 422 for invalid input (including unknown markets or
URLs outside the site's domains).

A site holds at most `monitoring.keyword_serp.weekly_cap_per_site` (100) active
keywords; keywords in the `paused` tier hold no slot. An import that needs more
slots than are left returns 422.

---

## Update a Tracked Keyword

```
PATCH /sites/{site}/tracked-keywords/{trackedKeyword}
```

Requires a Bearer token with `keywords:write` and a site belonging to the user's team.

| Field | Type | Required | Description |
|-------|------|----------|-------------|
| `tier` | string | yes | `daily`, `weekly`, `monthly`, `paused` |

**Request:**
```json
{"tier":"paused"}
```

**Response (200):** `{data: {...}}`, the keyword with the same fields as the list.

Pausing a keyword frees its active slot for the next import. Moving a paused
keyword back to `daily`, `weekly` or `monthly` takes a slot again and returns 422
when the site has none left, with the import's message. The tier is locked, as
when it is changed in the interface, so the tier planner leaves it alone.

`tier` is the only accepted field. Any other field (for example `is_target` or
`target_url`) returns 422 with an error that names it, and nothing is saved: set
`is_target` and `target_url` with `POST /sites/{site}/tracked-keywords/import`.

Errors: 401 without authentication, 403 without the capability or for another team's
site, 404 for a missing site or a keyword of another site, 422 for an unknown tier,
a field other than `tier`, or a full quota.

---

## Read-only Keyword SEO

All six endpoints below require Sanctum authentication, the `seo:read` token ability
(or `*`), and permission to view the keyword's site. Missing authentication returns
401; a missing ability returns 403. Another team's site or keyword returns 403 or
404. These endpoints do not write data.

### List Tracked Keywords

```
GET /sites/{site}/tracked-keywords
```

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `market` | string | all | A key from `monitoring.keyword_serp.markets` |
| `tier` | string | all | `daily`, `weekly`, `monthly`, `paused` |
| `active` | boolean | all | Filter active or inactive keywords (`1` / `0`) |
| `is_target` | boolean | all | Filter target keywords (`1` / `0`) |
| `q` | string | — | Keyword substring, at most 255 characters; `%`, `_`, and `\` are literal |
| `per_page` | integer | 50 | 1–200 |
| `page` | integer | 1 | Pagination page |

Returns a paginated `{data: [...], links: {...}, meta: {...}}` response, ordered by
`last_position` ascending (nulls last), then `keyword`, then `id`.
Each keyword contains `id`, `keyword`, `market`, `source`, `tier`, `is_target`,
`target_url`, `monthly_revenue`, `gsc_impressions_28d`, `search_volume`,
`keyword_difficulty`, `metrics_checked_at`, `last_position`, `last_checked_at`,
`last_seen_top20_at`, and `next_check_at`. `search_volume` (Google Ads, average monthly
searches on the keyword's market) and `keyword_difficulty` (DataForSEO Labs, 0–100) are
refreshed once a month by `keywords:refresh-metrics`; `metrics_checked_at` is the time of
that refresh, and all three are null until the first one.
`monthly_revenue` is a decimal string or null. `latest_serp` is null when no
snapshot exists; otherwise it contains `checked_at`, `position`, `our_url`,
`target_matched`, `features`, `has_ai_overview`, and `ai_overview_cites_us`.
Dates and timestamps may be null where the underlying data is unknown.

### Keyword History

```
GET /tracked-keywords/{trackedKeyword}/history?from=2026-09-01&to=2026-11-14
```

`from` and `to` use `YYYY-MM-DD`. Bounds are inclusive, with a maximum of 400
calendar days. `to` defaults to today; `from` defaults to 89 days before `to`
(a 90-day window). `from` must not be after `to`.

Returns `{keyword: {...}, gsc_daily: [...], serp: [...]}`. The keyword has the
same fields as the list, without `latest_serp`. Daily rows contain `day`,
`clicks`, `impressions`, `ctr`, `position`, and `page`, sorted by day ascending.
SERP snapshots contain the `latest_serp` fields above, sorted by `checked_at`
ascending, without results. Empty series are arrays.

### Latest SERP

```
GET /tracked-keywords/{trackedKeyword}/serp/latest
```

Returns `{data: {...}}` with the `latest_serp` fields and a `results` array sorted
by `rank_absolute` ascending. Each result contains `rank_absolute`, `rank_group`,
`type`, `domain`, `url`, `title`, and `is_ours`. Returns JSON 404 if no snapshot
exists.

It also returns the content of the feature blocks, kept from checks made on or after
2026-12-09 (null for older snapshots; an empty list when the SERP had no such block):

- `ai_overview`: null when the SERP had no AI Overview, otherwise `{references: [...]}`,
  the sources it cites (block and paragraph level, without duplicates), each with
  `domain`, `url`, `title`, `source`. These references also decide `ai_overview_cites_us`.
- `people_also_ask`: `question`, `rank_absolute` of the block, and the `url`, `domain`,
  `title` of the answer's source when Google shows one.
- `videos` (`video` and `short_videos` blocks): `block`, `rank_absolute`, `title`, `url`,
  `domain`, `source`, `timestamp`.
- `shopping` (`popular_products` and `shopping` blocks): `block`, `rank_absolute`,
  `title`, `url`, `domain`, `seller`, `price` (number), `currency`.

The keyword list (`latest_serp`) does not carry these blocks.

### Competitors

```
GET /sites/{site}/serp/competitors?days=28&limit=20
```

`days`: 7–90, default 28. `limit`: 1–100, default 20.
Returns `{data: [...]}` from `SerpCompetitorReport`, with `domain`, `keywords`,
`avg_position`, and `best_position` per row. Only organic top-10 competitors on
at least two active keywords qualify, using each keyword's latest snapshot
within the window.

### AI Overviews

```
GET /sites/{site}/serp/ai-overviews?days=28
```

`days`: 7–90, default 28. Returns `{data: {...}}` from
`AiOverviewPresenceReport`: `snapshots`, `with_ai_overview`, `citing_us`,
`share_citing` (null if no AI overview exists), and `keywords` containing
`keyword`, `market`, and `cites_us`. Counts cover snapshots in the window;
the keyword list uses each keyword's latest snapshot.

### SEO Insights

```
GET /sites/{site}/seo-insights?days=90&include_acknowledged=0&per_page=50
```

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `days` | integer | 90 | 1–365; rolling cutoff on `detected_at` |
| `include_acknowledged` | boolean | false | Include acknowledged insights (`1` / `0`) |
| `per_page` | integer | 50 | 1–100 |
| `page` | integer | 1 | Pagination page |

Returns a paginated `{data: [...], links: {...}, meta: {...}}` response containing
only the authorized site's `SEO_BUSINESS` insights. Fields: `id`, `type`,
`severity`, `title`, `payload`, `detected_at`, `acknowledged_at`. Ordered by
`detected_at` descending, then `id` descending. The global team scope remains
in effect. Snoozed insights are included if they satisfy these filters.

Invalid filters or date windows return 422 with Laravel's validation errors.

### Search engine updates

```
GET /api/search-engine-updates?from=2026-11-01&to=2026-11-14
```

Requires a Sanctum token with `seo:read`. This public ranking-update dataset has
no site or team restriction. Dates use `YYYY-MM-DD`, inclusive; `to` defaults
to today and `from` to 364 days before `to` (365 days). The maximum is three
calendar years, bounds included. Invalid, reversed, or excessive ranges return 422.

Returns `{data: [...]}`, ordered by `started_at` descending, then `id`
descending. Each update contains `id`, `engine`, `external_id`, `name`, `kind`
(`core`, `spam`, `discover`, `other`), `service`, `started_at`, nullable `ended_at`,
nullable `source_url`, `created_at`, and `updated_at`. Only Google Ranking
incidents are collected; ongoing incidents have no end date. The date filter
applies to `started_at`. Empty results return `{data: []}`.

### AI assistant referrals

```
GET /api/sites/{site}/ai-referrals?from=2026-11-01&to=2026-11-14&group=day
```

Requires `seo:read` and permission to view the site. Another team's site returns
404. Dates use `YYYY-MM-DD`, inclusive; `to` defaults to today and `from` to 89
days before `to` (90 days). Maximum: 400 days. `group` is `day` (default) or
`source`. Invalid filters, reversed dates, or excessive ranges return 422.

Returns `{data: [...]}`. `group=day` returns collected days in ascending order:
`day`, total `sessions`, `engaged_sessions`, `conversions`, merged `landing_pages`,
and `sources` (one object per source with `source` and the same metrics/pages).
Days without stored rows are omitted. `group=source` returns one object per
source with summed metrics and merged pages, ordered by sessions descending.
Empty results return `{data: []}`. Unauthenticated requests return 401; tokens
without `seo:read` return 403 on both routes.

`conversions` stores GA4's current `keyEvents` metric. `landing_pages` contains
objects `{path, sessions}`: the top ten pages per source and day, collected with
`landingPagePlusQueryString`. Grouping merges identical paths and sums their
stored sessions, sorted descending, without truncating the union. These page
counts cover the stored daily top tens, not every landing page.

The daily job rereads the last three complete calendar days (the scheduler's
current date determines the bounds; GA4 interprets dates in the property's
timezone). To backfill active sites (or one site), run
`seo:backfill-ai-referrals --days=90 [--site=ID]` (1–400 complete days).
AI source domains are maintained in `monitoring.ai_referrals.sources`.

### Tracked-page SEO history

All three routes require Sanctum authentication, the `seo:read` ability and the
`view` permission on the site. A site from another team is not visible (404).

| Route | Data |
|---|---|
| `GET /api/sites/{site}/index-states` | Google URL Inspection verdict, coverage/indexing/robots/fetch states, last crawl, Google/user canonicals and `inspected_at`. |
| `GET /api/sites/{site}/url-crux` | CrUX PHONE p75 LCP, INP, FCP and TTFB in milliseconds, CLS as a decimal string, `has_data`, collection period end and `captured_at`. A 404 from CrUX is stored as `has_data=false` with null metrics. |
| `GET /api/sites/{site}/backlinks` | Bing `link_count`, up to 20 sample `{source_url, anchor_text}` links and `captured_at`. A null sample means the page was outside the 50-page sampling budget; an empty array means the sample request returned no links. |

Without `url`, each route returns the latest stored row for each currently tracked
page. Pages without a stored row are omitted. Tracked pages are the normalized
non-null target URLs of active, non-paused keywords plus the URLs of the latest
SERP snapshots of active daily keywords. Normalization uses HTTPS, a lowercase
host and no fragment; paths and query strings are preserved. `latest=1` is accepted
for index states and is equivalent to the default.

With `url=https%3A%2F%2Fexample.com%2Fpage`, the route returns that URL's full stored
history, including pages no longer tracked. The URL is normalized before lookup.
The `url` filter takes precedence over `latest`; `latest=0` does not enable a
site-wide history query. Other sites' rows are always excluded.

Results are ordered by inspection/capture time descending, then ID descending.
Pagination uses `per_page` (default 50, range 1–100) and `page` (starting at 1).
The JSON response is a Laravel paginator with `data`, `total`, `per_page`,
`current_page`, `last_page` and pagination links. Invalid parameters return 422.

Index inspections run daily at 05:30, URL CrUX on Mondays at 05:00 and Bing
backlinks on Mondays at 05:15, in the scheduler's timezone. Index inspections
require an explicitly configured GSC property and normally rotate no faster than
every seven days, with a default daily site budget of 200. URL CrUX records,
including absence of data, are refreshed weekly.

### Site SEO brief

```text
GET /api/sites/{site}/seo-brief
PUT /api/sites/{site}/seo-brief
```

Both routes require Sanctum authentication. GET requires `seo:read` and the site's
`view` permission; PUT requires the new `seo:write` ability and `update` permission.
An unauthenticated request returns 401; a missing ability returns 403. Foreign-team
sites return 404 on GET (team-scoped binding), 403 on PUT (explicit policy check).

The response is wrapped in `data`, with `id`, `site_id`, `audience`, `money_pages`,
`focus_topics`, `known_competitors`, `notes_markdown`, `updated_by`, `created_at`, and
`updated_at`. GET also includes `recent_milestones`: the latest 20 milestones belonging
to this site, ordered by `occurred_on` descending, then ID descending, with the same
fields as the milestones API. Shared team-wide milestones are not included here.
With no brief yet, all brief fields are null; milestones are still returned.

PUT accepts a JSON object containing any of:

| Field | Validation |
|---|---|
| `audience` | Nullable string, at most 5,000 characters |
| `money_pages` | Nullable list, at most 100 `{url, note}` objects; required HTTP(S) URL at most 2,048 characters; optional nullable note at most 500 |
| `focus_topics` | Nullable list, at most 50 strings of at most 120 characters |
| `known_competitors` | Nullable list, at most 100 `{domain, note}` objects; required hostname without scheme or path (at most 253 characters); optional nullable note at most 500 |
| `notes_markdown` | Nullable string, at most 50,000 characters |

PUT has **PATCH semantics**: omitted fields remain unchanged, explicit null clears a
field, and lists replace the previous list. It upserts one brief per site and always
records the authenticated user as `updated_by`. JSON Markdown is stored verbatim,
including whitespace and an empty string; it is not rendered as HTML. Validation
errors return 422.

### Shared GA4 reports

The shared client used by the AI referral collector paginates GA4 `runReport`
responses and preserves `metadata.currencyCode`
([official GA4 documentation](https://developers.google.com/analytics/devguides/reporting/data/v1/quickstart)).

### Page revenue collection and keyword priority

The daily job collects the three most recent complete days. Manual backfill:
`seo:backfill-page-revenue --days=90 [--site=ID]` (1–400 complete days). Each day's
GA4 report uses `date` and `landingPage`, keeps positive-session rows, and reads the
top 5,000 by sessions. Landing pages are stored as normalized paths (see below), so
`/a` and `/a/` add up into one row. Paths longer than 1,024 characters are skipped. An unsupported
`totalAdRevenue` metric triggers a retry without it; ad revenue then stays zero.
Successful revised reports upsert their rows and remove pages no longer returned.

After collection, active keywords receive the sum of `total_revenue + ad_revenue`
for their page over the last 30 complete days, excluding today. `target_url` takes
precedence over the latest snapshot's `our_url`. Paths are matched without query
strings or trailing slashes; the root remains `/`. Each keyword on a shared page
receives the full page value: this is a priority signal, not accounting. Missing
page revenue becomes zero; a keyword without either URL has null revenue.

### Landing page revenue API

```text
GET /api/sites/{site}/page-revenue?from=2026-11-01&to=2026-11-14&page=1&per_page=100
```

Requires Sanctum authentication, `seo:read`, and the site's `view` permission.
Unauthenticated requests return 401, missing ability returns 403, and another team's
site returns 404. Invalid parameters return 422.

`from` and `to` are inclusive `Y-m-d` dates. `to` defaults to today and `from` to
29 days before `to` (30 days inclusive). The maximum window is 400 days. `page`
starts at 1. `per_page` is an integer from 1 to 500, default 100; `limit`, its former
name, is still accepted when `per_page` is absent.

Pages are joined on a normalized path, the same one both collectors store: host,
query string and fragment removed, trailing slash removed except for the root `/`,
percent-escapes decoded (kept as is when the result would not be valid UTF-8). The
join applies the same normalization when reading, so rows stored before it existed
(`/charades/` from AdSense, `/charades` from GA4) are merged without rewriting
history.

`data` is a list of totals per `page_path`: `sessions` and `key_events` are integers;
`total_revenue` and `ad_revenue` are decimal strings with four fractional digits;
`currency` comes from GA4 response metadata and is nullable. A page with multiple
known currencies returns null for currency; amounts are not converted.

Results are sorted by revenue descending, where a page's revenue is the larger of
GA4 `total_revenue + ad_revenue` and `adsense_revenue`, then by sessions descending,
then by path. The comparison ignores currencies. The response is a Laravel paginated
resource: `data`, `links` (`first`, `last`, `prev`, `next`) and `meta`
(`current_page`, `from`, `last_page`, `path`, `per_page`, `to`, `total`), as in the
other paginated SEO endpoints. Links keep the query string. An empty result has
`"data": []` and `meta.total` 0.

`adsense_revenue` is a separate four-decimal string, or null when no eligible
AdSense page data exists in the requested window. `adsense_currency` is separate
from GA4 currency (null for missing or mixed currencies). AdSense-only pages are
included with zero GA4 metrics and null GA4 currency. Never add AdSense and GA4 ad
revenue: linking the accounts would double count earnings; the sort takes the larger
of the two for that reason.

AdSense page collection reads the last three complete days daily. Backfill with
`adsense:backfill-page-revenue --days=30 [--site=ID]` (1–30 complete days).
Reports use DATE + PAGE_URL and ESTIMATED_EARNINGS, in chunks of at most seven
days. Days explicitly use the AdSense account timezone (`ACCOUNT_TIME_ZONE`).
Page URLs are stored as normalized paths, like GA4 landing pages: GA4 drops the
trailing slash that AdSense keeps, so `/charades/` is stored as `/charades`. Only the exact site host (with or without www) and its
declared domain aliases are accepted. If every returned row is ignored, existing
data is preserved with a warning. Successful revisions replace the
requested AdSense rows, independently of GA4. Missing pages do not imply zero
revenue: Google requires a minimum number of impressions.

Official documentation checked 2026-12-07: [Page URL breakdown](https://support.google.com/adsense/answer/11988478)
limits this breakdown to the last 30 days and AdSense for content; the
[API dimensions documentation](https://developers.google.com/adsense/management/metrics-dimensions)
specifies complete URLs that may be canonicalized. Collected history remains
stored locally beyond this API retrieval window.

Amazon revenue remains out of scope pending the decision on its data source.

### Zombie pages API

```text
GET /api/sites/{site}/zombie-pages?page=1&per_page=100
```

Every published page of the site with no search visibility: the full list behind the
`zombie_page` insight, whose payload only carries a sample.

Requires Sanctum authentication, `seo:read`, and the site's `view` permission.
Unauthenticated requests return 401, missing ability returns 403, and another team's
site returns 404. Invalid parameters return 422. Limited to 30 requests per minute.

`page` starts at 1. `per_page` is an integer from 1 to 500, default 100.

The list is computed on request with the insight's criterion: a URL of the site's
sitemap with no row in the page metrics nor in the seen pages over the last
`window_days` days (Google), and no Bing impression in a week of
`bing_page_stats` dated inside the same window (Bing). A successful result is cached for 10 minutes, so walking the
pages reads one consistent list.

The JSON response is a Laravel paginator (`data`, `total`, `per_page`,
`current_page`, `last_page`, ...). Each row holds `url`, `lastmod`, `impressions` and
`clicks` (Google), `bing_clicks` and `bing_impressions` (all four always 0, by
definition of the criterion), and `from` / `to`, the window examined.
Rows are unique and sorted by URL.

| Field | Meaning |
|-------|---------|
| `status` | `ok`, or why the site cannot be judged (empty list): `no_sitemap`, `insufficient_history`, `sitemap_unavailable`, `too_many_pages` |
| `published_count` | URLs read from the sitemap |
| `zombie_count` | Zombie URLs as the insight counts them (sitemap duplicates included, unlike `total`) |
| `meets_insight_thresholds` | Whether the share and number of zombie pages are high enough to raise the insight. The list is returned either way |
| `window_days` | Length of the window |
| `engines_checked` | Engines whose per-page data was read: `["google", "bing"]` when Up holds Bing per-page weeks for the site inside the window, `["google"]` otherwise, `[]` when `status` is not `ok` |

Bing counts only when it was checked: with `engines_checked` at `["google"]`, a
listed page may still get Bing traffic (Bing property not configured, or no weekly
collection yet). The `zombie_page` insight applies the same criterion and carries
`engines_checked` in its payload.

### Bing page stats API

```text
GET /api/sites/{site}/bing/page-stats?page_url=&from=&to=&page=1&per_page=100
```

Bing's weekly figures per page, as collected by `GetPageStats`: one call per site
with a `bing_url`, once a week. The pass runs daily at 05:45 and takes the sites
whose id falls on that day (`id % 7` = day of week), spaced by
`BING_PAGE_STATS_SPACING_MINUTES` (10 by default), so the weekly calls spread over
seven days on the shared Bing account. Each call returns about six months;
every week is kept, so a page can be compared with itself at the same season.

Requires Sanctum authentication, `seo:read`, and the site's `view` permission.
Unauthenticated requests return 401, missing ability returns 403, and another team's
site returns 404. Invalid parameters return 422.

| Parameter | Meaning |
|-----------|---------|
| `page_url` | Optional. One page, matched on the normalised URL (www and trailing slash ignored). Named `page_url` because `page` is the pagination index |
| `from`, `to` | Optional, `Y-m-d`, bounds included, applied to `week`. `to` must not precede `from` |
| `page`, `per_page` | Pagination: `page` from 1, `per_page` from 1 to 500, default 100 |

The JSON response is a Laravel paginator, newest week first, then by page. Each row:

| Field | Meaning |
|-------|---------|
| `page` | Page URL as Bing reports it |
| `week` | Week date given by Bing (`Y-m-d`) |
| `clicks`, `impressions` | Bing figures for that page and week |
| `avg_click_position`, `avg_impression_position` | Bing averages, `null` when there is nothing to average (Bing sends -1) |

### Create a recommendation

POST /api/sites/{site}/recommendations requires seo:write. Required: kind (problem/action/opportunity), title. Optional: facet, detail, evidence, impact, effort, run_id, seen_on, with batch validation limits. Reuses normalized-title sync; existing recommendations retain their status. Returns 201 for a new recommendation, or 200 when its normalized identity already exists; omitted optional fields on an existing row are preserved. Both return the recommendation in data. Missing fields: 422; missing ability: 403; another team: 404.

Recommendation status also accepts measuring: applied, awaiting measurement, before done. Batch sync preserves it. No schema change is needed (status is a string).

Milestone rows include bing_impact (null when ineligible): metric, before, after, delta_pct, verdict, impression_swing. Bing CTR is the unweighted mean of four seven-day CTRs per window; weeks without impressions are omitted. impression_swing flags an absolute change greater than 50% in total impressions (zero before and positive after is flagged). Computed from current Bing data at read time; existing impact remains the stored Google measurement.

Zombie-page rows include lastmod: the sitemap lastmod string for that URL, or null when absent. Selection criteria are unchanged. Metadata follows child sitemaps and is cached with the paginated selection.

Pages with a sitemap lastmod newer than min_history_days (30 days by default) are excluded from zombie lists and alerts, while remaining in published_count. Missing or invalid lastmod keeps the existing visibility-based classification.

### SERP tracking health

`GET /sites/{site}/serp/health` requires `seo:read` and permission to view the site.
Returns `{data: {from, to_exclusive, min_impressions, keywords_below_min_impressions,
eligible_snapshots, snapshots_without_position, share_without_position}}`. The window is
the seven completed UTC days before today, with an exclusive upper bound. Eligible
snapshots belong to active tracked keywords whose Search Console impression-weighted
average position over that same window is positive and at most 10, with at least
`min_impressions` impressions over the window. Only daily rows with positive impressions
and a non-null position contribute. `min_impressions` defaults to 20 and can be set with
the `min_impressions` query parameter (integer, 0 to 100000; 0 restores the unfiltered
count). A handful of impressions on a generic query often comes from a local pack shown
near the business or from a mobile result, which the national desktop capture cannot
see. `keywords_below_min_impressions` counts the active keywords left out for that reason. Every snapshot counts, including repeat checks for a keyword.
The share is a fraction from 0 to 1, or null when no snapshots qualify. Missing GSC
rows and keywords never checked are excluded; they are not healthy observations.
This measures disagreement between two data sources, not proof of a provider fault:
GSC combines devices and observations, unlike a single desktop SERP capture.

A null SERP `position` means the site's domain was absent from the returned organic
items. `depth` records the requested depth, not the number of unique organic URLs
received. Feature blocks and duplicate URLs may occur in the returned items;
rank_group is retained as reported by the provider, without deduplication or
renumbering. A null result alone does not establish absence from Google's top 20.

`last_seen_top20_at` can be advanced by either a SERP rank <=20 or a positive-
impression GSC daily average position <=20. It is not exclusively a timestamp
of a successful provider capture.

SERP snapshots include nullable `provider_metadata`. Legacy rows remain null
(no backfill). New DataForSEO observations contain `provider_task_id`,
`request_source: "provider_task_data"`, `request`, `response`, and `items_by_type`.
Request fields are the provider's echoed keyword, tag, depth, location code/name,
language code/name, device, OS and search-engine domain when supplied; missing
fields are omitted, not reconstructed from current keyword settings. Response
fields preserve effective values plus check_url, datetime, items_count and
se_results_count when returned. `items_by_type` counts top-level provider items
before local-block expansion. Only scalar allowlisted fields are persisted.
Keyword resources also expose `active`; tier alone does not mean a keyword is
enabled for paid checks. Use `active=1` when listing currently enabled keywords.

`provider_metadata.request.resolve_poisoned_results` records the echoed request
flag. `provider_metadata.from_web` is a list of `{rank_absolute, rank_group}` for
organic items whose provider `checks` array contains `from_web`. Empty means no
returned item was marked, not guaranteed verification: DataForSEO may return the
original results when its Web reference is unavailable. New tasks explicitly
request poisoned-result resolution, priced as one additional page per task.

### SERP budget configuration

`KEYWORD_SERP_BUDGET_USD` sets each team's monthly SERP budget in USD and defaults
to **7**. The budget guard uses the same $7 fallback when its configuration key
is absent. An explicit environment override takes precedence; changing the code
default does not replace an existing production override. At 100% of the budget,
only daily checks continue; at 110% ($7.70 with the default), all paid checks stop
until the next UTC month. Verification fees are included in estimated costs.

### DataForSEO research budget and spending ledger

Calls outside rank tracking (Labs discovery, keyword metrics, on-demand SERP, keyword research) are
logged one row per call in `dataforseo_spends` and capped per team and per UTC month by
`DATAFORSEO_RESEARCH_BUDGET_USD` (default **15**). This cap is separate from
`KEYWORD_SERP_BUDGET_USD`, so research never slows down rank checks. Before each call
the highest possible cost (every requested row returned) is checked against what is
left; a call that would exceed the cap is not sent. The ledger stores the cost the API
returns. When the reply is lost (timeout, 5xx), the call may still have been billed: the
row stores the pre-call estimate with `estimated: true`. A refused call (4xx, 40xxx) is
not billed and not logged. Calls are never retried automatically.

```text
GET /api/dataforseo/spend?month=2026-12&page=1&per_page=100
```

Requires `seo:read`; covers the caller's team. `month` is `YYYY-MM` (UTC), default the
current month. `per_page` is 1–500, default 100. Returns a paginated list, newest first:
`id`, `endpoint` (`labs/ranked_keywords`, `labs/competitors_domain`, …), `site_id`
(null once the site is deleted), `provider_task_id` (null when the call returned several
tasks or none), `tasks`, `rows` (rows returned and billed), `cost_usd` (six-decimal
string), `estimated`, `spent_at`. `summary` adds the month (`month`), the research cap
(`research.budget_usd`, `spent_usd`, `remaining_usd`, and `by_endpoint` with `calls`,
`tasks`, `rows`, `cost_usd`), rank tracking spending from the SERP ledger
(`serp_tracking.budget_usd`, `spent_usd`) and `total_spent_usd`.

### DataForSEO Labs discovery

`seo:labs-discovery` runs on the 2nd of each month at 05:30 UTC. For each active site it
calls Labs `ranked_keywords` and `competitors_domain` on the site's market: the market of
its `primary_locale`, otherwise the market most of its active tracked keywords use; a site
with neither is skipped. The target is the primary domain without `www.`. Ranked keywords
are organic positions only, sorted by estimated traffic (ETV) descending, at most
`DATAFORSEO_LABS_RANKED_KEYWORDS_LIMIT` rows (default 500); competitors at most
`DATAFORSEO_LABS_COMPETITORS_LIMIT` (default 50), the site itself removed. Each call is
paid (public price checked 2026-12-08: $0.012 per task + $0.00012 per returned row, at
most $0.072 and $0.018 per site with the defaults) and goes through the research budget.
A site already collected this month is skipped; options: `--site=ID`,
`--kind=ranked_keywords|competitors` (repeatable), `--force` (call again this month),
`--dry-run` (list calls and highest cost, send nothing).

```text
GET /api/sites/{site}/labs/ranked-keywords?page=1&per_page=100
GET /api/sites/{site}/labs/competitors?page=1&per_page=100
```

Both require `seo:read` and the site's `view` permission (another team's site: 404) and
never call DataForSEO. They return the latest snapshot of the site, or JSON 404 when none
exists. `per_page` is 1–500, default 100; the response is a Laravel paginated resource
like page revenue, plus `snapshot`: `fetched_at`, `market`, `location_code`,
`language_code`, `target`, `total_count` (results Labs knows for the target),
`items_count` (rows stored) and `cost_usd` (billed cost of the call, null if unknown).

Ranked keyword rows: `keyword` (normalized like tracked keywords), `search_volume`,
`keyword_difficulty`, `cpc`, `serp_type`, `position` (rank_group), `rank_absolute`,
`url`, `etv`, and `tracked_keyword_id`: the tracked keyword of this site with the same
keyword on the snapshot's market, or null. The match is made at read time, so a keyword
tracked after the snapshot shows as tracked. Sorted by `etv` then `search_volume`
descending (nulls last), then keyword.

Competitor rows: `domain`, `avg_position` (on shared keywords), `intersections` (shared
keywords), `organic_etv` and `organic_count` (whole domain), sorted by `intersections`
descending.

### Tracked keyword volume and difficulty

`keywords:refresh-metrics` runs on the 3rd of each month at 05:30 UTC. For each team it
takes the active keywords of active sites not refreshed since the start of the month, groups
them by market (location and language) across sites, and sends one Google Ads
`search_volume` task and one Labs `bulk_keyword_difficulty` task per group of up to 1,000
keywords. Both calls are paid and go through the research budget (public prices checked
2026-12-08: about $0.075 per search volume task, $0.01 per difficulty task plus $0.0001 per
keyword). Google Ads refuses a whole task for one keyword over 80 characters or 10 words or
with symbols it does not accept: such keywords are left out of the volume call and keep a
null volume. A failed call keeps the previous values. Options: `--site=ID` (only that site's
keywords), `--force` (refresh again this month), `--dry-run` (list tasks and highest cost,
send nothing). The values are read through `GET /sites/{site}/tracked-keywords`.

### SERP overlap

```text
POST /api/serp/overlap
{"query_a": "standing desk", "query_b": "bureau assis debout", "market": "fr"}
```

Requires `seo:write` (it may pay for up to two SERP checks); covers the caller's team;
10 requests per minute. `query_a` and `query_b`: 1–255 characters, normalized like tracked
keywords (lowercase, single spaces). `market`: a key of `monitoring.keyword_serp.markets`.

Each side reuses, in this order, the latest snapshot of a tracked keyword of the team with
the same keyword and market, then the latest on-demand check of the same query and market
(`serp_queries`), if younger than `DATAFORSEO_SERP_OVERLAP_MAX_AGE_DAYS` (default 30).
Otherwise it runs one live Google top 10 check (`/serp/google/organic/live/advanced`, desktop,
depth 10, `resolve_poisoned_results`; about $0.004, public price checked 2026-12-08),
logged in the research ledger (`endpoint`: `serp/organic_live_advanced`) under the research
budget, and stored, so the same comparison inside the window does not pay again. Two
identical calls at the same time pay once: the second waits for the first.

Response `data`: `market`; `a` and `b`, each with `query`, `source` (`tracked`, `cache`,
`live`), `checked_at`, `tracked_keyword_id` (for `tracked`, otherwise null) and `results`
(organic results ranked 1–10: `rank`, `domain`, `url`, `title`); `common`, the URLs found on
both sides with `url` (host without `www.`, path without trailing slash, no scheme, query
string or fragment), `rank_a` and `rank_b`, ordered by `rank_a`; `common_count`; `cost_usd`
(six-decimal string, what this call paid, `0.000000` when both sides were reused).

Errors: 422 invalid input, 403 missing ability, 429 research budget exhausted (nothing
sent), 503 DataForSEO not configured, 502 check failed (a lost reply is in the ledger at
its estimate), 409 the same query is already being checked.

### Keyword research

```text
POST /api/keywords/research
{"seed_keywords": ["standing desk", "bureau"], "market": "fr", "limit": 100, "match": "phrase",
 "include": ["bureau", "desk"], "min_volume": 50, "max_difficulty": 40, "intent": "commercial",
 "site_id": 12, "dry_run": false}
```

Requires `seo:write` (it may pay for DataForSEO Labs calls); covers the caller's team;
10 requests per minute. Exactly one of:

- `seed_keywords`: 1–20 strings of 1–255 characters, normalized like tracked keywords
  (lowercase, single spaces), deduplicated and sorted. `match` chooses the call:
  - `phrase` (default): Labs `keyword_ideas` with `closely_variants: true`, the phrase-match
    algorithm. The ideas still come from the seeds' product categories: DataForSEO does not
    promise that they contain the seed's words (add `include` for that).
  - `broad`: Labs `keyword_ideas` in broad match (the behaviour before `match` existed), the
    widest and the least on topic.
  - `contains`: Labs `keyword_suggestions`, one call per seed (1–5 seeds, each at least 3
    characters): only keywords that contain the seed's words, in any order. The `limit` is
    shared between the seeds (rounded up), the keywords of all seeds are merged by search
    volume and cut at `limit`.
- `target_domain`: a domain or subdomain (a URL is reduced to its host, without `www.`).
  Calls Labs `keywords_for_site`.

`market`: a key of `monitoring.keyword_serp.markets` (`fr`, `de`, `es`, `it`, `en` for the
United States, `en-GB`, `en-CA` for Canada in English, …), sent as its location and
language. `limit`: 1–1000, default 100. Optional filters, applied by DataForSEO before the
limit: `min_volume` (search volume ≥), `max_difficulty` (0–100, difficulty ≤), `intent`
(`informational`, `navigational`, `commercial`, `transactional`, the main intent),
`include` (1–5 words or phrases without `%`, `_` or `\`, normalized like keywords: keep the
keywords that contain at least one of them, sent as `keyword like %word%` conditions joined
by `or`; in both modes).
`site_id` (optional, a site of the team) is written on the research and its ledger row.

Each call returns, per keyword, the volume, difficulty, CPC, competition, main intent and
the last 12 months of volume: no second paid call. "People also ask" and related searches
are not returned (they would need another paid endpoint). Price: $0.012 per call plus
$0.00012 per returned keyword, the same for the three endpoints (public price checked
2026-12-18); the highest cost (every call billed, every requested keyword returned: about
$0.024 for 100 keywords in one call, $0.132 for 1000, $0.048 for 100 keywords from three
seeds in `contains`) is checked against the research budget before sending, and the cost
the API returns is logged in the research ledger as one row (`endpoint`:
`labs/keyword_ideas`, `labs/keyword_suggestions` with `tasks` the number of seeds, or
`labs/keywords_for_site`).

An identical research (same seeds or domain, market, limit, match and filters) of the team younger
than 30 days is served from the database for free (`source: cache`), whatever its
`site_id`. Two identical calls at the same time pay once: the second waits for the first.

`dry_run: true` sends nothing and stores nothing: `data` holds `dry_run`,
`cached_research_id` (the stored research that would answer, or null), `estimate_usd`
(highest cost, `0.000000` when a stored research would answer), `fits_budget` and `budget`.

Response `data`: `research_id`, `source` (`live` or `cache`), `site_id`, `mode` (`seeds` or
`domain`), `seed_keywords`, `target_domain`, `market`, `location_code`, `language_code`,
`limit`, `match` (null in domain mode; `broad` for a research stored before the parameter
existed), `filters`, `total_count` (keywords DataForSEO knows for this request, summed over
the seeds in `contains`),
`items_count`, `partial` and `failed_seeds` (`[{seed, status_code, status_message}]`, empty
unless a `contains` call failed: the research keeps the keywords of the other seeds, every
call stays in the ledger at its cost, and an identical request serves this partial
research from storage; run the failed seeds alone to complete it), `checked_at`, `cost_usd` (six-decimal string, what this call paid,
`0.000000` from the cache), `cost_paid_usd` (what the research cost when it ran),
`budget` (`budget_usd`, `spent_usd`, `remaining_usd` for the current UTC month) and
`keywords`, in DataForSEO order (by search volume in `contains`): `keyword`, `seed` (the
domain in domain mode; in `contains`, the seed of the call that returned it; in `broad` and
`phrase`, since `keyword_ideas` does not say which seed an idea comes from, the seed
contained in the keyword, else the one sharing the most significant words, else null: words
under three letters and common function words such as `des`, `pour`, `the` do not count),
`search_volume`,
`keyword_difficulty`, `cpc`, `competition` (0–1), `intent`, `monthly_searches`
(`[{year, month, search_volume}]`, newest first) and `tracked_keyword_id` (a tracked
keyword of the team, or of `site_id` when set, with the same keyword and market, read at
answer time). Any metric DataForSEO does not return is null.

Errors: 422 invalid input, 403 missing ability, 429 research budget exhausted (nothing
sent; the body adds `estimate_usd` and `budget` with what remains), 503 DataForSEO not
configured, 502 research failed (a lost reply is in the ledger at its estimate), 409 the
same research is already running.

```text
GET /api/keywords/research?site_id=12&page=1&per_page=25
GET /api/keywords/research/{research_id}
```

Require `seo:read`; never call DataForSEO. The list returns the team's researches, newest
first, optionally those of one site (`per_page` 1–100, default 25), each with the fields
above except `source`, `budget` and `keywords`, plus `cost_usd` (what it cost when it ran).
The detail returns the stored research like the POST, with `source: cache`; 404 for a
research of another team.
