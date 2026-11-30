<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('heartbeat_oncall_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('heartbeat_id')->constrained()->cascadeOnDelete();
            $table->foreignId('insight_id')->constrained()->cascadeOnDelete();
            $table->foreignId('notification_channel_id')->constrained()->cascadeOnDelete();
            $table->string('status', 16)->default('pending');
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('started_at')->nullable();
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->string('remote_message_id', 64)->nullable();
            $table->string('error_code', 32)->nullable();
            $table->timestamps();
            $table->unique(['insight_id', 'notification_channel_id'], 'heartbeat_oncall_episode_channel');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('heartbeat_oncall_deliveries');
    }
};
