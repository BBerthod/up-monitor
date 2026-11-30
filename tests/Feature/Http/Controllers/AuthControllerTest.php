<?php

namespace Tests\Feature\Http\Controllers;

use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class AuthControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_page_renders(): void
    {
        $response = $this->get(route('login'));

        $response->assertStatus(200);
    }

    public function test_users_can_login_with_valid_credentials(): void
    {
        $team = Team::factory()->create();
        $user = User::factory()->create([
            'email' => 'test@example.com',
            'password' => Hash::make('password'),
            'team_id' => $team->id,
        ]);

        $response = $this->post('/login', [
            'email' => 'test@example.com',
            'password' => 'password',
        ]);

        $response->assertRedirect();
        $this->assertAuthenticatedAs($user);
    }

    public function test_users_cannot_login_with_invalid_credentials(): void
    {
        $team = Team::factory()->create();
        User::factory()->create([
            'email' => 'test@example.com',
            'password' => Hash::make('password'),
            'team_id' => $team->id,
        ]);

        $response = $this->post('/login', [
            'email' => 'test@example.com',
            'password' => 'wrong-password',
        ]);

        $response->assertSessionHasErrors();
        $this->assertGuest();
    }

    public function test_login_redirects_to_intended_url_with_forwarded_https_scheme(): void
    {
        $team = Team::factory()->create();
        User::factory()->create([
            'email' => 'test@example.com',
            'password' => Hash::make('password'),
            'team_id' => $team->id,
        ]);

        $this->withHeader('X-Forwarded-Proto', 'https');

        $this->get('/dashboard')->assertRedirect();

        $response = $this->post('/login', [
            'email' => 'test@example.com',
            'password' => 'password',
        ]);

        $location = $response->headers->get('Location');
        $this->assertStringStartsWith('https://', $location);
        $this->assertStringEndsWith('/dashboard', $location);
    }

    public function test_failed_login_redirects_back_with_forwarded_https_scheme(): void
    {
        $team = Team::factory()->create();
        User::factory()->create([
            'email' => 'test@example.com',
            'password' => Hash::make('password'),
            'team_id' => $team->id,
        ]);

        $this->withoutVite();
        $this->withHeader('X-Forwarded-Proto', 'https');

        $this->get('/login')->assertOk();

        $response = $this->post('/login', [
            'email' => 'test@example.com',
            'password' => 'wrong-password',
        ]);

        $response->assertSessionHasErrors();
        $this->assertStringStartsWith('https://', $response->headers->get('Location'));
    }

    public function test_forwarded_host_and_port_are_ignored_from_proxies(): void
    {
        Route::get('/_test/proxy-headers', fn (Request $request) => [
            'ip' => $request->ip(),
            'secure' => $request->secure(),
            'url' => url('/somewhere'),
        ]);

        $response = $this->withHeaders([
            'X-Forwarded-Proto' => 'https',
            'X-Forwarded-For' => '203.0.113.9',
            'X-Forwarded-Host' => 'attacker.example.com',
            'X-Forwarded-Port' => '8443',
        ])->get('/_test/proxy-headers');

        $response->assertOk();
        $this->assertSame('203.0.113.9', $response->json('ip'));
        $this->assertTrue($response->json('secure'));
        $this->assertStringStartsWith('https://', $response->json('url'));
        $this->assertStringNotContainsString('attacker.example.com', $response->json('url'));
        $this->assertStringNotContainsString('8443', $response->json('url'));
    }

    public function test_register_route_is_removed(): void
    {
        $response = $this->get('/register');

        $response->assertNotFound();
    }

    public function test_authenticated_users_can_logout(): void
    {
        $team = Team::factory()->create();
        $user = User::factory()->create(['team_id' => $team->id]);

        $response = $this->actingAs($user)->post(route('logout'));

        $response->assertRedirect();
        $this->assertGuest();
    }
}
