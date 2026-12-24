<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Presence outside the organic results. local_pack_position is the rank of our
 * place in the local block (NULL when absent or without a block);
 * knowledge_panel_ours is NULL when the page has no knowledge panel.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('serp_snapshots', function (Blueprint $table): void {
            $table->smallInteger('local_pack_position')->nullable();
            $table->boolean('knowledge_panel_ours')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('serp_snapshots', function (Blueprint $table): void {
            $table->dropColumn(['local_pack_position', 'knowledge_panel_ours']);
        });
    }
};
