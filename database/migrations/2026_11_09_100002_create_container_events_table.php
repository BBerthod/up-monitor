<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('container_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('server_container_id')->constrained()->cascadeOnDelete();
            $table->string('type', 16);
            $table->timestamp('occurred_at');
            $table->smallInteger('exit_code')->nullable();
            $table->string('message', 255)->nullable();
            $table->string('source_ref', 64)->nullable();
            $table->timestamp('created_at')->nullable();

            $table->unique(['server_container_id', 'type', 'source_ref']);
            $table->index(['server_container_id', 'occurred_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('container_events');
    }
};
