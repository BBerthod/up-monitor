<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Same marker as monitors.paused_by_site_tracking: lets the way back to
        // "tracked" resume only the heartbeats a site status change paused.
        Schema::table('heartbeats', function (Blueprint $table): void {
            $table->boolean('paused_by_site_tracking')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('heartbeats', function (Blueprint $table): void {
            $table->dropColumn('paused_by_site_tracking');
        });
    }
};
