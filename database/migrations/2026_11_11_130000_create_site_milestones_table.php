<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Intervention log of a site ("milestones"): what was done and when, to plot it on
 * the SEO curves and measure its effect.
 *
 * site_id NULL is a marker shared by every site of the team (a Google update, for
 * instance). deploy_event_id is unique: a deployment yields at most one proposed
 * milestone. import_key is unique per team (NULLs do not collide): re-running an
 * import updates a row instead of duplicating it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_milestones', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('site_id')->nullable()->constrained()->cascadeOnDelete();
            $table->date('occurred_on');
            $table->date('ended_on')->nullable();
            $table->string('category');
            $table->string('title', 255);
            $table->text('detail')->nullable();
            $table->string('expected_metric')->nullable();
            $table->string('source', 255)->nullable();
            $table->string('confidence')->nullable();
            $table->string('origin')->default('manual');
            $table->string('status')->default('confirmed');
            $table->foreignId('deploy_event_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->string('import_key')->nullable();
            $table->timestamps();

            $table->index(['team_id', 'site_id', 'occurred_on']);
            $table->unique(['team_id', 'import_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_milestones');
    }
};
