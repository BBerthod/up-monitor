<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Measured effect of a milestone: the metric compared over the 28 days before and
 * the 28 days after the intervention (see MilestoneImpactService), with its
 * verdict. All NULL until the daily measurement has computed it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('site_milestones', function (Blueprint $table): void {
            $table->string('impact_metric')->nullable();
            $table->decimal('impact_before', 14, 4)->nullable();
            $table->decimal('impact_after', 14, 4)->nullable();
            $table->decimal('impact_delta_pct', 9, 2)->nullable();
            $table->string('impact_verdict')->nullable();
            $table->timestamp('impact_computed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('site_milestones', function (Blueprint $table): void {
            $table->dropColumn([
                'impact_metric',
                'impact_before',
                'impact_after',
                'impact_delta_pct',
                'impact_verdict',
                'impact_computed_at',
            ]);
        });
    }
};
