<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per ping received by a heartbeat.
 *
 * The heartbeat itself only keeps "when did it last report". A history is what
 * makes a backup observable: its duration and archive size over time, and the
 * median of recent sizes that exposes a run which succeeded while producing
 * almost nothing. Append-only; pruned by heartbeats:prune-pings.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('heartbeat_pings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('heartbeat_id')->constrained()->cascadeOnDelete();

            // success | fail | start
            $table->string('status', 16);
            $table->unsignedInteger('duration_seconds')->nullable();
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->unsignedSmallInteger('exit_code')->nullable();
            $table->string('message', 255)->nullable();

            $table->timestamp('created_at')->nullable();

            // Recent pings of one heartbeat, and the prune sweep by age.
            $table->index(['heartbeat_id', 'created_at']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('heartbeat_pings');
    }
};
