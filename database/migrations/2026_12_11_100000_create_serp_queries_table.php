<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Top 10 of a query checked on demand (SERP overlap) for a query no tracked keyword covers.
 * Kept so the same comparison inside the freshness window does not pay a second time.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('serp_queries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->string('market', 10);
            $table->string('keyword', 255);
            $table->unsignedInteger('location_code');
            $table->string('language_code', 8);
            // [{rank, domain, url, title}], organic results ranked 1 to 10.
            $table->json('results');
            $table->foreignId('dataforseo_spend_id')->nullable()->constrained('dataforseo_spends')->nullOnDelete();
            $table->timestamp('checked_at');

            $table->index(['team_id', 'market', 'keyword', 'checked_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('serp_queries');
    }
};
