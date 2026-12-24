<?php

namespace Tests\Feature\Database;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class TascinxItemIdMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const PATH = 'database/migrations/2026_11_11_130000_add_tascinx_item_id_to_vikunja_task_links_table.php';

    public function test_up_adds_a_nullable_indexed_uuid(): void
    {
        $column = collect(Schema::getColumns('vikunja_task_links'))->firstWhere('name', 'tascinx_item_id');

        $this->assertNotNull($column);
        $this->assertTrue($column['nullable']);
        $this->assertSame('uuid', $column['type_name']);
        $this->assertTrue(
            collect(Schema::getIndexes('vikunja_task_links'))->contains(fn (array $index): bool => $index['columns'] === ['tascinx_item_id']),
        );
    }

    public function test_down_drops_the_column_and_its_index_and_up_restores_them(): void
    {
        $migration = require base_path(self::PATH);

        $migration->down();
        $this->assertFalse(Schema::hasColumn('vikunja_task_links', 'tascinx_item_id'));
        $this->assertFalse(
            collect(Schema::getIndexes('vikunja_task_links'))->contains(fn (array $index): bool => in_array('tascinx_item_id', $index['columns'], true)),
        );

        $migration->up();
        $this->assertTrue(Schema::hasColumn('vikunja_task_links', 'tascinx_item_id'));
    }
}
