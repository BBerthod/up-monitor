<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('search_engine_updates', function (Blueprint $table) {
            $table->id();
            $table->string('engine', 16)->default('google');
            $table->string('external_id', 64);
            $table->string('name');
            $table->string('kind', 16);
            $table->string('service', 32);
            $table->timestamp('started_at')->index();
            $table->timestamp('ended_at')->nullable();
            $table->string('source_url', 2048)->nullable();
            $table->timestamps();
            $table->unique(['engine', 'external_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('search_engine_updates');
    }
};
