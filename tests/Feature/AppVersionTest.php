<?php

namespace Tests\Feature;

use Inertia\Inertia;
use Tests\TestCase;

class AppVersionTest extends TestCase
{
    public function test_it_is_public_and_returns_the_inertia_asset_version(): void
    {
        $response = $this->getJson('/asset-version');

        $response->assertOk()
            ->assertExactJson(['version' => Inertia::getVersion()]);
    }

    public function test_it_is_never_cached(): void
    {
        $this->assertStringContainsString(
            'no-store',
            $this->getJson('/asset-version')->headers->get('Cache-Control')
        );
    }

    public function test_the_version_is_accepted_by_inertia_as_the_current_one(): void
    {
        $version = $this->getJson('/asset-version')->json('version');

        $this->get('/login', ['X-Inertia' => 'true', 'X-Inertia-Version' => $version])
            ->assertOk()
            ->assertJsonPath('version', $version);
    }
}
