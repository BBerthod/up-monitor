<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('labs_competitors', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('labs_snapshot_id')->constrained()->cascadeOnDelete();
            $table->string('domain', 255);
            $table->double('avg_position')->nullable();
            $table->integer('intersections')->nullable();
            $table->double('organic_etv')->nullable();
            $table->integer('organic_count')->nullable();

            $table->index('labs_snapshot_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('labs_competitors');
    }
};
