<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cache-efficacy verification pass of a warming run.
 *
 * urls_hit / urls_total measure the FIRST access of each URL, which is EXPIRED/MISS
 * by construction on a CDN that has just been warmed. After the loop, RunWarmSite
 * re-requests a sample of the warmed URLs: verify_total is the number of sampled
 * URLs answered without error, verify_hit how many of them were a cache HIT.
 *
 * NULL = no verification pass (runs from before this column, time budget exhausted,
 * nothing warmed without error). Consumers then fall back to the first-access ratio.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('warm_runs', function (Blueprint $table): void {
            $table->unsignedSmallInteger('verify_total')->nullable();
            $table->unsignedSmallInteger('verify_hit')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('warm_runs', function (Blueprint $table): void {
            $table->dropColumn(['verify_total', 'verify_hit']);
        });
    }
};
