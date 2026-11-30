<?php

namespace Tests\Feature\Jobs;

use App\Enums\IngestIssueStatus;
use App\Jobs\PruneIngestEvents;
use App\Jobs\ResolveStaleIngestIssues;
use App\Models\IngestIssue;
use App\Models\IngestSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class IngestIssueLifecycleJobsTest extends TestCase
{
    use RefreshDatabase;

    private function issue(IngestSource $source, string $key, string $status, int $daysAgo): IngestIssue
    {
        return IngestIssue::create([
            'source_id' => $source->id,
            'fingerprint' => hash('sha256', $key),
            'type' => 'log',
            'level' => 'error',
            'title' => $key,
            'sample_message' => $key,
            'occurrences' => 3,
            'first_seen_at' => now()->subDays($daysAgo + 1),
            'last_seen_at' => now()->subDays($daysAgo),
            'status' => $status,
        ]);
    }

    public function test_quiet_open_issues_are_resolved_automatically(): void
    {
        config(['monitoring.ingest_issue_auto_resolve_days' => 7]);
        $source = IngestSource::factory()->create();

        $quiet = $this->issue($source, 'quiet', 'open', 8);
        $recent = $this->issue($source, 'recent', 'open', 6);
        $ignored = $this->issue($source, 'ignored', 'ignored', 20);
        $resolved = $this->issue($source, 'resolved', 'resolved', 20);

        (new ResolveStaleIngestIssues)->handle();

        $this->assertSame(IngestIssueStatus::RESOLVED, $quiet->fresh()->status);
        $this->assertNotNull($quiet->fresh()->resolved_at);
        $this->assertSame(IngestIssueStatus::OPEN, $recent->fresh()->status);
        $this->assertSame(IngestIssueStatus::IGNORED, $ignored->fresh()->status);
        $this->assertNull($resolved->fresh()->resolved_at);
    }

    public function test_prune_removes_old_issues_but_keeps_ignored_ones(): void
    {
        config(['monitoring.ingest_events_retention_days' => 30]);
        $source = IngestSource::factory()->create();

        $old = $this->issue($source, 'old', 'resolved', 40);
        $oldOpen = $this->issue($source, 'old-open', 'open', 40);
        $oldIgnored = $this->issue($source, 'old-ignored', 'ignored', 40);
        $fresh = $this->issue($source, 'fresh', 'open', 5);

        (new PruneIngestEvents)->handle();

        $this->assertNull(IngestIssue::find($old->id));
        $this->assertNull(IngestIssue::find($oldOpen->id));
        $this->assertNotNull(IngestIssue::find($oldIgnored->id));
        $this->assertNotNull(IngestIssue::find($fresh->id));
    }
}
