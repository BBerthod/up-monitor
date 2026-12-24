<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('adsense_page_revenue_daily', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->date('day');
            $table->string('page_path', 1024);
            $table->string('path_hash', 64);
            $table->decimal('estimated_earnings', 12, 4);
            $table->string('currency', 3)->nullable();
            $table->timestamps();
            $table->unique(['site_id', 'day', 'path_hash'], 'adsense_page_daily_site_day_path_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('adsense_page_revenue_daily');
    }
};
