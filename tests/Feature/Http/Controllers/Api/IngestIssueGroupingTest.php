<?php

namespace Tests\Feature\Http\Controllers\Api;

use App\Enums\IngestIssueStatus;
use App\Jobs\SendIngestNotification;
use App\Models\IngestEvent;
use App\Models\IngestIssue;
use App\Models\IngestSource;
use App\Models\NotificationChannel;
use App\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Tests\TestCase;

class IngestIssueGroupingTest extends TestCase
{
    use RefreshDatabase;

    private IngestSource $source;

    protected function setUp(): void
    {
        parent::setUp();

        $this->source = IngestSource::factory()->create(['team_id' => Team::factory()->create()->id]);
    }

    private function ingest(array $payload): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/ingest', $payload, ['Authorization' => 'Bearer '.$this->source->token]);
    }

    private function payload(string $message = 'Amazon API Error: SearchProducts', string $level = 'error', string $type = 'log'): array
    {
        return ['type' => $type, 'level' => $level, 'message' => $message];
    }

    private function attachChannel(): void
    {
        $channel = NotificationChannel::factory()->create(['team_id' => $this->source->team_id]);
        $this->source->notificationChannels()->attach($channel);
    }

    public function test_identical_events_share_one_issue(): void
    {
        $this->ingest($this->payload())->assertCreated()->assertJsonStructure(['id']);
        $this->ingest($this->payload())->assertCreated();

        $this->assertSame(1, IngestIssue::count());
        $this->assertSame(2, IngestEvent::count());

        $issue = IngestIssue::first();
        $this->assertSame(2, $issue->occurrences);
        $this->assertSame(IngestIssueStatus::OPEN, $issue->status);
        $this->assertSame($issue->id, IngestEvent::first()->issue_id);
        $this->assertSame(2, IngestEvent::where('issue_id', $issue->id)->count());
    }

    public function test_sql_variants_of_the_same_error_group_together(): void
    {
        $this->ingest($this->payload('SQLSTATE[HY000] [2002] refused (Connection: mysql, SQL: select * from `brands` where `locale` = de)'))->assertCreated();
        $this->ingest($this->payload('SQLSTATE[HY000] [2002] refused (Connection: mysql, SQL: select * from `brands` where `locale` = fr limit 3)'))->assertCreated();

        $this->assertSame(1, IngestIssue::count());
        $this->assertSame(2, IngestIssue::first()->occurrences);
    }

    public function test_issue_title_keeps_quoted_values_while_grouping_ignores_them(): void
    {
        $this->ingest($this->payload('Undefined array key "description"'))->assertCreated();
        $this->ingest($this->payload('Undefined array key "title"'))->assertCreated();

        $this->assertSame(1, IngestIssue::count());
        $this->assertSame('Undefined array key "description"', IngestIssue::first()->title);
    }

    public function test_distinct_messages_create_distinct_issues(): void
    {
        $this->ingest($this->payload('First problem'))->assertCreated();
        $this->ingest($this->payload('Second problem'))->assertCreated();

        $this->assertSame(2, IngestIssue::count());
    }

    public function test_ignored_issue_stores_no_event_and_returns_202(): void
    {
        $this->ingest($this->payload())->assertCreated();
        $issue = IngestIssue::first();
        $issue->update(['status' => IngestIssueStatus::IGNORED]);

        $this->ingest($this->payload())
            ->assertStatus(202)
            ->assertExactJson(['id' => null, 'issue_id' => $issue->id, 'ignored' => true]);

        $this->assertSame(1, IngestEvent::count());
        $this->assertSame(2, $issue->fresh()->occurrences);
        $this->assertSame(IngestIssueStatus::IGNORED, $issue->fresh()->status);
    }

    public function test_batch_counts_ignored_events(): void
    {
        $this->ingest($this->payload('Noisy'))->assertCreated();
        IngestIssue::first()->update(['status' => IngestIssueStatus::IGNORED]);

        $response = $this->ingest(['events' => [$this->payload('Noisy'), $this->payload('Useful')]]);

        $response->assertCreated()->assertJsonPath('count', 1)->assertJsonPath('ignored', 1);
        $this->assertSame(2, IngestEvent::count());
    }

    public function test_batch_with_only_ignored_events_returns_202(): void
    {
        $this->ingest($this->payload('Noisy'))->assertCreated();
        IngestIssue::first()->update(['status' => IngestIssueStatus::IGNORED]);

        $this->ingest(['events' => [$this->payload('Noisy')]])
            ->assertStatus(202)
            ->assertJson(['ids' => [], 'count' => 0, 'ignored' => 1]);
    }

    public function test_resolved_issue_is_reopened_on_new_occurrence(): void
    {
        $this->ingest($this->payload())->assertCreated();
        IngestIssue::first()->update(['status' => IngestIssueStatus::RESOLVED, 'resolved_at' => now()]);

        $this->ingest($this->payload())->assertCreated();

        $issue = IngestIssue::first();
        $this->assertSame(IngestIssueStatus::OPEN, $issue->status);
        $this->assertNull($issue->resolved_at);
        $this->assertSame(2, IngestEvent::count());
    }

    public function test_new_critical_issue_notifies_and_repeat_within_delay_does_not(): void
    {
        Bus::fake([SendIngestNotification::class]);
        $this->attachChannel();

        $this->ingest($this->payload('Disk failure', 'critical'))->assertCreated();
        Bus::assertDispatchedTimes(SendIngestNotification::class, 1);

        $this->ingest($this->payload('Disk failure', 'critical'))->assertCreated();
        Bus::assertDispatchedTimes(SendIngestNotification::class, 1);
    }

    public function test_another_critical_issue_notifies_during_the_delay(): void
    {
        Bus::fake([SendIngestNotification::class]);
        $this->attachChannel();

        $this->ingest($this->payload('Disk failure', 'critical'))->assertCreated();
        $this->ingest($this->payload('Memory exhausted', 'critical'))->assertCreated();

        Bus::assertDispatchedTimes(SendIngestNotification::class, 2);
    }

    public function test_recurring_issue_notifies_again_after_the_delay(): void
    {
        Bus::fake([SendIngestNotification::class]);
        $this->attachChannel();
        config(['monitoring.ingest_issue_renotify_minutes' => 60]);

        $this->ingest($this->payload('Disk failure', 'critical'))->assertCreated();
        $this->travel(61)->minutes();
        $this->ingest($this->payload('Disk failure', 'critical'))->assertCreated();

        Bus::assertDispatchedTimes(SendIngestNotification::class, 2);
    }

    public function test_reopened_issue_notifies_immediately(): void
    {
        Bus::fake([SendIngestNotification::class]);
        $this->attachChannel();

        $this->ingest($this->payload('Disk failure', 'critical'))->assertCreated();
        IngestIssue::first()->update(['status' => IngestIssueStatus::RESOLVED, 'resolved_at' => now()]);
        $this->ingest($this->payload('Disk failure', 'critical'))->assertCreated();

        Bus::assertDispatchedTimes(SendIngestNotification::class, 2);
    }

    public function test_ignored_issue_never_notifies(): void
    {
        Bus::fake([SendIngestNotification::class]);
        $this->attachChannel();

        $this->ingest($this->payload('Disk failure', 'critical'))->assertCreated();
        IngestIssue::first()->update(['status' => IngestIssueStatus::IGNORED]);
        $this->travel(2)->hours();
        $this->ingest($this->payload('Disk failure', 'critical'))->assertStatus(202);

        Bus::assertDispatchedTimes(SendIngestNotification::class, 1);
    }

    public function test_non_alert_events_do_not_notify(): void
    {
        Bus::fake([SendIngestNotification::class]);
        $this->attachChannel();

        $this->ingest($this->payload('Just an error', 'error'))->assertCreated();

        Bus::assertNotDispatched(SendIngestNotification::class);
    }
}
