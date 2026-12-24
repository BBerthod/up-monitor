<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * serp_tasks is the spending ledger of the SERP budget guard. Deleting a keyword or a site
 * cascaded to its tasks and erased their cost from the month. Tasks now keep their site and
 * team, and the keyword and site links are cleared instead of deleting the row.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('serp_tasks', function (Blueprint $table): void {
            $table->foreignId('site_id')->nullable()->after('tracked_keyword_id')->constrained()->nullOnDelete();
            $table->foreignId('team_id')->nullable()->after('site_id')->constrained()->nullOnDelete();
            $table->index(['team_id', 'posted_at']);
        });

        DB::table('serp_tasks')->update([
            'site_id' => DB::raw('(SELECT tracked_keywords.site_id FROM tracked_keywords WHERE tracked_keywords.id = serp_tasks.tracked_keyword_id)'),
        ]);
        DB::table('serp_tasks')->update([
            'team_id' => DB::raw('(SELECT sites.team_id FROM sites WHERE sites.id = serp_tasks.site_id)'),
        ]);

        Schema::table('serp_tasks', function (Blueprint $table): void {
            $table->dropForeign(['tracked_keyword_id']);
            $table->unsignedBigInteger('tracked_keyword_id')->nullable()->change();
            $table->foreign('tracked_keyword_id')->references('id')->on('tracked_keywords')->nullOnDelete();
        });
    }

    public function down(): void
    {
        // The previous schema deleted these rows with their keyword: restoring NOT NULL requires it.
        DB::table('serp_tasks')->whereNull('tracked_keyword_id')->delete();

        Schema::table('serp_tasks', function (Blueprint $table): void {
            $table->dropForeign(['tracked_keyword_id']);
            $table->unsignedBigInteger('tracked_keyword_id')->nullable(false)->change();
            $table->foreign('tracked_keyword_id')->references('id')->on('tracked_keywords')->cascadeOnDelete();
            $table->dropIndex(['team_id', 'posted_at']);
            $table->dropConstrainedForeignId('team_id');
            $table->dropConstrainedForeignId('site_id');
        });
    }
};
