<?php

namespace Tests\Feature\Console\Commands;

use App\Console\Commands\DispatchSerpChecksCommand;
use App\Enums\InsightSeverity;
use App\Enums\InsightType;
use App\Models\Insight;
use App\Models\SerpTask;
use App\Models\Site;
use App\Models\Team;
use App\Models\TrackedKeyword;
use App\Services\Serp\BudgetDecision;
use App\Services\Serp\SerpBudgetGuard;
use App\Services\Serp\SerpTaskDispatcher;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class DispatchSerpChecksCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
    }

    public function test_scheduled_dispatch_keeps_stderr_and_serp_logging_ignores_default_channel(): void
    {
        $events = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events());
        $dispatch = $events->first(fn ($event) => $event->description === 'keywords:dispatch-serp');
        $this->assertNotNull($dispatch);
        $this->assertInstanceOf(\Illuminate\Console\Scheduling\CallbackEvent::class, $dispatch);
        \Illuminate\Support\Facades\Artisan::shouldReceive('call')->once()->with('keywords:dispatch-serp')->andReturn(0);
        $dispatch->run(app());
        $this->assertSame(0, $dispatch->exitCode);
        config(['logging.default' => 'null']);
        $handler = Log::channel('serp')->getLogger()->getHandlers()[0];
        $this->assertSame('php://stderr', $handler->getUrl());
        $this->assertTrue($handler->isHandling(new \Monolog\LogRecord(new \DateTimeImmutable, 'test', \Monolog\Level::Info, 'decision')));
    }

    public function test_scheduled_dispatch_reports_a_nonzero_command_exit_as_failure(): void
    {
        $events = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events());
        $dispatch = $events->first(fn ($event) => $event->description === 'keywords:dispatch-serp');
        \Illuminate\Support\Facades\Artisan::shouldReceive('call')->twice()->with('keywords:dispatch-serp')->andReturn(1, 2);
        foreach (range(1, 2) as $attempt) {
            $dispatch->run(app());
            $this->assertSame(1, $dispatch->exitCode);
        }
    }

    /** @param  list<string>  $allowed */
    private function decision(bool $blocked = false, array $allowed = ['daily', 'weekly', 'monthly']): void
    {
        $this->mock(SerpBudgetGuard::class)->shouldReceive('decide')->andReturn(new BudgetDecision(
            ['daily' => 1, 'weekly' => 10, 'monthly' => 45], $blocked ? [] : $allowed, $blocked ? 37 : 0, 37, $blocked,
            100, ['daily' => 0.0012, 'weekly' => 0.0012, 'monthly' => 0.0012],
        ));
    }

    /** Dispatcher double that records each batch as posted tasks costing $cost each. */
    private function recordingDispatcher(array &$calls, float $cost = 0.0012, int $seconds = 0): void
    {
        $this->mock(SerpTaskDispatcher::class)->shouldReceive('dispatch')
            ->andReturnUsing(function (Collection $keywords, string $tier) use (&$calls, $cost, $seconds): int {
                foreach ($keywords as $keyword) {
                    SerpTask::factory()->create(['tracked_keyword_id' => $keyword->id, 'cost_usd' => $cost]);
                }
                $calls[] = [$tier, $keywords->pluck('id')->all()];
                // The provider call takes time: due dates must not depend on it.
                $this->travel($seconds)->seconds();

                return $keywords->count();
            });
    }

    public function test_only_due_keywords_without_posted_tasks_are_dispatched_and_accepted_dates_advance(): void
    {
        $this->decision();
        $site = Site::factory()->create();
        $due = TrackedKeyword::factory()->for($site)->create(['next_check_at' => now()]);
        $first = TrackedKeyword::factory()->for($site)->create(['next_check_at' => null]);
        $refused = TrackedKeyword::factory()->for($site)->create(['next_check_at' => now()->subDay()]);
        $pending = TrackedKeyword::factory()->for($site)->create(['next_check_at' => now()->subDay()]);
        SerpTask::factory()->create(['tracked_keyword_id' => $pending->id]);
        // An older completed task must not be mistaken for a newly accepted check.
        SerpTask::factory()->create(['tracked_keyword_id' => $refused->id, 'status' => SerpTask::STATUS_DONE]);
        $future = TrackedKeyword::factory()->for($site)->create(['next_check_at' => now()->addSecond()]);
        $paused = TrackedKeyword::factory()->for($site)->create(['tier' => 'paused']);
        $inactive = TrackedKeyword::factory()->for($site)->create(['active' => false]);
        $before = collect([$refused, $pending, $future, $paused, $inactive])->mapWithKeys(fn ($keyword) => [$keyword->id => $keyword->fresh()->getAttributes()]);
        $this->mock(SerpTaskDispatcher::class)->shouldReceive('dispatch')->once()
            ->andReturnUsing(function (Collection $keywords, string $tier) use ($due, $first, $refused): int {
                $this->assertSame('weekly', $tier);
                $this->assertSame([$due->id, $first->id, $refused->id], $keywords->pluck('id')->all());
                foreach ([$due, $first] as $keyword) {
                    SerpTask::factory()->create(['tracked_keyword_id' => $keyword->id]);
                }

                SerpTask::factory()->create(['tracked_keyword_id' => $refused->id, 'status' => SerpTask::STATUS_FAILED]);

                return 2;
            });

        $this->artisan('keywords:dispatch-serp')->assertSuccessful();
        foreach ([$due, $first] as $keyword) {
            $this->assertTrue($keyword->fresh()->next_check_at->equalTo(now()->startOfDay()->addDays(10)));
        }
        foreach ($before as $id => $attributes) {
            $this->assertSame($attributes, TrackedKeyword::findOrFail($id)->fresh()->getAttributes());
        }
    }

    public function test_sends_batches_of_at_most_100_and_respects_allowed_tiers(): void
    {
        $this->decision(allowed: ['daily']);
        $site = Site::factory()->create();
        TrackedKeyword::factory()->for($site)->count(205)->create(['tier' => 'daily']);
        $weekly = TrackedKeyword::factory()->for($site)->create(['tier' => 'weekly']);
        $sizes = [];
        $this->mock(SerpTaskDispatcher::class)->shouldReceive('dispatch')->times(3)
            ->andReturnUsing(function (Collection $keywords, string $tier) use (&$sizes): int {
                $this->assertSame('daily', $tier);
                $sizes[] = $keywords->count();
                foreach ($keywords as $keyword) {
                    SerpTask::factory()->create(['tracked_keyword_id' => $keyword->id]);
                }

                return $keywords->count();
            });
        $this->artisan('keywords:dispatch-serp')->assertSuccessful();
        $this->assertSame([100, 100, 5], $sizes);
        $this->assertDatabaseCount('serp_tasks', 205);
        $this->assertNull($weekly->fresh()->next_check_at);
        $this->assertSame(205, TrackedKeyword::where('tier', 'daily')->where('next_check_at', now()->startOfDay()->addDay())->count());
    }

    public function test_failed_dispatch_preserves_due_date_for_retry(): void
    {
        $this->decision();
        $keyword = TrackedKeyword::factory()->create(['next_check_at' => now()->subDay()]);
        $before = $keyword->fresh()->getAttributes();
        $this->mock(SerpTaskDispatcher::class)->shouldReceive('dispatch')->once()->andReturn(0);
        $this->artisan('keywords:dispatch-serp')->assertSuccessful();
        $this->assertSame($before, $keyword->fresh()->getAttributes());
        $this->assertDatabaseCount('serp_tasks', 0);
    }

    public function test_blocked_dispatch_warns_once_per_site_and_utc_month_even_after_acknowledgement(): void
    {
        $this->decision(blocked: true);
        $sites = Site::factory()->count(2)->create();
        foreach ($sites as $site) {
            TrackedKeyword::factory()->for($site)->count(2)->create();
        }
        $inactiveSite = Site::factory()->create(['is_active' => false]);
        TrackedKeyword::factory()->for($inactiveSite)->create();
        TrackedKeyword::factory()->create(['tier' => 'paused']);
        TrackedKeyword::factory()->create(['active' => false]);
        TrackedKeyword::factory()->create(['next_check_at' => now()->addYear()]);
        $this->mock(SerpTaskDispatcher::class)->shouldNotReceive('dispatch');

        $this->artisan('keywords:dispatch-serp')->assertSuccessful();
        $this->assertDatabaseCount('insights', 2);
        foreach (Insight::all() as $insight) {
            $this->assertSame(InsightSeverity::WARNING, $insight->severity);
            $this->assertSame(InsightType::SERP_BUDGET_EXCEEDED, $insight->type);
            $this->assertContains($insight->site_id, $sites->modelKeys());
            $this->assertSame('Monthly SERP budget exceeded; checks suspended', $insight->title);
            $insight->acknowledge();
        }
        $this->artisan('keywords:dispatch-serp')->assertSuccessful();
        $this->assertDatabaseCount('insights', 2);
        $this->travelTo(now()->utc()->startOfMonth()->addMonth());
        $this->artisan('keywords:dispatch-serp')->assertSuccessful();
        $this->assertDatabaseCount('insights', 4);
        $this->assertDatabaseCount('serp_tasks', 0);
    }

    public function test_dry_run_prints_counts_without_posting_or_writing_even_when_blocked(): void
    {
        $this->decision();
        $keyword = TrackedKeyword::factory()->create(['tier' => 'monthly']);
        $before = $keyword->fresh()->getAttributes();
        $this->mock(SerpTaskDispatcher::class)->shouldNotReceive('dispatch');
        $this->artisan('keywords:dispatch-serp', ['--dry-run' => true])
            ->expectsOutput('daily: 0')->expectsOutput('weekly: 0')->expectsOutput('monthly: 1')->assertSuccessful();
        $this->decision(blocked: true);
        $this->artisan('keywords:dispatch-serp', ['--dry-run' => true])
            ->expectsOutput('monthly: 0')->assertSuccessful();
        $this->assertSame($before, $keyword->fresh()->getAttributes());
        $this->assertDatabaseCount('serp_tasks', 0);
        $this->assertDatabaseCount('insights', 0);
    }

    public function test_due_dates_do_not_drift_when_a_run_lasts_a_few_seconds(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-20 04:30:00', 'UTC'));
        $this->mock(SerpBudgetGuard::class)->shouldReceive('decide')->andReturn(new BudgetDecision(
            ['daily' => 1, 'weekly' => 7, 'monthly' => 30], ['daily', 'weekly', 'monthly'], 0, 0, false,
            100, ['daily' => 0.0012, 'weekly' => 0.0012, 'monthly' => 0.0012],
        ));
        $site = Site::factory()->create();
        foreach (['daily', 'weekly', 'monthly'] as $tier) {
            TrackedKeyword::factory()->for($site)->create(['tier' => $tier]);
        }
        $calls = [];
        $this->recordingDispatcher($calls, seconds: 3);
        $start = now()->toImmutable();

        foreach (range(0, 30) as $day) {
            $this->travelTo($start->addDays($day));
            $calls = [];
            $this->artisan('keywords:dispatch-serp')->assertSuccessful();
            // Collection completes the posted checks before the next run.
            SerpTask::query()->update(['status' => SerpTask::STATUS_DONE]);
            $expected = array_values(array_filter([
                'daily',
                $day % 7 === 0 ? 'weekly' : null,
                $day % 30 === 0 ? 'monthly' : null,
            ]));
            $this->assertSame($expected, array_column($calls, 0), "day {$day}");
        }
    }

    public function test_keywords_of_inactive_sites_are_not_dispatched(): void
    {
        $this->decision();
        $active = TrackedKeyword::factory()->for(Site::factory())->create();
        TrackedKeyword::factory()->for(Site::factory()->state(['is_active' => false]))->create();
        $calls = [];
        $this->recordingDispatcher($calls);

        $this->artisan('keywords:dispatch-serp')->assertSuccessful();
        $this->assertSame([['weekly', [$active->id]]], $calls);
    }

    public function test_a_run_stops_at_the_budget_and_leaves_the_rest_due_with_one_warning(): void
    {
        // 1 $ budget: daily may run up to 110 %, weekly only up to 100 % (same thresholds as the guard).
        $this->mock(SerpBudgetGuard::class)->shouldReceive('decide')->andReturn(new BudgetDecision(
            ['daily' => 1, 'weekly' => 7, 'monthly' => 30], ['daily', 'weekly', 'monthly'], 0, 0, false,
            1, ['daily' => 0.008, 'weekly' => 0.008, 'monthly' => 0.008],
        ));
        $site = Site::factory()->create();
        TrackedKeyword::factory()->for($site)->count(150)->create(['tier' => 'daily']);
        TrackedKeyword::factory()->for($site)->count(5)->create(['tier' => 'weekly']);
        $calls = [];
        $this->recordingDispatcher($calls, cost: 0.008);
        Log::spy();
        Log::shouldReceive('channel')->with('serp')->andReturnSelf();

        $this->artisan('keywords:dispatch-serp')->assertSuccessful();
        // 100 x 0.008 = 0.80 $ sent, then floor(0.30 / 0.008) = 37 more; weekly has no room left.
        $this->assertSame([['daily', 100], ['daily', 37]], array_map(fn (array $call): array => [$call[0], count($call[1])], $calls));
        $this->assertSame(13, TrackedKeyword::where('tier', 'daily')->whereNull('next_check_at')->count());
        $this->assertSame(5, TrackedKeyword::where('tier', 'weekly')->whereNull('next_check_at')->count());
        $this->assertDatabaseCount('serp_tasks', 137);
        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message): bool => $message === 'SERP run stopped at the monthly budget');
    }

    public function test_the_month_spending_counts_against_the_run_budget(): void
    {
        $this->mock(SerpBudgetGuard::class)->shouldReceive('decide')->andReturn(new BudgetDecision(
            ['daily' => 1, 'weekly' => 7, 'monthly' => 30], ['daily', 'weekly', 'monthly'], 0.95, 0.95, false,
            1, ['daily' => 0.01, 'weekly' => 0.01, 'monthly' => 0.01],
        ));
        TrackedKeyword::factory()->for(Site::factory())->count(20)->create(['tier' => 'weekly']);
        $calls = [];
        $this->recordingDispatcher($calls, cost: 0.01);

        $this->artisan('keywords:dispatch-serp')->assertSuccessful();
        // floor((1 - 0.95) / 0.01) = 5 checks fit; the other 15 stay due.
        $this->assertSame([5], array_map(fn (array $call): int => count($call[1]), $calls));
        $this->assertSame(15, TrackedKeyword::whereNull('next_check_at')->count());
    }

    public function test_each_team_is_decided_separately(): void
    {
        [$exhausted, $healthy] = Team::factory()->count(2)->create()->all();
        $blockedSite = Site::factory()->for($exhausted)->create();
        TrackedKeyword::factory()->for($blockedSite)->create();
        $open = TrackedKeyword::factory()->for(Site::factory()->for($healthy))->create();
        $teams = [];
        $this->mock(SerpBudgetGuard::class)->shouldReceive('decide')
            ->andReturnUsing(function (?int $teamId) use ($exhausted, &$teams): BudgetDecision {
                $teams[] = $teamId;
                $blocked = $teamId === $exhausted->id;

                return new BudgetDecision(['daily' => 1, 'weekly' => 7, 'monthly' => 30],
                    $blocked ? [] : ['daily', 'weekly', 'monthly'], $blocked ? 5 : 0, $blocked ? 5 : 0, $blocked,
                    4, ['daily' => 0.0012, 'weekly' => 0.0012, 'monthly' => 0.0012]);
            });
        $calls = [];
        $this->recordingDispatcher($calls);

        $this->artisan('keywords:dispatch-serp')->assertSuccessful();
        $this->assertEqualsCanonicalizing([$exhausted->id, $healthy->id], $teams);
        $this->assertSame([['weekly', [$open->id]]], $calls);
        $this->assertSame([$blockedSite->id], Insight::withoutGlobalScopes()->pluck('site_id')->all());
        $this->assertSame($exhausted->id, Insight::withoutGlobalScopes()->sole()->team_id);
    }

    public function test_a_second_run_is_refused_while_one_holds_the_lock(): void
    {
        $this->decision();
        TrackedKeyword::factory()->create();
        $lock = Cache::lock(DispatchSerpChecksCommand::LOCK, 60);
        $this->assertTrue($lock->get());
        $this->mock(SerpTaskDispatcher::class)->shouldNotReceive('dispatch');

        $this->artisan('keywords:dispatch-serp')->expectsOutput('Another SERP dispatch is running; nothing sent.')->assertSuccessful();
        $this->assertDatabaseCount('serp_tasks', 0);

        $lock->release();
        $calls = [];
        $this->recordingDispatcher($calls);
        $this->artisan('keywords:dispatch-serp')->assertSuccessful();
        $this->assertCount(1, $calls);
        // The lock is released at the end of a run.
        $this->assertTrue(Cache::lock(DispatchSerpChecksCommand::LOCK, 60)->get());
    }
}
