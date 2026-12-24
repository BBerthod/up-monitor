<?php

use App\Http\Controllers\ActionPlanController;
use App\Http\Controllers\Admin\AdSenseConnectionController;
use App\Http\Controllers\Admin\UserController as AdminUserController;
use App\Http\Controllers\Api\SearchApiController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\PasswordResetController;
use App\Http\Controllers\Auth\TwoFactorChallengeController;
use App\Http\Controllers\BadgeController;
use App\Http\Controllers\ContainerController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DeploymentController;
use App\Http\Controllers\DigestController;
use App\Http\Controllers\EventController;
use App\Http\Controllers\FixPromptController;
use App\Http\Controllers\FunctionalCheckController;
use App\Http\Controllers\HeartbeatWebController;
use App\Http\Controllers\InboxController;
use App\Http\Controllers\IncidentController;
use App\Http\Controllers\IngestSourceController;
use App\Http\Controllers\InsightController;
use App\Http\Controllers\KpiTrendsController;
use App\Http\Controllers\MonitorController;
use App\Http\Controllers\MonitorReportPageController;
use App\Http\Controllers\NightViewController;
use App\Http\Controllers\NotificationChannelController;
use App\Http\Controllers\NotificationLogController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\PublicStatusPageController;
use App\Http\Controllers\PushSubscriptionController;
use App\Http\Controllers\ServerController;
use App\Http\Controllers\SiteController;
use App\Http\Controllers\SiteKeywordController;
use App\Http\Controllers\SiteMilestoneController;
use App\Http\Controllers\SiteRecommendationController;
use App\Http\Controllers\SiteSeoBriefController;
use App\Http\Controllers\StatusPageController;
use App\Http\Controllers\StrikingDistanceController;
use App\Http\Controllers\TeamSettingsController;
use App\Http\Controllers\TwoFactorController;
use App\Http\Controllers\WarmSiteController;
use App\Http\Controllers\WeekController;
use App\Http\Controllers\WelcomeController;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', WelcomeController::class)->name('welcome');

// Deployed asset version, the same value Inertia stamps on every page. An open tab
// that never navigates polls it (resources/js/lib/app-update.ts) to learn about a deploy.
// Not under /app: nginx sends every /app* path to the Reverb websocket proxy.
Route::get('/asset-version', fn () => response()
    ->json(['version' => Inertia::getVersion()])
    ->header('Cache-Control', 'no-store'))->name('asset-version');

Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'show'])->name('login');
    Route::post('/login', [LoginController::class, 'store'])->middleware('throttle:auth');

    // Second step of the login of a protected account. TwoFactorService limits the attempts.
    Route::get('/two-factor-challenge', [TwoFactorChallengeController::class, 'show'])->name('two-factor.challenge');
    Route::post('/two-factor-challenge', [TwoFactorChallengeController::class, 'store'])->name('two-factor.challenge.store');

    // Password reset
    Route::get('/forgot-password', [PasswordResetController::class, 'showForgotForm'])->name('password.request')->middleware('throttle:auth');
    Route::post('/forgot-password', [PasswordResetController::class, 'sendResetLink'])->name('password.email')->middleware('throttle:auth');
    Route::get('/reset-password/{token}', [PasswordResetController::class, 'showResetForm'])->name('password.reset')->middleware('throttle:auth');
    Route::post('/reset-password', [PasswordResetController::class, 'reset'])->name('password.update')->middleware('throttle:auth');
});

Route::middleware('auth')->group(function () {
    Route::post('/logout', [LoginController::class, 'destroy'])->name('logout');

    Route::get('/dashboard', DashboardController::class)->name('dashboard');
    Route::get('/night', NightViewController::class)->name('night');
    Route::get('/inbox', [InboxController::class, 'index'])->name('inbox.index');
    Route::get('/action-plan', [ActionPlanController::class, 'index'])->name('action-plan.index');
    Route::get('/week', [WeekController::class, 'index'])->name('week.index');
    Route::get('/kpi-trends', [KpiTrendsController::class, 'index'])->name('kpi-trends.index');
    Route::get('/monitor-reports', [MonitorReportPageController::class, 'index'])->name('monitor-reports.index');
    Route::get('/monitor-reports/{monitorReport}', [MonitorReportPageController::class, 'show'])->name('monitor-reports.show');
    Route::get('/striking-distance', [StrikingDistanceController::class, 'index'])->name('striking-distance.index');
    Route::get('/digest', [DigestController::class, 'index'])->name('digest.index');

    // JSON endpoints called by fetch() from the SPA. They mirror routes in
    // api.php, which sit behind auth:sanctum and therefore accept a Bearer
    // token only: Sanctum has no stateful middleware here, so a browser
    // session gets a 401 there.
    Route::get('/search', SearchApiController::class)->name('search');
    Route::post('/push-subscriptions', [PushSubscriptionController::class, 'store'])->name('push-subscriptions.store');
    Route::delete('/push-subscriptions', [PushSubscriptionController::class, 'destroy'])->name('push-subscriptions.destroy');

    // Profile
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    // These routes check the current password: they share one limit, so a stolen session cannot guess it.
    Route::put('/profile', [ProfileController::class, 'update'])->middleware('throttle:6,1,current-password')->name('profile.update');
    Route::put('/profile/password', [ProfileController::class, 'updatePassword'])->middleware('throttle:6,1,current-password')->name('profile.password');
    Route::post('/profile/two-factor', [TwoFactorController::class, 'store'])->middleware('throttle:6,1,current-password')->name('profile.two-factor.store');
    Route::delete('/profile/two-factor', [TwoFactorController::class, 'destroy'])->middleware('throttle:6,1,current-password')->name('profile.two-factor.destroy');
    Route::post('/profile/two-factor/recovery-codes', [TwoFactorController::class, 'regenerateRecoveryCodes'])->middleware('throttle:6,1,current-password')->name('profile.two-factor.recovery-codes.store');
    Route::put('/profile/two-factor', [TwoFactorController::class, 'confirm'])->name('profile.two-factor.confirm');
    // These two pages show secrets: nothing of them stays readable in the browser cache or history.
    Route::middleware(['inertia.encrypt', 'cache.headers:no_store'])->group(function () {
        Route::get('/profile/two-factor', [TwoFactorController::class, 'show'])->name('profile.two-factor.show');
        Route::get('/profile/two-factor/recovery-codes', [TwoFactorController::class, 'recoveryCodes'])->name('profile.two-factor.recovery-codes');
    });

    Route::get('/settings', [TeamSettingsController::class, 'index'])->name('settings.index');
    Route::get('/settings/alerts', [TeamSettingsController::class, 'edit'])->name('settings.alerts.edit');
    Route::put('/settings/alerts', [TeamSettingsController::class, 'update'])->name('settings.alerts.update');
    Route::put('/settings/team', [TeamSettingsController::class, 'updateTeam'])->name('settings.team.update');
    Route::post('/settings/tokens', [TeamSettingsController::class, 'createToken'])->name('settings.tokens.store');
    Route::delete('/settings/tokens/{tokenId}', [TeamSettingsController::class, 'deleteToken'])->name('settings.tokens.destroy');
    Route::delete('/settings/purge', [TeamSettingsController::class, 'purgeAll'])->name('settings.purge');
    Route::post('/settings/weekly-report', [TeamSettingsController::class, 'updateWeeklyReport'])->name('settings.weekly-report.update');

    Route::post('/insights/{insight}/acknowledge', [InsightController::class, 'acknowledge'])->name('insights.acknowledge');
    Route::post('/insights/{insight}/snooze', [InsightController::class, 'snooze'])->name('insights.snooze');
    Route::post('/insights/{insight}/vikunja', [InsightController::class, 'toVikunja'])->name('insights.vikunja');
    Route::post('/insights/{insight}/agent', [InsightController::class, 'toAgent'])->name('insights.agent');

    Route::get('/incidents/{incident}/fix', [FixPromptController::class, 'incident'])->name('incidents.fix');
    Route::get('/insights/{insight}/fix', [FixPromptController::class, 'insight'])->name('insights.fix');

    Route::get('/incidents', [IncidentController::class, 'index'])->name('incidents.index');
    Route::get('/incidents/export', [IncidentController::class, 'export'])->name('incidents.export');
    Route::put('/incidents/{incident}', [IncidentController::class, 'update'])->name('incidents.update');

    Route::get('/containers', [ContainerController::class, 'index'])->name('containers.index');
    Route::get('/servers/{server}/containers', [ContainerController::class, 'server'])->name('servers.containers');
    Route::get('/servers/{server}/containers/{container}', [ContainerController::class, 'show'])->scopeBindings()->name('servers.containers.show');
    Route::patch('/servers/{server}/containers/{container}/site', [ContainerController::class, 'linkSite'])->scopeBindings()->name('servers.containers.site');
    Route::resource('servers', ServerController::class);
    Route::post('/servers/{server}/rotate-token', [ServerController::class, 'rotateToken'])->name('servers.rotate-token');
    Route::resource('sites', SiteController::class);
    Route::get('/sites/{site}/keywords', [SiteKeywordController::class, 'index'])->name('sites.keywords');
    Route::patch('/sites/{site}/keywords/{trackedKeyword}', [SiteKeywordController::class, 'update'])->name('sites.keywords.update');
    Route::put('/sites/{site}/seo-brief', [SiteSeoBriefController::class, 'update'])->name('sites.seo-brief.update');
    Route::post('/sites/{site}/milestones', [SiteMilestoneController::class, 'store'])->name('sites.milestones.store');
    Route::patch('/milestones/{milestone}', [SiteMilestoneController::class, 'update'])->name('milestones.update');
    Route::delete('/milestones/{milestone}', [SiteMilestoneController::class, 'destroy'])->name('milestones.destroy');
    Route::patch('/recommendations/{recommendation}', [SiteRecommendationController::class, 'update'])->name('recommendations.update');
    Route::post('/recommendations/{recommendation}/kanban', [SiteRecommendationController::class, 'kanban'])->name('recommendations.kanban');
    Route::post('/recommendations/{recommendation}/agent', [SiteRecommendationController::class, 'toAgent'])->name('recommendations.agent');

    Route::post('/monitors/bulk-action', [MonitorController::class, 'bulkAction'])->name('monitors.bulk-action');
    Route::resource('monitors', MonitorController::class);
    Route::post('/monitors/{monitor}/pause', [MonitorController::class, 'pause'])->name('monitors.pause');
    Route::post('/monitors/{monitor}/resume', [MonitorController::class, 'resume'])->name('monitors.resume');
    Route::post('/monitors/{monitor}/lighthouse', [MonitorController::class, 'lighthouse'])->name('monitors.lighthouse');
    Route::get('/monitors/{monitor}/lighthouse-history', [MonitorController::class, 'lighthouseHistory'])->name('monitors.lighthouse-history');
    Route::delete('/monitors/{monitor}/purge', [MonitorController::class, 'purge'])->name('monitors.purge');

    Route::prefix('monitors/{monitor}/functional-checks')->name('monitors.functional-checks.')->group(function () {
        Route::post('/', [FunctionalCheckController::class, 'store'])->name('store');
        Route::put('/{functionalCheck}', [FunctionalCheckController::class, 'update'])->name('update');
        Route::delete('/{functionalCheck}', [FunctionalCheckController::class, 'destroy'])->name('destroy');
        Route::post('/{functionalCheck}/run-now', [FunctionalCheckController::class, 'runNow'])->name('run-now');
    });

    Route::resource('channels', NotificationChannelController::class)->except(['show']);
    Route::post('/channels/{channel}/test', [NotificationChannelController::class, 'test'])->middleware('throttle:3,10')->name('channels.test');

    Route::resource('status-pages', StatusPageController::class)->except(['show']);

    // Ingest Sources
    Route::get('/sources', [IngestSourceController::class, 'index'])->name('sources.index');
    Route::post('/sources', [IngestSourceController::class, 'store'])->name('sources.store');
    Route::put('/sources/{source}', [IngestSourceController::class, 'update'])->name('sources.update');
    Route::delete('/sources/{source}', [IngestSourceController::class, 'destroy'])->name('sources.destroy');
    Route::post('/sources/{source}/rotate-token', [IngestSourceController::class, 'rotateToken'])->name('sources.rotate-token');

    // Heartbeats (dead-man switches for crons and backups)
    Route::get('/heartbeats', [HeartbeatWebController::class, 'index'])->name('heartbeats.index');
    Route::post('/heartbeats', [HeartbeatWebController::class, 'store'])->name('heartbeats.store');
    Route::put('/heartbeats/{heartbeat}', [HeartbeatWebController::class, 'update'])->name('heartbeats.update');
    Route::delete('/heartbeats/{heartbeat}', [HeartbeatWebController::class, 'destroy'])->name('heartbeats.destroy');
    Route::post('/heartbeats/{heartbeat}/rotate-token', [HeartbeatWebController::class, 'rotateToken'])->name('heartbeats.rotate-token');

    // Notification History
    Route::get('/notification-logs', [NotificationLogController::class, 'index'])->name('notification-logs.index');

    // Events
    Route::get('/events', [EventController::class, 'index'])->name('events.index');
    Route::patch('/events/issues/{issue}', [EventController::class, 'updateIssue'])->name('events.issues.update');

    // Deploy gates
    Route::get('/deployments', [DeploymentController::class, 'index'])->name('deployments.index');
    Route::post('/deployments/smoke-test-configs', [DeploymentController::class, 'storeSmokeTestConfig'])->name('deployments.smoke-test-configs.store');
    Route::delete('/deployments/smoke-test-configs/{config}', [DeploymentController::class, 'destroySmokeTestConfig'])->name('deployments.smoke-test-configs.destroy');

    // Cache Warming
    Route::resource('warming', WarmSiteController::class);
    Route::post('/warming/{warming}/warm-now', [WarmSiteController::class, 'warmNow'])->name('warming.warm-now');
    Route::get('/warming/{warming}/runs/{warmRun}', [WarmSiteController::class, 'runDetail'])->name('warming.run-detail');

    // Admin routes
    Route::middleware('admin')->prefix('admin')->name('admin.')->group(function () {
        Route::resource('users', AdminUserController::class)->except(['show'])
            ->middlewareFor('update', 'throttle:6,1,current-password');

        // AdSense OAuth connection of the admin's team.
        Route::get('/adsense', [AdSenseConnectionController::class, 'show'])->name('adsense.show');
        Route::post('/adsense/connect', [AdSenseConnectionController::class, 'connect'])->middleware('throttle:10,1')->name('adsense.connect');
        Route::get('/adsense/callback', [AdSenseConnectionController::class, 'callback'])->middleware('throttle:10,1')->name('adsense.callback');
        Route::delete('/adsense', [AdSenseConnectionController::class, 'destroy'])->name('adsense.destroy');
    });
});

// Public routes (no auth)
Route::get('/status/{slug}', [PublicStatusPageController::class, 'show'])->name('status.show');
Route::get('/badge/{secret}.svg', BadgeController::class)->name('badge');
