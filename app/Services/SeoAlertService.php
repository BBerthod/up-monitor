<?php

namespace App\Services;

use App\Enums\ChannelType;
use App\Enums\InsightSeverity;
use App\Enums\InsightType;
use App\Jobs\Notifications\SendClaudeRoutineAlert;
use App\Jobs\Notifications\SendInsightAlert;
use App\Models\Insight;
use App\Models\NotificationChannel;
use App\Models\Team;
use App\Services\Claude\ClaudeAlertPolicy;
use App\Support\AlertDuration;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Orchestrates SEO directional alert dispatching for one team.
 *
 * Responsibilities:
 *   1. Find unnotified WARNING/CRITICAL insights and due infrastructure reminders.
 *   2. Prioritise alerts from monitors flagged is_priority=true (money sites).
 *   3. Leave out the declines that repeat one already sent (TrendAlertDeduplicator), and
 *      announce the zombie pages of every site in one message.
 *   4. Apply an anti-spam cap (config seo_alerts.max_per_run).
 *   5. Fan-out to every active notification channel of the team.
 *   6. Mark each dispatched insight with notified_at (last dispatch / reminder cadence).
 *
 * Priority escalation design: we do NOT mutate the stored severity, because that
 * would distort historical reporting. Instead, priority monitors are sorted first
 * in the queue, and their alert title is prefixed with "[Priority]" so recipients
 * can visually distinguish them at a glance. This is a minimal, reversible signal.
 *
 * Called from DispatchSeoAlerts — no auth() context, all queries are explicit by
 * team_id with withoutGlobalScopes() so the job-tenant boundary does not rely on
 * session-bound middleware.
 */
class SeoAlertService
{
    public function __construct(
        private readonly TrendAlertDeduplicator $deduplicator,
    ) {}

    /**
     * Dispatch pending SEO insight alerts for the given team.
     *
     * @param  array<string>|null  $onlyTypes  When provided, only insights whose type
     *                                         value is in this list are dispatched.
     *                                         Null (default) dispatches all alertable types,
     *                                         preserving existing behaviour for DispatchSeoAlerts.
     * @return int Number of insights dispatched (not individual channel deliveries).
     */
    public function dispatchForTeam(Team $team, ?array $onlyTypes = null): int
    {
        $reminderHours = (int) app(TeamSettings::class)->get($team, 'server_alert_reminder_hours');

        // 1. Fetch new alerts and due CRITICAL infrastructure reminders that are not
        //    acknowledged. withoutGlobalScopes() bypasses ScopedByTeam middleware
        //    that expects an authenticated session — safe here because team_id is explicit.
        $query = Insight::withoutGlobalScopes()
            ->where('team_id', $team->id)
            ->where(function ($query) use ($reminderHours) {
                $query->whereNull('notified_at');

                if ($reminderHours > 0) {
                    $query->orWhere(fn ($reminder) => $reminder
                        ->whereIn('type', [InsightType::SERVER_HEALTH->value, InsightType::HEARTBEAT_MISSED->value, InsightType::HEARTBEAT_FAILED->value])
                        ->where('severity', InsightSeverity::CRITICAL->value)
                        ->where('notified_at', '<=', now()->subHours($reminderHours)));
                }
            })
            ->whereNull('acknowledged_at')
            ->notSnoozed()
            ->whereIn('severity', [InsightSeverity::WARNING->value, InsightSeverity::CRITICAL->value])
            ->with('monitor') // eager-load to read is_priority without N+1
            ->orderByDesc('impact_score');

        if ($onlyTypes !== null) {
            $query->whereIn('type', $onlyTypes);
        }

        $insights = $query->get();

        if ($insights->isEmpty()) {
            return 0;
        }

        // 2. Retrieve active channels for this team.
        $channels = NotificationChannel::where('team_id', $team->id)
            ->where('is_active', true)
            ->get();

        if ($channels->isEmpty()) {
            Log::debug('SeoAlertService: no active channels for team, skipping', [
                'team_id' => $team->id,
            ]);

            return 0;
        }
        // 3. Sort: CRITICAL+priority first, then CRITICAL|priority, then rest.
        //    Within each tier, business-weight breaks ties, then impact_score.
        //
        //    Composite key (descending integer):
        //      base_tier * 10_000  -- 3 tiers from original logic
        //      + businessWeight * 100 -- breaks ties within tier (0-10 range)
        //      + min(99, impact_score) -- final tiebreaker (clamped, no bucket bleed)
        //
        //    REVENUE_AT_RISK (weight=10) sorts above CTR_CHANGE (weight=1) at equal
        //    tier and equal impact_score. Existing tier contract unchanged:
        //      CRITICAL+priority > CRITICAL|priority > WARNING regular.
        $sorted = $insights->sortByDesc(function (Insight $insight): int {
            $isCritical = $insight->severity === InsightSeverity::CRITICAL;
            $isPriority = $insight->monitor?->is_priority ?? false;

            $baseTier = match (true) {
                $isCritical && $isPriority => 2,
                $isCritical || $isPriority => 1,
                default => 0,
            };

            // Guard: type is cast to InsightType by the model, but protect against
            // raw string values on rows created before the cast was in place.
            $typeEnum = $insight->type instanceof InsightType
                ? $insight->type
                : InsightType::tryFrom((string) $insight->type);

            $weight = $typeEnum?->businessWeight() ?? 0;

            return $baseTier * 10_000
                + $weight * 100
                + (int) min(99, (float) $insight->impact_score);
        })->values();

        // 4. Leave out the duplicates before the cap, so they never take the place of a
        //    new finding. A repeat of an alert sent earlier is stamped now; a repeat of
        //    an insight of this run waits until that one is really sent (step 6): when
        //    the cap cuts it, both come back on the next run.
        $criticals = $sorted->filter(fn (Insight $i) => $i->severity === InsightSeverity::CRITICAL);
        $candidates = collect();
        $leaders = [];     // event key => id of the insight that speaks for the event
        $repeats = [];     // leader id => insights it silences
        $zombies = collect(); // sites with zombie pages: one background finding, one message

        // CRITICALs first: they are always sent, whatever the sort says of a priority WARNING.
        foreach ($criticals->concat($sorted->filter(fn (Insight $i) => $i->severity === InsightSeverity::WARNING)) as $insight) {
            $key = TrendAlertDeduplicator::eventKey($insight);

            if ($key !== null && $insight->severity !== InsightSeverity::CRITICAL) {
                $original = $this->deduplicator->originalOfInsight($insight);

                if ($original !== null) {
                    $this->markDuplicate($insight, $original['ref'], $original['sent_at']);

                    continue;
                }
            }

            if ($key !== null && $insight->severity !== InsightSeverity::CRITICAL && isset($leaders[$key])) {
                $repeats[$leaders[$key]][] = $insight;

                continue;
            }

            if ($key !== null) {
                $leaders[$key] ??= $insight->id;
            }

            if ($insight->type === InsightType::ZOMBIE_PAGE && $zombies->push($insight)->count() > 1) {
                continue;
            }

            $candidates->push($insight);
        }

        // 5. Apply anti-spam cap. CRITICAL insights bypass the cap to avoid silently
        //    dropping the most urgent signals.
        $maxPerRun = (int) config('monitoring.seo_alerts.max_per_run', 10);
        $warnings = $candidates->filter(fn (Insight $i) => $i->severity === InsightSeverity::WARNING);

        // Always include all CRITICALs; fill remaining budget with WARNINGs.
        $criticalCount = $criticals->count();
        $warningBudget = max(0, $maxPerRun - $criticalCount);
        $retained = $criticals->concat($warnings->take($warningBudget));

        $suppressed = $candidates->count() - $retained->count();
        if ($suppressed > 0) {
            Log::info('SeoAlertService: alerts suppressed by anti-spam cap', [
                'team_id' => $team->id,
                'suppressed' => $suppressed,
                'cap' => $maxPerRun,
            ]);
        }

        // 6. For each retained insight: prefix priority titles, fan out to all channels,
        //    stamp the last dispatch time (one mark covers all channels).
        $dispatched = 0;

        foreach ($retained as $insight) {
            $isPriority = $insight->monitor?->is_priority ?? false;

            // Priority money-site alerts get a "[Priority]" prefix. We pass it as a
            // scalar override rather than mutating $insight->title, because the job
            // serialises $insight by ID (SerializesModels) and would reload the
            // original title from the DB at execution time, dropping any mutation.
            $titleOverride = $isPriority ? '[Priority] '.$insight->title : null;

            $announced = $insight->type === InsightType::ZOMBIE_PAGE ? $zombies : collect([$insight]);

            if ($announced->count() > 1) {
                $titleOverride = $this->zombiePagesTitle($announced);
            }

            if ($insight->notified_at !== null) {
                $duration = AlertDuration::format($insight->detected_at ?? now());
                $titleOverride = '[En cours depuis '.$duration.'] '.($titleOverride ?? $insight->title);
            }

            $kind = $insight->notified_at !== null ? 'reminder' : 'alert';

            foreach ($channels as $channel) {
                // A Claude channel never gets an insight alert: it launches the routine for
                // critical server/heartbeat alerts and reminders only, and ignores everything else.
                if ($channel->type === ChannelType::CLAUDE) {
                    if (ClaudeAlertPolicy::isUrgentInsight($insight, $kind)) {
                        SendClaudeRoutineAlert::dispatch($channel, 'insight', $insight->id);
                    }

                    continue;
                }

                // EMAIL is restricted to a category allowlist (see config comment): most
                // insight types already have an independent visibility path via Vikunja,
                // so an unrestricted daily email would just be noise. Non-email channels
                // are unaffected — none is active in production today, but the fan-out
                // stays generic rather than hardcoding EMAIL-only behaviour.
                if ($channel->type === ChannelType::EMAIL && ! $this->isEmailAlertable($insight)) {
                    continue;
                }

                SendInsightAlert::dispatch($channel, $insight, $titleOverride, $kind);
            }

            // Mark as notified now regardless of whether it actually reached an EMAIL
            // channel — an insight parked outside the email allowlist is still "handled"
            // for this purpose (Vikunja tracks it independently of notified_at), and
            // leaving it unmarked would make DispatchSeoAlerts retry it forever without
            // ever delivering anything new.
            //
            // If the job fails and retries, it will still deliver to the channel (circuit
            // breaker may open), but we will not dispatch a second wave of channel jobs
            // for this insight on the next scheduler run.
            $sentAt = now();
            Insight::withoutGlobalScopes()
                ->whereIn('id', $announced->pluck('id'))
                ->update(['notified_at' => $sentAt]);

            foreach ($repeats[$insight->id] ?? [] as $repeat) {
                $this->markDuplicate($repeat, 'insight:'.$insight->id, $sentAt);
            }

            $dispatched++;
        }

        Log::info('SeoAlertService: alerts dispatched', [
            'team_id' => $team->id,
            'dispatched' => $dispatched,
            'channels' => $channels->count(),
        ]);

        return $dispatched;
    }

    /**
     * Every site stays an insight of its own in the inbox; the message names them all, up
     * to the 150 characters a Slack header accepts.
     *
     * @param  Collection<int, Insight>  $insights
     */
    private function zombiePagesTitle(Collection $insights): string
    {
        return mb_strimwidth(
            "{$insights->count()} sites with pages without search visibility: {$insights->pluck('site')->implode(', ')}",
            0,
            150,
            '…',
        );
    }

    /**
     * Close the sending of an insight that repeats a finding already sent. It takes the
     * date of that sending, not now(): the deduplication window must not extend itself.
     */
    private function markDuplicate(Insight $insight, string $originalRef, CarbonInterface $sentAt): void
    {
        $insight->update([
            'notified_at' => $sentAt,
            'payload' => [...$insight->payload, TrendAlertDeduplicator::DUPLICATE_KEY => $originalRef],
        ]);

        Log::info('SeoAlertService: alert not sent, same event already notified', [
            'team_id' => $insight->team_id,
            'insight_id' => $insight->id,
            'site' => $insight->site,
            'original' => $originalRef,
            'original_sent_at' => $sentAt->toIso8601String(),
        ]);
    }

    /**
     * Use the same active team channels and email gates as the original alert.
     * Called while the detector holds the insight's resolution lock; jobs must
     * wait for commit so a worker cannot observe an uncommitted recovery.
     */
    public function dispatchRecovery(Insight $insight, string $title): void
    {
        $channels = NotificationChannel::where('team_id', $insight->team_id)
            ->where('is_active', true)
            ->get();

        foreach ($channels as $channel) {
            // The Claude routine is launched for alerts only, never for a recovery.
            if ($channel->type === ChannelType::CLAUDE) {
                continue;
            }

            if ($channel->type === ChannelType::EMAIL && ! $this->isEmailAlertable($insight)) {
                continue;
            }

            SendInsightAlert::dispatch($channel, $insight, $title, 'recovery')->afterCommit();
        }
    }

    /**
     * Whether this insight is allowed to reach an EMAIL channel.
     *
     * Two gates: the type must be in the configured allowlist, AND the insight must
     * not already carry an "already_notified_directly" flag — set by CreateUptimeInsight
     * on incidents that came from a FunctionalCheck (sitemap/redirect/content/robots.txt),
     * which already fired an immediate MonitorAlertMail when the incident opened. Without
     * this second gate, an allowlisted UPTIME_INCIDENT of that origin would be emailed
     * twice: once immediately, once again the next day by DispatchSeoAlerts.
     */
    private function isEmailAlertable(Insight $insight): bool
    {
        if (($insight->payload['already_notified_directly'] ?? false) === true) {
            return false;
        }

        // Guard: type is cast to InsightType by the model, but protect against
        // raw string values on rows created before the cast was in place.
        $typeEnum = $insight->type instanceof InsightType
            ? $insight->type
            : InsightType::tryFrom((string) $insight->type);

        if ($typeEnum === null) {
            return false;
        }

        $allowlist = config('monitoring.seo_alerts.email_alertable_types', []);

        return in_array($typeEnum->value, $allowlist, true);
    }
}
