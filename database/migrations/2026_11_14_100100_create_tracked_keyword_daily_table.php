<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tracked_keyword_daily', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tracked_keyword_id')->constrained()->cascadeOnDelete();
            $table->date('day');
            $table->unsignedInteger('clicks');
            $table->unsignedInteger('impressions');
            $table->decimal('ctr', 6, 4);
            $table->decimal('position', 6, 2);
            $table->string('page', 2048)->nullable();

            $table->unique(['tracked_keyword_id', 'day']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tracked_keyword_daily');
    }
};
