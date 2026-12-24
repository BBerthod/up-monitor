<?php

namespace Tests\Feature\Http\Controllers;

use App\Enums\InsightSeverity;
use App\Enums\InsightType;
use App\Http\Presenters\InsightTriagePresenter;
use App\Models\Insight;
use App\Models\Team;
use App\Models\User;
use App\Models\VikunjaTaskLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** The triage card's board button: Tascinx when enabled for the team, Vikunja otherwise. */
class InsightToBoardTest extends TestCase
{
    use RefreshDatabase;

    private const ITEM = '01990000-0000-7000-8000-0000000000a1';

    private Team $team;

    private User $user;

    private Insight $insight;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('tascinx.enabled', true);
        config()->set('tascinx.base_url', 'https://tascinx.example.com');
        config()->set('tascinx.service_key', 'test-service-key');
        config()->set('tascinx.board_id', '01990000-0000-7000-8000-0000000000b1');
        config()->set('vikunja.enabled', false);
        config()->set('services.dokploy.api_token', null);
        Cache::flush();

        $data = ['item_id' => self::ITEM];
        $message = ['jsonrpc' => '2.0', 'id' => 1, 'result' => ['content' => [['type' => 'text', 'text' => json_encode($data)]], 'structuredContent' => $data]];
        Http::fake(['tascinx.example.com/mcp' => Http::response(
            "event: message\ndata: ".json_encode($message)."\n\n",
            200,
            ['Content-Type' => 'text/event-stream'],
        )]);

        $this->team = Team::factory()->create();
        $this->user = User::factory()->create(['team_id' => $this->team->id]);
        // A WARNING, freshly seen: only a human click can put it on the board.
        $this->insight = Insight::factory()->create([
            'team_id' => $this->team->id,
            'type' => InsightType::CONTENT_DECAY->value,
            'severity' => InsightSeverity::WARNING->value,
            'acknowledged_at' => null,
            'snoozed_until' => null,
        ]);
    }

    private function send()
    {
        return $this->actingAs($this->user)
            ->from('/inbox')
            ->post(route('insights.vikunja', $this->insight));
    }

    private function creations(): int
    {
        return collect(Http::recorded())
            ->filter(fn (array $pair): bool => (json_decode($pair[0]->body(), true)['params']['name'] ?? null) === 'create_item')
            ->count();
    }

    public function test_the_first_click_creates_the_card_and_the_second_creates_nothing(): void
    {
        $this->send()->assertRedirect('/inbox')->assertSessionHas('status', 'Carte Tascinx envoyée.');

        $this->assertSame(self::ITEM, VikunjaTaskLink::withoutGlobalScopes()->firstOrFail()->tascinx_item_id);
        $this->assertSame(1, $this->creations());

        $this->send()->assertSessionHas('status', 'Carte Tascinx envoyée.');

        $this->assertSame(1, $this->creations(), 'a second click must not create a second card');
        $this->assertSame(1, VikunjaTaskLink::withoutGlobalScopes()->count());
    }

    public function test_a_refusal_names_tascinx(): void
    {
        Http::fake(['*' => Http::response(['error' => 'unauthorized'], 401)]);
        config()->set('tascinx.base_url', 'https://other.example.com');

        $this->send()->assertSessionHasErrors(['tascinx']);

        $this->assertNull(VikunjaTaskLink::withoutGlobalScopes()->firstOrFail()->tascinx_item_id);
    }

    public function test_a_team_that_switched_tascinx_off_falls_back_to_vikunja(): void
    {
        $this->team->update(['settings' => ['tascinx_enabled' => false]]);

        $this->send()->assertSessionHasErrors(['vikunja']);

        $this->assertSame(0, $this->creations());
    }

    public function test_the_triage_card_names_the_board_it_sends_to(): void
    {
        $card = InsightTriagePresenter::present($this->insight);
        $this->assertSame('Tascinx', $card['board_name']);
        $this->assertSame(route('insights.vikunja', $this->insight->id), $card['vikunja_url']);

        $this->team->update(['settings' => ['tascinx_enabled' => false, 'vikunja_enabled' => true]]);
        $this->assertSame('Vikunja', InsightTriagePresenter::present($this->insight)['board_name']);

        $this->team->update(['settings' => ['tascinx_enabled' => false]]);
        $card = InsightTriagePresenter::present($this->insight);
        $this->assertNull($card['board_name']);
        $this->assertNull($card['vikunja_url'], 'no board, no button');
    }
}
