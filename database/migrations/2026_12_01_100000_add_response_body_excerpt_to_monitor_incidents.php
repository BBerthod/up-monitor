<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('monitor_incidents', function (Blueprint $table): void {
            $table->text('response_body_excerpt')->nullable()->after('notes');
        });
    }

    public function down(): void
    {
        Schema::table('monitor_incidents', function (Blueprint $table): void {
            $table->dropColumn('response_body_excerpt');
        });
    }
};
