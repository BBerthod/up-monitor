<?php

namespace Tests\Feature\Http\Controllers\Api;

use App\Jobs\SendIngestNotification;
use App\Models\IngestEvent;
use App\Models\IngestSource;
use App\Models\NotificationChannel;
use App\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * The notification queue is shared by every team: one source sending distinct
 * errors in a loop must not fill it.
 */
class IngestNotificationCapTest extends TestCase
{
    use RefreshDatabase;

    private IngestSource $source;

    protected function setUp(): void
    {
        parent::setUp();

        $this->source = $this->sourceWithChannel();
        Bus::fake([SendIngestNotification::class]);
    }

    private function sourceWithChannel(): IngestSource
    {
        $source = IngestSource::factory()->create(['team_id' => Team::factory()->create()->id]);
        $source->notificationChannels()->attach(NotificationChannel::factory()->create(['team_id' => $source->team_id]));

        return $source;
    }

    /** @param  list<string>  $messages */
    private function ingest(array $messages, string $level = 'critical', string $type = 'log', ?IngestSource $source = null): void
    {
        $this->postJson('/api/ingest', [
            'events' => array_map(fn (string $message): array => ['type' => $type, 'level' => $level, 'message' => $message], $messages),
        ], ['Authorization' => 'Bearer '.($source ?? $this->source)->token])->assertCreated();
    }

    /** @return list<string> Letters only: numbers would be normalised into one issue. */
    private function distinctMessages(int $count, string $prefix = 'Failure'): array
    {
        return array_map(
            fn (int $i): string => $prefix.' '.strtr((string) $i, '0123456789', 'abcdefghij'),
            range(1, $count),
        );
    }

    public function test_a_flood_of_distinct_errors_notifies_a_bounded_number_of_times(): void
    {
        Log::spy();

        $this->ingest($this->distinctMessages(60));

        Bus::assertDispatchedTimes(SendIngestNotification::class, 20);
        $this->assertSame(60, IngestEvent::count(), 'Events over the cap stay recorded.');
        Log::shouldHaveReceived('warning')->once();
    }

    public function test_a_capped_issue_can_notify_once_the_window_has_passed(): void
    {
        $messages = $this->distinctMessages(21);
        $this->ingest($messages);
        Bus::assertDispatchedTimes(SendIngestNotification::class, 20);

        $this->travel(11)->minutes();
        $this->ingest([$messages[20]]);

        Bus::assertDispatchedTimes(SendIngestNotification::class, 21);
    }

    public function test_an_issue_reopened_while_capped_can_notify_once_the_window_has_passed(): void
    {
        $this->ingest(['Disk failure']);
        $this->ingest($this->distinctMessages(20));
        $this->source->issues()->where('title', 'Disk failure')->update(['status' => 'resolved', 'resolved_at' => now()]);
        $this->ingest(['Disk failure']);
        Bus::assertDispatchedTimes(SendIngestNotification::class, 20);

        $this->travel(11)->minutes();
        $this->ingest(['Disk failure']);

        Bus::assertDispatchedTimes(SendIngestNotification::class, 21);
    }

    public function test_a_flood_does_not_hold_back_more_severe_events(): void
    {
        $this->ingest($this->distinctMessages(30, 'Job failed'), 'error', 'job_failed');
        $this->ingest($this->distinctMessages(30, 'Critical'), 'critical');
        Bus::assertDispatchedTimes(SendIngestNotification::class, 40);

        $this->ingest(['Database lost'], 'emergency');

        Bus::assertDispatchedTimes(SendIngestNotification::class, 41);
    }

    public function test_repeats_of_a_notified_issue_do_not_use_up_the_cap(): void
    {
        $this->ingest(array_fill(0, 30, 'Disk failure'));
        $this->ingest(['Memory exhausted']);

        Bus::assertDispatchedTimes(SendIngestNotification::class, 2);
    }

    public function test_one_source_does_not_use_up_the_cap_of_another(): void
    {
        $this->ingest($this->distinctMessages(30));
        $this->ingest(['Disk failure'], source: $this->sourceWithChannel());

        Bus::assertDispatchedTimes(SendIngestNotification::class, 21);
    }
}
