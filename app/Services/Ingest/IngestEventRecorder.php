<?php

namespace App\Services\Ingest;

use App\DTOs\IngestRecordResult;
use App\Enums\IngestIssueStatus;
use App\Events\IngestEventReceived;
use App\Jobs\SendIngestNotification;
use App\Models\IngestEvent;
use App\Models\IngestIssue;
use App\Models\IngestSource;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Records one validated ingest payload: groups it into an issue, stores the raw event
 * (unless the issue is ignored), then broadcasts and notifies once the transaction is committed.
 */
class IngestEventRecorder
{
    public const SAMPLE_MAX_LENGTH = 10000;

    /** Size of the JSON-encoded context above which it is not stored. */
    public const CONTEXT_MAX_BYTES = 65536;

    /**
     * Events one source may notify per window, for each severity. The
     * notification queue is shared by every team, so a source in a loop must not
     * fill it.
     */
    public const NOTIFICATIONS_PER_WINDOW = 20;

    public const NOTIFICATION_WINDOW_SECONDS = 600;

    public function __construct(private readonly IngestFingerprinter $fingerprinter) {}

    /**
     * @param  array{type: string, level: string, message: string, context?: array<string, mixed>|null, occurred_at?: mixed}  $data
     */
    public function record(IngestSource $source, array $data): IngestRecordResult
    {
        $occurredAt = isset($data['occurred_at']) ? Carbon::parse($data['occurred_at']) : now();
        $context = $data['context'] ?? null;

        $fingerprint = $this->fingerprinter->fingerprint($source, $data['type'], $data['level'], $data['message'], $context);
        $context = $this->boundedContext($context);

        [$issue, $event, $isNew, $reopened] = DB::transaction(function () use ($source, $data, $context, $occurredAt, $fingerprint): array {
            $now = now();

            // Concurrency-safe upsert: the unique (source_id, fingerprint) index arbitrates, the row lock serializes counters.
            $inserted = DB::table('ingest_issues')->insertOrIgnore([
                'source_id' => $source->id,
                'fingerprint' => $fingerprint,
                'type' => $data['type'],
                'level' => $data['level'],
                'title' => $this->fingerprinter->summarize($data['message']),
                'sample_message' => mb_substr($data['message'], 0, self::SAMPLE_MAX_LENGTH),
                'occurrences' => 1,
                'first_seen_at' => $occurredAt,
                'last_seen_at' => $occurredAt,
                'status' => IngestIssueStatus::OPEN->value,
                'created_at' => $now,
                'updated_at' => $now,
            ]) === 1;

            $issue = IngestIssue::query()
                ->where('source_id', $source->id)
                ->where('fingerprint', $fingerprint)
                ->lockForUpdate()
                ->firstOrFail();

            $reopened = false;

            if (! $inserted) {
                $issue->occurrences++;

                if ($occurredAt->greaterThanOrEqualTo($issue->last_seen_at)) {
                    $issue->last_seen_at = $occurredAt;
                    $issue->sample_message = mb_substr($data['message'], 0, self::SAMPLE_MAX_LENGTH);
                }

                if ($occurredAt->lessThan($issue->first_seen_at)) {
                    $issue->first_seen_at = $occurredAt;
                }

                // A resolved issue that fires again is a regression.
                if ($issue->status === IngestIssueStatus::RESOLVED) {
                    $issue->status = IngestIssueStatus::OPEN;
                    $issue->resolved_at = null;
                    $reopened = true;
                }

                $issue->save();
            }

            if ($issue->status === IngestIssueStatus::IGNORED) {
                return [$issue, null, $inserted, $reopened];
            }

            $event = IngestEvent::create([
                'source_id' => $source->id,
                'issue_id' => $issue->id,
                'type' => $data['type'],
                'level' => $data['level'],
                'message' => $data['message'],
                'context' => $context,
                'occurred_at' => $occurredAt,
                'created_at' => $now,
            ]);

            return [$issue, $event, $inserted, $reopened];
        });

        if ($event === null) {
            return new IngestRecordResult($issue, null, true);
        }

        IngestEventReceived::dispatch($source, $event, $issue);

        $this->notify($source, $issue, $event, $isNew || $reopened);

        return new IngestRecordResult($issue, $event, false);
    }

    private function notify(IngestSource $source, IngestIssue $issue, IngestEvent $event, bool $immediate): void
    {
        if (! $event->shouldNotify()) {
            return;
        }

        $key = "ingest_issue_notify:{$issue->id}";
        $ttl = now()->addMinutes((int) config('monitoring.ingest_issue_renotify_minutes', 60));

        if (! $immediate && Cache::has($key)) {
            return;
        }

        if (! $this->withinNotificationCap($source, $event)) {
            // Left free, so the issue can still notify once the window has passed.
            Cache::forget($key);

            return;
        }

        if ($immediate) {
            Cache::put($key, true, $ttl);
        } elseif (! Cache::add($key, true, $ttl)) {
            return;
        }

        $channels = $source->notificationChannels()
            ->where('is_active', true)
            ->where('notification_channels.team_id', $source->team_id)
            ->get();

        foreach ($channels as $channel) {
            SendIngestNotification::dispatch($channel, $source, $event);
        }
    }

    /**
     * Counted apart for emergencies, criticals and failed jobs of a lower level:
     * a flood of one never holds back a more severe one.
     */
    private function withinNotificationCap(IngestSource $source, IngestEvent $event): bool
    {
        $severity = $event->level->isAlert() ? $event->level->value : 'other';
        $count = RateLimiter::hit("ingest_source_notify:{$source->id}:{$severity}", self::NOTIFICATION_WINDOW_SECONDS);

        if ($count === self::NOTIFICATIONS_PER_WINDOW + 1) {
            Log::warning('Ingest notifications capped: events are still recorded', [
                'source_id' => $source->id,
                'severity' => $severity,
                'max' => self::NOTIFICATIONS_PER_WINDOW,
                'window_seconds' => self::NOTIFICATION_WINDOW_SECONDS,
            ]);
        }

        return $count <= self::NOTIFICATIONS_PER_WINDOW;
    }

    /**
     * @param  array<string, mixed>|null  $context
     * @return array<string, mixed>|null
     */
    private function boundedContext(?array $context): ?array
    {
        $bytes = strlen((string) json_encode($context));

        if ($bytes <= self::CONTEXT_MAX_BYTES) {
            return $context;
        }

        return ['_context_dropped' => sprintf('Context of %d bytes not stored: the limit is %d bytes.', $bytes, self::CONTEXT_MAX_BYTES)];
    }
}
