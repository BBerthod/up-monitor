<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('url_crux_snapshots', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->string('url', 2048);
            $table->string('url_hash', 64);
            $table->string('form_factor', 16);
            $table->boolean('has_data');
            $table->unsignedInteger('lcp_ms')->nullable();
            $table->unsignedInteger('inp_ms')->nullable();
            $table->decimal('cls', 6, 3)->nullable();
            $table->unsignedInteger('fcp_ms')->nullable();
            $table->unsignedInteger('ttfb_ms')->nullable();
            $table->date('collection_period_end')->nullable();
            $table->timestamp('captured_at');
            $table->timestamps();
            $table->unique(['site_id', 'url_hash', 'form_factor', 'captured_at'], 'url_crux_page_capture_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('url_crux_snapshots');
    }
};
