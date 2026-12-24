# SERP false absence investigation (2026-12-08)

## Evidence and limits

Only authenticated GETs of the five keyword histories and latest snapshots were
used. No provider request, production database access, monitor/keyword edit or
environment-file read was performed. Raw provider responses were not stored;
production application logs were lost at redeployment (coordinator confirmation).
The fixtures in `tests/Fixtures/serp/reconstructed` reconstruct provider envelopes
from persisted rows, explicitly not raw responses. They reproduce the outcomes
below through the provider parser and recorder without dropping any stored rows.

| Keyword id | Latest capture UTC | Requested depth | Organic rows / unique URLs | Recorded and replayed position | GSC positions Dec 1–5 |
| --- | --- | --- | --- | --- | --- |
| 144 enigme logique | Dec 8 04:35:07 | 20 | 17 / 17 | 6 | 3.83–5.57 |
| 157 charade difficile | Dec 7 04:34:42 | 20 | 17 / 15 | null | 5.61–6.81 |
| 145 devinette difficile avec réponse | Dec 8 04:34:44 | 20 | 18 / 16 | null | 4.04–8.70 |
| 112 blague humour noir 2026 | Dec 8 04:34:50 | 20 | 19 / 18 | null | 4.68–5.42 |
| 162 enigme | Dec 7 04:34:58 | 20 | 18 / 18 | null | 8.50–12.49 |

144 contains riddles.example at organic rank 6 (absolute 7), correctly
recognized. The other four contain no organic URL/domain for the tracked site;
a parser-only fix cannot recover an absent observation or infer its exact rank.
GSC averages are corroborating measurements, not the exact expected rank of one
desktop request. Their exact missing SERP positions remain unknown.

157 repeats the same ru.pinterest.com pin at ranks 2/9 and the same Etsy URL at
4/11. 145 repeats a Pinterest pin at 8/14 and a Scribd document at 9/11. 112
repeats a Scribd document. 162 has no duplicate organic URL, so duplicate removal
alone cannot solve the incident. All five have fewer organic rows than depth 20.
Deduplication would not retrieve missing results and renumbering would falsify
provider positions; neither is applied.

`last_seen_top20_at` is **not exclusively a SERP observation**:
`TrackedKeywordDailyCollector` also advances it to the latest GSC day whose
positive-impression average position is <=20. This explains the midnight Dec 5
value on 157/145 even when their last provider positions are null. The 258
non-null last_seen timestamps therefore do not independently prove a successful
provider capture; the daily GSC rows remain the direct corroborating evidence.

## Reconstructed request and code audit

`SerpTaskDispatcher::dispatch` supplies keyword text, stored `location_code`,
stored `language_code`, keyword id as tag, and depth to
`DataForSeoProvider::post`. The latter POSTs a JSON array to
`/v3/serp/google/organic/task_post` with `device: desktop`. It sends neither
`se_domain`, `os`, `search_param`, pagination offset nor an explicit search URL.
Depth is 10 when previous last_position is non-null and <=7, otherwise the
configured default (20). The five latest captures all retain requested depth 20.
French imports use location 2250 / language fr from the market configuration;
the read API did not expose their historical stored locale values. Thus
`location_code:2250, language_code:fr` is the code/config reconstruction, not
proof of what the provider actually executed. Task acknowledgements and effective
locale/search engine parameters cannot be recovered retroactively.

Before this fix, for each latest snapshot the reconstructed JSON task (assuming the unexposed
stored French locale matches market configuration) is:

```json
[
  {"keyword":"enigme logique","location_code":2250,"language_code":"fr","device":"desktop","depth":20,"tag":"144"},
  {"keyword":"charade difficile","location_code":2250,"language_code":"fr","device":"desktop","depth":20,"tag":"157"},
  {"keyword":"devinette difficile avec réponse","location_code":2250,"language_code":"fr","device":"desktop","depth":20,"tag":"145"},
  {"keyword":"blague humour noir 2026","location_code":2250,"language_code":"fr","device":"desktop","depth":20,"tag":"112"},
  {"keyword":"enigme","location_code":2250,"language_code":"fr","device":"desktop","depth":20,"tag":"162"}
]
```

These are five task bodies, not evidence that they were submitted together (the
latest dates differ). Tests assert these exact French request bodies without
making a provider call.

Fetch uses `/task_get/advanced/{id}`, takes the first task/result and preserves
all top-level items and provider ranks. Only `organic` rows can set organic
position; local/knowledge/AI/image blocks cannot. Matching lowercases domains,
removes www and accepts subdomains with a dot boundary. Regression tests cover
www, bare and subdomain ownership and nonorganic results. Latest snapshot uses
Laravel latestOfMany(checked_at), with id as the tie-breaker, rather than latest
inserted id. Keyword state also protects against out-of-order delivery.

Ranked remaining explanations (hypotheses, not proven causes):

1. Provider/Google capture quality or query interpretation: off-topic first
   results, duplicate URLs and large GSC disagreement across several sites. Raw
   check_url/effective keyword/engine metadata are needed to identify the cause.
2. Coverage: requested depth 20 demonstrably does not mean 20 unique organic
   URLs; prior rank <=7 also reduces the next request to depth 10. This can hide
   a rank near/beyond the returned boundary but does not explain every first-page
   discrepancy. Increasing paid depth without evidence was not done.
3. Locale, engine and device: desktop is explicit, locale comes from stored
   keyword values, se_domain is provider default. Foreign domains alone do not
   prove an incorrect French location. GSC averages can span devices and times.
4. Local normalization: replay finds no loss, rank mixup or www matching bug in
   these persisted rows. Unstored nested fields or redirect breadcrumbs cannot
   be audited retroactively.

## Missing checks

The dispatcher only selects active keywords on active sites, tier != paused,
next_check_at <= now (or null), and **no posted task**. A posted task can block a
new check for up to 25 days before collection marks it expired. Scheduling is
04:30 daily; collection runs every fifteen minutes on the default queue. The planner
can change tiers and due dates; intervals are daily 1, weekly 7, monthly 30 days,
with budget stretching up to weekly 14 / monthly 60. Monthly alone can explain a
Nov 14 observation still being current on Dec 8, but not overdue daily/weekly
keywords by itself.

Budget is per team, `monitoring.keyword_serp.budget_monthly_usd`, configured by
KEYWORD_SERP_BUDGET_USD (default $7, raised from $4 with Billy's approval).
At 100% only daily is allowed; at 110% all checks suspend. Dispatch also limits each batch to remaining estimated headroom.
The effective production setting is unknown and was not changed. Spending alone
cannot prove a ceiling was reached without knowing that effective setting.

Two code defects were reproduced and fixed:

- A failure of tasks_ready skipped the entire provider iteration, including the
  documented retry-by-id for known tasks older than one hour. Discovery failure
  now leaves known-task recovery enabled. Provider failures still defer safely.
- Adoption after a lost POST acknowledgement calculated intervals using the
  entire instance's budget and cached them across teams. It now calculates and
  caches by the keyword owner's team, matching normal dispatch.

Neither defect is claimed as the proven November production cause. The two
read-only queries in `serp-false-absent.sql` distinguish posted-task blockage,
future due dates, tiers, inactive sites and ledger spending. Billy approved these read-only queries and the coordinator supplied their output.
For the 61 keyword rows in those three sites, the cause is now established:

| Site | State from SQL | Why no new capture |
| --- | --- | --- |
| 2 | 25 inactive (8 daily, 8 weekly, 9 monthly), one active monthly | Inactive keywords are intentionally excluded, including all 8 never-checked rows here. The active monthly keyword is next due Dec 14. |
| 21 | All 18 inactive (10 daily, 5 weekly, 3 monthly) | Intentionally excluded despite old daily/weekly tier labels. |
| 20 | 14 active monthly, one paused, one active weekly, one active daily | Monthly next dates Dec 14–16; paused excluded; weekly checked Dec 7, daily checked Dec 8. None are currently overdue. |

All ledger rows since Nov 1 are done; no posted backlog is present. Team 1
spending totals $1.7412 in November and $0.9954 in December: below the then-default
$4, but an unknown custom budget cannot be ruled out from spending alone. SQL
shows future dates/inactive states fully explain the sampled three sites;
there is no evidence for a budget or queue blockage in that cohort. Site 18
has no ledger task since Nov 14, but its keyword states were not queried, so its
state was not established by that SQL sample. The complementary GET audit below
extends the evidence to all 15 tracked sites.
The API previously omitted active from keyword output; it now exposes that
boolean so an inactive daily keyword is distinguishable from an overdue one.
No database setting or task state has been changed in production.

## Full GET audit of the reported missing checks

A complementary read-only audit on Dec 8 around 05:47–05:49 UTC paginated
`GET /sites`, then compared each site's complete keyword list with its
`?active=1` list (the old resource omitted the active field). There are 587
keyword rows across 15 sites: 417 with tier != paused, **89 of those inactive**.
The paid-check perimeter is 328 active, non-paused keywords on 12 active sites.
The initial number 417 corresponds to non-paused rows, not enabled checks.

- All **15 never-checked non-paused keywords are inactive**. Another 21
  never-checked rows are active but paused and intentionally excluded.
- The **102 non-paused rows last checked before Nov 24** split into 74 inactive
  and 28 active rows with future next_check_at (27 monthly, one weekly).
- The **79 non-paused rows last checked on Nov 14** split into the same 74
  inactive rows and five active rows with future dates (four monthly, one weekly).
- Including Nov 24 adds one more active monthly row, next due Dec 24.

These figures reproduce the original 417/15/102/79 cohort counts and explain
why the old daily/weekly labels were misleading. No keyword needs a forced state
change to fix these apparent delays. Site 18's state is also covered by the GET
audit: it has no enabled non-paused keyword, consistent with no tasks since Nov 14.

## Poisoned SERP resolution and official sources

Checked on **2026-12-08**, using public documentation pages only (no DataForSEO
product API calls):

- [Official release announcement, Nov 16, 2026](https://dataforseo.com/update/detect-and-resolve-poisoned-google-results-with-dataforseo-serp-api).
- [Official explanation, published Nov 16, updated Nov 19, 2026](https://dataforseo.com/blog/poisoned-serps-the-fix-is-live-heres-how-it-works).
- [Google Organic task_post documentation, modified Nov 16, 2026](https://docs.dataforseo.com/v3/serp/google/organic/task_post/).
- [Advanced result documentation, modified Dec 4, 2026](https://docs.dataforseo.com/v3/serp/google/organic/task_get/advanced/).

The exact task parameter is `resolve_poisoned_results: true` on
`POST /v3/serp/google/organic/task_post`, Up's existing Standard endpoint.
It is also supported for Live, both devices and JSON/HTML. DataForSEO compares
the first page with Google's Web results and replaces affected organic listings;
other feature blocks remain unchanged. Marked organic items have **the string
`from_web` in `items[].checks`**, not a top-level boolean. If the reference fetch
fails, the provider can still return the original result, so enabling the option
is not proof that every response was independently verified. Do not combine it
with udm=web/14. Up sends neither incompatible parameter.

Up now explicitly enables the option on every task and stores both the echoed
request flag and the rank_absolute/rank_group pairs of organic items marked
from_web in provider_metadata.from_web. An empty list means no returned organic
item was marked; it does not prove a clean SERP. The documented behavior closely
fits the observed off-topic organic rows and GSC disagreement. The five historical
captures lack the source checks and cannot be proven poisoned retrospectively;
a new approved capture is required to validate the effect on those queries.

### Monthly cost model and budget proposal

The release announcement specifies a **fixed surcharge of one SERP page per
task**, independent of requested depth and whether poisoning is detected. At
Standard normal priority, the configured base is $0.0006/page:

| Requested depth | Before | With verification |
| --- | --- | --- |
| 10 | $0.0006 | $0.0012 (+100%) |
| 20 | $0.0012 | $0.0018 (+50%) |

This differs from doubling the whole price of a multi-page task. Up uses
Standard, not Live. The documented Live example is $0.002 to $0.004 for one page.

The GET audit's enabled cohort is 77 daily, 215 weekly and 36 monthly keywords.
Using code intervals 1/7/30 and adaptive depth (last_position <=7: one page,
otherwise two), there are three shallow daily and seven shallow weekly keywords.
Assume stable tiers and positions, successful checks, no budget stretching and a
30-day month. Expected checks are `count * 30 / interval`; current-day due dates
and exact calendar phase can move individual checks between months.

| Tier | Enabled | Tasks / 30 days | Before USD | With verification USD |
| --- | --- | --- | --- | --- |
| daily | 77 | 2,310 | 2.718000 | 4.104000 |
| weekly | 215 | 921.4286 | 1.087714 | 1.640571 |
| monthly | 36 | 36 | 0.043200 | 0.064800 |
| total | 328 | 3,267.4286 | **3.848914** | **5.809371** |

The extra fee is about **$1.960457/month (+50.9%)** for the current cohort.
If corrected rankings later make every check shallow, the same cadence would cost
about $3.920914/month; if every check stays at depth 20, about $5.881371/month.
Future adaptive-depth savings are not assumed when setting the new default budget.
Even stretching weekly to 14 days and monthly to 60 leaves about $4.956686 for
30 days, above the former $4 default budget. Daily-only verification costs $4.104 at
current depths. Thus the former $4 default could not sustain the full current cadence.
The effective production override remains unknown; nothing has been changed.

Billy approved raising the default to **KEYWORD_SERP_BUDGET_USD=7** per team.
Both application configuration and the guard fallback now use $7; an explicit
production environment override continues to take precedence.
For a conservative 31-day calendar phase with every task at depth 20, at most
`77*31 + 215*ceil(31/7) + 36*ceil(31/30) = 3,534` checks cost **$6.3612**.
$7 absorbs that current-cohort bound with a margin; growth and actual provider
prices still need monitoring. Team-level guard projections and fallback dispatch
estimates now include the extra page immediately, even while historical averages
still reflect cheaper, unverified requests. Accepted-task ledger costs remain the
actual provider acknowledgement, and adopted-task estimates add the fee when the
provider request echo confirms it.

## Durable diagnostics

SERP decisions, dispatch reasons and collection failures use a dedicated JSON
stderr channel at info level, independent of default file logging/LOG_LEVEL.
Budget decisions include effective budget, spend, projected spend, allowed tiers
and stretched intervals. Tier dispatch logs include due/sent counts and due date;
missing credentials, lock contention, refusals, uncertain POSTs and collection
failures have explicit reasons. The scheduled dispatch runs through an Artisan callback in the scheduler process.
Laravel command events redirect both streams to /dev/null by default, and even
targeting /dev/stderr leaves output swallowed by the child-process callback.
The scheduler-process callback lets service logging receive the JSON diagnostics.
Container log retention remains an infrastructure responsibility.

The approved migration adds nullable `serp_snapshots.provider_metadata`, with no
backfill. New DataForSEO captures retain an allowlisted request echo from task.data,
requested task id, effective response fields (including check_url, engine, locale,
device) and top-level item counts by type. Missing echo fields are not inferred;
old rows remain null. No full response, nested arbitrary data or credentials are
stored. The metadata is exposed with snapshots in the read API.

The API health indicator and its scope are described in `docs/api.md`.

## Production recheck after deployment (requires Billy's approval)

Run once inside the production application directory. This uses the application
provider and shared dispatch lock, checks the effective team budget and existing
posted tasks, and creates only new paid task ledger entries. Normal scheduled
collection will record the results within its next passes. It leaves tier,
active, target URL and the existing next_check_at cadence unchanged. If a POST is
uncertain, inspect logs/provider state before repeating; do not blindly retry.
The cost check is a conservative estimate, subject to the actual provider price.
With verification enabled, five depth-20 tasks are estimated at $0.009 total.

```sh
php artisan tinker --execute='
$lock = Illuminate\Support\Facades\Cache::lock(App\Console\Commands\DispatchSerpChecksCommand::LOCK, 3600);
if (! $lock->get()) { throw new RuntimeException("SERP dispatch already running"); }
try {
    $keywords = App\Models\TrackedKeyword::query()->onActiveSites()->where("active", true)->whereIn("id", [144,157,145,112,162])->with("site")->get();
    if ($keywords->count() !== 5) { throw new RuntimeException("Expected all five active keywords on active sites"); }
    if (App\Models\SerpTask::whereIn("tracked_keyword_id", $keywords->modelKeys())->where("status", "posted")->exists()) { throw new RuntimeException("Existing posted task: collect it first"); }
    $plans = [];
    foreach ($keywords->groupBy("site.team_id") as $teamId => $teamKeywords) {
        $decision = app(App\Services\Serp\SerpBudgetGuard::class)->decide((int) $teamId);
        $reserved = 0;
        foreach ($teamKeywords->sortBy(fn ($k) => $k->tier === "daily" ? 1 : 0)->groupBy("tier") as $tier => $batch) {
            if ($decision->blocked || ! in_array($tier, $decision->allowedTiers, true)) { throw new RuntimeException("Tier blocked by effective budget"); }
            $unit = max($decision->unitCostsUsd[$tier] ?? 0, config("monitoring.keyword_serp.cost_per_serp_page_usd") * (ceil(config("monitoring.keyword_serp.depth_default") / 10) + 1));
            $reserved += $unit * $batch->count();
            $limit = $decision->budgetUsd * ($tier === "daily" ? 1.1 : 1);
            if ($decision->spentUsd + $reserved > $limit) { throw new RuntimeException("Insufficient budget headroom"); }
            $plans[] = [$tier, $batch];
        }
    }
    foreach ($plans as [$tier, $batch]) { echo $tier.": ".app(App\Services\Serp\SerpTaskDispatcher::class)->dispatch($batch, $tier)." accepted\n"; }
} finally { $lock->release(); }
'
```

## Delivery and verification

PR: https://github.com/BBerthod/up-monitor/pull/300, branch
`bugfix/serp-false-absent`, based on origin/main `282a00fc`.
The migration was written only after Billy's approval, in its own commit before
the storage implementation. No production deployment, paid provider request,
monitor/keyword edit, production budget change or secret environment-file read
was performed.
Billy approved the $7 default budget; this changes the code default, not any
existing production environment override. The production recheck command above
still requires Billy's approval before execution.

| Check | Result | Exit code |
| --- | --- | --- |
| Targeted SERP/API/security tests | 129 tests, 1,143 assertions | 0 |
| Complete suite, PHP 8.4 / 512 MiB | 3,588 tests, 15,728 assertions | 0 |
| Pint, all 26 changed PHP files | passed | 0 |
| Frontend build for view-test assets | passed | 0 |
| git diff --check | passed | 0 |

The full suite reported four PHPUnit deprecations and two skipped tests, with no
failure. PostgreSQL 16 and Redis 7 ran in disposable `up_verif_serp_*` containers
on a Docker internal network; all verification containers and their network were
removed. No package-lock.json or .env.testing was committed. The initial local
package-lock.json modification was left untouched.

Earlier verification attempts, all exit codes read: the default 128 MiB PHP run
exhausted memory (255); a run without the Vite manifest was stopped after that
precondition was diagnosed (137); a preliminary run was stopped when migration
approval arrived so the final schema could be tested (137); the first completed
suite found the new route missing from the reviewed security allowlist (1), fixed
in 343a700e. The final complete run above passed after all changes.

Local logs: `/tmp/up-serp-targeted.log`, `/tmp/up-serp-full.log`,
`/tmp/up-serp-pint-all.log`, `/tmp/up-serp-build.log`.
The report and fixtures retain the reproducible evidence; transient logs are not
committed.

Implementation commits (the final report update follows these):

- `97ca1b7b` fix(serp): preserve budget and collection diagnostics on stderr.
- `40b54cbb` fix(serp): recover known tasks during discovery failures per team.
- `f3f8f79e` feat(api): expose SERP tracking health.
- `63514f5c` test(serp): replay five stored observations and document diagnostic limits.
- `d6bc0a50` docs(serp): clarify GSC visibility timestamps and missing-rank evidence.
- `e5ec10e9` feat(db): add nullable SERP provider metadata without backfill.
- `150ea4ba` fix(serp): emit scheduled diagnostics from the scheduler process.
- `539d6afa` feat(serp): persist allowlisted provider request and response diagnostics.
- `723cca28` feat(api): expose active keyword state alongside its tier.
- `3e7e84b4` docs(serp): explain inactive and monthly checks from approved SQL evidence.
- `6c9ec659` feat(serp): request resolved poisoned results from DataForSEO.
- `343a700e` test(api): include SERP health in the reviewed token ability routes.
- `34cfa9be` fix(serp): include the fixed verification fee in budget estimates.
- `7c8b7d43` docs(serp): cite poisoning resolution and estimate monthly verification costs.
