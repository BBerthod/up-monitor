<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-site flag: the registrar auto-renews this domain.
 *
 * DomainExpiryService raises no DOMAIN_EXPIRY insight for a flagged site while its
 * domain still has days remaining; an already-expired domain is always alerted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table): void {
            $table->boolean('domain_auto_renew')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table): void {
            $table->dropColumn('domain_auto_renew');
        });
    }
};
