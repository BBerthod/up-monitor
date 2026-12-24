<?php

namespace App\Services;

use App\Contracts\MonitorChecker;
use App\DTOs\CheckResult;
use App\Enums\CheckStatus;
use App\Enums\IncidentCause;
use App\Enums\IncidentSeverity;
use App\Enums\MonitorType;
use App\Events\IncidentConfirmed;
use App\Events\IncidentCreated;
use App\Events\IncidentResolved;
use App\Models\Monitor;
use App\Models\MonitorCheck;
use App\Models\MonitorIncident;
use App\Services\Checkers\DnsChecker;
use App\Services\Checkers\HttpChecker;
use App\Services\Checkers\PingChecker;
use App\Services\Checkers\PortChecker;
use App\Support\UptimeInsightGroup;
use Illuminate\Support\Facades\Cache;

class CheckService
{
    /** Network error detail type of a timeout incident opened by slow responses, not by curl. */
    private const SLOW_RESPONSE_DETAIL = 'slow_response';

    private array $checkers = [];

    public function __construct(
        private NotificationService $notificationService
    ) {}

    public function check(Monitor $monitor): MonitorCheck
    {
        return $this->record($monitor, $this->probe($monitor));
    }

    /**
     * Run the monitor's checker without recording anything.
     */
    public function probe(Monitor $monitor): CheckResult
    {
        return $this->resolveChecker($monitor->type ?? MonitorType::HTTP)->check($monitor);
    }

    /**
     * Whether a failed result must be re-checked before it is recorded.
     *
     * Only HTTP monitors with no open availability incident are confirmed: a
     * monitor already down keeps its current behaviour. $attempt is the number
     * of re-checks already run for this failure.
     */
    public function shouldConfirmFailure(Monitor $monitor, CheckResult $result, int $attempt): bool
    {
        return $result->status !== CheckStatus::UP
            && ($monitor->type ?? MonitorType::HTTP) === MonitorType::HTTP
            && $attempt < (int) config('monitoring.availability_confirmation.retries', 2)
            && ! $monitor->incidents()->availability()->whereNull('resolved_at')->exists();
    }

    /**
     * Persist a check result, then open, notify or resolve incidents.
     */
    public function record(Monitor $monitor, CheckResult $result): MonitorCheck
    {
        $check = MonitorCheck::create([
            'monitor_id' => $monitor->id,
            'status' => $result->status,
            'response_time_ms' => $result->responseTimeMs,
            'status_code' => $result->statusCode,
            'ssl_expires_at' => $result->sslExpiresAt,
            'error_message' => $result->errorMessage,
            'checked_at' => now(),
        ]);

        $monitor->update(['last_checked_at' => now()]);

        $monitor->load('notificationChannels');

        // TTL of 60s: the lock covers incident detection + checkThresholds() DB queries.
        // 30s was too tight under load; flapping monitors with threshold checks could exceed it.
        $lock = Cache::lock("monitor:check:{$monitor->id}", 60);

        if ($lock->block(10)) {
            try {
                $alertAfter = $monitor->alert_after_failures ?? 3;

                // Fetch enough checks to detect the transition and count consecutive failures.
                // The current check is already persisted, so checks()->latest() includes it.
                $recentChecks = $monitor->checks()
                    ->latest('checked_at')
                    ->limit($alertAfter + 1)
                    ->get();

                $isUp = $result->status === CheckStatus::UP;
                $previousCheck = $recentChecks->skip(1)->first();
                $wasUp = $previousCheck === null || $previousCheck->status === CheckStatus::UP;

                if (! $isUp && ($wasUp || ! $monitor->incidents()->availability()->whereNull('resolved_at')->exists())) {
                    // Anti-flapping guard: if a previous incident was resolved very
                    // recently (within the configured flap window), reopen it instead
                    // of creating a new one. This collapses rapid down/up oscillations
                    // — e.g. 765 incidents/week on a flapping monitor — into a single
                    // incident record, avoiding dashboard noise and notification spam.
                    $flapWindowMinutes = config('monitoring.flap_window_minutes', 10);
                    $incident = null;

                    if ($wasUp && $flapWindowMinutes > 0) {
                        $recentlyResolved = $monitor->incidents()
                            ->availability()
                            ->whereNotNull('resolved_at')
                            ->latest('resolved_at')
                            ->first();

                        if (
                            $recentlyResolved !== null
                            && $recentlyResolved->resolved_at->gte(now()->subMinutes($flapWindowMinutes))
                        ) {
                            // Reopen: clear resolved_at so the incident is active again.
                            // We intentionally keep the original cause — the initial failure
                            // cause is more stable and avoids noise from transient error types.
                            // We do NOT reset down_notified_at (if it already alerted, no re-alert;
                            // if it never alerted, the threshold logic on subsequent checks handles it).
                            // Same for the body excerpt and the network error detail: kept, only
                            // filled if the first failure had none. A slow-response detail is no
                            // network error, so a real one from this failure replaces it.
                            $keptDetail = $recentlyResolved->network_error_detail;
                            $recentlyResolved->update([
                                'resolved_at' => null,
                                'response_body_excerpt' => $recentlyResolved->response_body_excerpt ?? $result->responseBodyExcerpt,
                                'network_error_detail' => ($keptDetail['type'] ?? null) === self::SLOW_RESPONSE_DETAIL
                                    ? ($result->networkErrorDetail ?? $keptDetail)
                                    : ($keptDetail ?? $result->networkErrorDetail),
                            ]);
                            $incident = $recentlyResolved;

                            // We DO fire IncidentCreated on reopen (unlike notifications, which
                            // must not re-spam): the realtime UI must show the monitor down again.
                            event(new IncidentCreated($incident));
                            MetricsService::invalidateCache($monitor->team_id);

                            // An incident already mirrored in the inbox was a confirmed outage,
                            // and its insight was closed by the recovery: bring it back at once.
                            // Any other one waits for the threshold, on the next failures.
                            if ($alertAfter <= 1 || UptimeInsightGroup::mirroring($incident, $monitor->team_id)->exists()) {
                                event(new IncidentConfirmed($incident));
                            }
                            $this->confirmSharedOutage($monitor, $incident);
                            // No notification here: the threshold counter in the next
                            //  cycle will fire if alertAfter > 1,
                            // and alertAfter <= 1 monitors had already been notified on
                            // the first down — we must not re-spam on flap reopen.
                        }
                    }

                    if ($incident === null) {
                        // No recent resolved incident (or flap window disabled): create a new one.
                        $incident = MonitorIncident::create([
                            'monitor_id' => $monitor->id,
                            'started_at' => now(),
                            'cause' => $result->cause,
                            'severity' => $this->resolveSeverity($result->cause),
                            'response_body_excerpt' => $result->responseBodyExcerpt,
                            'network_error_detail' => $result->networkErrorDetail,
                        ]);

                        event(new IncidentCreated($incident));
                        MetricsService::invalidateCache($monitor->team_id);

                        // A safety-net closure may leave the failure count already past the threshold.
                        $consecutiveFailures = $recentChecks->takeWhile(fn (MonitorCheck $c): bool => $c->status !== CheckStatus::UP)->count();
                        if ($consecutiveFailures >= $alertAfter) {
                            event(new IncidentConfirmed($incident));
                            $this->notificationService->notifyDown($monitor, $incident, $check);
                        }
                        $this->confirmSharedOutage($monitor, $incident);
                    }
                } elseif (! $wasUp && ! $isUp) {
                    // Continuing failure: count consecutive failures from the most-recent check.
                    $consecutiveFailures = 0;
                    foreach ($recentChecks as $c) {
                        if ($c->status !== CheckStatus::UP) {
                            $consecutiveFailures++;
                        } else {
                            break;
                        }
                    }

                    if ($consecutiveFailures >= $alertAfter) {
                        $incident = $monitor->incidents()
                            ->availability()
                            ->whereNull('resolved_at')
                            ->latest('started_at')
                            ->first();

                        // Past the threshold too, until the inbox mirrors the incident: the
                        // check that crossed it may have been lost (lock not acquired, failed
                        // job). Once mirrored, never again: an operator may have acknowledged
                        // the insight while the outage goes on.
                        if ($incident && ! UptimeInsightGroup::mirroring($incident, $monitor->team_id)->exists()) {
                            event(new IncidentConfirmed($incident));
                        }

                        // Fire the notification exactly when we cross the configured threshold.
                        if ($incident && $consecutiveFailures === $alertAfter) {
                            $this->notificationService->notifyDown($monitor, $incident, $check);
                        } elseif ($incident) {
                            // Past the threshold: only if the alert was lost or a relapse is unannounced.
                            $this->notificationService->notifyDownIfOwed($monitor, $incident, $check);
                        }
                    }
                } elseif (! $wasUp && $isUp) {
                    // Resolve ALL non-functional open incidents for this monitor.
                    // Functional incidents are managed by FunctionalCheckService and must
                    // not be force-resolved here — they track content/redirect/sitemap health
                    // independently of the HTTP check status.
                    $openIncidents = $monitor->incidents()
                        ->availability()
                        ->whereNull('resolved_at')
                        ->get();

                    foreach ($openIncidents as $incident) {
                        $incident->resolve();
                        event(new IncidentResolved($incident));
                        $this->notificationService->notifyUp($monitor, $incident, $check);
                    }

                    if ($openIncidents->isNotEmpty()) {
                        MetricsService::invalidateCache($monitor->team_id);
                    }
                }

                $this->checkThresholds($monitor, $check);

                // Flap mute is lifted only after the monitor stays up with no new
                // incident for stable_minutes. That can happen on an UP→UP check,
                // which never calls notifyUp(), so recovery must run on every check.
                $this->notificationService->recoverFlappingIfStable($monitor, $isUp, $check);
            } finally {
                $lock->release();
            }
        } else {
            \Log::warning('CheckService: could not acquire lock', ['monitor_id' => $monitor->id]);
        }

        return $check;
    }

    /**
     * Confirm at once an outage shared by several sites, without waiting for each of them
     * to reach its own threshold.
     *
     * One failed check of one site is a blip; the same failure on enough hosts at the same
     * time is not (01/12: 22 sites down together for less than 5 minutes, each one back
     * before its third failure). "Enough" is server_correlation_storm_threshold, "together"
     * is still open, same cause, started within the window CreateUptimeInsight groups on,
     * so the inbox gets one insight. A monitor being deployed proves nothing.
     */
    private function confirmSharedOutage(Monitor $monitor, MonitorIncident $incident): void
    {
        $window = (int) config('monitoring.uptime_insight.group_window_minutes', 20);

        if ($window <= 0) {
            return;
        }

        $incidents = MonitorIncident::withoutGlobalScopes()
            ->availability()
            ->whereNull('resolved_at')
            ->where('cause', $incident->cause)
            ->where('started_at', '>', $incident->started_at->copy()->subMinutes($window))
            ->whereHas('monitor', fn ($query) => $query->withoutGlobalScopes()
                ->where('team_id', $monitor->team_id)
                ->where('is_active', true)
                ->where(fn ($q) => $q->whereNull('deploying_until')->orWhere('deploying_until', '<=', now())))
            ->with(['monitor' => fn ($query) => $query->withoutGlobalScopes()])
            ->orderBy('started_at')
            // started_at is stored to the second: sites that fall together tie.
            ->orderBy('id')
            ->get();

        // Several monitors of one host are one site.
        $hosts = $incidents->map(fn (MonitorIncident $i): string => (string) parse_url((string) $i->monitor->url, PHP_URL_HOST))->unique();

        if ($hosts->count() < max(2, (int) config('monitoring.server_correlation_storm_threshold', 3))) {
            return;
        }

        foreach ($incidents as $shared) {
            if (! UptimeInsightGroup::mirroring($shared, $monitor->team_id)->exists()) {
                event(new IncidentConfirmed($shared));
            }
        }
    }

    /**
     * Re-send the "down" alert that NotificationService::notifyDown() swallowed
     * because the monitor was inside its post-deploy silence window.
     *
     * notifyDown() is called once, when the failure threshold is crossed. If that
     * moment falls inside the deploy window the alert is dropped and nothing ever
     * fires it again, so an outage that starts during (or right after) a deploy
     * and lasts would never be reported. This runs when the window ends and sends
     * the missing alert, once, only if the outage is still going on:
     *
     *  - incident already notified (down_notified_at set)  -> nothing (no duplicate);
     *  - incident resolved in the meantime                  -> nothing (no orphan alert);
     *  - failure threshold not reached yet                  -> nothing (the regular
     *    threshold logic in check() will notify when it is crossed);
     *  - window re-armed by a newer deploy                  -> nothing (that deploy
     *    schedules its own re-emission).
     *
     * Slow-response (TIMEOUT) incidents opened by checkThresholds() are not
     * covered: the monitor answers, so there is no consecutive failure to count.
     */
    public function reemitDeferredDownAlert(Monitor $monitor): void
    {
        $lock = Cache::lock("monitor:check:{$monitor->id}", 60);

        if (! $lock->block(10)) {
            \Log::warning('CheckService: could not acquire lock for down re-emission', ['monitor_id' => $monitor->id]);

            return;
        }

        try {
            // State is read after the lock is held: a deploy or a pause may have
            // landed while we waited for it.
            $monitor->refresh();

            if (! $monitor->is_active
                || ($monitor->deploying_until !== null && $monitor->deploying_until->isFuture())) {
                return;
            }

            $monitor->load('notificationChannels');

            $openUnnotified = $monitor->incidents()
                ->whereNull('resolved_at')
                ->whereNull('down_notified_at')
                ->latest('started_at')
                ->get();

            // Functional incidents are opened after their own 3 failed runs and stay
            // open until a run passes, so "still open" means "still failing".
            foreach ($openUnnotified->whereNotNull('functional_check_id') as $incident) {
                $this->notificationService->notifyDown($monitor, $incident);
            }

            $incident = $monitor->incidents()
                ->availability()
                ->whereKey($openUnnotified->modelKeys())
                ->latest('started_at')
                ->first();

            if ($incident === null) {
                return;
            }

            $alertAfter = max(1, $monitor->alert_after_failures ?? 3);

            $recentChecks = $monitor->checks()
                ->latest('checked_at')
                ->limit($alertAfter)
                ->get();

            $stillFailing = $recentChecks->count() === $alertAfter
                && $recentChecks->every(fn (MonitorCheck $c): bool => $c->status !== CheckStatus::UP);

            if ($stillFailing) {
                $this->notificationService->notifyDown($monitor, $incident, $recentChecks->first());
            }
        } finally {
            $lock->release();
        }
    }

    private function resolveChecker(MonitorType $type): MonitorChecker
    {
        return $this->checkers[$type->value] ??= match ($type) {
            MonitorType::HTTP => new HttpChecker,
            MonitorType::PING => new PingChecker,
            MonitorType::PORT => new PortChecker,
            MonitorType::DNS => new DnsChecker,
        };
    }

    private function checkThresholds(Monitor $monitor, MonitorCheck $check): void
    {
        if ($check->status !== CheckStatus::UP || ! $monitor->critical_threshold_ms) {
            return;
        }

        $recentChecks = $monitor->checks()
            ->latest('checked_at')
            ->limit(3)
            ->pluck('response_time_ms');

        if ($recentChecks->count() < 3) {
            return;
        }

        $allExceedCritical = $recentChecks->every(fn ($ms) => $ms >= $monitor->critical_threshold_ms);

        if ($allExceedCritical) {
            $hasActiveIncident = $monitor->incidents()
                ->whereNull('resolved_at')
                ->where('cause', IncidentCause::TIMEOUT)
                ->exists();

            if (! $hasActiveIncident) {
                // The monitor answers, so there is no curl error to keep: the detail
                // says what opened this timeout incident instead.
                $incident = MonitorIncident::create([
                    'monitor_id' => $monitor->id,
                    'started_at' => now(),
                    'cause' => IncidentCause::TIMEOUT,
                    'severity' => IncidentSeverity::CRITICAL,
                    'network_error_detail' => [
                        'type' => self::SLOW_RESPONSE_DETAIL,
                        'errno' => null,
                        'message' => sprintf(
                            'Last 3 checks took %s ms, over the critical threshold of %d ms',
                            $recentChecks->implode(', '),
                            $monitor->critical_threshold_ms,
                        ),
                    ],
                ]);
                event(new IncidentCreated($incident));
                event(new IncidentConfirmed($incident));
                MetricsService::invalidateCache($monitor->team_id);
                $this->notificationService->notifyDown($monitor, $incident, $check);
            }
        } else {
            // Asymmetric on purpose (same philosophy as ServerHealthDetector: opened
            // after N consecutive breaching samples, closed on the first healthy one).
            // Opening requires all 3 recent checks over the threshold to avoid flapping
            // on a single slow request. But requiring all 3 to be back under threshold
            // to resolve creates a dead zone when latency oscillates around the
            // threshold: e.g. 2 checks above / 1 below never satisfies either branch,
            // so the incident never closes even though the monitor is effectively UP.
            // Resolving on the most-recent check alone avoids that zombie incident.
            $latestBelowThreshold = $recentChecks->first() < $monitor->critical_threshold_ms;

            if ($latestBelowThreshold) {
                $incident = $monitor->incidents()
                    ->whereNull('resolved_at')
                    ->where('cause', IncidentCause::TIMEOUT)
                    ->latest('started_at')
                    ->first();

                if ($incident) {
                    $incident->resolve();
                    event(new IncidentResolved($incident));
                    MetricsService::invalidateCache($monitor->team_id);
                    $this->notificationService->notifyUp($monitor, $incident, $check);
                }
            }
        }
    }

    private function resolveSeverity(IncidentCause $cause): IncidentSeverity
    {
        return match ($cause) {
            IncidentCause::TIMEOUT, IncidentCause::ERROR => IncidentSeverity::CRITICAL,
            IncidentCause::STATUS_CODE, IncidentCause::KEYWORD => IncidentSeverity::MAJOR,
            IncidentCause::SSL => IncidentSeverity::MINOR,
            IncidentCause::FUNCTIONAL => IncidentSeverity::WARNING,
        };
    }
}
