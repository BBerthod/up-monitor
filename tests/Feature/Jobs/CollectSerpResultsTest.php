<?php

namespace Tests\Feature\Jobs;

use App\Jobs\CollectSerpResults;
use App\Models\SerpSnapshot;
use App\Models\SerpTask;
use App\Models\Site;
use App\Models\TrackedKeyword;
use App\Services\Serp\NormalizedSerp;
use App\Services\Serp\SerpResultRecorder;
use App\Support\CircuitBreaker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class CollectSerpResultsTest extends TestCase
{
    use RefreshDatabase;

    private const TASK_ID = '11141200-1535-0066-0000-000000000001';

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        config([
            'services.dataforseo.login' => 'test-login',
            'services.dataforseo.password' => 'test-password',
            'monitoring.keyword_serp.providers' => ['daily' => 'dataforseo', 'weekly' => 'dataforseo', 'monthly' => 'dataforseo'],
        ]);
        CircuitBreaker::reset('dataforseo');
        Http::preventStrayRequests();
    }

    public function test_collects_known_ready_task_once_for_shared_provider(): void
    {
        $keyword = TrackedKeyword::factory()->for(Site::factory()->create([
            'primary_domain' => 'example.com', 'domains' => ['example.com'],
        ]))->create(['next_check_at' => now()->addDay()]);
        $task = SerpTask::factory()->for($keyword)->create(['provider_task_id' => self::TASK_ID]);
        Http::fakeSequence()->push($this->fixture('ready'))->push($this->fixture('advanced'));
        $this->collectResults();
        Http::assertSentCount(2);
        $this->assertSame(SerpTask::STATUS_DONE, $task->fresh()->status);
        $this->assertDatabaseHas('serp_snapshots', [
            'serp_task_id' => $task->id, 'position' => 2, 'has_ai_overview' => true, 'ai_overview_cites_us' => true,
        ]);
        $this->assertDatabaseCount('serp_results', 6);
        $this->assertSame(2, $keyword->fresh()->last_position);
        $metadata = SerpSnapshot::where('serp_task_id', $task->id)->firstOrFail()->provider_metadata;
        $this->assertSame(self::TASK_ID, $metadata['provider_task_id']);
        $this->assertSame(6, array_sum($metadata['items_by_type']));
        $this->assertSame('google.com', $metadata['response']['se_domain']);
        $this->assertTrue($keyword->fresh()->next_check_at->equalTo(now()->addDay()));
    }

    public function test_unknown_and_non_posted_tasks_are_not_fetched(): void
    {
        $done = SerpTask::factory()->create(['provider_task_id' => self::TASK_ID, 'status' => SerpTask::STATUS_DONE]);
        $ready = $this->fixture('ready');
        $ready['tasks'][0]['result'][] = ['id' => 'unknown-task', 'tag' => '999', 'endpoint_advanced' => '/ignored'];
        Http::fakeSequence()->push($ready);
        $this->collectResults();
        Http::assertSentCount(1);
        $this->assertSame(SerpTask::STATUS_DONE, $done->fresh()->status);
        $this->assertDatabaseCount('serp_snapshots', 0);
    }

    public function test_ready_id_owned_by_another_provider_is_ignored(): void
    {
        $task = SerpTask::factory()->create(['provider' => 'other', 'provider_task_id' => self::TASK_ID]);
        Http::fakeSequence()->push($this->fixture('ready'));
        $this->collectResults();
        Http::assertSentCount(1);
        $this->assertSame(SerpTask::STATUS_POSTED, $task->fresh()->status);
    }

    public function test_expiration_is_strictly_after_twenty_five_days_even_without_credentials(): void
    {
        config(['services.dataforseo.login' => '']);
        $expired = SerpTask::factory()->create(['posted_at' => now()->subDays(25)->subSecond()]);
        $boundary = SerpTask::factory()->create(['posted_at' => now()->subDays(25)]);
        $done = SerpTask::factory()->create(['posted_at' => now()->subDays(26), 'status' => SerpTask::STATUS_DONE]);
        Http::fake();
        $this->collectResults();
        Http::assertNothingSent();
        $this->assertSame(SerpTask::STATUS_FAILED, $expired->fresh()->status);
        $this->assertSame('expired', $expired->fresh()->error);
        $this->assertSame(SerpTask::STATUS_POSTED, $boundary->fresh()->status);
        $this->assertSame(SerpTask::STATUS_DONE, $done->fresh()->status);
    }

    public function test_definitive_provider_exception_marks_task_failed(): void
    {
        $task = SerpTask::factory()->create(['provider_task_id' => self::TASK_ID]);
        Http::fakeSequence()->push($this->fixture('ready'))->push($this->fixture('failed'));
        $this->collectResults();
        $this->assertSame(SerpTask::STATUS_FAILED, $task->fresh()->status);
        $this->assertSame('Task Not Found.', $task->fresh()->error);
        $this->assertDatabaseCount('serp_snapshots', 0);
    }

    public function test_queued_task_remains_posted_for_next_pass(): void
    {
        $task = SerpTask::factory()->create(['provider_task_id' => self::TASK_ID]);
        Http::fakeSequence()->push($this->fixture('ready'))->push($this->fixture('queued'));
        $this->collectResults();
        $this->assertSame(SerpTask::STATUS_POSTED, $task->fresh()->status);
        $this->assertNull($task->fresh()->error);
        $this->assertDatabaseCount('serp_snapshots', 0);
    }

    public function test_transient_fetch_failure_leaves_task_posted(): void
    {
        $task = SerpTask::factory()->create(['provider_task_id' => self::TASK_ID]);
        Http::fakeSequence()->push($this->fixture('ready'))->push([], 503);
        $this->collectResults();
        $this->assertSame(SerpTask::STATUS_POSTED, $task->fresh()->status);
        $this->assertNull($task->fresh()->error);
    }

    public function test_recording_failure_after_a_successful_read_is_retried_by_id_without_a_new_post(): void
    {
        $keyword = TrackedKeyword::factory()->for(Site::factory()->create([
            'primary_domain' => 'example.com', 'domains' => ['example.com'],
        ]))->create(['next_check_at' => now()->addDay()]);
        $task = SerpTask::factory()->for($keyword)->create(['provider_task_id' => self::TASK_ID]);
        $this->app->instance(SerpResultRecorder::class, new class extends SerpResultRecorder
        {
            private bool $failed = false;

            public function record(SerpTask $task, NormalizedSerp $serp): SerpSnapshot
            {
                if (! $this->failed) {
                    $this->failed = true;
                    throw new RuntimeException('deadlock detected');
                }

                return parent::record($task, $serp);
            }
        });
        // tasks_ready lists a finished task once: the second pass no longer sees it there.
        $notListed = $this->fixture('ready');
        $notListed['tasks'][0]['result'] = [];
        Http::fakeSequence()->push($this->fixture('ready'))->push($this->fixture('advanced'))
            ->push($notListed)->push($this->fixture('advanced'));

        $this->collectResults();
        $this->assertSame(SerpTask::STATUS_POSTED, $task->fresh()->status);
        $this->assertDatabaseCount('serp_snapshots', 0);

        $this->travel(61)->minutes();
        $this->collectResults();
        $this->assertSame(SerpTask::STATUS_DONE, $task->fresh()->status);
        $this->assertDatabaseHas('serp_snapshots', ['serp_task_id' => $task->id, 'position' => 2]);
        $this->assertDatabaseCount('serp_tasks', 1);
        Http::assertSentCount(4);
        $this->assertSame(2, collect(Http::recorded())->filter(fn (array $pair): bool => str_ends_with($pair[0]->url(), '/task_get/advanced/'.self::TASK_ID))->count());
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/task_post'));
    }

    public function test_recent_unlisted_task_waits_and_old_unlisted_task_is_read_by_id(): void
    {
        $recent = SerpTask::factory()->create(['posted_at' => now()->subMinutes(59)]);
        $old = SerpTask::factory()->create(['posted_at' => now()->subMinutes(61)]);
        $notListed = $this->fixture('ready');
        $notListed['tasks'][0]['result'] = [];
        Http::fakeSequence()->push($notListed)->push($this->fixture('queued'));
        $this->collectResults();
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/task_get/advanced/'.$old->provider_task_id));
        Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/task_get/advanced/'.$recent->provider_task_id));
        $this->assertSame(SerpTask::STATUS_POSTED, $old->fresh()->status);
        $this->assertSame(SerpTask::STATUS_POSTED, $recent->fresh()->status);
    }

    public function test_timed_out_post_is_adopted_from_its_tag_and_not_posted_again(): void
    {
        $keyword = TrackedKeyword::factory()->for(Site::factory()->create([
            'primary_domain' => 'example.com', 'domains' => ['example.com'],
        ]))->create(['keyword' => 'standing desk', 'tier' => 'weekly', 'next_check_at' => now()->subMinute()]);
        $ready = $this->fixture('ready');
        $ready['tasks'][0]['result'][0]['tag'] = (string) $keyword->id;
        $ready['tasks'][0]['result'][0]['date_posted'] = now()->format('Y-m-d H:i:s P');
        Http::fakeSequence()->pushFailedConnection('Operation timed out')
            ->push($ready)->push($this->fixture('advanced'));

        $this->artisan('keywords:dispatch-serp')->assertSuccessful();
        $this->assertDatabaseCount('serp_tasks', 0);
        $this->collectResults();

        $this->assertDatabaseHas('serp_tasks', [
            'tracked_keyword_id' => $keyword->id, 'provider' => 'dataforseo', 'provider_task_id' => self::TASK_ID,
            'depth' => 20, 'cost_usd' => '0.001200', 'status' => SerpTask::STATUS_DONE, 'posted_at' => now()->toDateTimeString(),
        ]);
        $this->assertDatabaseHas('serp_snapshots', ['tracked_keyword_id' => $keyword->id, 'position' => 2, 'depth' => 20]);
        $this->assertTrue($keyword->fresh()->next_check_at->equalTo(now()->addDays(7)));

        $this->travel(1)->days();
        $this->artisan('keywords:dispatch-serp')->assertSuccessful();
        Http::assertSentCount(3);
        $this->assertDatabaseCount('serp_tasks', 1);
    }

    public function test_adopted_task_prices_verification_only_when_the_provider_echo_confirms_it(): void
    {
        $keyword = TrackedKeyword::factory()->create(['keyword' => 'standing desk', 'tier' => 'weekly', 'next_check_at' => null]);
        $ready = $this->fixture('ready');
        $ready['tasks'][0]['result'][0]['tag'] = (string) $keyword->id;
        $ready['tasks'][0]['result'][0]['date_posted'] = now()->format('Y-m-d H:i:s P');
        $result = $this->fixture('advanced');
        $result['tasks'][0]['data']['resolve_poisoned_results'] = true;
        $result['tasks'][0]['result'][0]['items'][1]['checks'] = ['from_web'];
        Http::fakeSequence()->push($ready)->push($result);
        $this->collectResults();
        $this->assertDatabaseHas('serp_tasks', ['tracked_keyword_id' => $keyword->id, 'depth' => 20, 'cost_usd' => '0.001800']);
        $metadata = SerpSnapshot::where('tracked_keyword_id', $keyword->id)->firstOrFail()->provider_metadata;
        $this->assertTrue($metadata['request']['resolve_poisoned_results']);
        $this->assertSame([['rank_absolute' => 2, 'rank_group' => 1]], $metadata['from_web']);
    }

    public function test_unknown_ready_task_is_adopted_only_by_a_due_keyword_with_the_same_query(): void
    {
        $site = Site::factory()->create();
        $otherQuery = TrackedKeyword::factory()->for($site)->create(['keyword' => 'office chair', 'next_check_at' => null]);
        $notDue = TrackedKeyword::factory()->for($site)->create(['keyword' => 'standing desk', 'next_check_at' => now()->addDay()]);
        $ready = $this->fixture('ready');
        $ready['tasks'][0]['result'] = [
            ['id' => 'foreign-task', 'tag' => (string) $otherQuery->id, 'date_posted' => now()->format('Y-m-d H:i:s P')],
            ['id' => 'early-task', 'tag' => (string) $notDue->id, 'date_posted' => now()->format('Y-m-d H:i:s P')],
        ];
        Http::fakeSequence()->push($ready)->push($this->fixture('advanced'));
        $this->collectResults();
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/task_get/advanced/foreign-task'));
        $this->assertDatabaseCount('serp_tasks', 0);
        $this->assertDatabaseCount('serp_snapshots', 0);
        $this->assertNull($otherQuery->fresh()->next_check_at);
    }

    public function test_ready_endpoint_outage_does_not_fail_posted_tasks(): void
    {
        $task = SerpTask::factory()->create();
        Http::fakeSequence()->push([], 503);
        $this->collectResults();
        $this->assertSame(SerpTask::STATUS_POSTED, $task->fresh()->status);
    }

    public function test_known_old_tasks_are_collected_even_when_discovery_is_unavailable(): void
    {
        $keyword = TrackedKeyword::factory()->create(['keyword' => 'standing desk']);
        $task = SerpTask::factory()->for($keyword)->create(['provider_task_id' => self::TASK_ID, 'posted_at' => now()->subHours(2)]);
        Http::fakeSequence()->push([], 503)->push($this->fixture('advanced'));
        $this->collectResults();
        Http::assertSentCount(2);
        $this->assertSame(SerpTask::STATUS_DONE, $task->fresh()->status);
        $this->assertDatabaseHas('serp_snapshots', ['serp_task_id' => $task->id]);
    }

    public function test_adoption_uses_each_teams_budget_intervals_instead_of_the_instance_budget(): void
    {
        $keywords = collect([7, 14])->map(fn (int $interval) => TrackedKeyword::factory()->create([
            'keyword' => 'standing desk', 'tier' => 'weekly', 'next_check_at' => null,
        ]));
        $guard = $this->mock(\App\Services\Serp\SerpBudgetGuard::class);
        $ready = $this->fixture('ready');
        $ready['tasks'][0]['result'] = [];
        foreach ($keywords as $index => $keyword) {
            $days = $index === 0 ? 7 : 14;
            $guard->shouldReceive('decide')->once()->with($keyword->site->team_id)->andReturn(new \App\Services\Serp\BudgetDecision(
                ['weekly' => $days], ['weekly'], 0, 0, false, 4, ['weekly' => 0.0012],
            ));
            $ready['tasks'][0]['result'][] = ['id' => 'lost-'.$index, 'tag' => (string) $keyword->id, 'date_posted' => now()->format('Y-m-d H:i:s P')];
        }
        Http::fakeSequence()->push($ready)->push($this->fixture('advanced'))->push($this->fixture('advanced'));
        $this->collectResults();
        foreach ($keywords as $index => $keyword) {
            $this->assertTrue($keyword->fresh()->next_check_at->equalTo(now()->addDays($index === 0 ? 7 : 14)));
        }
    }

    private function collectResults(): void
    {
        app()->call([new CollectSerpResults, 'handle']);
    }

    private function fixture(string $name): array
    {
        return json_decode(file_get_contents(base_path("tests/Fixtures/dataforseo/{$name}.json")), true, 512, JSON_THROW_ON_ERROR);
    }
}
