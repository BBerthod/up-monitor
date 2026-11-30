<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('serp_tasks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tracked_keyword_id')->constrained()->cascadeOnDelete();
            $table->string('provider', 16);
            $table->string('provider_task_id', 64);
            $table->tinyInteger('depth');
            $table->decimal('cost_usd', 10, 6);
            $table->string('status', 8);
            $table->timestamp('posted_at');
            $table->timestamp('completed_at')->nullable();
            $table->string('error')->nullable();

            $table->unique(['provider', 'provider_task_id']);
            $table->index('status');
            $table->index('posted_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('serp_tasks');
    }
};
