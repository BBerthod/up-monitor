<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('server_containers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            $table->string('key', 255);
            $table->string('kind', 16);
            $table->string('project', 255)->nullable();
            $table->string('name', 255);
            $table->string('image', 255)->nullable();
            $table->unsignedInteger('image_size_mb')->nullable();
            $table->string('state', 16);
            $table->string('health', 16);
            $table->unsignedSmallInteger('replicas_running')->nullable();
            $table->unsignedSmallInteger('replicas_desired')->nullable();
            $table->string('update_state', 32)->nullable();
            $table->timestamp('service_updated_at')->nullable();
            $table->string('container_id', 12)->nullable();
            $table->unsignedInteger('restart_count')->default(0);
            $table->smallInteger('exit_code')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->decimal('cpu_percent', 7, 2)->default(0);
            $table->unsignedInteger('mem_used_mb')->default(0);
            $table->unsignedInteger('mem_limit_mb')->nullable();
            $table->unsignedSmallInteger('unhealthy_streak')->default(0);
            $table->timestamp('down_since')->nullable();
            $table->timestamp('partial_since')->nullable();
            $table->timestamp('mem_high_since')->nullable();
            $table->timestamp('last_seen_at');
            $table->timestamp('removed_at')->nullable();
            $table->timestamps();

            $table->unique(['server_id', 'key']);
            $table->index(['server_id', 'removed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('server_containers');
    }
};
