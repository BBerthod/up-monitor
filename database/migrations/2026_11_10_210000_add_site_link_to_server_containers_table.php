<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('server_containers', function (Blueprint $table): void {
            // index() before constrained(): chaining ->index() after
            // ->constrained()->nullOnDelete() would overwrite the foreign key name.
            $table->foreignId('site_id')->nullable()->index()->constrained()->nullOnDelete();
            // True when an operator picked the site by hand: the automatic linker
            // (containers:link-sites) must then leave the row alone.
            $table->boolean('site_link_manual')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('server_containers', function (Blueprint $table): void {
            $table->dropForeign(['site_id']);
            $table->dropIndex(['site_id']);
            $table->dropColumn(['site_id', 'site_link_manual']);
        });
    }
};
