<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('monitor_incidents', function (Blueprint $table): void {
            $table->json('network_error_detail')->nullable()->after('response_body_excerpt');
        });
    }

    public function down(): void
    {
        Schema::table('monitor_incidents', function (Blueprint $table): void {
            $table->dropColumn('network_error_detail');
        });
    }
};
