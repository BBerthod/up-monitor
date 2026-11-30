<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Names under which Google may show the site without its domain: the business
 * name of a local pack entry, or brand terms. brand_terms is a list of strings.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('site_seo_briefs', function (Blueprint $table): void {
            $table->string('business_name', 200)->nullable();
            $table->json('brand_terms')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('site_seo_briefs', function (Blueprint $table): void {
            $table->dropColumn(['business_name', 'brand_terms']);
        });
    }
};
