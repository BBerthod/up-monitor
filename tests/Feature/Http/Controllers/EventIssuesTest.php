<?php

namespace Tests\Feature\Http\Controllers;

use App\Enums\IngestIssueStatus;
use App\Models\IngestEvent;
use App\Models\IngestIssue;
use App\Models\IngestSource;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class EventIssuesTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private IngestSource $source;

    protected function setUp(): void
    {
        parent::setUp();

        $team = Team::factory()->create();
        $this->user = User::factory()->create(['team_id' => $team->id]);
        $this->source = IngestSource::factory()->create(['team_id' => $team->id]);
    }

    private function issue(IngestSource $source, string $title, string $status = 'open', string $level = 'error', int $hoursAgo = 1): IngestIssue
    {
        return IngestIssue::create([
            'source_id' => $source->id,
            'fingerprint' => hash('sha256', $source->id.$title),
            'type' => 'log',
            'level' => $level,
            'title' => $title,
            'sample_message' => $title,
            'occurrences' => 4,
            'first_seen_at' => now()->subDays(2),
            'last_seen_at' => now()->subHours($hoursAgo),
            'status' => $status,
        ]);
    }

    public function test_index_lists_open_issues_of_the_team_by_default(): void
    {
        $other = IngestSource::factory()->create();
        $this->issue($this->source, 'Mine open', 'open', 'error', 2);
        $this->issue($this->source, 'Mine newest', 'open', 'error', 1);
        $this->issue($this->source, 'Mine resolved', 'resolved');
        $this->issue($other, 'Not mine');

        $this->actingAs($this->user)->get('/events')->assertInertia(fn (Assert $page) => $page
            ->component('Events/Index')
            ->has('issues.data', 2)
            ->where('issues.data.0.title', 'Mine newest')
            ->where('issues.data.1.title', 'Mine open')
            ->has('issues.data.0', fn (Assert $row) => $row
                ->where('source_name', $this->source->name)
                ->where('status', 'open')
                ->where('occurrences', 4)
                ->where('type', 'log')
                ->where('level', 'error')
                ->hasAll(['id', 'source_id', 'title', 'sample_message', 'first_seen_at', 'last_seen_at', 'resolved_at'])
            )
            ->where('filters.view', 'issues')
            ->where('filters.status', 'open')
            ->has('statuses', 3)
        );
    }

    public function test_index_filters_issues_by_status_level_and_source(): void
    {
        $this->issue($this->source, 'Open one');
        $this->issue($this->source, 'Resolved one', 'resolved');
        $this->issue($this->source, 'Critical one', 'open', 'critical');

        $this->actingAs($this->user)->get('/events?status=resolved')
            ->assertInertia(fn (Assert $page) => $page->has('issues.data', 1)->where('issues.data.0.title', 'Resolved one'));

        $this->actingAs($this->user)->get('/events?status=all')
            ->assertInertia(fn (Assert $page) => $page->has('issues.data', 3));

        $this->actingAs($this->user)->get('/events?level=critical')
            ->assertInertia(fn (Assert $page) => $page->has('issues.data', 1)->where('issues.data.0.title', 'Critical one'));

        $this->actingAs($this->user)->get('/events?source_id=999999')
            ->assertInertia(fn (Assert $page) => $page->has('issues.data', 0));
    }

    public function test_alert_count_only_counts_recent_open_critical_issues(): void
    {
        $this->issue($this->source, 'Counted', 'open', 'critical', 2);
        $this->issue($this->source, 'Emergency', 'open', 'emergency', 3);
        $this->issue($this->source, 'Resolved', 'resolved', 'critical', 2);
        $this->issue($this->source, 'Too old', 'open', 'critical', 30);
        $this->issue($this->source, 'Just an error', 'open', 'error', 1);
        $this->issue(IngestSource::factory()->create(), 'Other team', 'open', 'critical', 1);

        $this->actingAs($this->user)->get('/events')
            ->assertInertia(fn (Assert $page) => $page->where('alertCount', 2));
    }

    public function test_raw_stream_can_be_filtered_by_issue(): void
    {
        $first = $this->issue($this->source, 'First');
        $second = $this->issue($this->source, 'Second');

        foreach ([$first, $first, $second] as $issue) {
            IngestEvent::create([
                'source_id' => $this->source->id,
                'issue_id' => $issue->id,
                'type' => 'log',
                'level' => 'error',
                'message' => $issue->title,
                'occurred_at' => now(),
                'created_at' => now(),
            ]);
        }

        $this->actingAs($this->user)->get('/events?view=raw&issue_id='.$first->id)
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.view', 'raw')
                ->where('filters.issue_id', (string) $first->id)
                ->has('events.data', 2)
            );
    }

    public function test_user_can_change_the_status_of_a_team_issue(): void
    {
        $issue = $this->issue($this->source, 'Fix me');

        $this->actingAs($this->user)->from('/events')
            ->patch(route('events.issues.update', $issue), ['status' => 'resolved'])
            ->assertRedirect('/events');

        $issue->refresh();
        $this->assertSame(IngestIssueStatus::RESOLVED, $issue->status);
        $this->assertNotNull($issue->resolved_at);

        $this->actingAs($this->user)->patch(route('events.issues.update', $issue), ['status' => 'ignored'])->assertRedirect();
        $this->assertSame(IngestIssueStatus::IGNORED, $issue->fresh()->status);
        $this->assertNull($issue->fresh()->resolved_at);

        $this->actingAs($this->user)->patch(route('events.issues.update', $issue), ['status' => 'open'])->assertRedirect();
        $this->assertSame(IngestIssueStatus::OPEN, $issue->fresh()->status);
    }

    public function test_status_change_on_another_teams_issue_is_refused(): void
    {
        $issue = $this->issue(IngestSource::factory()->create(), 'Foreign');

        $this->actingAs($this->user)
            ->patch(route('events.issues.update', $issue), ['status' => 'ignored'])
            ->assertForbidden();

        $this->assertSame(IngestIssueStatus::OPEN, $issue->fresh()->status);
    }

    public function test_status_change_rejects_an_unknown_status(): void
    {
        $issue = $this->issue($this->source, 'Fix me');

        $this->actingAs($this->user)
            ->patch(route('events.issues.update', $issue), ['status' => 'bogus'])
            ->assertSessionHasErrors('status');
    }

    public function test_guests_cannot_change_a_status(): void
    {
        $issue = $this->issue($this->source, 'Fix me');

        $this->patch(route('events.issues.update', $issue), ['status' => 'resolved'])->assertRedirect();
        $this->assertSame(IngestIssueStatus::OPEN, $issue->fresh()->status);
    }
}
