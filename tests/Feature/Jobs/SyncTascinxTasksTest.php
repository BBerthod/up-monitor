<?php

namespace Tests\Feature\Jobs;

use App\Enums\InsightSeverity;
use App\Enums\InsightType;
use App\Jobs\SyncTascinxTasks;
use App\Jobs\SyncVikunjaTasks;
use App\Models\Insight;
use App\Models\Team;
use App\Models\VikunjaTaskLink;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SyncTascinxTasksTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('tascinx.enabled', true);
        config()->set('tascinx.base_url', 'https://tascinx.example.com');
        config()->set('tascinx.service_key', 'test-service-key');
        config()->set('tascinx.board_id', '01990000-0000-7000-8000-0000000000b1');

        Http::fake();
    }

    private function insightFor(Team $team): Insight
    {
        return Insight::factory()->create([
            'team_id' => $team->id,
            'type' => InsightType::CONTENT_DECAY->value,
            'severity' => InsightSeverity::CRITICAL->value,
            'acknowledged_at' => null,
            'snoozed_until' => null,
        ]);
    }

    private function links(Team $team): int
    {
        return VikunjaTaskLink::withoutGlobalScopes()->where('team_id', $team->id)->count();
    }

    public function test_it_does_nothing_when_tascinx_is_not_configured(): void
    {
        config()->set('tascinx.enabled', false);
        $team = Team::factory()->create();
        $this->insightFor($team);

        app()->call([new SyncTascinxTasks, 'handle']);

        $this->assertSame(0, $this->links($team));
        Http::assertNothingSent();
    }

    public function test_it_skips_a_team_that_switched_the_integration_off(): void
    {
        $off = Team::factory()->create(['settings' => ['tascinx_enabled' => false]]);
        $on = Team::factory()->create();
        $this->insightFor($off);
        $this->insightFor($on);

        app()->call([new SyncTascinxTasks, 'handle']);

        $this->assertSame(0, $this->links($off));
        $this->assertSame(1, $this->links($on));
    }

    public function test_the_vikunja_sync_leaves_alone_a_team_tascinx_serves(): void
    {
        config()->set('vikunja.enabled', true);
        config()->set('vikunja.token', 'tk_test');
        config()->set('vikunja.base_url', 'https://vikunja.example.com/api/v1');

        $tascinx = Team::factory()->create();
        $vikunja = Team::factory()->create(['settings' => ['tascinx_enabled' => false]]);
        $this->insightFor($tascinx);
        $this->insightFor($vikunja);

        app()->call([new SyncVikunjaTasks, 'handle']);

        $this->assertSame(0, $this->links($tascinx), 'only one board sync may write a team\'s links');
        $this->assertSame(1, $this->links($vikunja));
    }

    public function test_it_is_scheduled_every_fifteen_minutes_without_overlapping(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($e): bool => $e->description === SyncTascinxTasks::class);

        $this->assertNotNull($event, 'SyncTascinxTasks is not scheduled');
        $this->assertSame('*/15 * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
    }
}
