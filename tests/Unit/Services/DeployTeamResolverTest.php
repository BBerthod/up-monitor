<?php

namespace Tests\Unit\Services;

use App\Models\Site;
use App\Models\Team;
use App\Services\DeployTeamResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DeployTeamResolverTest extends TestCase
{
    use RefreshDatabase;

    private function resolve(string $applicationId, ?string $applicationName = null): ?int
    {
        return app(DeployTeamResolver::class)->resolve($applicationId, $applicationName);
    }

    public function test_no_team_resolves_to_null(): void
    {
        $this->assertNull($this->resolve('app-example'));
    }

    public function test_single_team_instance_owns_every_application(): void
    {
        $team = Team::factory()->create();

        $this->assertSame($team->id, $this->resolve('app-example', 'Example'));
    }

    public function test_only_team_with_a_site_for_the_dokploy_app_owns_it(): void
    {
        $owner = Team::factory()->create();
        Team::factory()->create();
        Site::factory()->for($owner)->create(['dokploy_app_id' => 'app-example']);

        $this->assertSame($owner->id, $this->resolve('app-example'));
    }

    public function test_alias_matching_the_application_id_or_name_resolves_the_team(): void
    {
        $owner = Team::factory()->create();
        Team::factory()->create();
        Site::factory()->for($owner)->create(['alias' => 'example-alias']);

        $this->assertSame($owner->id, $this->resolve('example-alias'));
        $this->assertSame($owner->id, $this->resolve('app-example', 'example-alias'));
    }

    public function test_several_sites_of_the_same_team_still_resolve_it(): void
    {
        $owner = Team::factory()->create();
        Team::factory()->create();
        Site::factory()->for($owner)->create(['dokploy_app_id' => 'app-example']);
        Site::factory()->for($owner)->create(['alias' => 'app-example']);

        $this->assertSame($owner->id, $this->resolve('app-example'));
    }

    public function test_dokploy_app_id_takes_priority_over_another_teams_matching_alias(): void
    {
        $owner = Team::factory()->create();
        $other = Team::factory()->create();
        Site::factory()->for($owner)->create([
            'dokploy_app_id' => 'app-example', 'alias' => 'example.com',
            'primary_domain' => 'example.com', 'domains' => ['example.com'],
        ]);
        Site::factory()->for($other)->create([
            'alias' => 'app-example',
            'primary_domain' => 'example.com', 'domains' => ['example.com'],
        ]);

        $this->assertSame($owner->id, $this->resolve('app-example'));
    }

    public function test_two_teams_with_the_same_dokploy_app_id_resolve_to_null(): void
    {
        $first = Team::factory()->create();
        $second = Team::factory()->create();
        Site::factory()->for($first)->create([
            'dokploy_app_id' => 'app-example', 'alias' => 'app-example',
            'primary_domain' => 'example.com', 'domains' => ['example.com'],
        ]);
        Site::factory()->for($second)->create([
            'dokploy_app_id' => 'app-example', 'alias' => 'example.com',
            'primary_domain' => 'example.com', 'domains' => ['example.com'],
        ]);

        $this->assertNull($this->resolve('app-example'));
    }

    public function test_two_teams_with_the_same_alias_and_no_dokploy_app_id_resolve_to_null(): void
    {
        $first = Team::factory()->create();
        $second = Team::factory()->create();
        Site::factory()->for($first)->create([
            'dokploy_app_id' => null, 'alias' => 'app-example',
            'primary_domain' => 'example.com', 'domains' => ['example.com'],
        ]);
        Site::factory()->for($second)->create([
            'dokploy_app_id' => null, 'alias' => 'app-example',
            'primary_domain' => 'example.com', 'domains' => ['example.com'],
        ]);

        $this->assertNull($this->resolve('app-example'));
    }

    public function test_application_name_matching_another_teams_alias_does_not_override_dokploy_app_id(): void
    {
        $owner = Team::factory()->create();
        $other = Team::factory()->create();
        Site::factory()->for($owner)->create([
            'dokploy_app_id' => 'app-example', 'alias' => 'app-example',
            'primary_domain' => 'example.com', 'domains' => ['example.com'],
        ]);
        Site::factory()->for($other)->create([
            'alias' => 'example.com',
            'primary_domain' => 'example.com', 'domains' => ['example.com'],
        ]);

        $this->assertSame($owner->id, $this->resolve('app-example', 'example.com'));
    }

    public function test_no_matching_site_among_several_teams_resolves_to_null(): void
    {
        Team::factory()->count(2)->create();
        Site::factory()->create(['dokploy_app_id' => 'app-other']);

        $this->assertNull($this->resolve('app-example', 'Example'));
    }
}
