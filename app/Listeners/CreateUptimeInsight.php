<?php

namespace App\Listeners;

use App\Enums\IncidentSeverity;
use App\Enums\InsightSeverity;
use App\Enums\InsightType;
use App\Events\IncidentConfirmed;
use App\Models\Insight;
use App\Models\Monitor;
use App\Models\MonitorIncident;
use App\Support\UptimeInsightGroup;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Mirrors a confirmed uptime incident into the unified copilot inbox as an
 * UPTIME_INCIDENT insight, so availability signals sit alongside SEO/server ones.
 * Covers both real monitor-down incidents and FunctionalCheck failures
 * (sitemap/redirect/content/robots.txt) — the latter previously only existed as an
 * email (MonitorAlertMail), invisible to the Vikunja board and never auto-resolved
 * anywhere but the inbox.
 *
 * Monitors that go down together for the same cause share one insight (see
 * UptimeInsightGroup): on 14/12 a broken reverse proxy opened 40 for one problem.
 *
 * The MonitorIncident remains the source of truth for the incident lifecycle and
 * notifications; this insight is purely the triage-inbox projection. Resolution is
 * handled by ResolveUptimeInsight (listens to IncidentResolved).
 *
 * Queued on `monitors`, so a failure here never breaks the check pipeline. Exceptions
 * are left to the queue: a lock that could not be taken must be retried, not lost.
 */
class CreateUptimeInsight implements ShouldQueue
{
    private const TITLE_MAX_LENGTH = 255;

    public string $queue = 'monitors';

    public int $tries = 3;

    public array $backoff = [30, 60];

    public function handle(IncidentConfirmed $event): void
    {
        $incident = $event->incident;
        $monitor = $incident->monitor;

        if ($monitor === null) {
            return;
        }

        UptimeInsightGroup::locked($monitor->team_id, function () use ($incident, $monitor): void {
            // Read under the lock: once resolved (late or retried job), nothing would
            // ever close the insight again.
            $isOpen = MonitorIncident::withoutGlobalScopes()
                ->whereKey($incident->id)
                ->whereNull('resolved_at')
                ->exists();

            if (! $isOpen) {
                return;
            }

            $incident->functional_check_id !== null
                ? $this->mirrorFunctional($incident, $monitor)
                : $this->mirrorOutage($incident, $monitor);
        });
    }

    public function failed(IncidentConfirmed $event, Throwable $e): void
    {
        Log::error('CreateUptimeInsight: failed to mirror incident to inbox', [
            'incident_id' => $event->incident->id,
            'error' => $e->getMessage(),
        ]);
    }

    /**
     * Functional incidents are never grouped. They are skipped while the monitor already
     * has a functional insight, or is down itself: its open outage insight covers them.
     */
    private function mirrorFunctional(MonitorIncident $incident, Monitor $monitor): void
    {
        $open = UptimeInsightGroup::openNaming($monitor->id)->get();

        $isCovered = $open->contains(fn (Insight $i): bool => ($i->payload['functional_check_id'] ?? null) !== null)
            || ($open->isNotEmpty() && $monitor->incidents()->availability()->whereNull('resolved_at')->exists());

        if ($isCovered) {
            return;
        }

        // Functional checks (sitemap/redirect/content/robots.txt) all share the
        // generic IncidentCause::FUNCTIONAL, which says nothing about what actually
        // broke — read the check itself for a title that is actually actionable.
        $title = sprintf(
            'Functional check failed: %s (%s)',
            $incident->functionalCheck?->name ?? 'unknown check',
            $this->hostname((string) $monitor->url),
        );

        $this->create($incident, $monitor, $title);
    }

    private function mirrorOutage(MonitorIncident $incident, Monitor $monitor): void
    {
        // Idempotence: CheckService may confirm the same incident more than once.
        if (UptimeInsightGroup::mirroring($incident, $monitor->team_id)->whereNull('acknowledged_at')->exists()) {
            return;
        }

        $entry = [
            'monitor_id' => $monitor->id,
            'incident_id' => $incident->id,
            'hostname' => $this->hostname((string) $monitor->url),
            'started_at' => $incident->started_at->toIso8601String(),
        ];

        $group = $this->findGroup($incident, $monitor);

        if ($group === null) {
            $this->create(
                $incident,
                $monitor,
                $this->outageTitle([$entry], $this->cause($incident)),
                ['incidents' => [$entry]],
            );

            return;
        }

        // A monitor that recovered and fell again keeps one entry, with its new incident.
        $incidents = collect(UptimeInsightGroup::incidents($group))
            ->keyBy('monitor_id')
            ->put($monitor->id, $entry)
            ->values()
            ->all();

        // notified_at and detected_at stay: a monitor joining is not a new alert.
        $group->update([
            'title' => $this->outageTitle($incidents, $this->cause($incident)),
            'payload' => array_merge($group->payload, ['incidents' => $incidents]),
        ]);
    }

    /**
     * The open insight of the outage this incident belongs to: same team, same cause,
     * started less than group_window_minutes from the group's first or latest incident.
     *
     * The first one counts too because monitors are confirmed out of order: a 5-minute
     * monitor confirms its incident long after the 1-minute ones that failed later.
     * A snoozed insight is not joined, or the new site would be hidden with it.
     */
    private function findGroup(MonitorIncident $incident, Monitor $monitor): ?Insight
    {
        $window = (int) config('monitoring.uptime_insight.group_window_minutes', 20);

        return UptimeInsightGroup::query()
            ->where('team_id', $monitor->team_id)
            ->where('source', 'internal')
            ->whereNull('acknowledged_at')
            ->notSnoozed()
            ->where('payload->cause', $this->cause($incident))
            ->whereNull('payload->functional_check_id')
            ->latest('id')
            ->get()
            ->first(function (Insight $insight) use ($incident, $window): bool {
                $starts = array_map(CarbonImmutable::parse(...), array_column(UptimeInsightGroup::incidents($insight), 'started_at'));

                return $starts !== []
                    && $incident->started_at->gt(min($starts)->subMinutes($window))
                    && $incident->started_at->lt(max($starts)->addMinutes($window));
            });
    }

    /** @param  list<array{monitor_id: int, hostname: string}>  $incidents */
    private function outageTitle(array $incidents, string $cause): string
    {
        if (count($incidents) === 1) {
            return sprintf('Monitor DOWN: %s (%s)', $incidents[0]['hostname'], $cause);
        }

        // Several monitors may watch the same host: name it once.
        $hostnames = array_values(array_unique(array_column($incidents, 'hostname')));
        $others = count($hostnames) - 3;

        $title = sprintf(
            '%d monitors DOWN: %s%s (%s)',
            count($incidents),
            implode(', ', array_slice($hostnames, 0, 3)),
            $others > 0 ? " +{$others}" : '',
            $cause,
        );

        return mb_substr($title, 0, self::TITLE_MAX_LENGTH);
    }

    /** @param  array<string, mixed>  $extraPayload */
    private function create(MonitorIncident $incident, Monitor $monitor, string $title, array $extraPayload = []): void
    {
        Insight::create([
            'team_id' => $monitor->team_id,
            'site' => $this->hostname((string) $monitor->url),
            'site_id' => $monitor->site_id,
            'monitor_id' => $monitor->id,
            'type' => InsightType::UPTIME_INCIDENT->value,
            'severity' => $this->mapSeverity($incident->severity)->value,
            'title' => $title,
            'payload' => [
                'incident_id' => $incident->id,
                'monitor_id' => $monitor->id,
                'cause' => $this->cause($incident),
                'severity' => $incident->severity?->value,
                'started_at' => $incident->started_at?->toIso8601String(),
                'functional_check_id' => $incident->functional_check_id,
                // FunctionalCheckService already dispatched an immediate
                // MonitorAlertMail (NotificationService::notifyDown) when this
                // incident opened. This insight exists purely for Vikunja-board
                // visibility, so SeoAlertService must not email it a second time
                // during the next DispatchSeoAlerts run.
                'already_notified_directly' => $incident->functional_check_id !== null,
                ...$extraPayload,
            ],
            // Availability incidents are top-priority in the inbox.
            'impact_score' => 100,
            'detected_at' => now(),
        ]);
    }

    private function cause(MonitorIncident $incident): string
    {
        return $incident->cause?->value ?? 'error';
    }

    /**
     * Map an incident severity onto an insight severity.
     * CRITICAL/MAJOR are genuine outages -> CRITICAL; everything else -> WARNING.
     */
    private function mapSeverity(?IncidentSeverity $severity): InsightSeverity
    {
        return match ($severity) {
            IncidentSeverity::CRITICAL, IncidentSeverity::MAJOR => InsightSeverity::CRITICAL,
            default => InsightSeverity::WARNING,
        };
    }

    private function hostname(string $url): string
    {
        $host = (string) parse_url($url, PHP_URL_HOST);

        // str_starts_with + substr, NOT ltrim($host, 'www.') -- ltrim strips a char set.
        if (str_starts_with($host, 'www.')) {
            $host = substr($host, 4);
        }

        return $host !== '' ? $host : $url;
    }
}
