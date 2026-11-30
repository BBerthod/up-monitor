<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-site overrides of the SEO alert reference-volume floors.
 *
 * NULL means "use the global default" (monitoring.seo_alert_min_impressions /
 * seo_alert_min_users), so a small site can alert on lower volumes and a large one
 * on higher volumes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table): void {
            $table->unsignedInteger('seo_alert_min_impressions')->nullable();
            $table->unsignedInteger('seo_alert_min_users')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table): void {
            $table->dropColumn(['seo_alert_min_impressions', 'seo_alert_min_users']);
        });
    }
};
