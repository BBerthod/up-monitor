<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Content of the feature blocks a serp_results row cannot hold: AI Overview sources,
 * "People also ask" questions, video and shopping items. Null for checks made before.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('serp_snapshots', function (Blueprint $table): void {
            $table->json('serp_details')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('serp_snapshots', function (Blueprint $table): void {
            $table->dropColumn('serp_details');
        });
    }
};
