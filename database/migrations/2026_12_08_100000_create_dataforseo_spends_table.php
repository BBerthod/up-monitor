<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ledger of the DataForSEO calls made outside rank tracking (Labs, keyword metrics, on-demand
 * SERP). Rank tracking keeps its own ledger, serp_tasks. Rows keep their team and site once
 * either is deleted, so the month's spending never shrinks.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dataforseo_spends', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('site_id')->nullable()->constrained()->nullOnDelete();
            $table->string('endpoint', 64);
            $table->string('provider_task_id', 64)->nullable();
            $table->unsignedSmallInteger('tasks');
            $table->unsignedInteger('row_count');
            $table->decimal('cost_usd', 10, 6);
            // True when the reply was lost: the cost is the pre-call estimate, not the billed amount.
            $table->boolean('estimated')->default(false);
            $table->timestamp('spent_at');

            $table->index(['team_id', 'spent_at']);
            $table->index('spent_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dataforseo_spends');
    }
};
