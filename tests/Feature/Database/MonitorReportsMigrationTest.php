<?php

namespace Tests\Feature\Database;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class MonitorReportsMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const PATH = 'database/migrations/2026_11_10_100000_create_monitor_reports_table.php';

    public function test_up_creates_the_table_with_its_columns(): void
    {
        $this->assertTrue(Schema::hasColumns('monitor_reports', [
            'id', 'team_id', 'run_id', 'run_at', 'scope', 'organization', 'verdict',
            'counts', 'artifact_url', 'site_aliases', 'payload', 'created_at', 'updated_at',
        ]));
    }

    public function test_down_drops_the_table_and_up_restores_it(): void
    {
        $migration = require base_path(self::PATH);

        $migration->down();
        $this->assertFalse(Schema::hasTable('monitor_reports'));

        $migration->up();
        $this->assertTrue(Schema::hasTable('monitor_reports'));
    }
}
