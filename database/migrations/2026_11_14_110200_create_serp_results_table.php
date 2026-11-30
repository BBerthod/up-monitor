<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('serp_results', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('serp_snapshot_id')->constrained()->cascadeOnDelete();
            $table->smallInteger('rank_absolute');
            $table->smallInteger('rank_group');
            $table->string('type');
            $table->string('domain');
            $table->string('url', 2048)->nullable();
            $table->string('title')->nullable();
            $table->boolean('is_ours');

            $table->index('domain');
            $table->index('serp_snapshot_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('serp_results');
    }
};
