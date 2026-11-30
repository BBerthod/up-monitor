<?php

namespace Tests\Feature\Console;

use App\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ImportServersCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_fails_when_dokploy_base_url_is_not_configured(): void
    {
        Http::fake();
        $team = Team::factory()->create();

        config([
            'services.dokploy.api_token' => 'test-token',
            'services.dokploy.base_url' => null,
        ]);

        $this->artisan('servers:import', ['--team' => $team->id])
            ->expectsOutputToContain('services.dokploy.base_url')
            ->assertFailed();

        Http::assertNothingSent();
    }
}
