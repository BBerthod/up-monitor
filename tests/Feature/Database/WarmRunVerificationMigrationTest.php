<?php

namespace Tests\Feature\Database;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class WarmRunVerificationMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const PATH = 'database/migrations/2026_11_03_100000_add_verification_to_warm_runs_table.php';

    public function test_up_adds_nullable_verification_columns(): void
    {
        $this->assertTrue(Schema::hasColumns('warm_runs', ['verify_total', 'verify_hit']));

        $columns = collect(Schema::getColumns('warm_runs'))->keyBy('name');
        $this->assertTrue($columns['verify_total']['nullable']);
        $this->assertTrue($columns['verify_hit']['nullable']);
        $this->assertNull($columns['verify_total']['default']);
    }

    public function test_down_drops_them_and_up_restores_them(): void
    {
        $migration = require base_path(self::PATH);

        $migration->down();
        $this->assertFalse(Schema::hasColumn('warm_runs', 'verify_total'));
        $this->assertFalse(Schema::hasColumn('warm_runs', 'verify_hit'));

        $migration->up();
        $this->assertTrue(Schema::hasColumns('warm_runs', ['verify_total', 'verify_hit']));
    }
}
