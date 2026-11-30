<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('page_revenue_daily', function (Blueprint $table) {
            $table->id();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->date('day');
            $table->string('page_path', 1024);
            $table->string('path_hash', 64);
            $table->unsignedInteger('sessions')->default(0);
            $table->unsignedInteger('key_events')->default(0);
            $table->decimal('total_revenue', 12, 4)->default(0);
            $table->decimal('ad_revenue', 12, 4)->default(0);
            $table->string('currency', 3)->nullable();
            $table->timestamps();
            $table->unique(['site_id', 'day', 'path_hash']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('page_revenue_daily');
    }
};
