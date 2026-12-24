<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('monitor_lighthouse_scores', function (Blueprint $table) {
            // Elements that shifted during the audit (Lighthouse `layout-shifts`),
            // at most 5, as [{selector, score}], to tell a consent dialog or an ad
            // slot from a real layout bug when a CLS regression is reported.
            $table->json('layout_shifts')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('monitor_lighthouse_scores', function (Blueprint $table) {
            $table->dropColumn('layout_shifts');
        });
    }
};
