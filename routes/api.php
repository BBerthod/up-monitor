<?php

use App\Http\Controllers\Api\AiReferralApiController;
use App\Http\Controllers\Api\BingPageStatsApiController;
use App\Http\Controllers\Api\ContainerSnapshotController;
use App\Http\Controllers\Api\CspReportController;
use App\Http\Controllers\Api\DataForSeoSpendApiController;
use App\Http\Controllers\Api\DeployHookController;
use App\Http\Controllers\Api\HeartbeatController;
use App\Http\Controllers\Api\IngestController;
use App\Http\Controllers\Api\IngestSourceApiController;
use App\Http\Controllers\Api\InsightDispatchApiController;
use App\Http\Controllers\Api\InsightIngestionController;
use App\Http\Controllers\Api\InsightSnoozeApiController;
use App\Http\Controllers\Api\KeywordResearchApiController;
use App\Http\Controllers\Api\KeywordSeoApiController;
use App\Http\Controllers\Api\KpiCollectionApiController;
use App\Http\Controllers\Api\LabsApiController;
use App\Http\Controllers\Api\LinkMonitorsApiController;
use App\Http\Controllers\Api\MonitorApiController;
use App\Http\Controllers\Api\MonitorFindingSyncController;
use App\Http\Controllers\Api\MonitorReportController;
use App\Http\Controllers\Api\NotificationChannelApiController;
use App\Http\Controllers\Api\OperationsApiController;
use App\Http\Controllers\Api\PageRevenueApiController;
use App\Http\Controllers\Api\SearchApiController;
use App\Http\Controllers\Api\SearchEngineUpdateApiController;
use App\Http\Controllers\Api\SerpOverlapApiController;
use App\Http\Controllers\Api\ServerMetricController;
use App\Http\Controllers\Api\SiteApiController;
use App\Http\Controllers\Api\SiteMilestoneApiController;
use App\Http\Controllers\Api\SiteRecommendationApiController;
use App\Http\Controllers\Api\SiteSeoBriefApiController;
use App\Http\Controllers\Api\SiteSeoDailyApiController;
use App\Http\Controllers\Api\StatusPageApiController;
use App\Http\Controllers\Api\TrackedKeywordImportController;
use App\Http\Controllers\Api\TrackedKeywordUpdateController;
use App\Http\Controllers\Api\TrackedPageMetricsApiController;
use App\Http\Controllers\Api\ZombiePageApiController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\PushSubscriptionController;
use App\Http\Middleware\RequireDeclaredTokenAbility;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Route;

Route::get('/health', HealthController::class);

// Deploy hooks — auth via X-Dokploy-Secret header (checked inside controller)
Route::post('/deploy-hooks/dokploy', [DeployHookController::class, 'dokploy'])
    ->name('api.deploy-hooks.dokploy')
    ->middleware('throttle:30,1');

// Content security policy reports, sent by any visitor's browser (no auth).
// Own limiter only: a page full of violations must not use up the `api` quota that the
// agents and heartbeats behind the same address share.
Route::post('/csp-report', CspReportController::class)
    ->name('api.csp-report')
    ->middleware('throttle:csp-report')
    ->withoutMiddleware(ThrottleRequests::class.':api');

// Public status page API (no auth)
Route::get('/status-pages/public/{slug}', [StatusPageApiController::class, 'publicShow'])->name('api.status-pages.public');

// Event ingestion — legacy URL-path token (deprecated, kept for backward compat).
// New integrations should use POST /api/ingest with Authorization: Bearer <token>.
Route::post('/ingest/{token}', [IngestController::class, 'receive'])
    ->name('api.ingest.receive')
    ->middleware('throttle:60,1');

// Event ingestion — Bearer token (preferred).
Route::post('/ingest', [IngestController::class, 'receive'])
    ->name('api.ingest.receive.bearer')
    ->middleware('throttle:60,1');

// Heartbeat pings — dead-man switches for scheduled work running outside Up
// (wp-cron, nightly rebuilds, sitemap regeneration).
//
// GET as well as POST, and the token accepted in the path: the realistic caller
// is a trailing `curl` on a crontab line, and a shape that cannot be expressed
// there would leave the feature unused on exactly the tasks it exists for. The
// token can only record a ping, so the exposure is bounded to a forged
// all-clear.
//
// Throttle is generous relative to the nominal cadence (minutes to days between
// pings) while still bounding a looping caller.
Route::match(['get', 'post'], '/heartbeat/{token}', [HeartbeatController::class, 'ping'])
    ->name('api.heartbeat.ping.token')
    ->middleware('throttle:60,1');

Route::match(['get', 'post'], '/heartbeat', [HeartbeatController::class, 'ping'])
    ->name('api.heartbeat.ping')
    ->middleware('throttle:60,1');

// Server metrics ingestion — push model (self-hosted agent).
// Auth: Authorization: Bearer <Server.ingest_token>. Self-hosted alternative to
// the Dokploy pull collector (Dokploy server monitoring is Cloud-only).
// Throttle is tight: nominal cadence is 1 push / 5 min, so 12/min leaves ample
// headroom for retries while a looping agent or stolen token cannot flood the
// metrics table or poison the sustained-CPU window.
Route::post('/servers/metrics', [ServerMetricController::class, 'store'])
    ->name('api.servers.metrics')
    ->middleware('throttle:12,1');

Route::post('/servers/containers', [ContainerSnapshotController::class, 'store'])
    ->name('api.servers.containers')
    ->middleware('throttle:server-containers');

// Authenticated API routes
// A token without `*` may only call a route that declares one of its abilities
// with `->middleware('ability:…')`; every other route refuses it (403).
Route::middleware(['auth:sanctum', RequireDeclaredTokenAbility::class])->group(function () {
    Route::get('/search-engine-updates', SearchEngineUpdateApiController::class)->name('api.search-engine-updates.index')->middleware('ability:seo:read');
    Route::get('/sites/{site}/seo-brief', [SiteSeoBriefApiController::class, 'show'])->name('api.sites.seo-brief.show')->middleware('ability:seo:read');
    Route::put('/sites/{site}/seo-brief', [SiteSeoBriefApiController::class, 'update'])->name('api.sites.seo-brief.update')->middleware('ability:seo:write');
    Route::get('/sites/{site}/page-revenue', PageRevenueApiController::class)->name('api.sites.page-revenue.index')->middleware('ability:seo:read');
    Route::get('/sites/{site}/bing/page-stats', BingPageStatsApiController::class)->name('api.sites.bing.page-stats.index')->middleware('ability:seo:read');
    Route::get('/sites/{site}/ai-referrals', AiReferralApiController::class)->name('api.sites.ai-referrals.index')->middleware('ability:seo:read');
    // Throttled: a cache miss downloads the site's sitemaps.
    Route::get('/sites/{site}/zombie-pages', ZombiePageApiController::class)->name('api.sites.zombie-pages.index')->middleware(['ability:seo:read', 'throttle:30,1']);
    Route::get('/search', SearchApiController::class)->name('api.search');
    Route::apiResource('monitors', MonitorApiController::class)->names('api.monitors');
    Route::post('/monitors/{monitor}/pause', [MonitorApiController::class, 'pause'])->name('api.monitors.pause');
    Route::post('/monitors/{monitor}/resume', [MonitorApiController::class, 'resume'])->name('api.monitors.resume');
    Route::get('/monitors/{monitor}/checks', [MonitorApiController::class, 'checks'])->name('api.monitors.checks');

    Route::apiResource('notification-channels', NotificationChannelApiController::class)->names('api.notification-channels');

    Route::apiResource('status-pages', StatusPageApiController::class)->names('api.status-pages');

    Route::post('/push-subscriptions', [PushSubscriptionController::class, 'store']);
    Route::delete('/push-subscriptions', [PushSubscriptionController::class, 'destroy']);

    Route::apiResource('ingest-sources', IngestSourceApiController::class)->names('api.ingest-sources');
    Route::post('/ingest-sources/{ingestSource}/rotate-token', [IngestSourceApiController::class, 'rotateToken'])->name('api.ingest-sources.rotate-token');
    Route::get('/ingest-sources/{ingestSource}/events', [IngestSourceApiController::class, 'events'])->name('api.ingest-sources.events');

    Route::apiResource('sites', SiteApiController::class)->names('api.sites')
        ->middlewareFor(['index', 'show'], 'ability:seo:read');
    Route::get('/sites/{site}/kpis', [SiteApiController::class, 'kpis'])->name('api.sites.kpis');

    Route::post('/sites/{site}/tracked-keywords/import', TrackedKeywordImportController::class)->name('api.sites.tracked-keywords.import')->middleware('ability:keywords:write');
    Route::patch('/sites/{site}/tracked-keywords/{trackedKeyword}', TrackedKeywordUpdateController::class)->whereNumber('trackedKeyword')->name('api.sites.tracked-keywords.update')->middleware('ability:keywords:write');
    Route::get('/sites/{site}/index-states', [TrackedPageMetricsApiController::class, 'indexStates'])->name('api.sites.index-states.index')->middleware('ability:seo:read');
    Route::get('/sites/{site}/url-crux', [TrackedPageMetricsApiController::class, 'crux'])->name('api.sites.url-crux.index')->middleware('ability:seo:read');
    Route::get('/sites/{site}/backlinks', [TrackedPageMetricsApiController::class, 'backlinks'])->name('api.sites.backlinks.index')->middleware('ability:seo:read');
    Route::get('/sites/{site}/tracked-keywords', [KeywordSeoApiController::class, 'index'])->name('api.sites.tracked-keywords.index')->middleware('ability:seo:read');
    Route::get('/tracked-keywords/{trackedKeyword}/history', [KeywordSeoApiController::class, 'history'])->name('api.tracked-keywords.history')->middleware('ability:seo:read');
    Route::get('/tracked-keywords/{trackedKeyword}/serp/latest', [KeywordSeoApiController::class, 'latest'])->name('api.tracked-keywords.serp.latest')->middleware('ability:seo:read');
    Route::get('/sites/{site}/serp/health', [KeywordSeoApiController::class, 'health'])->name('api.sites.serp.health')->middleware('ability:seo:read');
    Route::get('/sites/{site}/serp/competitors', [KeywordSeoApiController::class, 'competitors'])->name('api.sites.serp.competitors')->middleware('ability:seo:read');
    Route::get('/sites/{site}/serp/ai-overviews', [KeywordSeoApiController::class, 'aiOverviews'])->name('api.sites.serp.ai-overviews')->middleware('ability:seo:read');
    Route::get('/sites/{site}/seo-insights', [KeywordSeoApiController::class, 'insights'])->name('api.sites.seo-insights.index')->middleware('ability:seo:read');
    // Read-only: the last stored Labs snapshots. Paid calls only come from seo:labs-discovery.
    Route::get('/sites/{site}/labs/ranked-keywords', [LabsApiController::class, 'rankedKeywords'])->name('api.sites.labs.ranked-keywords')->middleware('ability:seo:read');
    Route::get('/sites/{site}/labs/competitors', [LabsApiController::class, 'competitors'])->name('api.sites.labs.competitors')->middleware('ability:seo:read');
    // DataForSEO spending ledger of the caller's team, rank tracking and research calls.
    Route::get('/dataforseo/spend', DataForSeoSpendApiController::class)->name('api.dataforseo.spend')->middleware('ability:seo:read');
    // May pay for up to two live SERP checks, under the research budget.
    Route::post('/serp/overlap', SerpOverlapApiController::class)->name('api.serp.overlap')->middleware(['ability:seo:write', 'throttle:10,1']);
    // Keyword research through DataForSEO Labs: the POST may pay one call under the research
    // budget; the GETs only read stored researches.
    Route::post('/keywords/research', [KeywordResearchApiController::class, 'store'])->name('api.keywords.research.store')->middleware(['ability:seo:write', 'throttle:10,1']);
    Route::get('/keywords/research', [KeywordResearchApiController::class, 'index'])->name('api.keywords.research.index')->middleware('ability:seo:read');
    Route::get('/keywords/research/{research}', [KeywordResearchApiController::class, 'show'])->whereNumber('research')->name('api.keywords.research.show')->middleware('ability:seo:read');

    // Intervention log of a site; site_id NULL = marker shared by the whole team.
    Route::get('/sites/{site}/milestones', [SiteMilestoneApiController::class, 'index'])->name('api.sites.milestones.index')->middleware('ability:seo:read');
    Route::post('/sites/{site}/milestones', [SiteMilestoneApiController::class, 'store'])->name('api.sites.milestones.store');
    Route::post('/sites/{site}/milestones/batch', [SiteMilestoneApiController::class, 'batch'])->name('api.sites.milestones.batch');
    Route::patch('/milestones/{milestone}', [SiteMilestoneApiController::class, 'update'])->name('api.milestones.update');
    Route::delete('/milestones/{milestone}', [SiteMilestoneApiController::class, 'destroy'])->name('api.milestones.destroy');

    // Weekly recommendations of a site, pushed by an external analysis.
    Route::get('/recommendations', [SiteRecommendationApiController::class, 'teamIndex'])->name('api.recommendations.index')->middleware('ability:seo:read');
    Route::get('/sites/{site}/recommendations', [SiteRecommendationApiController::class, 'index'])->name('api.sites.recommendations.index')->middleware('ability:seo:read');
    Route::post('/sites/{site}/recommendations', [SiteRecommendationApiController::class, 'store'])->name('api.sites.recommendations.store')->middleware('ability:seo:write');
    Route::post('/sites/{site}/recommendations/batch', [SiteRecommendationApiController::class, 'batch'])->name('api.sites.recommendations.batch')->middleware('ability:seo:write');
    Route::patch('/recommendations/{recommendation}', [SiteRecommendationApiController::class, 'update'])->name('api.recommendations.update')->middleware('ability:seo:write');

    // Daily Search Console / Bing series of a site.
    Route::get('/sites/{site}/seo-daily', [SiteSeoDailyApiController::class, 'index'])->name('api.sites.seo-daily.index')->middleware('ability:seo:read');

    // On-demand KPI collection (TTFB + GSC + GA4 per site) instead of waiting for 03:00.
    Route::post('/kpi/collect', [KpiCollectionApiController::class, 'collect'])->middleware('throttle:2,1')->name('api.kpi.collect');

    // On-demand insight detection (striking-distance, content-decay, broken pages,
    // affiliate leaks) instead of waiting for 04:00. Run after a KPI collection.
    Route::post('/insights/dispatch', [InsightDispatchApiController::class, 'dispatch'])->middleware('throttle:2,1')->name('api.insights.dispatch');

    // External insight ingestion — e.g. the /monitor Claude Code skill pushes
    // pre-computed findings (ssl_expiry, domain_expiry, uptime_incident …)
    // directly into Up. source is forced to 'monitor' server-side.
    Route::post('/insights', [InsightIngestionController::class, 'store'])->name('api.insights.store');

    Route::post('/insights/{insight}/snooze', [InsightSnoozeApiController::class, 'snooze'])->whereNumber('insight')->name('api.insights.snooze')->middleware('ability:insights:write');
    Route::post('/insights/{insight}/unsnooze', [InsightSnoozeApiController::class, 'unsnooze'])->whereNumber('insight')->name('api.insights.unsnooze')->middleware('ability:insights:write');

    // Full sync of a /monitor run: findings become acknowledgeable insights,
    // deduplicated by fingerprint, and their state comes back to the report.
    Route::post('/monitor-findings/sync', [MonitorFindingSyncController::class, 'sync'])->middleware('throttle:10,1')->name('api.monitor-findings.sync');

    // History of the /monitor runs (idempotent on run_id) and its read endpoints.
    Route::get('/monitor-reports', [MonitorReportController::class, 'index'])->name('api.monitor-reports.index');
    Route::post('/monitor-reports', [MonitorReportController::class, 'store'])->name('api.monitor-reports.store');
    Route::get('/monitor-reports/{monitorReport}', [MonitorReportController::class, 'show'])->name('api.monitor-reports.show');

    // On-demand monitor↔site linking (sets monitor.site_id by domain) instead of
    // waiting for the 02:45 scheduled run. Run after adding monitors or sites.
    Route::post('/sites/link-monitors', [LinkMonitorsApiController::class, 'link'])->name('api.sites.link-monitors');

    // Read-only operational API: everything needed to build a daily health report
    // (incidents, insights, servers, cache warming, deployments, heartbeats,
    // Lighthouse) plus a single aggregated /overview with a derived attention list.
    Route::get('/overview', [OperationsApiController::class, 'overview'])->name('api.overview');
    Route::get('/incidents', [OperationsApiController::class, 'incidents'])->name('api.incidents');
    Route::get('/failed-jobs', [OperationsApiController::class, 'failedJobs'])->name('api.failed-jobs');
    Route::get('/insights', [OperationsApiController::class, 'insights'])->name('api.insights');
    Route::get('/servers', [OperationsApiController::class, 'servers'])->name('api.servers');
    Route::get('/servers/{server}/metrics', [OperationsApiController::class, 'serverMetrics'])->name('api.servers.history');
    Route::get('/warm-sites', [OperationsApiController::class, 'warmSites'])->name('api.warm-sites');
    Route::get('/warm-sites/{warmSite}/runs', [OperationsApiController::class, 'warmRuns'])->name('api.warm-sites.runs');
    Route::get('/deployments', [OperationsApiController::class, 'deployments'])->name('api.deployments');
    Route::get('/heartbeats', [OperationsApiController::class, 'heartbeats'])->name('api.heartbeats');
    Route::get('/lighthouse', [OperationsApiController::class, 'lighthouse'])->name('api.lighthouse');
});
