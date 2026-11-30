<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('monitor_lighthouse_scores', function (Blueprint $table) {
            // CSS selector (or label) of the element Lighthouse picked as the LCP,
            // e.g. a consent dialog that inflates the lab LCP.
            $table->string('lcp_element')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('monitor_lighthouse_scores', function (Blueprint $table) {
            $table->dropColumn('lcp_element');
        });
    }
};
