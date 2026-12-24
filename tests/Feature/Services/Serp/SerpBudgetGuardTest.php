<?php

namespace Tests\Feature\Services\Serp;

use App\Models\SerpTask;
use App\Models\Site;
use App\Models\Team;
use App\Models\TrackedKeyword;
use App\Services\Serp\SerpBudgetGuard;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class SerpBudgetGuardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-14 12:00:00', 'UTC'));
        $this->freezeSecond();
    }

    public function test_defaults_below_budget_and_logs_the_decision(): void
    {
        TrackedKeyword::factory()->create(['tier' => 'daily']);
        Log::spy();
        Log::shouldReceive('channel')->with('serp')->andReturnSelf();
        $decision = app(SerpBudgetGuard::class)->decide();
        $this->assertSame(['daily' => 1, 'weekly' => 7, 'monthly' => 30], $decision->intervals);
        $this->assertSame(['daily', 'weekly', 'monthly'], $decision->allowedTiers);
        $this->assertFalse($decision->blocked);
        $this->assertSame(0.0, $decision->spentUsd);
        $this->assertEqualsWithDelta(0.0297, $decision->projectedUsd, 0.000001);
        Log::shouldHaveReceived('info')->once()->with('SERP budget decision', [
            'intervals' => $decision->intervals, 'budget_usd' => 7.0, 'spent_usd' => $decision->spentUsd,
            'projected_usd' => $decision->projectedUsd, 'allowed_tiers' => $decision->allowedTiers, 'blocked' => false,
        ]);
    }

    public function test_stretches_only_monthly_and_stops_at_the_first_fitting_step(): void
    {
        $site = Site::factory()->create();
        foreach (['weekly', 'monthly'] as $tier) {
            $keyword = TrackedKeyword::factory()->for($site)->create(['tier' => $tier]);
            SerpTask::factory()->create(['tracked_keyword_id' => $keyword->id, 'cost_usd' => 1, 'posted_at' => now()->subDay()]);
        }

        config(['monitoring.keyword_serp.budget_monthly_usd' => 4.8]);
        $decision = app(SerpBudgetGuard::class)->decide();
        $this->assertSame(['daily' => 1, 'weekly' => 7, 'monthly' => 45], $decision->intervals);
        $this->assertEqualsWithDelta(4.7238095238, $decision->projectedUsd, 0.000001);
        $this->assertLessThanOrEqual(4.8, $decision->projectedUsd);

        config(['monitoring.keyword_serp.budget_monthly_usd' => 4.7]);
        $decision = app(SerpBudgetGuard::class)->decide();
        $this->assertSame(['daily' => 1, 'weekly' => 7, 'monthly' => 60], $decision->intervals);
        $this->assertEqualsWithDelta(4.6321428571, $decision->projectedUsd, 0.000001);
        $this->assertLessThanOrEqual(4.7, $decision->projectedUsd);
    }

    public function test_also_stretches_weekly_when_monthly_alone_cannot_fit_the_budget(): void
    {
        $site = Site::factory()->create();
        foreach (['weekly', 'monthly'] as $tier) {
            $keyword = TrackedKeyword::factory()->for($site)->create(['tier' => $tier]);
            SerpTask::factory()->create(['tracked_keyword_id' => $keyword->id, 'cost_usd' => 1, 'posted_at' => now()->subDay()]);
        }

        config(['monitoring.keyword_serp.budget_monthly_usd' => 4.2]);
        $decision = app(SerpBudgetGuard::class)->decide();
        $this->assertSame(['daily' => 1, 'weekly' => 10, 'monthly' => 60], $decision->intervals);
        $this->assertEqualsWithDelta(3.925, $decision->projectedUsd, 0.000001);
        $this->assertLessThanOrEqual(4.2, $decision->projectedUsd);

        config(['monitoring.keyword_serp.budget_monthly_usd' => 3]);
        $decision = app(SerpBudgetGuard::class)->decide();
        $this->assertSame(['daily' => 1, 'weekly' => 14, 'monthly' => 60], $decision->intervals);
        $this->assertEqualsWithDelta(3.4535714286, $decision->projectedUsd, 0.000001);
        $this->assertGreaterThan(3.0, $decision->projectedUsd);
        $this->assertFalse($decision->blocked);
    }

    public function test_spending_at_budget_only_allows_daily_and_110_percent_blocks_everything(): void
    {
        $keyword = TrackedKeyword::factory()->create(['tier' => 'weekly']);
        $task = SerpTask::factory()->create(['tracked_keyword_id' => $keyword->id, 'cost_usd' => 7]);
        $decision = app(SerpBudgetGuard::class)->decide();
        $this->assertSame(['daily'], $decision->allowedTiers);
        $this->assertSame(7.0, $decision->spentUsd);
        $this->assertSame(7.0, $decision->projectedUsd);
        $this->assertSame(7.0, $decision->budgetUsd);
        $this->assertFalse($decision->blocked);

        $task->update(['cost_usd' => 7.7]);
        $decision = app(SerpBudgetGuard::class)->decide();
        $this->assertTrue($decision->blocked);
        $this->assertSame([], $decision->allowedTiers);
        $this->assertSame(7.7, $decision->projectedUsd);
    }

    public function test_default_monthly_budget_is_seven_dollars(): void
    {
        $this->assertSame(7.0, config('monitoring.keyword_serp.budget_monthly_usd'));
        $this->assertSame(7.0, app(SerpBudgetGuard::class)->decide(log: false)->budgetUsd);
    }

    public function test_missing_budget_configuration_falls_back_to_seven_dollars(): void
    {
        $settings = config('monitoring.keyword_serp');
        unset($settings['budget_monthly_usd']);
        config(['monitoring.keyword_serp' => $settings]);
        $this->assertSame(7.0, app(SerpBudgetGuard::class)->decide(log: false)->budgetUsd);
    }

    public function test_budget_and_spending_are_decided_per_team(): void
    {
        [$exhausted, $healthy] = Team::factory()->count(2)->create()->all();
        $spent = TrackedKeyword::factory()->for(Site::factory()->for($exhausted))->create(['tier' => 'weekly']);
        SerpTask::factory()->create(['tracked_keyword_id' => $spent->id, 'cost_usd' => 8]);
        $light = TrackedKeyword::factory()->for(Site::factory()->for($healthy))->create(['tier' => 'weekly']);
        SerpTask::factory()->create(['tracked_keyword_id' => $light->id, 'cost_usd' => 1]);
        $guard = app(SerpBudgetGuard::class);

        $decision = $guard->decide($exhausted->id);
        $this->assertTrue($decision->blocked);
        $this->assertSame(8.0, $decision->spentUsd);

        $decision = $guard->decide($healthy->id);
        $this->assertFalse($decision->blocked);
        $this->assertSame(['daily', 'weekly', 'monthly'], $decision->allowedTiers);
        $this->assertSame(1.0, $decision->spentUsd);
        // Only the healthy team's weekly keyword is projected, at its own average cost.
        $this->assertEqualsWithDelta(1 + (16.5 / 7) * 1, $decision->projectedUsd, 0.000001);
        $this->assertEqualsWithDelta(1.0, $decision->unitCostsUsd['weekly'], 0.000001);
    }

    public function test_keywords_of_inactive_sites_are_not_projected(): void
    {
        TrackedKeyword::factory()->for(Site::factory()->state(['is_active' => false]))->create(['tier' => 'daily']);
        $this->assertSame(0.0, app(SerpBudgetGuard::class)->decide()->projectedUsd);
    }

    public function test_deleting_a_site_keeps_its_month_spending(): void
    {
        $site = Site::factory()->create();
        $keyword = TrackedKeyword::factory()->for($site)->create();
        $task = SerpTask::factory()->create(['tracked_keyword_id' => $keyword->id, 'cost_usd' => 1.5]);
        $this->assertSame(1.5, app(SerpBudgetGuard::class)->decide($site->team_id)->spentUsd);

        $site->delete();
        $this->assertSame(1.5, app(SerpBudgetGuard::class)->decide($site->team_id)->spentUsd);
        $this->assertSame(['tracked_keyword_id' => null, 'site_id' => null, 'team_id' => $site->team_id],
            $task->fresh()->only('tracked_keyword_id', 'site_id', 'team_id'));
    }

    public function test_decision_can_be_read_without_logging(): void
    {
        Log::spy();
        Log::shouldReceive('channel')->with('serp')->andReturnSelf();
        app(SerpBudgetGuard::class)->decide(log: false);
        Log::shouldNotHaveReceived('info');
    }

    public function test_uses_average_cost_for_current_tier_over_the_last_30_days(): void
    {
        config(['monitoring.keyword_serp.budget_monthly_usd' => 1000]);
        $daily = TrackedKeyword::factory()->create(['tier' => 'daily']);
        foreach ([1, 3] as $cost) {
            SerpTask::factory()->create(['tracked_keyword_id' => $daily->id, 'cost_usd' => $cost, 'posted_at' => now()->subDay()]);
        }
        SerpTask::factory()->create(['tracked_keyword_id' => $daily->id, 'cost_usd' => 900, 'posted_at' => now()->subDays(31)]);
        $weekly = TrackedKeyword::factory()->create(['tier' => 'weekly']);
        SerpTask::factory()->create(['tracked_keyword_id' => $weekly->id, 'cost_usd' => 7, 'posted_at' => now()->subDay()]);
        $decision = app(SerpBudgetGuard::class)->decide();
        $this->assertSame(11.0, $decision->spentUsd);
        $this->assertEqualsWithDelta(60.5, $decision->projectedUsd, 0.000001);
    }

    public function test_fallback_counts_adaptive_pages_and_ignores_inactive_and_paused_keywords(): void
    {
        $site = Site::factory()->create();
        TrackedKeyword::factory()->for($site)->create(['tier' => 'monthly', 'last_position' => 7]);
        TrackedKeyword::factory()->for($site)->create(['tier' => 'monthly', 'last_position' => 8]);
        TrackedKeyword::factory()->for($site)->create(['tier' => 'monthly', 'last_position' => null]);
        TrackedKeyword::factory()->for($site)->create(['tier' => 'daily', 'active' => false]);
        TrackedKeyword::factory()->for($site)->create(['tier' => 'paused']);
        $this->assertEqualsWithDelta(0.00264, app(SerpBudgetGuard::class)->decide()->projectedUsd, 0.000001);
    }

    public function test_historical_unverified_prices_cannot_underestimate_the_new_fixed_verification_fee(): void
    {
        $keyword = TrackedKeyword::factory()->create(['tier' => 'weekly', 'last_position' => null]);
        $task = SerpTask::factory()->for($keyword)->create(['depth' => 20, 'cost_usd' => 0.0012]);
        $decision = app(SerpBudgetGuard::class)->decide();
        $this->assertEqualsWithDelta(0.0018, $decision->unitCostsUsd['weekly'], 0.00000001);
        $task->update(['cost_usd' => 0.0018]);
        $this->assertEqualsWithDelta(0.0018, app(SerpBudgetGuard::class)->decide()->unitCostsUsd['weekly'], 0.00000001);
        $this->assertSame(0.0018, app(SerpBudgetGuard::class)->decide()->spentUsd);
    }

    public function test_utc_month_boundary_amortizes_even_due_checks_and_includes_spending(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-31 23:59:59', 'UTC'));
        $this->freezeSecond();
        $keyword = TrackedKeyword::factory()->create(['tier' => 'monthly', 'next_check_at' => now()]);
        SerpTask::factory()->create(['tracked_keyword_id' => $keyword->id, 'cost_usd' => 0.25, 'posted_at' => now()]);
        SerpTask::factory()->create(['tracked_keyword_id' => $keyword->id, 'cost_usd' => 99, 'posted_at' => now()->startOfMonth()->subSecond()]);
        $decision = app(SerpBudgetGuard::class)->decide();
        $this->assertSame(0.25, $decision->spentUsd);
        $this->assertEqualsWithDelta(0.25000009645, $decision->projectedUsd, 0.000000001);
    }
}
