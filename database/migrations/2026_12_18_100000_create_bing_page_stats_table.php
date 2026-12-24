<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per site, page and week: Bing's GetPageStats answer.
 *
 * One call returns about six months of weekly rows for the site's pages. Every
 * week is kept, so a page can be compared with itself at the same season. The
 * unique key uses the hash of the normalised page (no www, no trailing slash),
 * because Bing and the sitemap disagree on those without meaning another page,
 * and a URL can exceed the length a btree index accepts. team_id is read
 * through the site, like seo_daily.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bing_page_stats', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->text('page');
            $table->char('page_hash', 64);
            $table->date('week');
            $table->unsignedInteger('clicks');
            $table->unsignedInteger('impressions');
            $table->decimal('avg_click_position', 6, 2)->nullable();
            $table->decimal('avg_impression_position', 6, 2)->nullable();
            $table->timestamps();

            $table->unique(['site_id', 'page_hash', 'week']);
            $table->index(['site_id', 'week']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bing_page_stats');
    }
};
