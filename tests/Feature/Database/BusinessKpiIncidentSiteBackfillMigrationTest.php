<?php

namespace Tests\Feature\Database;

use App\Models\Monitor;
use App\Models\Site;
use App\Models\Team;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class BusinessKpiIncidentSiteBackfillMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const PATH = 'database/migrations/2026_11_11_100100_backfill_site_and_team_on_business_kpi_incidents.php';

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function migration(): object
    {
        return require base_path(self::PATH);
    }

    private function insertIncident(string $site, ?\DateTimeInterface $detectedAt = null, ?int $id = null): int
    {
        $row = [
            'site' => $site,
            'source' => 'gsc',
            'metric' => 'clicks_28d',
            'severity' => 'major',
            'baseline_value' => 100,
            'current_value' => 50,
            'delta_pct' => -50,
            'detected_at' => $detectedAt ?? now(),
        ];

        if ($id !== null) {
            DB::table('business_kpi_incidents')->insert($row + ['id' => $id]);

            return $id;
        }

        return DB::table('business_kpi_incidents')->insertGetId($row);
    }

    /**
     * @return array{0: ?int, 1: ?int} [site_id, team_id]
     */
    private function ownerOf(int $id): array
    {
        $row = DB::table('business_kpi_incidents')->where('id', $id)->first(['site_id', 'team_id']);

        return [
            $row->site_id === null ? null : (int) $row->site_id,
            $row->team_id === null ? null : (int) $row->team_id,
        ];
    }

    public function test_unique_host_is_attached_ambiguous_host_stays_null_and_a_sole_monitoring_team_is_kept(): void
    {
        $owner = Site::factory()->for(Team::factory())->create(['primary_domain' => 'example.com', 'domains' => ['example.com']]);
        Site::factory()->for(Team::factory())->create(['primary_domain' => 'shared.example.com', 'domains' => ['shared.example.com']]);
        Site::factory()->for(Team::factory())->create(['primary_domain' => 'shared.example.com', 'domains' => ['shared.example.com']]);
        $soleTeam = Team::factory()->create();
        Monitor::factory()->for($soleTeam)->create(['url' => 'https://www.orphan.example.com/pricing']);
        Monitor::factory()->for(Team::factory())->create(['url' => 'https://contested.example.com']);
        Monitor::factory()->for(Team::factory())->create(['url' => 'https://contested.example.com/status']);

        $unique = $this->insertIncident('example.com');
        $shared = $this->insertIncident('shared.example.com');
        $orphan = $this->insertIncident('orphan.example.com');
        $contested = $this->insertIncident('contested.example.com');

        Log::spy();
        $this->migration()->up();

        $this->assertSame([$owner->id, $owner->team_id], $this->ownerOf($unique));
        $this->assertSame([null, null], $this->ownerOf($shared));
        $this->assertSame([null, $soleTeam->id], $this->ownerOf($orphan));
        $this->assertSame([null, null], $this->ownerOf($contested));

        // Nothing resolved, nothing deleted.
        $this->assertSame(4, DB::table('business_kpi_incidents')->whereNull('resolved_at')->count());

        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => $context['attached'] === 1
            && $context['attached_by_team'] === [$owner->team_id => 1]
            && $context['team_only'] === 1
            && $context['left_null'] === 2
            && $context['left_without_site_ambiguous'] === 1
            && $context['ambiguous_keys'] === ['shared.example.com']
            && $context['unattributed_keys'] === ['contested.example.com', 'shared.example.com']);
    }

    public function test_a_monitor_attached_to_a_site_does_not_give_its_team(): void
    {
        $team = Team::factory()->create();
        $site = Site::factory()->for($team)->create(['primary_domain' => 'example.net', 'domains' => ['example.net']]);
        Monitor::factory()->for($team)->create(['site_id' => $site->id, 'url' => 'https://elsewhere.example.com']);

        $row = $this->insertIncident('elsewhere.example.com');

        $this->migration()->up();

        $this->assertSame([null, null], $this->ownerOf($row));
    }

    public function test_with_several_teams_an_incident_older_than_its_site_stays_without_a_site(): void
    {
        Carbon::setTestNow('2026-09-01 12:00:00');
        Site::factory()->for(Team::factory())->create(['primary_domain' => 'example.org', 'domains' => ['example.org']]);
        $siteB = Site::factory()->for(Team::factory())->create(['primary_domain' => 'example.com', 'domains' => ['example.com']]);

        $before = $this->insertIncident('example.com', now()->subDays(30));
        $after = $this->insertIncident('example.com', now()->addDay());

        Log::spy();
        $this->migration()->up();

        $this->assertSame([null, null], $this->ownerOf($before));
        $this->assertSame([$siteB->id, $siteB->team_id], $this->ownerOf($after));
        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => $context['several_teams'] === true
            && $context['left_without_site_older_than_site'] === 1);
    }

    public function test_batches_span_the_whole_id_range_and_a_rerun_moves_nothing(): void
    {
        $owner = Site::factory()->create(['primary_domain' => 'example.com', 'domains' => ['example.com']]);
        $other = Site::factory()->create(['primary_domain' => 'example.org', 'domains' => ['example.org']]);

        $first = $this->insertIncident('example.com');
        $far = $this->insertIncident('example.com', id: $first + 25_000);
        $alreadySet = $this->insertIncident('example.com');
        DB::table('business_kpi_incidents')->where('id', $alreadySet)->update(['site_id' => $other->id, 'team_id' => $other->team_id]);

        Log::spy();
        $migration = $this->migration();
        $migration->up();
        $migration->up();
        $migration->down();

        $this->assertSame([$owner->id, $owner->team_id], $this->ownerOf($first));
        $this->assertSame([$owner->id, $owner->team_id], $this->ownerOf($far));
        $this->assertSame([$other->id, $other->team_id], $this->ownerOf($alreadySet));
        Log::shouldHaveReceived('info')->twice();
    }
}
