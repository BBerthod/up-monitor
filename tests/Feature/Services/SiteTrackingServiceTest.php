<?php

namespace Tests\Feature\Services;

use App\Enums\SiteTrackingStatus;
use App\Models\Heartbeat;
use App\Models\Insight;
use App\Models\Monitor;
use App\Models\Site;
use App\Models\Team;
use App\Services\SiteTrackingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SiteTrackingServiceTest extends TestCase
{
    use RefreshDatabase;

    private function service(): SiteTrackingService
    {
        return app(SiteTrackingService::class);
    }

    private function monitorFor(Site $site, bool $active = true): Monitor
    {
        return Monitor::factory()->for($site->team)->create([
            'site_id' => $site->id,
            'is_active' => $active,
        ]);
    }

    public function test_a_new_site_is_tracked_by_default(): void
    {
        $site = Site::factory()->for(Team::factory())->create();

        $this->assertSame(SiteTrackingStatus::TRACKED, $site->fresh()->tracking_status);
        $this->assertNull($site->fresh()->tracking_changed_at);
    }

    public function test_leaving_tracked_pauses_active_monitors_and_acknowledges_open_insights(): void
    {
        $site = Site::factory()->for(Team::factory())->create();
        $active = $this->monitorFor($site);
        $alreadyPaused = $this->monitorFor($site, active: false);
        $otherSiteMonitor = $this->monitorFor(Site::factory()->for($site->team)->create());

        $open = Insight::factory()->create(['team_id' => $site->team_id, 'site_id' => $site->id, 'acknowledged_at' => null]);
        $elsewhere = Insight::factory()->create(['team_id' => $site->team_id, 'site_id' => Site::factory()->for($site->team)->create()->id, 'acknowledged_at' => null]);

        $this->service()->change($site, SiteTrackingStatus::PAUSED, 'client on hold');

        $site->refresh();
        $this->assertSame(SiteTrackingStatus::PAUSED, $site->tracking_status);
        $this->assertSame('client on hold', $site->tracking_reason);
        $this->assertNotNull($site->tracking_changed_at);

        $this->assertFalse($active->fresh()->is_active);
        $this->assertTrue($active->fresh()->paused_by_site_tracking);
        $this->assertFalse($alreadyPaused->fresh()->paused_by_site_tracking);
        $this->assertTrue($otherSiteMonitor->fresh()->is_active);
        $this->assertFalse($otherSiteMonitor->fresh()->paused_by_site_tracking);

        $this->assertNotNull($open->fresh()->acknowledged_at);
        $this->assertNull($elsewhere->fresh()->acknowledged_at);
    }

    public function test_coming_back_to_tracked_resumes_only_the_monitors_it_paused(): void
    {
        $site = Site::factory()->for(Team::factory())->create();
        $paused = $this->monitorFor($site);
        $pausedByHand = $this->monitorFor($site, active: false);

        $this->service()->change($site, SiteTrackingStatus::PAUSED, 'on hold');
        $this->service()->change($site, SiteTrackingStatus::TRACKED, null);

        $this->assertSame(SiteTrackingStatus::TRACKED, $site->fresh()->tracking_status);
        $this->assertNull($site->fresh()->tracking_reason);
        $this->assertTrue($paused->fresh()->is_active);
        $this->assertFalse($paused->fresh()->paused_by_site_tracking);
        $this->assertFalse($pausedByHand->fresh()->is_active);
    }

    public function test_moving_from_paused_to_dropped_keeps_monitors_paused_and_back_to_tracked_resumes_them(): void
    {
        $site = Site::factory()->for(Team::factory())->create();
        $monitor = $this->monitorFor($site);

        $this->service()->change($site, SiteTrackingStatus::PAUSED, null);
        $this->service()->change($site, SiteTrackingStatus::DROPPED, 'contract ended');

        $this->assertFalse($monitor->fresh()->is_active);
        $this->assertTrue($monitor->fresh()->paused_by_site_tracking);

        $this->service()->change($site, SiteTrackingStatus::TRACKED, null);

        $this->assertTrue($monitor->fresh()->is_active);
    }

    public function test_leaving_tracked_pauses_active_heartbeats_and_marks_them(): void
    {
        $site = Site::factory()->for(Team::factory())->create();
        $active = Heartbeat::factory()->create(['team_id' => $site->team_id, 'site_id' => $site->id]);
        $alreadyOff = Heartbeat::factory()->create(['team_id' => $site->team_id, 'site_id' => $site->id, 'is_active' => false]);
        $otherSite = Heartbeat::factory()->create([
            'team_id' => $site->team_id,
            'site_id' => Site::factory()->for($site->team)->create()->id,
        ]);

        $this->service()->change($site, SiteTrackingStatus::PAUSED, 'on hold');

        $this->assertFalse($active->fresh()->is_active);
        $this->assertTrue($active->fresh()->paused_by_site_tracking);
        $this->assertFalse($alreadyOff->fresh()->paused_by_site_tracking);
        $this->assertTrue($otherSite->fresh()->is_active);
        $this->assertFalse($otherSite->fresh()->paused_by_site_tracking);
    }

    public function test_coming_back_to_tracked_resumes_only_the_heartbeats_it_paused(): void
    {
        $site = Site::factory()->for(Team::factory())->create();
        $paused = Heartbeat::factory()->create(['team_id' => $site->team_id, 'site_id' => $site->id]);
        $offByHand = Heartbeat::factory()->create(['team_id' => $site->team_id, 'site_id' => $site->id, 'is_active' => false]);

        $this->service()->change($site, SiteTrackingStatus::PAUSED, 'on hold');
        $this->service()->change($site, SiteTrackingStatus::TRACKED, null);

        $this->assertTrue($paused->fresh()->is_active);
        $this->assertFalse($paused->fresh()->paused_by_site_tracking);
        $this->assertFalse($offByHand->fresh()->is_active);
    }

    public function test_coming_back_to_tracked_clears_the_reason_even_when_one_is_sent(): void
    {
        $site = Site::factory()->for(Team::factory())->create();

        $this->service()->change($site, SiteTrackingStatus::DROPPED, 'contract ended');
        $this->service()->change($site, SiteTrackingStatus::TRACKED, 'contract ended');

        $this->assertNull($site->fresh()->tracking_reason);
    }

    public function test_an_unchanged_status_does_nothing(): void
    {
        $site = Site::factory()->for(Team::factory())->create();
        $monitor = $this->monitorFor($site);

        $this->service()->change($site, SiteTrackingStatus::TRACKED, 'ignored');

        $site->refresh();
        $this->assertNull($site->tracking_reason);
        $this->assertNull($site->tracking_changed_at);
        $this->assertTrue($monitor->fresh()->is_active);
    }

    public function test_scope_active_excludes_paused_and_dropped_sites(): void
    {
        $team = Team::factory()->create();
        $tracked = Site::factory()->for($team)->create();
        Site::factory()->for($team)->create(['tracking_status' => SiteTrackingStatus::PAUSED]);
        Site::factory()->for($team)->create(['tracking_status' => SiteTrackingStatus::DROPPED]);
        Site::factory()->for($team)->create(['is_active' => false]);

        $this->assertSame([$tracked->id], Site::withoutGlobalScopes()->active()->pluck('id')->all());
        $this->assertCount(2, Site::withoutGlobalScopes()->tracked()->get());
        $this->assertCount(4, Site::withoutGlobalScopes()->get());
    }
}
