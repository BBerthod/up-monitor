<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Site ownership of KPI snapshots.
 *
 * A snapshot was only tied to its site by the `site` hostname, and a hostname is
 * free text that two teams can both declare. site_id records the site the row was
 * collected for. It stays nullable: monitors without a site still write rows, and
 * a historical row whose owner cannot be told apart is left NULL by the backfill.
 *
 * nullOnDelete, like every other foreign key to sites: deleting a site has never
 * deleted its KPI history (PruneKpiSnapshots ages it out), and a NULL row is
 * served to no site, so a site recreated with the same hostname does not inherit it.
 *
 * The index mirrors (site, source, metric, captured_at) for site-scoped reads; its
 * leading site_id also serves the foreign key on site deletion.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('kpi_snapshots', function (Blueprint $table): void {
            $table->foreignId('site_id')->nullable()->constrained()->nullOnDelete();
            $table->index(['site_id', 'source', 'metric', 'captured_at']);
        });
    }

    public function down(): void
    {
        Schema::table('kpi_snapshots', function (Blueprint $table): void {
            $table->dropIndex(['site_id', 'source', 'metric', 'captured_at']);
            $table->dropConstrainedForeignId('site_id');
        });
    }
};
