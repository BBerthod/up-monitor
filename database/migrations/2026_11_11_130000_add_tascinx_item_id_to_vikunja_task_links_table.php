<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lets a problem link carry its Tascinx card next to its Vikunja one.
 *
 * The link table already holds what matters — the stable key, first_seen_at,
 * promoted_at, closed_at — so Tascinx reuses it instead of starting a table of
 * its own that would forget how long every live problem has lasted. A link
 * without tascinx_item_id and not closed is one Tascinx has yet to receive.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vikunja_task_links', function (Blueprint $table): void {
            $table->uuid('tascinx_item_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('vikunja_task_links', function (Blueprint $table): void {
            $table->dropIndex(['tascinx_item_id']);
            $table->dropColumn('tascinx_item_id');
        });
    }
};
