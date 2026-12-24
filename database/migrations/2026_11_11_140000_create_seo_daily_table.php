<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per site, search engine and day: the daily Search Console / Bing series.
 *
 * Unlike kpi_snapshots (a rolling 28-day aggregate), these are the raw per-day
 * figures, which is what a before/after comparison around a milestone needs. The
 * team is read through the site, so there is no team_id here. ctr is a 0-1 ratio;
 * position is NULL for Bing, which does not report one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('seo_daily', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->string('engine');
            $table->date('day');
            $table->unsignedInteger('clicks');
            $table->unsignedInteger('impressions');
            $table->decimal('ctr', 7, 4)->nullable();
            $table->decimal('position', 6, 2)->nullable();
            $table->timestamps();

            $table->unique(['site_id', 'engine', 'day']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('seo_daily');
    }
};
