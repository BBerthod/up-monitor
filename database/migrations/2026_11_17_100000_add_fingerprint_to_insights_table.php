<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('insights', function (Blueprint $table): void {
            // Stable identity of an insight pushed by an external source (e.g.
            // "<site alias>|<finding key>" for /monitor), so a re-run updates the
            // same row instead of duplicating it. Null for the built-in detectors:
            // PostgreSQL ignores NULLs in a unique index, so they stay unconstrained.
            $table->string('fingerprint', 191)->nullable()->after('source');
            $table->unique(['team_id', 'source', 'fingerprint'], 'insights_team_source_fingerprint_unique');
        });
    }

    public function down(): void
    {
        Schema::table('insights', function (Blueprint $table): void {
            $table->dropUnique('insights_team_source_fingerprint_unique');
            $table->dropColumn('fingerprint');
        });
    }
};
