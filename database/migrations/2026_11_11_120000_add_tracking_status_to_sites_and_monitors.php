<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table): void {
            $table->string('tracking_status')->default('tracked')->index();
            $table->string('tracking_reason')->nullable();
            $table->timestamp('tracking_changed_at')->nullable();
        });

        // Marks the monitors that a site status change paused, so that putting
        // the site back to "tracked" resumes only those and never one that was
        // paused by hand beforehand.
        Schema::table('monitors', function (Blueprint $table): void {
            $table->boolean('paused_by_site_tracking')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('monitors', function (Blueprint $table): void {
            $table->dropColumn('paused_by_site_tracking');
        });

        Schema::table('sites', function (Blueprint $table): void {
            $table->dropIndex(['tracking_status']);
            $table->dropColumn(['tracking_status', 'tracking_reason', 'tracking_changed_at']);
        });
    }
};
