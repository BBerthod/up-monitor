<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tells a plain cron apart from a backup.
 *
 * A backup is a heartbeat whose pings also carry a size, which is what lets Up
 * notice a run that "succeeded" but produced a suspiciously small archive.
 * Existing rows are crons, hence the default.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('heartbeats', function (Blueprint $table): void {
            $table->string('kind', 16)->default('cron')->after('name');
        });
    }

    public function down(): void
    {
        Schema::table('heartbeats', function (Blueprint $table): void {
            $table->dropColumn('kind');
        });
    }
};
