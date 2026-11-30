<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tracked_keywords', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->string('market', 10);
            $table->string('keyword', 255);
            $table->integer('location_code');
            $table->string('language_code', 8);
            $table->string('gsc_country', 3)->nullable();
            $table->string('target_url', 2048)->nullable();
            $table->string('source', 16);
            $table->boolean('is_target')->default(false);
            $table->decimal('monthly_revenue', 10, 2)->nullable();
            $table->string('tier', 8)->default('weekly');
            $table->timestamp('tier_changed_at')->nullable();
            $table->timestamp('next_check_at')->nullable();
            $table->timestamp('last_checked_at')->nullable();
            $table->smallInteger('last_position')->nullable();
            $table->timestamp('last_seen_top20_at')->nullable();
            $table->integer('gsc_impressions_28d')->default(0);
            $table->boolean('active')->default(true);
            $table->timestamps();

            $table->unique(['site_id', 'market', 'keyword']);
            $table->index(['tier', 'next_check_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tracked_keywords');
    }
};
