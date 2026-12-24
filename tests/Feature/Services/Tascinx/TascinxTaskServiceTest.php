<?php

namespace Tests\Feature\Services\Tascinx;

use App\Enums\InsightSeverity;
use App\Enums\InsightType;
use App\Jobs\SyncTascinxTasks;
use App\Models\Insight;
use App\Models\Site;
use App\Models\Team;
use App\Models\VikunjaTaskLink;
use App\Services\Tascinx\TascinxTaskService;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * HTTP is faked at the wire, shaped like the real /mcp replies (an SSE stream
 * carrying one JSON-RPC message). The fake keeps the server's replay rule: the
 * same request_id with the same arguments returns the first item, with
 * `duplicate: true`, instead of creating another.
 */
class TascinxTaskServiceTest extends TestCase
{
    use RefreshDatabase;

    private const BOARD = '01990000-0000-7000-8000-0000000000b1';

    private const TODO = '01990000-0000-7000-8000-0000000000c1';

    private const DOING = '01990000-0000-7000-8000-0000000000c2';

    private const DONE = '01990000-0000-7000-8000-0000000000c3';

    private Team $team;

    private Site $site;

    /** @var array<string, string> request_id|arguments => created item id */
    private array $created = [];

    /** @var array<string, array<string, mixed>> item id => fields overriding the default item */
    private array $items = [];

    /** @var array<int, string> item ids get_item reports as not found */
    private array $missing = [];

    /** @var array<int, string> item ids get_item fails on with an internal error */
    private array $broken = [];

    /** @var array<string, int> tool => call number answered `rate_limited` */
    private array $rateLimitAt = [];

    /** @var array<string, int> tool => calls seen */
    private array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('tascinx.enabled', true);
        config()->set('tascinx.base_url', 'https://tascinx.example.com');
        config()->set('tascinx.service_key', 'test-service-key');
        config()->set('tascinx.board_id', self::BOARD);
        config()->set('tascinx.promotion.severities', ['critical']);
        config()->set('tascinx.promotion.persistence_hours', 6);
        config()->set('tascinx.promotion.transient_types', ['uptime_incident']);
        config()->set('tascinx.promotion.transient_persistence_hours', 24);
        config()->set('tascinx.promotion.immediate_types', ['ssl_expiry']);
        config()->set('tascinx.promotion.never_types', []);
        config()->set('tascinx.promotion.max_per_run', 5);
        config()->set('tascinx.reconcile.resolved_after_hours', 2);
        config()->set('tascinx.reconcile.reopen_cooldown_hours', 24);
        // The fix prompt looks up the repo in Dokploy: never from a test.
        config()->set('services.dokploy.api_token', null);

        // Frozen card fields live in the cache: a stale entry would leak between tests.
        Cache::flush();

        $this->team = Team::factory()->create();
        $this->site = Site::factory()->create(['team_id' => $this->team->id, 'alias' => 'shop']);

        $this->fakeTascinx();
    }

    // -------------------------------------------------------------------------
    // Fake server
    // -------------------------------------------------------------------------

    private function fakeTascinx(): void
    {
        Http::fake(['tascinx.example.com/mcp' => function (Request $request): PromiseInterface {
            $rpc = json_decode($request->body(), true);
            $tool = $rpc['params']['name'];
            $args = $rpc['params']['arguments'];
            $call = $this->calls[$tool] = ($this->calls[$tool] ?? 0) + 1;

            if (($this->rateLimitAt[$tool] ?? null) === $call) {
                return $this->tool(['rejected' => [['op_id' => 'x', 'code' => 'rate_limited', 'detail' => 'cap']]], true);
            }

            return match ($tool) {
                'list_boards' => $this->tool(['boards' => [[
                    'id' => self::BOARD,
                    'name' => 'Up',
                    'writable' => true,
                    'columns' => [
                        ['id' => self::TODO, 'name' => 'À faire', 'role' => 'none', 'position' => 'a0'],
                        ['id' => self::DOING, 'name' => 'En cours', 'role' => 'doing', 'position' => 'a1'],
                        ['id' => self::DONE, 'name' => 'Fait', 'role' => 'done', 'position' => 'a2'],
                    ],
                ]]]),
                'create_item' => $this->createItem($args),
                'get_item' => match (true) {
                    in_array($args['item_id'], $this->missing, true) => $this->tool(['error' => 'not_found', 'detail' => 'item not found'], true),
                    in_array($args['item_id'], $this->broken, true) => $this->tool(['error' => 'internal_error'], true),
                    default => $this->tool(['item' => array_merge([
                        'id' => $args['item_id'],
                        'board_id' => self::BOARD,
                        'column_id' => self::TODO,
                        'done_at' => null,
                        'archived_at' => null,
                    ], $this->items[$args['item_id']] ?? [])]),
                },
                default => $this->tool(['item_id' => $args['item_id'] ?? null]),
            };
        }]);
    }

    private function createItem(array $args): PromiseInterface
    {
        $requestId = $args['request_id'];
        unset($args['request_id']);

        // Tascinx derives the item id from the request_id AND the arguments: the
        // same pair returns the first item, anything else is a new call.
        $replayKey = $requestId.'|'.json_encode($args);

        if (isset($this->created[$replayKey])) {
            return $this->tool(['item_id' => $this->created[$replayKey], 'duplicate' => true]);
        }

        $id = sprintf('01990000-0000-7000-8000-%012d', count($this->created) + 1);
        $this->created[$replayKey] = $id;

        return $this->tool(['item_id' => $id, 'column_id' => self::TODO, 'position' => 'a0', 'version' => 1]);
    }

    private function tool(array $data, bool $isError = false): PromiseInterface
    {
        $message = [
            'jsonrpc' => '2.0',
            'id' => 1,
            'result' => [
                'content' => [['type' => 'text', 'text' => json_encode($data)]],
                'structuredContent' => $data,
            ] + ($isError ? ['isError' => true] : []),
        ];

        return Http::response("event: message\ndata: ".json_encode($message)."\n\n", 200, ['Content-Type' => 'text/event-stream']);
    }

    /** @return array<int, array<string, mixed>> arguments of every call to $tool, in order */
    private function sent(string $tool): array
    {
        return collect(Http::recorded())
            ->filter(fn (array $pair): bool => str_ends_with($pair[0]->url(), '/mcp'))
            ->map(fn (array $pair): array => json_decode($pair[0]->body(), true)['params'])
            ->filter(fn (array $params): bool => $params['name'] === $tool)
            ->map(fn (array $params): array => $params['arguments'])
            ->values()
            ->all();
    }

    /** Cards the fake server holds. */
    private function cardCount(): int
    {
        return count($this->created);
    }

    // -------------------------------------------------------------------------
    // Fixtures
    // -------------------------------------------------------------------------

    private function service(): TascinxTaskService
    {
        return app(TascinxTaskService::class);
    }

    private function insight(array $attributes = []): Insight
    {
        return Insight::factory()->create(array_merge([
            'team_id' => $this->team->id,
            'site_id' => $this->site->id,
            'site' => $this->site->primary_domain,
            'monitor_id' => null,
            'type' => InsightType::CONTENT_DECAY->value,
            'severity' => InsightSeverity::CRITICAL->value,
            'title' => 'Traffic is decaying',
            'acknowledged_at' => null,
            'snoozed_until' => null,
        ], $attributes));
    }

    /** Observe the insights seven hours ago, then now: past the six-hour gate. */
    private function observeSevenHoursAgo(): void
    {
        $this->travelTo(now()->subHours(7));
        $this->service()->observe($this->team);
        $this->travelBack();
        $this->service()->observe($this->team);
    }

    private function link(): VikunjaTaskLink
    {
        return VikunjaTaskLink::withoutGlobalScopes()->firstOrFail();
    }

    /** A promoted link whose problem disappeared three hours ago. */
    private function promotedThenResolved(): VikunjaTaskLink
    {
        $insight = $this->insight();
        $this->observeSevenHoursAgo();
        $this->service()->promote($this->team);

        $insight->delete();
        $this->travel(3)->hours();

        return $this->link();
    }

    // -------------------------------------------------------------------------
    // observe
    // -------------------------------------------------------------------------

    public function test_observe_opens_a_link_without_a_card(): void
    {
        $insight = $this->insight();

        $this->assertSame(1, $this->service()->observe($this->team));

        $link = $this->link();
        $this->assertSame('site:'.$this->site->id.'|content_decay', $link->scope_key);
        $this->assertSame($insight->id, $link->insight_id);
        $this->assertNull($link->tascinx_item_id);
        Http::assertNothingSent();
    }

    public function test_a_recurrence_after_the_cooldown_clears_the_card_and_changes_the_request_id(): void
    {
        $this->insight();
        $this->observeSevenHoursAgo();
        $this->service()->promote($this->team);
        $this->link()->update(['closed_at' => now(), 'close_reason' => 'resolved']);

        $this->travel(25)->hours();
        $this->service()->observe($this->team);

        $link = $this->link();
        $this->assertNull($link->closed_at);
        $this->assertNull($link->tascinx_item_id, 'a recurrence earns a fresh card');

        $this->travel(7)->hours();
        $this->service()->observe($this->team);
        $this->assertSame(1, $this->service()->promote($this->team));

        $requestIds = array_column($this->sent('create_item'), 'request_id');
        $this->assertCount(2, $requestIds);
        $this->assertNotSame($requestIds[0], $requestIds[1], 'a new window must not replay the closed one');
        $this->assertSame(2, $this->cardCount());
    }

    // -------------------------------------------------------------------------
    // promote
    // -------------------------------------------------------------------------

    public function test_a_fresh_problem_is_not_promoted(): void
    {
        $this->insight();
        $this->service()->observe($this->team);

        $this->assertSame(0, $this->service()->promote($this->team));
        Http::assertNothingSent();
    }

    public function test_warnings_are_never_promoted_automatically(): void
    {
        $this->insight(['severity' => InsightSeverity::WARNING->value]);
        $this->observeSevenHoursAgo();

        $this->assertSame(0, $this->service()->promote($this->team));
    }

    public function test_a_persistent_problem_gets_a_card_in_the_default_column(): void
    {
        $this->insight();
        $this->observeSevenHoursAgo();

        $this->assertSame(1, $this->service()->promote($this->team));

        $link = $this->link();
        $this->assertNotNull($link->tascinx_item_id);
        $this->assertNotNull($link->promoted_at);

        [$args] = $this->sent('create_item');
        $this->assertSame(self::BOARD, $args['board_id']);
        $this->assertSame('[shop] Traffic is decaying', $args['title']);
        $this->assertSame(3, $args['priority'], 'CRITICAL is the highest Tascinx priority, Haute');
        $this->assertArrayNotHasKey('column_id', $args, 'the server picks its to-do column');
        $this->assertArrayNotHasKey('due_at', $args, 'no deadline is invented');
        $this->assertSame(
            sprintf('up-%d-create-%d', $link->id, $link->first_seen_at->getTimestamp()),
            $args['request_id'],
        );
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{8,64}$/', $args['request_id']);
    }

    public function test_the_body_is_plain_text_with_the_fix_prompt_in_one_block(): void
    {
        $this->insight();
        $this->observeSevenHoursAgo();
        $this->service()->promote($this->team);

        $body = $this->sent('create_item')[0]['body'];

        $this->assertStringNotContainsString('<p>', $body);
        $this->assertStringNotContainsString('<pre>', $body);
        $this->assertMatchesRegularExpression('/----- début du prompt -----\n.+\n----- fin du prompt -----/s', $body);
        $this->assertStringContainsString('Traffic is decaying', $body);
    }

    public function test_an_expiry_becomes_the_due_date(): void
    {
        $this->insight([
            'type' => InsightType::SSL_EXPIRY->value,
            'payload' => ['expires_at' => '2026-12-01T00:00:00+00:00'],
        ]);
        $this->service()->observe($this->team);

        $this->assertSame(1, $this->service()->promote($this->team));
        $this->assertSame('2026-12-01T00:00:00Z', $this->sent('create_item')[0]['due_at']);
    }

    public function test_promotion_is_capped_per_run(): void
    {
        config()->set('tascinx.promotion.max_per_run', 2);

        for ($i = 0; $i < 4; $i++) {
            $site = Site::factory()->create(['team_id' => $this->team->id]);
            $this->insight(['site_id' => $site->id, 'site' => $site->primary_domain]);
        }
        $this->observeSevenHoursAgo();

        $this->assertSame(2, $this->service()->promote($this->team));
        $this->assertSame(2, VikunjaTaskLink::withoutGlobalScopes()->whereNotNull('tascinx_item_id')->count());
    }

    /** Sharp case 5: a link Vikunja already carries is published here once, within the cap. */
    public function test_open_links_promoted_to_vikunja_are_published_once_within_the_cap(): void
    {
        config()->set('tascinx.promotion.max_per_run', 2);

        $promotedAt = now()->subDays(3)->startOfSecond();

        for ($i = 0; $i < 3; $i++) {
            $site = Site::factory()->create(['team_id' => $this->team->id]);
            VikunjaTaskLink::factory()->create([
                'team_id' => $this->team->id,
                'site_id' => $site->id,
                'scope_key' => "site:{$site->id}|content_decay",
                'insight_type' => InsightType::CONTENT_DECAY,
                'severity' => InsightSeverity::CRITICAL,
                'first_seen_at' => now()->subDays(4)->addMinutes($i),
                'last_seen_at' => now(),
                'vikunja_task_id' => 100 + $i,
                'vikunja_project_id' => 13,
                'promoted_at' => $promotedAt,
            ]);
        }

        $this->assertSame(2, $this->service()->promote($this->team));
        $this->assertSame(1, $this->service()->promote($this->team));
        $this->assertSame(0, $this->service()->promote($this->team));

        $this->assertCount(3, $this->sent('create_item'));
        $this->assertSame(3, $this->cardCount());

        foreach (VikunjaTaskLink::withoutGlobalScopes()->get() as $link) {
            $this->assertNotNull($link->tascinx_item_id);
            $this->assertNotNull($link->vikunja_task_id, 'the Vikunja side is left as it was');
            $this->assertTrue($promotedAt->equalTo($link->promoted_at), 'promoted_at is shared, not reset');
        }
    }

    /**
     * Sharp case 1: the card was created but the link never recorded it. The
     * replayed job must send the same request_id with the same arguments, and
     * end with the one card Tascinx returns.
     */
    public function test_a_replayed_job_after_an_unsaved_creation_does_not_create_a_second_card(): void
    {
        $this->insight();
        $this->observeSevenHoursAgo();

        $failOnce = true;
        VikunjaTaskLink::updating(function (VikunjaTaskLink $link) use (&$failOnce): void {
            if ($failOnce && $link->isDirty('tascinx_item_id')) {
                $failOnce = false;

                throw new \RuntimeException('database went away');
            }
        });

        app()->call([new SyncTascinxTasks, 'handle']);
        $this->assertNull($this->link()->tascinx_item_id, 'the local save failed');

        // Meanwhile the detector rebuilt the insight: a recomputed body would differ.
        $this->travel(20)->minutes();
        $this->link()->insight?->update(['detected_at' => now()]);

        app()->call([new SyncTascinxTasks, 'handle']);

        $calls = $this->sent('create_item');
        $this->assertCount(2, $calls);
        $this->assertSame($calls[0], $calls[1], 'same request_id, same arguments');
        $this->assertSame(1, $this->cardCount(), 'Tascinx answered the replay with the first card');
        $this->assertSame(array_values($this->created)[0], $this->link()->tascinx_item_id);
    }

    /** Sharp case 2: a rate limit stops the sweep cleanly, nothing is retried. */
    public function test_a_rate_limit_mid_sweep_stops_cleanly(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $site = Site::factory()->create(['team_id' => $this->team->id]);
            $this->insight(['site_id' => $site->id, 'site' => $site->primary_domain]);
        }
        $this->observeSevenHoursAgo();
        $this->rateLimitAt = ['create_item' => 2];

        $service = $this->service();

        $this->assertSame(1, $service->promote($this->team));
        $this->assertTrue($service->isRateLimited());

        $links = VikunjaTaskLink::withoutGlobalScopes()->orderBy('first_seen_at')->orderBy('id')->get();
        $this->assertSame(1, $links->whereNotNull('tascinx_item_id')->count(), 'the card made before the refusal stays linked');

        // No retry, no third creation, and the rest of the sweep stays quiet.
        $this->assertSame(['closed' => 0, 'acknowledged' => 0], $service->reconcile($this->team));
        $this->assertSame(0, $service->promote($this->team));
        $this->assertCount(2, $this->sent('create_item'));
        $this->assertCount(0, $this->sent('get_item'));
        $this->assertCount(0, $this->sent('list_boards'));
    }

    // -------------------------------------------------------------------------
    // reconcile
    // -------------------------------------------------------------------------

    public function test_a_card_finished_by_a_human_acknowledges_the_insight(): void
    {
        $insight = $this->insight();
        $this->observeSevenHoursAgo();
        $this->service()->promote($this->team);
        $this->items[$this->link()->tascinx_item_id] = ['column_id' => self::DONE, 'done_at' => now()->toIso8601ZuluString()];

        $outcome = $this->service()->reconcile($this->team);

        $this->assertSame(['closed' => 1, 'acknowledged' => 1], $outcome);
        $this->assertNotNull($insight->fresh()->acknowledged_at);
        $this->assertSame('done_in_tascinx', $this->link()->close_reason);
    }

    public function test_a_card_in_the_done_column_counts_as_done_even_without_done_at(): void
    {
        $insight = $this->insight();
        $this->observeSevenHoursAgo();
        $this->service()->promote($this->team);
        $this->items[$this->link()->tascinx_item_id] = ['column_id' => self::DONE];

        $this->service()->reconcile($this->team);

        $this->assertNotNull($insight->fresh()->acknowledged_at);
    }

    public function test_a_live_problem_leaves_its_card_alone(): void
    {
        $this->insight();
        $this->observeSevenHoursAgo();
        $this->service()->promote($this->team);

        $this->assertSame(['closed' => 0, 'acknowledged' => 0], $this->service()->reconcile($this->team));
        $this->assertNull($this->link()->closed_at);
        $this->assertCount(0, $this->sent('move_item'));
    }

    public function test_a_resolved_problem_moves_its_card_to_done_with_one_comment(): void
    {
        $link = $this->promotedThenResolved();

        $this->assertSame(['closed' => 1, 'acknowledged' => 0], $this->service()->reconcile($this->team));
        $this->assertSame(['closed' => 0, 'acknowledged' => 0], $this->service()->reconcile($this->team));

        $this->assertSame('resolved', $this->link()->close_reason);

        $moves = $this->sent('move_item');
        $this->assertCount(1, $moves);
        $this->assertSame(self::DONE, $moves[0]['column_id']);
        $this->assertSame($link->tascinx_item_id, $moves[0]['item_id']);

        $comments = $this->sent('comment');
        $this->assertCount(1, $comments);
        $this->assertStringStartsWith('Résolu', $comments[0]['body']);
        $this->assertSame(1, $this->calls['list_boards'], 'one board read per sweep at most');
    }

    public function test_a_failed_move_is_replayed_without_a_second_comment_body(): void
    {
        $this->promotedThenResolved();
        $this->rateLimitAt = ['move_item' => 1];

        $first = $this->service();
        $this->assertSame(0, $first->reconcile($this->team)['closed']);
        $this->assertNull($this->link()->closed_at);

        $this->assertSame(1, $this->service()->reconcile($this->team)['closed']);

        $comments = $this->sent('comment');
        $this->assertCount(2, $comments);
        $this->assertSame($comments[0], $comments[1], 'identical replay: Tascinx keeps one comment');
    }

    /** Sharp case 4: a card someone is working on is never closed by a sweep. */
    public function test_a_card_in_progress_is_not_closed_when_the_problem_resolves(): void
    {
        $link = $this->promotedThenResolved();
        $this->items[$link->tascinx_item_id] = ['column_id' => self::DOING];

        $this->assertSame(['closed' => 0, 'acknowledged' => 0], $this->service()->reconcile($this->team));

        $this->assertCount(0, $this->sent('move_item'), 'the card stays in progress');
        $this->assertCount(1, $this->sent('comment'));
        $this->assertSame('resolved', $this->link()->close_reason, 'and is no longer polled');

        $this->service()->reconcile($this->team);
        $this->assertCount(1, $this->sent('comment'));
    }

    /** Sharp case 3: a card deleted by hand closes its link, and polling stops. */
    public function test_a_deleted_card_closes_the_link_without_looping(): void
    {
        $this->insight();
        $this->observeSevenHoursAgo();
        $this->service()->promote($this->team);
        $this->missing[] = $this->link()->tascinx_item_id;

        $this->assertSame(1, $this->service()->reconcile($this->team)['closed']);
        $this->service()->reconcile($this->team);
        $this->service()->promote($this->team);

        $this->assertSame('abandoned', $this->link()->close_reason);
        $this->assertCount(1, $this->sent('get_item'), 'a closed link is not polled again');
        $this->assertCount(1, $this->sent('create_item'), 'and gets no new card during the cooldown');
    }

    public function test_an_archived_card_closes_the_link(): void
    {
        $this->insight();
        $this->observeSevenHoursAgo();
        $this->service()->promote($this->team);
        $this->items[$this->link()->tascinx_item_id] = ['archived_at' => now()->toIso8601ZuluString()];

        $this->assertSame(1, $this->service()->reconcile($this->team)['closed']);
        $this->assertSame('abandoned', $this->link()->close_reason);
        $this->assertCount(0, $this->sent('move_item'));
    }

    public function test_an_unexpected_tool_error_is_logged_and_the_sweep_continues(): void
    {
        for ($i = 0; $i < 2; $i++) {
            $site = Site::factory()->create(['team_id' => $this->team->id]);
            $this->insight(['site_id' => $site->id, 'site' => $site->primary_domain]);
        }
        $this->observeSevenHoursAgo();
        $this->service()->promote($this->team);

        [$first, $second] = VikunjaTaskLink::withoutGlobalScopes()->orderBy('id')->get()->all();
        $this->broken[] = $first->tascinx_item_id;
        $this->items[$second->tascinx_item_id] = ['done_at' => now()->toIso8601ZuluString()];

        $outcome = $this->service()->reconcile($this->team);

        $this->assertSame(1, $outcome['closed'], 'the second link is still reconciled');
        $this->assertNull($first->fresh()->closed_at);
    }
}
