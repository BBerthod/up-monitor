<?php

namespace Tests\Feature\Http\Controllers;

use App\Enums\InsightSeverity;
use App\Models\Insight;
use App\Models\Site;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InboxFilterCountsTest extends TestCase
{
    use RefreshDatabase;

    private function userWithTeam(): User
    {
        $team = Team::factory()->create();

        return User::factory()->create(['team_id' => $team->id]);
    }

    public function test_filter_counts_reflect_full_open_set_even_when_filtered(): void
    {
        $user = $this->userWithTeam();
        $site = Site::factory()->create(['team_id' => $user->team_id]);
        Insight::factory()->create(['team_id' => $user->team_id, 'site_id' => $site->id, 'severity' => InsightSeverity::CRITICAL->value, 'acknowledged_at' => null, 'snoozed_until' => null]);
        Insight::factory()->create(['team_id' => $user->team_id, 'site_id' => $site->id, 'severity' => InsightSeverity::WARNING->value, 'acknowledged_at' => null, 'snoozed_until' => null]);

        $this->actingAs($user)
            ->get(route('inbox.index', ['severity' => 'critical']))
            ->assertOk()
            ->assertInertia(fn ($p) => $p
                // Filtered list has 1 item.
                ->where('items.total', 1)
                // Counts cover the FULL open set, not just the filtered list.
                ->where('severityCounts.critical', 1)
                ->where('severityCounts.warning', 1)
                ->where('siteOptions.0.count', 2)
            );
    }

    public function test_severity_counts_collapse_info_and_opportunity(): void
    {
        $user = $this->userWithTeam();
        Insight::factory()->create(['team_id' => $user->team_id, 'severity' => InsightSeverity::CRITICAL->value, 'acknowledged_at' => null, 'snoozed_until' => null]);
        Insight::factory()->create(['team_id' => $user->team_id, 'severity' => InsightSeverity::WARNING->value, 'acknowledged_at' => null, 'snoozed_until' => null]);
        Insight::factory()->create(['team_id' => $user->team_id, 'severity' => InsightSeverity::INFO->value, 'acknowledged_at' => null, 'snoozed_until' => null]);
        Insight::factory()->create(['team_id' => $user->team_id, 'severity' => InsightSeverity::OPPORTUNITY->value, 'acknowledged_at' => null, 'snoozed_until' => null]);

        $this->actingAs($user)
            ->get(route('inbox.index'))
            ->assertOk()
            ->assertInertia(fn ($p) => $p
                ->where('severityCounts.critical', 1)
                ->where('severityCounts.warning', 1)
                // INFO + OPPORTUNITY both collapse into the 'info' bucket.
                ->where('severityCounts.info', 2)
            );
    }
}
