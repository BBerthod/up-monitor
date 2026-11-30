<?php

namespace Tests\Feature\Database;

use App\Models\Site;
use App\Models\Team;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class DeployTeamScopeMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const PATH = 'database/migrations/2026_11_10_110000_add_team_id_to_deploy_events_and_smoke_test_configs.php';

    private function migration(): object
    {
        return require base_path(self::PATH);
    }

    private function insertEvent(string $applicationId, string $applicationName): int
    {
        return DB::table('deploy_events')->insertGetId([
            'application_id' => $applicationId,
            'application_name' => $applicationName,
            'deployed_at' => now(),
            'smoke_test_status' => 'passed',
        ]);
    }

    private function insertConfig(string $applicationId): int
    {
        return DB::table('smoke_test_configs')->insertGetId([
            'application_id' => $applicationId,
            'application_name' => 'Example',
            'tests' => json_encode([]),
            'is_active' => true,
        ]);
    }

    private function teamOf(string $table, int $id): ?int
    {
        $teamId = DB::table($table)->where('id', $id)->value('team_id');

        return $teamId === null ? null : (int) $teamId;
    }

    public function test_down_removes_team_id_and_restores_the_global_unique_application_id(): void
    {
        $this->migration()->down();

        $this->assertFalse(Schema::hasColumn('deploy_events', 'team_id'));
        $this->assertFalse(Schema::hasColumn('smoke_test_configs', 'team_id'));

        $this->insertConfig('app-example');
        $this->expectException(UniqueConstraintViolationException::class);
        $this->insertConfig('app-example');
    }

    public function test_up_allows_the_same_application_id_in_two_teams_but_not_twice_in_one(): void
    {
        $first = Team::factory()->create();
        $second = Team::factory()->create();
        $row = ['application_id' => 'app-example', 'application_name' => 'Example', 'tests' => json_encode([]), 'is_active' => true];

        DB::table('smoke_test_configs')->insert($row + ['team_id' => $first->id]);
        DB::table('smoke_test_configs')->insert($row + ['team_id' => $second->id]);
        $this->assertSame(2, DB::table('smoke_test_configs')->count());

        $this->expectException(UniqueConstraintViolationException::class);
        DB::table('smoke_test_configs')->insert($row + ['team_id' => $first->id]);
    }

    public function test_single_team_instance_owns_every_existing_row(): void
    {
        $team = Team::factory()->create();
        $migration = $this->migration();
        $migration->down();
        $event = $this->insertEvent('app-unknown', 'Unknown');
        $config = $this->insertConfig('app-unknown');

        $migration->up();

        $this->assertSame($team->id, $this->teamOf('deploy_events', $event));
        $this->assertSame($team->id, $this->teamOf('smoke_test_configs', $config));
    }

    public function test_multi_team_rows_go_to_the_only_matching_team_and_stay_null_otherwise(): void
    {
        $teamA = Team::factory()->create();
        $teamB = Team::factory()->create();
        Site::factory()->for($teamA)->create(['dokploy_app_id' => 'app-a', 'alias' => 'alias-a']);
        Site::factory()->for($teamB)->create(['alias' => 'alias-b']);
        Site::factory()->for($teamA)->create(['alias' => 'app-shared']);
        Site::factory()->for($teamB)->create(['dokploy_app_id' => 'app-shared']);

        $migration = $this->migration();
        $migration->down();
        $byDokployId = $this->insertEvent('app-a', 'Example A');
        $byName = $this->insertEvent('app-unknown', 'alias-b');
        $shared = $this->insertEvent('app-shared', 'Example');
        $nobody = $this->insertEvent('app-nobody', 'Nobody');
        $configByAlias = $this->insertConfig('alias-a');
        $configShared = $this->insertConfig('app-shared');
        $configNobody = $this->insertConfig('app-nobody');

        $migration->up();

        $this->assertSame($teamA->id, $this->teamOf('deploy_events', $byDokployId));
        $this->assertSame($teamB->id, $this->teamOf('deploy_events', $byName));
        $this->assertNull($this->teamOf('deploy_events', $shared));
        $this->assertNull($this->teamOf('deploy_events', $nobody));
        $this->assertSame($teamA->id, $this->teamOf('smoke_test_configs', $configByAlias));
        $this->assertNull($this->teamOf('smoke_test_configs', $configShared));
        $this->assertNull($this->teamOf('smoke_test_configs', $configNobody));
    }
}
