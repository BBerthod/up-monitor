<?php

namespace Tests\Feature\Http\Controllers\Api;

use App\Models\DataForSeoSpend;
use App\Models\SerpTask;
use App\Models\Site;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DataForSeoSpendApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_lists_the_month_ledger_with_research_and_tracking_totals(): void
    {
        $this->travelTo('2026-12-08 10:00:00');
        config(['monitoring.dataforseo.research_budget_monthly_usd' => 3.0, 'monitoring.keyword_serp.budget_monthly_usd' => 7.0]);
        $team = Team::factory()->create();
        $site = Site::factory()->for($team)->create();
        $user = User::factory()->create(['team_id' => $team->id]);
        $row = ['team_id' => $team->id, 'site_id' => $site->id, 'tasks' => 1];
        DataForSeoSpend::create($row + ['endpoint' => 'labs/ranked_keywords', 'row_count' => 500, 'cost_usd' => 0.072, 'spent_at' => '2026-12-02 05:30:00']);
        DataForSeoSpend::create($row + ['endpoint' => 'labs/competitors_domain', 'row_count' => 50, 'cost_usd' => 0.018, 'estimated' => true, 'spent_at' => '2026-12-02 05:31:00']);
        DataForSeoSpend::create($row + ['endpoint' => 'labs/ranked_keywords', 'row_count' => 500, 'cost_usd' => 0.072, 'spent_at' => '2026-11-02 05:30:00']);
        DataForSeoSpend::create(['team_id' => Team::factory()->create()->id, 'endpoint' => 'labs/ranked_keywords', 'tasks' => 1, 'row_count' => 1, 'cost_usd' => 1, 'spent_at' => '2026-12-03 00:00:00']);
        SerpTask::factory()->create(['site_id' => $site->id, 'team_id' => $team->id, 'cost_usd' => 0.5, 'posted_at' => '2026-12-05 04:30:00']);
        Sanctum::actingAs($user, ['seo:read']);

        $this->getJson('/api/dataforseo/spend')->assertOk()
            ->assertJsonPath('summary.month', '2026-12')
            ->assertJsonPath('summary.research.spent_usd', '0.090000')
            ->assertJsonPath('summary.research.remaining_usd', '2.910000')
            ->assertJsonPath('summary.research.by_endpoint.0.endpoint', 'labs/competitors_domain')
            ->assertJsonPath('summary.research.by_endpoint.1.rows', 500)
            ->assertJsonPath('summary.serp_tracking.spent_usd', '0.500000')
            ->assertJsonPath('summary.total_spent_usd', '0.590000')
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.endpoint', 'labs/competitors_domain')
            ->assertJsonPath('data.0.estimated', true)
            ->assertJsonPath('data.0.cost_usd', '0.018000');
        $this->getJson('/api/dataforseo/spend?month=2026-11')->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('summary.total_spent_usd', '0.072000');
        $this->getJson('/api/dataforseo/spend?month=2026-13')->assertUnprocessable();
        Sanctum::actingAs($user, ['monitors:read']);
        $this->getJson('/api/dataforseo/spend')->assertForbidden();
    }
}
