<?php

namespace App\Services\Ingest;

use App\Enums\IngestIssueStatus;
use App\Models\IngestEvent;
use App\Models\IngestIssue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Attaches events stored before issue grouping existed (issue_id IS NULL) to issues.
 * Safe to run again: only unattached events are read, and each is attached exactly once.
 */
class IngestIssueBackfiller
{
    public function __construct(private readonly IngestFingerprinter $fingerprinter) {}

    /**
     * @return array{events: int, issues: int}
     */
    public function run(int $batchSize = 1000, ?callable $onBatch = null): array
    {
        $totalEvents = 0;
        $touchedIssues = [];

        while (true) {
            $events = IngestEvent::query()
                ->select(['id', 'source_id', 'type', 'level', 'message', 'context', 'occurred_at'])
                ->whereNull('issue_id')
                ->orderBy('id')
                ->limit($batchSize)
                ->get();

            if ($events->isEmpty()) {
                break;
            }

            $attached = DB::transaction(function () use ($events, &$touchedIssues): int {
                $attached = 0;

                $groups = $events->groupBy(fn (IngestEvent $event): string => $this->fingerprintOf($event));

                foreach ($groups as $fingerprint => $group) {
                    $issue = $this->attachGroup((string) $fingerprint, $group);
                    $touchedIssues[$issue->id] = true;
                    $attached += $group->count();
                }

                return $attached;
            });

            if ($attached === 0) {
                break;
            }

            $totalEvents += $attached;

            if ($onBatch !== null) {
                $onBatch($totalEvents, count($touchedIssues));
            }
        }

        return ['events' => $totalEvents, 'issues' => count($touchedIssues)];
    }

    private function fingerprintOf(IngestEvent $event): string
    {
        return $this->fingerprinter->fingerprint(
            $event->source_id,
            $event->getRawOriginal('type'),
            $event->getRawOriginal('level'),
            $event->message,
            $event->context,
        );
    }

    /**
     * @param  Collection<int, IngestEvent>  $group  events sharing one source and fingerprint
     */
    private function attachGroup(string $fingerprint, Collection $group): IngestIssue
    {
        $first = $group->sortBy('occurred_at')->first();
        $last = $group->sortByDesc('occurred_at')->first();
        $now = now();

        $firstSeen = $first->occurred_at;
        $lastSeen = $last->occurred_at;

        $inserted = DB::table('ingest_issues')->insertOrIgnore([
            'source_id' => $last->source_id,
            'fingerprint' => $fingerprint,
            'type' => $last->getRawOriginal('type'),
            'level' => $last->getRawOriginal('level'),
            'title' => $this->fingerprinter->summarize($first->message),
            'sample_message' => mb_substr($last->message, 0, IngestEventRecorder::SAMPLE_MAX_LENGTH),
            'occurrences' => $group->count(),
            'first_seen_at' => $firstSeen,
            'last_seen_at' => $lastSeen,
            'status' => IngestIssueStatus::OPEN->value,
            'created_at' => $now,
            'updated_at' => $now,
        ]) === 1;

        $issue = IngestIssue::query()
            ->where('source_id', $last->source_id)
            ->where('fingerprint', $fingerprint)
            ->lockForUpdate()
            ->firstOrFail();

        if (! $inserted) {
            $issue->occurrences += $group->count();
            $issue->first_seen_at = $this->earliest($issue->first_seen_at, $firstSeen);

            if ($lastSeen->greaterThan($issue->last_seen_at)) {
                $issue->last_seen_at = $lastSeen;
                $issue->sample_message = mb_substr($last->message, 0, IngestEventRecorder::SAMPLE_MAX_LENGTH);
            }

            $issue->save();
        }

        IngestEvent::query()
            ->whereIn('id', $group->pluck('id'))
            ->update(['issue_id' => $issue->id]);

        return $issue;
    }

    private function earliest(Carbon $a, Carbon $b): Carbon
    {
        return $a->lessThan($b) ? $a : $b;
    }
}
