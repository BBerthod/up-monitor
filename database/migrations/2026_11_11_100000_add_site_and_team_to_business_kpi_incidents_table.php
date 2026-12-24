<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Site and team ownership of business KPI incidents.
 *
 * An incident was only tied to its owner by the `site` hostname, and a hostname is
 * free text that two teams can both declare: the open incident of one team stopped
 * the other from opening its own, and the other's recovery resolved it. site_id
 * records the site the incident was detected for; team_id the team it belongs to,
 * which is all a monitor without a site can tell. Both stay nullable: a historical
 * incident whose owner cannot be told apart is left NULL by the backfill.
 *
 * site_id is nullOnDelete, like every other foreign key to sites: deleting a site
 * keeps its incident history, and a row without a site is served to no site. team_id
 * is cascadeOnDelete, like every team-owned table: a deleted team takes its rows.
 *
 * The index mirrors (site, source, metric, resolved_at) for the open-incident lookup
 * of a site; its leading site_id also serves the foreign key on site deletion.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('business_kpi_incidents', function (Blueprint $table): void {
            $table->foreignId('site_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('team_id')->nullable()->constrained()->cascadeOnDelete();
            $table->index(['site_id', 'source', 'metric', 'resolved_at']);
        });
    }

    public function down(): void
    {
        Schema::table('business_kpi_incidents', function (Blueprint $table): void {
            $table->dropIndex(['site_id', 'source', 'metric', 'resolved_at']);
            $table->dropConstrainedForeignId('team_id');
            $table->dropConstrainedForeignId('site_id');
        });
    }
};
