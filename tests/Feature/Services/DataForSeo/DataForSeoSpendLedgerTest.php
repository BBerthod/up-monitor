<?php

namespace Tests\Feature\Services\DataForSeo;

use App\Models\DataForSeoSpend;
use App\Models\Site;
use App\Models\Team;
use App\Services\DataForSeo\DataForSeoBudgetExceeded;
use App\Services\DataForSeo\DataForSeoClient;
use App\Services\DataForSeo\DataForSeoSpendLedger;
use App\Services\Serp\SerpRequestRefused;
use App\Support\CircuitBreaker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class DataForSeoSpendLedgerTest extends TestCase
{
    use RefreshDatabase;

    private Site $site;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.dataforseo.login' => 'test-login',
            'services.dataforseo.password' => 'test-password',
            'monitoring.dataforseo.research_budget_monthly_usd' => 1.0,
        ]);
        CircuitBreaker::reset('dataforseo');
        Http::preventStrayRequests();
        $this->site = Site::factory()->for(Team::factory())->create();
    }

    public function test_records_the_cost_and_rows_returned_by_the_api(): void
    {
        Http::fake(['*/v3/dataforseo_labs/google/competitors_domain/live' => Http::response([
            'status_code' => 20000, 'cost' => 0.0151,
            'tasks' => [['id' => 'task-1', 'status_code' => 20000, 'cost' => 0.0151, 'result_count' => 1, 'result' => [['items_count' => 26, 'items' => []]]]],
        ])]);

        $call = app(DataForSeoSpendLedger::class)->post($this->site->team_id, $this->site->id, 'labs/competitors_domain',
            '/dataforseo_labs/google/competitors_domain/live', [['target' => 'example.com']], 0.018);

        $this->assertSame('task-1', $call->spend->provider_task_id);
        $this->assertSame(26, $call->spend->row_count);
        $this->assertSame(1, $call->spend->tasks);
        $this->assertSame('0.015100', $call->spend->cost_usd);
        $this->assertFalse($call->spend->estimated);
        $this->assertSame($this->site->team_id, $call->spend->team_id);
        Http::assertSent(fn ($request) => $request->url() === 'https://api.dataforseo.com/v3/dataforseo_labs/google/competitors_domain/live'
            && $request->data() === [['target' => 'example.com']]);
    }

    public function test_refuses_before_sending_when_the_estimate_exceeds_the_monthly_budget(): void
    {
        Http::fake();
        DataForSeoSpend::create(['team_id' => $this->site->team_id, 'endpoint' => 'labs/ranked_keywords', 'tasks' => 1, 'row_count' => 500, 'cost_usd' => 0.95, 'spent_at' => now()]);
        // Spending of last month and of another team does not count.
        DataForSeoSpend::create(['team_id' => $this->site->team_id, 'endpoint' => 'labs/ranked_keywords', 'tasks' => 1, 'row_count' => 1, 'cost_usd' => 5, 'spent_at' => now()->utc()->startOfMonth()->subSecond()]);

        try {
            app(DataForSeoSpendLedger::class)->post($this->site->team_id, $this->site->id, 'labs/ranked_keywords', '/dataforseo_labs/google/ranked_keywords/live', [[]], 0.072);
            $this->fail('The budget should refuse the call.');
        } catch (DataForSeoBudgetExceeded) {
        }

        Http::assertNothingSent();
        $this->assertSame(2, DataForSeoSpend::count());
        $this->assertEqualsWithDelta(0.05, app(DataForSeoSpendLedger::class)->remainingUsd($this->site->team_id), 0.000001);
    }

    public function test_a_lost_reply_is_recorded_at_the_estimate_and_a_refusal_is_not_recorded(): void
    {
        Http::fakeSequence()
            ->pushFailedConnection()
            ->push(['status_code' => 40100, 'status_message' => 'Unauthorized'], 401);
        $ledger = app(DataForSeoSpendLedger::class);

        $this->expectExceptionOnCall(RuntimeException::class, fn () => $ledger->post($this->site->team_id, $this->site->id, 'labs/ranked_keywords', '/dataforseo_labs/google/ranked_keywords/live', [[]], 0.072));
        $this->expectExceptionOnCall(SerpRequestRefused::class, fn () => $ledger->post($this->site->team_id, $this->site->id, 'labs/ranked_keywords', '/dataforseo_labs/google/ranked_keywords/live', [[]], 0.072));

        $spend = DataForSeoSpend::sole();
        $this->assertTrue($spend->estimated);
        $this->assertSame('0.072000', $spend->cost_usd);
        $this->assertNull($spend->provider_task_id);
    }

    public function test_post_each_sends_one_call_per_task_and_records_one_row_with_the_summed_cost(): void
    {
        Http::fakeSequence()
            ->push(['status_code' => 20000, 'cost' => 0.0132, 'tasks' => [['id' => 'a', 'status_code' => 20000, 'cost' => 0.0132, 'result' => [['items_count' => 10, 'items' => []]]]]])
            ->push(['status_code' => 20000, 'cost' => 0.0126, 'tasks' => [['id' => 'b', 'status_code' => 20000, 'cost' => 0.0126, 'result' => [['items_count' => 5, 'items' => []]]]]]);

        $call = app(DataForSeoSpendLedger::class)->postEach($this->site->team_id, null, 'labs/keyword_suggestions',
            '/dataforseo_labs/google/keyword_suggestions/live', [['keyword' => 'one'], ['keyword' => 'two']], 0.05);

        Http::assertSentCount(2);
        $this->assertSame([[['keyword' => 'one']], [['keyword' => 'two']]], array_map(fn (array $pair): array => $pair[0]->data(), Http::recorded()->all()));
        $this->assertSame(['a', 'b'], array_column($call->response['tasks'], 'id'));
        $spend = DataForSeoSpend::sole();
        $this->assertSame([2, 15, '0.025800', false, null], [$spend->tasks, $spend->row_count, $spend->cost_usd, $spend->estimated, $spend->provider_task_id]);
    }

    public function test_post_each_checks_the_whole_estimate_and_records_what_was_paid_before_a_failure(): void
    {
        config(['monitoring.dataforseo.research_budget_monthly_usd' => 0.04]);
        $ledger = app(DataForSeoSpendLedger::class);
        $this->expectExceptionOnCall(DataForSeoBudgetExceeded::class, fn () => $ledger->postEach($this->site->team_id, null, 'labs/keyword_suggestions',
            '/dataforseo_labs/google/keyword_suggestions/live', [['keyword' => 'one'], ['keyword' => 'two']], 0.05));
        $this->assertSame(0, DataForSeoSpend::count());

        config(['monitoring.dataforseo.research_budget_monthly_usd' => 1.0]);
        Http::fakeSequence()
            ->push(['status_code' => 20000, 'cost' => 0.0132, 'tasks' => [['id' => 'a', 'status_code' => 20000, 'result' => [['items_count' => 10, 'items' => []]]]]])
            ->pushFailedConnection();
        $this->expectExceptionOnCall(RuntimeException::class, fn () => $ledger->postEach($this->site->team_id, null, 'labs/keyword_suggestions',
            '/dataforseo_labs/google/keyword_suggestions/live', [['keyword' => 'one'], ['keyword' => 'two'], ['keyword' => 'three']], 0.06));

        // First call paid, second lost at its share of the estimate, third never sent.
        $spend = DataForSeoSpend::sole();
        $this->assertSame([2, 10, '0.033200', true], [$spend->tasks, $spend->row_count, $spend->cost_usd, $spend->estimated]);
    }

    public function test_post_each_writes_the_ledger_as_it_goes_so_a_cut_process_leaves_the_paid_calls(): void
    {
        // The third call never returns and nothing after it runs, like a PHP-FPM timeout or a
        // redeploy killing the worker: no catch block, no final write.
        $this->app->instance(DataForSeoClient::class, new class extends DataForSeoClient
        {
            public int $calls = 0;

            public function request(string $method, string $path, array $payload = [], int $timeout = 30): array
            {
                if (++$this->calls === 3) {
                    throw new \LogicException('Process cut.');
                }

                return ['status_code' => 20000, 'cost' => 0.0132, 'tasks' => [['id' => "t{$this->calls}", 'status_code' => 20000, 'result' => [['items_count' => 10, 'items' => []]]]]];
            }
        });

        try {
            app(DataForSeoSpendLedger::class)->postEach($this->site->team_id, null, 'labs/keyword_suggestions',
                '/dataforseo_labs/google/keyword_suggestions/live', [['keyword' => 'one'], ['keyword' => 'two'], ['keyword' => 'three'], ['keyword' => 'four']], 0.08);
            $this->fail('The cut should propagate.');
        } catch (\LogicException) {
        }

        // The two paid calls at their real cost, the call in flight at its share of the estimate
        // (0.08 / 4), the fourth never sent.
        $spend = DataForSeoSpend::sole();
        $this->assertSame([3, 20, '0.046400', true], [$spend->tasks, $spend->row_count, $spend->cost_usd, $spend->estimated]);
        $this->assertEqualsWithDelta(0.0464, DataForSeoSpend::spentThisMonth($this->site->team_id), 0.000001);
    }

    /** @param class-string<\Throwable> $class */
    private function expectExceptionOnCall(string $class, callable $call): void
    {
        try {
            $call();
        } catch (\Throwable $e) {
            $this->assertInstanceOf($class, $e);
            $this->assertNotInstanceOf(ConnectionException::class, $e);

            return;
        }
        $this->fail("Expected {$class}.");
    }
}
