<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('labs_ranked_keywords', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('labs_snapshot_id')->constrained()->cascadeOnDelete();
            // Normalized like tracked_keywords.keyword, to join the keywords already tracked.
            $table->string('keyword', 255);
            $table->integer('search_volume')->nullable();
            $table->smallInteger('keyword_difficulty')->nullable();
            $table->decimal('cpc', 10, 4)->nullable();
            $table->string('serp_type', 32)->nullable();
            $table->smallInteger('position')->nullable();
            $table->smallInteger('rank_absolute')->nullable();
            $table->string('url', 2048)->nullable();
            $table->double('etv')->nullable();

            $table->index(['labs_snapshot_id', 'keyword']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('labs_ranked_keywords');
    }
};
