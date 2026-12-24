<?php

namespace App\Providers;

use App\Models\Heartbeat;
use App\Models\IngestSource;
use App\Models\Insight;
use App\Models\Monitor;
use App\Models\MonitorIncident;
use App\Models\MonitorReport;
use App\Models\NotificationChannel;
use App\Models\Server;
use App\Models\Site;
use App\Models\SiteMilestone;
use App\Models\SiteRecommendation;
use App\Models\StatusPage;
use App\Models\User;
use App\Models\WarmSite;
use App\Observers\SiteObserver;
use App\Policies\HeartbeatPolicy;
use App\Policies\IngestSourcePolicy;
use App\Policies\InsightPolicy;
use App\Policies\MonitorIncidentPolicy;
use App\Policies\MonitorPolicy;
use App\Policies\MonitorReportPolicy;
use App\Policies\NotificationChannelPolicy;
use App\Policies\ServerPolicy;
use App\Policies\SiteMilestonePolicy;
use App\Policies\SitePolicy;
use App\Policies\SiteRecommendationPolicy;
use App\Policies\StatusPagePolicy;
use App\Policies\WarmSitePolicy;
use App\Services\Ai\AiProvider;
use App\Services\Ai\GeminiProvider;
use App\Services\Ai\NullProvider;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{
    protected $policies = [
        Heartbeat::class => HeartbeatPolicy::class,
        IngestSource::class => IngestSourcePolicy::class,
        Insight::class => InsightPolicy::class,
        Monitor::class => MonitorPolicy::class,
        MonitorIncident::class => MonitorIncidentPolicy::class,
        MonitorReport::class => MonitorReportPolicy::class,
        NotificationChannel::class => NotificationChannelPolicy::class,
        Server::class => ServerPolicy::class,
        Site::class => SitePolicy::class,
        SiteMilestone::class => SiteMilestonePolicy::class,
        SiteRecommendation::class => SiteRecommendationPolicy::class,
        StatusPage::class => StatusPagePolicy::class,
        WarmSite::class => WarmSitePolicy::class,
    ];

    public function register(): void
    {
        $this->app->bind(AiProvider::class, function ($app) {
            $provider = config('services.ai.provider', 'null');

            return match ($provider) {
                'gemini' => $app->make(GeminiProvider::class),
                default => $app->make(NullProvider::class),
            };
        });
    }

    public function boot(): void
    {
        // Same address as in the built JavaScript, which starts at the root. With an
        // absolute URL, Vite does not recognise the page's stylesheet in the HTML,
        // requests it again and holds back the render until it arrives.
        Vite::createAssetPathsUsing(fn (string $path): string => rtrim((string) config('app.asset_url'), '/').'/'.$path);

        foreach ($this->policies as $model => $policy) {
            Gate::policy($model, $policy);
        }

        RateLimiter::for('api', function (Request $request) {
            return $request->user()
                ? Limit::perMinute(60)->by($request->user()->id)
                : Limit::perMinute(30)->by($request->ip());
        });

        RateLimiter::for('auth', function (Request $request) {
            return Limit::perMinute(5)->by($request->email.'|'.$request->ip());
        });

        RateLimiter::for('server-containers', function (Request $request) {
            return [
                Limit::perMinute(6)->by('token:'.sha1($request->bearerToken() ?? $request->ip())),
                Limit::perMinute(60)->by('ip:'.$request->ip()),
            ];
        });

        // Address first, so that a flooding one stops there instead of using up the shared limit.
        RateLimiter::for('csp-report', function (Request $request) {
            return [
                Limit::perMinute(60)->by('ip:'.$request->ip()),
                Limit::perMinute(600)->by('all'),
            ];
        });

        $forceHttps = $this->app->environment('production');

        if ($forceHttps) {
            URL::forceScheme('https');
        }

        // Never the requested host: a forged Host header would send the token elsewhere.
        ResetPassword::createUrlUsing(function (User $user, string $token) use ($forceHttps): string {
            $root = rtrim((string) config('app.url'), '/');

            return ($forceHttps ? Str::replaceStart('http://', 'https://', $root) : $root)
                .route('password.reset', ['token' => $token, 'email' => $user->getEmailForPasswordReset()], false);
        });

        Site::observe(SiteObserver::class);
    }
}
