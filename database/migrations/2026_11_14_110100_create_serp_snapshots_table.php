<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('serp_snapshots', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tracked_keyword_id')->constrained()->cascadeOnDelete();
            $table->foreignId('serp_task_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('checked_at');
            $table->tinyInteger('depth');
            $table->smallInteger('position')->nullable();
            $table->string('our_url', 2048)->nullable();
            $table->boolean('target_matched')->nullable();
            $table->json('features');
            $table->boolean('has_ai_overview');
            $table->boolean('ai_overview_cites_us')->nullable();

            $table->index(['tracked_keyword_id', 'checked_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('serp_snapshots');
    }
};
