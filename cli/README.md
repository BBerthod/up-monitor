# Up CLI

Requires Node.js 18 or later and the dependencies declared in `package.json`.
Run the installed `up` binary, or `node cli/bin/up.js` from the repository root.

## SEO commands

The SEO group only sends GET requests. For an agent, use `--json`: stdout contains
only the full API JSON response, including any pagination metadata and links.
Without it, the CLI prints compact tables or named sections; long cells are
shortened to 64 characters. Use JSON to obtain complete values.

In Up, open **Settings → API tokens**, create a token with the **SEO read-only**
preset (`seo:read`), and copy it. This preset is provided by the application.
Configure it with:

```sh
up login '<token>' --url https://up.example.com
up seo sites --json
up seo keywords my-site --tier daily --is-target 1 --page 1 --per-page 50 --json
up seo history 123 --from 2026-10-01 --to 2026-10-31 --json
```

For an agent, inject `UP_TOKEN` through its environment or secret manager and set
`UP_URL=https://up.example.com`. These variables override saved settings and are
never saved by the CLI. The URL is the application base URL, **without `/api`**.
The default is `http://localhost:8000`. `up login` saves its explicit token and,
when provided, `--url`; it does not print the token.

Every command below accepts `--json`. `<site>` can be a numeric ID or a site alias
(case insensitive). Aliases are resolved using every page of `/api/sites`, with
no tracking filter. Unknown or ambiguous aliases fail with a clear message;
use the numeric ID to disambiguate. Numeric IDs do not require a listing request.

All routes in this table have the `/api` prefix. Options use hyphens in the CLI
and underscores in the HTTP query (`--per-page` becomes `per_page`). Every query
option takes a value; for boolean options, pass `0` or `1` explicitly.

| Command | GET route | Query options |
| --- | --- | --- |
| `up seo sites` | `/sites` | `--tracking`, `--page`, `--per-page` |
| `up seo keywords <site>` | `/sites/{site}/tracked-keywords` | `--market`, `--tier`, `--active`, `--is-target`, `--q`, `--page`, `--per-page` |
| `up seo history <keywordId>` | `/tracked-keywords/{id}/history` | `--from`, `--to` |
| `up seo serp <keywordId>` | `/tracked-keywords/{id}/serp/latest` | None |
| `up seo competitors <site>` | `/sites/{site}/serp/competitors` | `--days`, `--limit` |
| `up seo ai-overviews <site>` | `/sites/{site}/serp/ai-overviews` | `--days`, `--limit` (accepted but ignored by the current report) |
| `up seo insights <site>` | `/sites/{site}/seo-insights` | `--days`, `--include-acknowledged`, `--page`, `--per-page` |
| `up seo brief <site>` | `/sites/{site}/seo-brief` | None |
| `up seo updates` | `/search-engine-updates` | `--from`, `--to` |
| `up seo index <site>` | `/sites/{site}/index-states` | `--url`, `--latest`, `--page`, `--per-page` |
| `up seo crux <site>` | `/sites/{site}/url-crux` | `--url`, `--latest`, `--page`, `--per-page` |
| `up seo links <site>` | `/sites/{site}/backlinks` | `--url`, `--latest`, `--page`, `--per-page` |
| `up seo ai-traffic <site>` | `/sites/{site}/ai-referrals` | `--from`, `--to`, `--group` |
| `up seo revenue <site>` | `/sites/{site}/page-revenue` | `--from`, `--to`, `--limit` |
| `up seo daily <site>` | `/sites/{site}/seo-daily` | `--from`, `--to`, `--engine` |

Filters and API limits:

- `--tracking`: `tracked`, `paused`, `dropped`. `sites` defaults to 15 rows per page.
- Keywords: `--tier daily|weekly|monthly|paused`, `--market` must be a configured
  market key, `--q` is a substring (maximum 255 characters). Default page size 50,
  maximum 200. `--active` and `--is-target` accept `0` or `1`.
- History dates are `YYYY-MM-DD`, inclusive; default 90 days ending today,
  maximum 400 days. History contains `keyword`, `gsc_daily`, and `serp` sections.
- Competitors and AI overviews: `--days` 7–90 (default 28); `--limit` 1–100
  (competitors default 20). AI overviews returns counts and a keyword list.
- Insights: `--days` 1–365 (default 90), default page size 50, maximum 100;
  `--include-acknowledged 1` includes acknowledged insights (excluded by default).
- Index, CrUX, backlinks: default page size 50, maximum 100. Without `--url`,
  the API returns the latest row per tracked URL; with `--url`, it returns that
  URL's history. The API validates `--latest 0|1` but currently does not use it.
- AI traffic: `--group day|source` (default `day`); default 90 days, maximum 400.
- Revenue: default 30 days, maximum 400; `--limit` 1–500 (default 100).
- Updates: default 365 days, maximum three years.
- Daily: `--engine google|bing` (omit for both); default 90 days, maximum 500.
- Date ranges use `--from` and `--to` (`YYYY-MM-DD`); omitted `--to` means today.
  For paginated endpoints, request subsequent pages explicitly. Numeric
  `--page` starts at 1; `--per-page` starts at 1. JSON preserves server metadata.

Exit status is **0** on success, **1** on failure. Errors go to stderr, including
missing authentication, HTTP 401, 403 (`token lacks the seo:read ability` or denied
resource access), 404, validation errors and network failures. A missing latest
SERP snapshot can return 404. Errors never dump Axios request headers or tokens.

```sh
up seo --help
up seo keywords --help
cd cli
node --test
```

Tests use simulated HTTP clients and do not contact a server. The Commander
integration test runs when Commander is available; other tests need no npm
packages. Help does not load stored configuration or require an API token.
