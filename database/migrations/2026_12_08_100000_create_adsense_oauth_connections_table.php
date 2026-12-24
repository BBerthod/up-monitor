<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('adsense_oauth_connections', function (Blueprint $table): void {
            $table->id();
            // One connection per team: the collector picks the connection of the site's team.
            $table->foreignId('team_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('connected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('google_email')->nullable();
            // Encrypted with APP_KEY through the model cast: the ciphertext exceeds 255 characters.
            $table->text('refresh_token');
            $table->string('scopes', 512)->nullable();
            $table->string('status', 16)->default('active');
            $table->text('last_error')->nullable();
            $table->timestamp('last_error_at')->nullable();
            $table->timestamp('last_refreshed_at')->nullable();
            $table->timestamp('connected_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('adsense_oauth_connections');
    }
};
