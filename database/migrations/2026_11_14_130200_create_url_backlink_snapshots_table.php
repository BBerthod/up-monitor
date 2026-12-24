<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('url_backlink_snapshots', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->string('url', 2048);
            $table->string('url_hash', 64);
            $table->unsignedInteger('link_count');
            $table->json('sample')->nullable();
            $table->timestamp('captured_at');
            $table->timestamps();
            $table->unique(['site_id', 'url_hash', 'captured_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('url_backlink_snapshots');
    }
};
