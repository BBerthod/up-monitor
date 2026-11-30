<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('server_containers', function (Blueprint $table): void {
            $table->timestamp('cpu_high_since')->nullable()->after('mem_high_since');
        });
    }

    public function down(): void
    {
        Schema::table('server_containers', function (Blueprint $table): void {
            $table->dropColumn('cpu_high_since');
        });
    }
};
