<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('monitor_reports', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->string('run_id', 64);
            $table->timestamp('run_at');
            $table->string('scope', 190);
            $table->string('organization', 190)->nullable();
            $table->string('verdict', 32)->nullable();
            $table->jsonb('counts');
            $table->string('artifact_url', 2048)->nullable();
            $table->jsonb('site_aliases');
            $table->jsonb('payload');
            $table->timestamps();

            $table->unique(['team_id', 'run_id']);
            $table->index(['team_id', 'run_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('monitor_reports');
    }
};
