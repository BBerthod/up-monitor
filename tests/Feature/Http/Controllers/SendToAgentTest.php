<?php

namespace Tests\Feature\Http\Controllers;

use App\Enums\InsightSeverity;
use App\Enums\InsightType;
use App\Enums\RecommendationLevel;
use App\Http\Presenters\InsightTriagePresenter;
use App\Models\Insight;
use App\Models\Site;
use App\Models\SiteRecommendation;
use App\Models\Team;
use App\Models\User;
use App\Models\VikunjaTaskLink;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** "Envoyer à Claude / Codex": a labelled card in the to-do column of the @claude board. */
class SendToAgentTest extends TestCase
{
    use RefreshDatabase;

    private const CLAUDE_BOARD = '01990000-0000-7000-8000-0000000000c0';

    private const TODO = '01990000-0000-7000-8000-0000000000c1';

    private const DONE = '01990000-0000-7000-8000-0000000000c2';

    private const ITEM = '01990000-0000-7000-8000-0000000000a1';

    private Team $team;

    private User $user;

    private Site $site;

    /** The tool whose call Tascinx refuses, if any. */
    private ?string $failing = null;

    /** @var list<array<string, mixed>>|null What list_boards answers; null for the default @claude board. */
    private ?array $boards = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(PreventRequestForgery::class);

        config()->set('tascinx.enabled', true);
        config()->set('tascinx.base_url', 'https://tascinx.example.com');
        config()->set('tascinx.service_key', 'test-service-key');
        config()->set('tascinx.board_id', '01990000-0000-7000-8000-0000000000b1');
        config()->set('tascinx.agent.claude_board_id', self::CLAUDE_BOARD);
        config()->set('tascinx.agent.sphere', 'tests');
        config()->set('tascinx.agent.host', 'mac');
        config()->set('tascinx.agent.projects', []);
        config()->set('tascinx.agent.fallback_project', 'up');
        config()->set('vikunja.enabled', false);
        Cache::flush();

        $this->fakeTascinx();

        $this->team = Team::factory()->create();
        $this->user = User::factory()->create(['team_id' => $this->team->id, 'role' => 'member']);
        $this->site = Site::factory()->for($this->team)->create(['alias' => 'alpha', 'primary_domain' => 'alpha.example.com']);
    }

    /** Answers each MCP tool the way the server does, one SSE message per call. */
    private function fakeTascinx(): void
    {
        Http::fake(['tascinx.example.com/mcp' => function (Request $request) {
            $tool = json_decode($request->body(), true)['params']['name'];

            $data = match ($tool) {
                'list_boards' => ['boards' => $this->boards ?? [[
                    'id' => self::CLAUDE_BOARD,
                    'name' => '@claude',
                    'writable' => true,
                    'columns' => [
                        ['id' => self::DONE, 'name' => 'Fait', 'role' => 'done', 'position' => 3],
                        ['id' => self::TODO, 'name' => 'À faire', 'role' => 'none', 'position' => 1],
                    ],
                ]]],
                'create_item' => ['item_id' => self::ITEM],
                'create_label' => ['created' => true],
                default => ['ok' => true],
            };

            $isError = $tool === $this->failing;
            $result = [
                'content' => [['type' => 'text', 'text' => json_encode($data)]],
                'structuredContent' => $isError ? ['error' => 'forbidden'] : $data,
            ] + ($isError ? ['isError' => true] : []);

            return Http::response(
                "event: message\ndata: ".json_encode(['jsonrpc' => '2.0', 'id' => 1, 'result' => $result])."\n\n",
                200,
                ['Content-Type' => 'text/event-stream'],
            );
        }]);
    }

    private function insight(array $attributes = []): Insight
    {
        return Insight::factory()->create($attributes + [
            'team_id' => $this->team->id,
            'site_id' => $this->site->id,
            'type' => InsightType::CONTENT_DECAY->value,
            'severity' => InsightSeverity::WARNING->value,
            'title' => 'Traffic is falling on the guides',
            'acknowledged_at' => null,
            'snoozed_until' => null,
        ]);
    }

    private function recommendation(): SiteRecommendation
    {
        return SiteRecommendation::factory()->forSite($this->site)->impact(RecommendationLevel::HIGH)->create([
            'title' => 'Thin category pages',
            'detail' => 'Detail text',
            'evidence' => 'Seen on 12 pages',
        ]);
    }

    private function sendInsight(Insight $insight, string $agent = 'claude', ?User $as = null)
    {
        return $this->actingAs($as ?? $this->user)
            ->from('/inbox')
            ->post(route('insights.agent', $insight), ['agent' => $agent]);
    }

    private function sendRecommendation(SiteRecommendation $recommendation, string $agent = 'claude', ?User $as = null)
    {
        return $this->actingAs($as ?? $this->user)
            ->from('/week')
            ->post(route('recommendations.agent', $recommendation), ['agent' => $agent]);
    }

    /** @return list<array{name: string, arguments: array<string, mixed>}> The MCP calls, in order. */
    private function calls(): array
    {
        return collect(Http::recorded())
            ->map(fn (array $pair): array => json_decode($pair[0]->body(), true)['params'])
            ->values()
            ->all();
    }

    /** @return list<string> */
    private function tools(): array
    {
        return array_column($this->calls(), 'name');
    }

    private function toolArgs(string $tool, int $nth = 0): array
    {
        return array_values(array_filter($this->calls(), fn (array $c): bool => $c['name'] === $tool))[$nth]['arguments'];
    }

    private function otherTeamUser(): User
    {
        return User::factory()->create(['team_id' => Team::factory()->create()->id, 'role' => 'member']);
    }

    // -------------------------------------------------------------------------
    // Insight
    // -------------------------------------------------------------------------

    public function test_an_insight_goes_to_the_todo_column_then_gets_its_three_labels(): void
    {
        $insight = $this->insight();

        $this->sendInsight($insight)->assertRedirect('/inbox')->assertSessionHas('success', 'Carte envoyée à Claude');

        $this->assertSame(
            ['list_boards', 'create_item', 'create_label', 'create_label', 'create_label', 'set_labels', 'set_labels'],
            $this->tools(),
        );

        $create = $this->toolArgs('create_item');
        $link = VikunjaTaskLink::withoutGlobalScopes()->firstOrFail();
        $this->assertSame(self::CLAUDE_BOARD, $create['board_id']);
        $this->assertSame(self::TODO, $create['column_id']);
        $this->assertSame('[alpha] Traffic is falling on the guides', $create['title']);
        $this->assertSame("up-agent-insight-{$link->id}-claude-create", $create['request_id']);
        $this->assertStringContainsString('Site : alpha (alpha.example.com)', $create['body']);
        $this->assertStringContainsString('Message : Traffic is falling on the guides', $create['body']);
        $this->assertStringContainsString(route('sites.show', $this->site), $create['body']);

        $this->assertSame('projet: alpha', $this->toolArgs('create_label', 0)['name']);
        $this->assertSame('sphère: tests', $this->toolArgs('create_label', 1)['name']);
        $this->assertSame('orca: claude-mac', $this->toolArgs('create_label', 2)['name']);
        $this->assertSame(self::CLAUDE_BOARD, $this->toolArgs('create_label', 0)['board_id']);

        // Project and sphere first, the `orca:` label the relay acts on last and alone.
        $this->assertSame(['item_id' => self::ITEM, 'labels' => ['projet: alpha', 'sphère: tests']], array_diff_key($this->toolArgs('set_labels', 0), ['request_id' => 1]));
        $this->assertSame(['item_id' => self::ITEM, 'labels' => ['orca: claude-mac']], array_diff_key($this->toolArgs('set_labels', 1), ['request_id' => 1]));
    }

    public function test_the_project_label_comes_from_the_override_map(): void
    {
        config()->set('tascinx.agent.projects', ['alpha' => 'orca-alpha']);

        $this->sendInsight($this->insight());

        $this->assertSame('projet: orca-alpha', $this->toolArgs('create_label', 0)['name']);
    }

    public function test_the_project_label_falls_back_to_the_alias_when_the_map_does_not_list_it(): void
    {
        config()->set('tascinx.agent.projects', ['other' => 'elsewhere']);

        $this->sendInsight($this->insight());

        $this->assertSame('projet: alpha', $this->toolArgs('create_label', 0)['name']);
    }

    public function test_an_insight_without_a_site_goes_to_the_fallback_project(): void
    {
        $insight = $this->insight(['site_id' => null, 'type' => InsightType::SERVER_HEALTH->value]);

        $this->sendInsight($insight)->assertSessionHas('success');

        $this->assertSame('projet: up', $this->toolArgs('create_label', 0)['name']);
        $this->assertSame('Traffic is falling on the guides', $this->toolArgs('create_item')['title']);
    }

    public function test_codex_gets_the_codex_orca_label_and_its_name_in_the_card(): void
    {
        $this->sendInsight($this->insight(), 'codex')->assertSessionHas('success', 'Carte envoyée à Codex');

        $this->assertSame('orca: codex-mac', $this->toolArgs('create_label', 2)['name']);
        $this->assertStringContainsString('Envoyé depuis Up à Codex.', $this->toolArgs('create_item')['body']);
    }

    public function test_the_server_host_gives_a_serveur_orca_label(): void
    {
        config()->set('tascinx.agent.host', 'serveur');

        $this->sendInsight($this->insight(), 'claude');

        $this->assertSame('orca: claude-serveur', $this->toolArgs('create_label', 2)['name']);
    }

    public function test_a_stray_host_value_falls_back_to_mac(): void
    {
        config()->set('tascinx.agent.host', 'anything-else');

        $this->sendInsight($this->insight(), 'codex');

        $this->assertSame('orca: codex-mac', $this->toolArgs('create_label', 2)['name']);
    }

    public function test_a_second_click_for_the_same_insight_and_agent_creates_no_second_card(): void
    {
        $insight = $this->insight();

        $this->sendInsight($insight)->assertSessionHas('success', 'Carte envoyée à Claude');
        $sent = count($this->calls());

        $this->sendInsight($insight)->assertSessionHas('success', 'Carte déjà envoyée à Claude');

        $this->assertCount($sent, $this->calls(), 'the second click must not call Tascinx');
        $this->assertSame(1, VikunjaTaskLink::withoutGlobalScopes()->count());
    }

    public function test_the_other_agent_gets_its_own_card(): void
    {
        $insight = $this->insight();

        $this->sendInsight($insight, 'claude');
        $this->sendInsight($insight, 'codex')->assertSessionHas('success', 'Carte envoyée à Codex');

        $this->assertSame(2, count(array_keys($this->tools(), 'create_item', true)));
    }

    public function test_a_recreated_insight_is_still_the_same_card(): void
    {
        $first = $this->insight();
        $this->sendInsight($first);
        $sent = count($this->calls());

        // Detectors delete and re-insert their insights: the id changes, the link does not.
        $first->delete();
        $second = $this->insight();

        $this->assertNotSame($first->id, $second->id);
        $this->sendInsight($second)->assertSessionHas('success', 'Carte déjà envoyée à Claude');
        $this->assertCount($sent, $this->calls());
    }

    public function test_a_tascinx_failure_is_a_flash_error_and_the_retry_replays_the_same_card(): void
    {
        $insight = $this->insight();
        $this->failing = 'create_label';

        $this->sendInsight($insight)
            ->assertRedirect('/inbox')
            ->assertSessionHas('error', "Tascinx n'a pas répondu, la carte n'a pas été envoyée à Claude.")
            ->assertSessionMissing('success');

        $this->failing = null;
        $this->sendInsight($insight)->assertSessionHas('success', 'Carte envoyée à Claude');

        $this->assertSame($this->toolArgs('create_item', 0), $this->toolArgs('create_item', 1), 'the retry replays the same create_item, argument for argument');
    }

    public function test_a_board_without_a_todo_column_is_a_flash_error(): void
    {
        $this->boards = [['id' => self::CLAUDE_BOARD, 'columns' => [['id' => self::DONE, 'role' => 'done', 'position' => 0]]]];

        $this->sendInsight($this->insight())->assertSessionHas('error');

        $this->assertSame(['list_boards'], $this->tools());
    }

    public function test_an_unknown_agent_is_refused_by_validation(): void
    {
        $this->sendInsight($this->insight(), 'gemini')->assertSessionHasErrors('agent');

        $this->assertSame([], $this->tools());
    }

    public function test_another_team_cannot_send_an_insight(): void
    {
        $this->sendInsight($this->insight(), 'claude', $this->otherTeamUser())->assertNotFound();

        $this->assertSame([], $this->tools());
    }

    // -------------------------------------------------------------------------
    // Feature switch
    // -------------------------------------------------------------------------

    public static function offSwitches(): array
    {
        return [
            'integration off' => ['tascinx.enabled', false],
            'no @claude board' => ['tascinx.agent.claude_board_id', null],
            'no sphere' => ['tascinx.agent.sphere', ''],
        ];
    }

    #[DataProvider('offSwitches')]
    public function test_the_actions_vanish_and_the_routes_refuse_when_the_feature_is_off(string $key, mixed $value): void
    {
        $insight = $this->insight();
        $recommendation = $this->recommendation();
        config()->set($key, $value);

        $this->assertNull(InsightTriagePresenter::present($insight)['agent_url']);
        $this->sendInsight($insight)->assertForbidden();
        $this->sendRecommendation($recommendation)->assertForbidden();

        $this->assertSame([], $this->tools());
    }

    public function test_the_team_switch_turns_the_actions_off(): void
    {
        $insight = $this->insight();
        $this->team->update(['settings' => ['tascinx_enabled' => false]]);

        $this->assertNull(InsightTriagePresenter::present($insight)['agent_url']);
        $this->sendInsight($insight)->assertForbidden();

        $this->assertSame([], $this->tools());
    }

    public function test_the_triage_card_carries_the_agent_url_when_the_feature_is_on(): void
    {
        $insight = $this->insight();

        $this->assertSame(route('insights.agent', $insight->id), InsightTriagePresenter::present($insight)['agent_url']);
    }

    public function test_the_week_and_site_pages_tell_whether_the_actions_are_offered(): void
    {
        $this->actingAs($this->user)->get(route('week.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('agentEnabled', true));

        config()->set('tascinx.agent.sphere', null);

        $this->actingAs($this->user)->get(route('week.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('agentEnabled', false));
    }

    // -------------------------------------------------------------------------
    // Recommendation
    // -------------------------------------------------------------------------

    public function test_a_recommendation_is_sent_with_its_site_context(): void
    {
        $recommendation = $this->recommendation();

        $this->sendRecommendation($recommendation, 'codex')
            ->assertRedirect('/week')
            ->assertSessionHas('success', 'Carte envoyée à Codex');

        $create = $this->toolArgs('create_item');
        $this->assertSame("up-agent-reco-{$recommendation->id}-codex-create", $create['request_id']);
        $this->assertSame('[alpha] Thin category pages', $create['title']);
        $this->assertSame(3, $create['priority']);
        $this->assertStringContainsString('Detail text', $create['body']);
        $this->assertStringContainsString('Seen on 12 pages', $create['body']);
        $this->assertStringContainsString(route('sites.show', $this->site), $create['body']);
        $this->assertSame('projet: alpha', $this->toolArgs('create_label', 0)['name']);
        $this->assertSame('orca: codex-mac', $this->toolArgs('create_label', 2)['name']);
    }

    public function test_a_second_click_on_a_recommendation_creates_no_second_card(): void
    {
        $recommendation = $this->recommendation();

        $this->sendRecommendation($recommendation);
        $sent = count($this->calls());
        $this->sendRecommendation($recommendation)->assertSessionHas('success', 'Carte déjà envoyée à Claude');

        $this->assertCount($sent, $this->calls());
    }

    public function test_a_recommendation_of_another_team_is_refused(): void
    {
        $this->sendRecommendation($this->recommendation(), 'claude', $this->otherTeamUser())->assertNotFound();

        $this->assertSame([], $this->tools());
    }

    public function test_a_tascinx_failure_on_a_recommendation_is_a_flash_error(): void
    {
        $this->failing = 'create_item';

        $this->sendRecommendation($this->recommendation())
            ->assertSessionHas('error', "Tascinx n'a pas répondu, la carte n'a pas été envoyée à Claude.");
    }
}
