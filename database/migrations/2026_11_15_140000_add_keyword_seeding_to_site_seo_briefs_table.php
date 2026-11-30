<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lets a site opt out of the automatic seeding of tracked keywords from the
 * Search Console (keywords:seed-from-gsc). Seeding stays on by default.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('site_seo_briefs', function (Blueprint $table): void {
            $table->boolean('keyword_seeding')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('site_seo_briefs', function (Blueprint $table): void {
            $table->dropColumn('keyword_seeding');
        });
    }
};
