<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tracked_keywords', function (Blueprint $table): void {
            $table->boolean('tier_locked')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('tracked_keywords', function (Blueprint $table): void {
            $table->dropColumn('tier_locked');
        });
    }
};
