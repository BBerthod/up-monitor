<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('url_index_states', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->string('url', 2048);
            $table->string('url_hash', 64);
            $table->string('verdict');
            $table->text('coverage_state')->nullable();
            $table->string('indexing_state')->nullable();
            $table->string('robots_txt_state')->nullable();
            $table->string('page_fetch_state')->nullable();
            $table->timestamp('last_crawl_at')->nullable();
            $table->string('google_canonical', 2048)->nullable();
            $table->string('user_canonical', 2048)->nullable();
            $table->timestamp('inspected_at');
            $table->timestamps();
            $table->unique(['site_id', 'url_hash', 'inspected_at']);
            $table->index(['site_id', 'url_hash', 'inspected_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('url_index_states');
    }
};
