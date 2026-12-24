<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pages Google has shown at least once, with no impressions floor.
 *
 * WHY THIS EXISTS
 * ───────────────
 * page_metrics only stores pages above content_decay.min_impressions (50) and
 * is fed by a query x page request capped at 1000 rows, so a page with 10
 * impressions is simply absent from it. ZombiePageService read that absence as
 * "search has never seen this page" and reported pages that do have (low)
 * visibility. This table records every page GSC returns for the page-only
 * request, whatever its volume, so "seen" can be told apart from "never seen".
 *
 * SHAPE
 * ─────
 * Current-state table, not a time series: one row per (site, page), upserted on
 * every collection. impressions/clicks hold the latest 28-day values and
 * last_seen_at the last run that returned the page; first_seen_at is set on
 * insert and never rewritten. A page that stops appearing simply stops having
 * its last_seen_at refreshed, and a pruning job drops it after 90 days.
 *
 * page_hash is sha256 of the page string exactly as stored (after the 1024
 * character truncation). A 1024-character varchar is too wide to be a sensible
 * unique key, and the hash lets the upsert target a fixed-size index. The raw
 * page is kept as-is; URL normalisation (www, trailing slash) stays a read-time
 * concern of ZombiePageService.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('search_seen_pages', function (Blueprint $table): void {
            $table->id();
            $table->string('site');
            $table->string('page', 1024);
            $table->char('page_hash', 64);

            $table->decimal('impressions', 14, 2);
            $table->decimal('clicks', 12, 2);

            $table->timestamp('first_seen_at');
            $table->timestamp('last_seen_at');
            $table->timestamps();

            $table->unique(['site', 'page_hash'], 'search_seen_pages_site_hash_unique');
            $table->index(['site', 'last_seen_at'], 'search_seen_pages_site_last_seen');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('search_seen_pages');
    }
};
