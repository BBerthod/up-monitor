<?php

namespace Tests\Feature\Http\Controllers;

use App\Enums\InsightSeverity;
use App\Enums\InsightType;
use App\Models\Insight;
use App\Models\Monitor;
use App\Models\Server;
use App\Models\Site;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Alert lists read by people: critical, then warning, then the rest.
 */
class AlertSeverityOrderTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create(['team_id' => Team::factory()->create()->id]);
    }

    public function test_inbox_lists_critical_before_higher_impact_warning(): void
    {
        $this->seedAlerts([]);

        $this->assertOrder(route('inbox.index'), 'items.data');
    }

    public function test_site_page_lists_critical_first(): void
    {
        $site = Site::factory()->create(['team_id' => $this->user->team_id, 'server_id' => null]);
        $this->seedAlerts(['site_id' => $site->id]);

        $this->assertOrder(route('sites.show', $site), 'insights');
    }

    public function test_server_page_lists_critical_first(): void
    {
        $server = Server::factory()->create(['team_id' => $this->user->team_id]);
        $this->seedAlerts(['server_id' => $server->id]);

        $this->assertOrder(route('servers.show', $server), 'insights');
    }

    public function test_monitor_page_lists_critical_first(): void
    {
        $monitor = Monitor::factory()->create(['team_id' => $this->user->team_id]);
        $this->seedAlerts(['monitor_id' => $monitor->id]);

        $this->assertOrder(route('monitors.show', $monitor), 'insights');
    }

    /** Impact runs against severity, so ordering by impact alone reverses the list. */
    private function seedAlerts(array $attributes): void
    {
        $alerts = [
            'opportunity' => [InsightSeverity::OPPORTUNITY, 90],
            'warning' => [InsightSeverity::WARNING, 80],
            'critical-low' => [InsightSeverity::CRITICAL, 10],
            'critical-high' => [InsightSeverity::CRITICAL, 20],
        ];

        foreach ($alerts as $title => [$severity, $impact]) {
            Insight::factory()->unacknowledged()->create($attributes + [
                'team_id' => $this->user->team_id,
                'type' => InsightType::CONTENT_DECAY->value,
                'severity' => $severity->value,
                'title' => $title,
                'impact_score' => $impact,
            ]);
        }
    }

    private function assertOrder(string $url, string $prop): void
    {
        $this->actingAs($this->user)->get($url)
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has($prop, 4)
                ->where("{$prop}.0.title", 'critical-high')
                ->where("{$prop}.1.title", 'critical-low')
                ->where("{$prop}.2.title", 'warning')
                ->where("{$prop}.3.title", 'opportunity')
            );
    }
}
