<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Weekly recommendations of a site (problems, actions, opportunities) pushed by an
 * external analysis and kept from one week to the next with their status.
 *
 * title_key is the normalised title: the unique (site_id, kind, title_key) lets a
 * later run find the recommendation it already knows instead of duplicating it, so
 * a row closed as done or dismissed stays closed when the analysis rewords it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_recommendations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->string('kind');
            $table->string('facet', 40)->nullable();
            $table->string('title', 255);
            $table->string('title_key', 255);
            $table->text('detail')->nullable();
            $table->text('evidence')->nullable();
            $table->string('impact')->nullable();
            $table->string('effort')->nullable();
            $table->string('status')->default('open');
            $table->timestamp('status_changed_at')->nullable();
            $table->date('first_seen_on');
            $table->date('last_seen_on');
            $table->string('source_run_id', 64)->nullable();
            $table->unsignedBigInteger('vikunja_task_id')->nullable();
            $table->uuid('tascinx_item_id')->nullable()->index();
            $table->timestamps();

            $table->unique(['site_id', 'kind', 'title_key']);
            $table->index(['team_id', 'status', 'last_seen_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_recommendations');
    }
};
