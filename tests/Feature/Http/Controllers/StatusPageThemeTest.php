<?php

namespace Tests\Feature\Http\Controllers;

use App\Models\StatusPage;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StatusPageThemeTest extends TestCase
{
    use RefreshDatabase;

    private function payload(string $theme): array
    {
        return ['name' => 'Acme status', 'slug' => 'acme-status', 'is_active' => true, 'theme' => $theme];
    }

    public function test_auto_theme_follows_the_visitor_and_is_stored(): void
    {
        $team = Team::factory()->create();
        $user = User::factory()->create(['team_id' => $team->id]);

        $this->actingAs($user)->post(route('status-pages.store'), $this->payload('auto'))->assertSessionHasNoErrors();

        $this->assertSame('auto', StatusPage::query()->where('slug', 'acme-status')->value('theme'));

        $this->get('/status/acme-status')->assertOk()->assertInertia(fn ($p) => $p
            ->component('StatusPages/Public')
            ->where('statusPage.theme', 'auto')
        );
    }

    public function test_theme_color_meta_follows_the_effective_theme_in_both_directions(): void
    {
        $team = Team::factory()->create();
        StatusPage::factory()->create(['team_id' => $team->id, 'slug' => 'auto-page', 'theme' => 'auto', 'is_active' => true]);

        $html = $this->get('/status/auto-page')->assertOk()->getContent();

        $this->assertStringContainsString("theme === 'light' ? '#e9ece6' : '#07090a'", $html);
    }

    public function test_unknown_theme_is_rejected(): void
    {
        $team = Team::factory()->create();
        $user = User::factory()->create(['team_id' => $team->id]);

        $this->actingAs($user)->post(route('status-pages.store'), $this->payload('sepia'))->assertSessionHasErrors('theme');
    }
}
