<?php

namespace Tests\Feature\Console;

use App\Enums\IngestIssueStatus;
use App\Models\IngestEvent;
use App\Models\IngestIssue;
use App\Models\IngestSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BackfillIngestIssuesCommandTest extends TestCase
{
    use RefreshDatabase;

    private function event(IngestSource $source, string $message, string $at, string $level = 'error'): IngestEvent
    {
        return IngestEvent::create([
            'source_id' => $source->id,
            'type' => 'log',
            'level' => $level,
            'message' => $message,
            'occurred_at' => $at,
            'created_at' => $at,
        ]);
    }

    public function test_it_groups_existing_events_with_exact_counts_and_bounds(): void
    {
        $source = IngestSource::factory()->create();
        $this->event($source, 'Amazon API Error: SearchProducts', '2026-10-01 10:00:00');
        $this->event($source, 'Amazon API Error: SearchProducts', '2026-10-05 12:00:00');
        $this->event($source, 'Amazon API Error: SearchProducts', '2026-10-03 08:00:00');
        $this->event($source, 'Other problem', '2026-10-02 09:00:00');

        $this->artisan('ingest:backfill-issues', ['--batch' => 2])->assertSuccessful();

        $this->assertSame(2, IngestIssue::count());
        $this->assertSame(0, IngestEvent::whereNull('issue_id')->count());

        $amazon = IngestIssue::where('title', 'Amazon API Error: SearchProducts')->firstOrFail();
        $this->assertSame(3, $amazon->occurrences);
        $this->assertSame('2026-10-01 10:00:00', $amazon->first_seen_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-10-05 12:00:00', $amazon->last_seen_at->format('Y-m-d H:i:s'));
        $this->assertSame(IngestIssueStatus::OPEN, $amazon->status);
        $this->assertSame(3, IngestEvent::where('issue_id', $amazon->id)->count());
    }

    public function test_issue_title_is_the_readable_summary_of_the_first_occurrence(): void
    {
        $source = IngestSource::factory()->create();
        $this->event($source, 'Class "App\Foo" not found', '2026-10-01 10:00:00');
        $this->event($source, 'Class "App\Bar" not found', '2026-10-02 10:00:00');

        $this->artisan('ingest:backfill-issues')->assertSuccessful();

        $this->assertSame(1, IngestIssue::count());
        $this->assertSame('Class "App\Foo" not found', IngestIssue::first()->title);
    }

    public function test_it_is_idempotent(): void
    {
        $source = IngestSource::factory()->create();
        $this->event($source, 'Same error', '2026-10-01 10:00:00');
        $this->event($source, 'Same error', '2026-10-02 10:00:00');

        $this->artisan('ingest:backfill-issues')->assertSuccessful();
        $this->artisan('ingest:backfill-issues')->assertSuccessful();

        $this->assertSame(1, IngestIssue::count());
        $this->assertSame(2, IngestIssue::first()->occurrences);
    }

    public function test_it_merges_into_an_issue_already_created_by_live_traffic(): void
    {
        $source = IngestSource::factory()->create();
        $this->event($source, 'Same error', '2026-10-01 10:00:00');
        $this->event($source, 'Same error', '2026-10-02 10:00:00');

        $this->artisan('ingest:backfill-issues')->assertSuccessful();

        // A live event arrives afterwards, then a legacy event is discovered late.
        $this->postJson('/api/ingest', ['type' => 'log', 'level' => 'error', 'message' => 'Same error', 'occurred_at' => '2026-10-10 10:00:00'], ['Authorization' => 'Bearer '.$source->token])->assertCreated();
        $this->event($source, 'Same error', '2026-09-20 10:00:00');

        $this->artisan('ingest:backfill-issues')->assertSuccessful();

        $issue = IngestIssue::firstOrFail();
        $this->assertSame(1, IngestIssue::count());
        $this->assertSame(4, $issue->occurrences);
        $this->assertSame('2026-09-20 10:00:00', $issue->first_seen_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-10-10 10:00:00', $issue->last_seen_at->format('Y-m-d H:i:s'));
        $this->assertSame(4, IngestEvent::where('issue_id', $issue->id)->count());
    }

    public function test_the_same_message_in_two_sources_makes_two_issues(): void
    {
        $this->event(IngestSource::factory()->create(), 'Shared message', '2026-10-01 10:00:00');
        $this->event(IngestSource::factory()->create(), 'Shared message', '2026-10-01 11:00:00');

        $this->artisan('ingest:backfill-issues')->assertSuccessful();

        $this->assertSame(2, IngestIssue::count());
    }
}
