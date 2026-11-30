<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('container_metrics', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('server_container_id')->constrained()->cascadeOnDelete();
            $table->decimal('cpu_percent', 7, 2);
            $table->unsignedInteger('mem_used_mb');
            $table->unsignedInteger('mem_limit_mb')->nullable();
            $table->timestamp('captured_at');

            $table->index(['server_container_id', 'captured_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('container_metrics');
    }
};
