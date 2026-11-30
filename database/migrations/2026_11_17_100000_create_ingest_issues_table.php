<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ingest_issues', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('source_id')->constrained('ingest_sources')->cascadeOnDelete();
            $table->string('fingerprint', 64);
            $table->string('type');
            $table->string('level');
            $table->string('title', 500);
            $table->text('sample_message');
            $table->unsignedBigInteger('occurrences')->default(0);
            $table->timestamp('first_seen_at');
            $table->timestamp('last_seen_at');
            $table->string('status')->default('open');
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->unique(['source_id', 'fingerprint']);
            $table->index(['source_id', 'status', 'last_seen_at']);
        });

        Schema::table('ingest_events', function (Blueprint $table): void {
            $table->foreignId('issue_id')->nullable()->constrained('ingest_issues')->nullOnDelete();
            $table->index(['issue_id', 'occurred_at']);
        });
    }

    public function down(): void
    {
        Schema::table('ingest_events', function (Blueprint $table): void {
            $table->dropIndex(['issue_id', 'occurred_at']);
            $table->dropConstrainedForeignId('issue_id');
        });

        Schema::dropIfExists('ingest_issues');
    }
};
