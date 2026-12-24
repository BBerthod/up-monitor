<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * On-demand keyword research (DataForSEO Labs keyword_ideas or keywords_for_site) and its
 * keywords. Kept so the same research inside the cache window is served without paying again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('keyword_researches', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('site_id')->nullable()->constrained()->nullOnDelete();
            // "seeds" (keyword_ideas) or "domain" (keywords_for_site).
            $table->string('mode', 8);
            // Normalized, deduplicated and sorted seeds; null in domain mode.
            $table->json('seed_keywords')->nullable();
            $table->string('target_domain', 255)->nullable();
            $table->string('market', 10);
            $table->unsignedInteger('location_code');
            $table->string('language_code', 8);
            $table->unsignedSmallInteger('limit');
            // {min_volume, max_difficulty, intent}, only the filters that were sent.
            $table->json('filters')->nullable();
            // sha256 of the research identity (seeds or domain, market, limit, filters).
            $table->string('cache_key', 64);
            $table->unsignedBigInteger('total_count')->nullable();
            $table->unsignedInteger('items_count')->default(0);
            $table->foreignId('dataforseo_spend_id')->nullable()->constrained('dataforseo_spends')->nullOnDelete();
            $table->timestamp('checked_at');

            $table->index(['team_id', 'cache_key', 'checked_at']);
            $table->index(['team_id', 'site_id', 'checked_at']);
        });

        Schema::create('keyword_research_rows', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('keyword_research_id')->constrained()->cascadeOnDelete();
            $table->string('keyword', 255);
            // Seed the keyword is attributed to, or the domain in domain mode.
            $table->string('seed', 255)->nullable();
            $table->unsignedBigInteger('search_volume')->nullable();
            $table->unsignedSmallInteger('keyword_difficulty')->nullable();
            $table->decimal('cpc', 10, 4)->nullable();
            $table->decimal('competition', 5, 4)->nullable();
            $table->string('intent', 16)->nullable();
            // [{year, month, search_volume}], newest first as DataForSEO returns it.
            $table->json('monthly_searches')->nullable();
            $table->unsignedSmallInteger('position');

            $table->index(['keyword_research_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('keyword_research_rows');
        Schema::dropIfExists('keyword_researches');
    }
};
