<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_referral_daily', function (Blueprint $table) {
            $table->id();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->date('day');
            $table->string('source', 64);
            $table->unsignedInteger('sessions')->default(0);
            $table->unsignedInteger('engaged_sessions')->default(0);
            $table->unsignedInteger('conversions')->default(0);
            $table->json('landing_pages')->nullable();
            $table->timestamps();
            $table->unique(['site_id', 'day', 'source']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_referral_daily');
    }
};
