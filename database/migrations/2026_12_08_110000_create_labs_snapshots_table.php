<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** One DataForSEO Labs call for a site: ranked keywords or competing domains, dated. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('labs_snapshots', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 32);
            $table->string('market', 10);
            $table->integer('location_code');
            $table->string('language_code', 8);
            $table->string('target', 255);
            $table->integer('total_count')->nullable();
            $table->integer('items_count');
            $table->foreignId('dataforseo_spend_id')->nullable()->constrained('dataforseo_spends')->nullOnDelete();
            $table->timestamp('fetched_at');

            $table->index(['site_id', 'kind', 'fetched_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('labs_snapshots');
    }
};
