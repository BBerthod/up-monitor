<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('two_factor_authentications', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            // Encrypted with APP_KEY through the model cast: the ciphertext exceeds 255 characters.
            $table->text('secret');
            // SHA-256 hashes of the codes still unused.
            $table->json('recovery_codes')->nullable();
            // 30-second step of the last accepted code: that code and older ones are refused.
            $table->unsignedBigInteger('last_used_step')->nullable();
            // Null while the setup waits for its first valid code: the login ignores the row.
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('two_factor_authentications');
    }
};
