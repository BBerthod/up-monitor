<?php

namespace Tests\Feature\Http\Controllers;

use App\Models\Site;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SiteReportSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(PreventRequestForgery::class);
    }

    private function createAuthenticatedUser(): User
    {
        $team = Team::factory()->create();
        $user = User::factory()->create([
            'team_id' => $team->id,
            'role' => 'member',
        ]);
        $this->actingAs($user);

        return $user;
    }

    public function test_update_accepts_a_valid_frequency_and_recipients(): void
    {
        $user = $this->createAuthenticatedUser();
        $site = Site::factory()->create(['team_id' => $user->team_id]);

        $response = $this->put(route('sites.update', $site->id), [
            'report_frequency' => 'weekly',
            'report_recipients' => ['owner@example.com', 'second@example.com'],
        ]);

        $response->assertRedirect(route('sites.index'));
        $site->refresh();
        $this->assertSame('weekly', $site->report_frequency->value);
        $this->assertSame(['owner@example.com', 'second@example.com'], $site->report_recipients);
    }

    public function test_update_rejects_an_invalid_frequency(): void
    {
        $user = $this->createAuthenticatedUser();
        $site = Site::factory()->create(['team_id' => $user->team_id]);

        $response = $this->put(route('sites.update', $site->id), [
            'report_frequency' => 'daily',
        ]);

        $response->assertSessionHasErrors('report_frequency');
    }

    public function test_update_rejects_a_null_frequency_because_the_column_is_not_nullable(): void
    {
        $user = $this->createAuthenticatedUser();
        $site = Site::factory()->create(['team_id' => $user->team_id]);

        $response = $this->put(route('sites.update', $site->id), [
            'report_frequency' => null,
        ]);

        $response->assertSessionHasErrors('report_frequency');
    }

    public function test_update_rejects_a_non_email_recipient(): void
    {
        $user = $this->createAuthenticatedUser();
        $site = Site::factory()->create(['team_id' => $user->team_id]);

        $response = $this->put(route('sites.update', $site->id), [
            'report_recipients' => ['not-an-email'],
        ]);

        $response->assertSessionHasErrors('report_recipients.0');
    }

    public function test_update_persists_the_domain_auto_renew_flag_checked_then_unchecked(): void
    {
        $user = $this->createAuthenticatedUser();
        $site = Site::factory()->create(['team_id' => $user->team_id]);
        $this->assertFalse($site->fresh()->domain_auto_renew);

        $this->put(route('sites.update', $site->id), ['domain_auto_renew' => true])
            ->assertRedirect(route('sites.index'));
        $this->assertTrue($site->fresh()->domain_auto_renew);

        $this->put(route('sites.update', $site->id), ['domain_auto_renew' => false])
            ->assertRedirect(route('sites.index'));
        $this->assertFalse($site->fresh()->domain_auto_renew);
    }

    public function test_store_persists_the_domain_auto_renew_flag(): void
    {
        $this->createAuthenticatedUser();

        $this->post(route('sites.store'), [
            'alias' => 'auto-renew-site',
            'primary_domain' => 'auto-renew.example.com',
            'domains' => ['auto-renew.example.com'],
            'type' => 'static',
            'domain_auto_renew' => true,
        ])->assertRedirect(route('sites.index'));

        $this->assertTrue(Site::where('alias', 'auto-renew-site')->firstOrFail()->domain_auto_renew);
    }

    public function test_update_rejects_a_non_boolean_domain_auto_renew(): void
    {
        $user = $this->createAuthenticatedUser();
        $site = Site::factory()->create(['team_id' => $user->team_id]);

        $this->put(route('sites.update', $site->id), ['domain_auto_renew' => 'maybe'])
            ->assertSessionHasErrors('domain_auto_renew');
    }

    public function test_update_persists_then_clears_the_seo_alert_overrides(): void
    {
        $user = $this->createAuthenticatedUser();
        $site = Site::factory()->create(['team_id' => $user->team_id]);
        $this->assertNull($site->fresh()->seo_alert_min_impressions);

        $this->put(route('sites.update', $site->id), ['seo_alert_min_impressions' => 20, 'seo_alert_min_users' => 0])
            ->assertRedirect(route('sites.index'));
        $this->assertSame(20, $site->fresh()->seo_alert_min_impressions);
        $this->assertSame(0, $site->fresh()->seo_alert_min_users);

        $this->put(route('sites.update', $site->id), ['seo_alert_min_impressions' => '', 'seo_alert_min_users' => null])
            ->assertRedirect(route('sites.index'));
        $this->assertNull($site->fresh()->seo_alert_min_impressions);
        $this->assertNull($site->fresh()->seo_alert_min_users);
    }

    public function test_store_persists_the_seo_alert_overrides(): void
    {
        $this->createAuthenticatedUser();

        $this->post(route('sites.store'), [
            'alias' => 'seo-floor-site',
            'primary_domain' => 'seo-floor.example.com',
            'domains' => ['seo-floor.example.com'],
            'type' => 'static',
            'seo_alert_min_impressions' => 30,
        ])->assertRedirect(route('sites.index'));

        $created = Site::where('alias', 'seo-floor-site')->firstOrFail();
        $this->assertSame(30, $created->seo_alert_min_impressions);
        $this->assertNull($created->seo_alert_min_users);
    }

    public function test_update_rejects_invalid_seo_alert_overrides(): void
    {
        $user = $this->createAuthenticatedUser();
        $site = Site::factory()->create(['team_id' => $user->team_id]);

        $this->put(route('sites.update', $site->id), ['seo_alert_min_impressions' => -1, 'seo_alert_min_users' => 1000001])
            ->assertSessionHasErrors(['seo_alert_min_impressions', 'seo_alert_min_users']);

        $this->put(route('sites.update', $site->id), ['seo_alert_min_impressions' => 'abc'])
            ->assertSessionHasErrors('seo_alert_min_impressions');
    }
}
