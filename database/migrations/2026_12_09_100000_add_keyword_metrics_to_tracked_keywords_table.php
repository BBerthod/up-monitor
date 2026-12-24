<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tracked_keywords', function (Blueprint $table): void {
            // Google Ads monthly search volume and DataForSEO Labs difficulty (0-100), refreshed monthly.
            $table->integer('search_volume')->nullable();
            $table->smallInteger('keyword_difficulty')->nullable();
            $table->timestamp('metrics_checked_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tracked_keywords', function (Blueprint $table): void {
            $table->dropColumn(['search_volume', 'keyword_difficulty', 'metrics_checked_at']);
        });
    }
};
