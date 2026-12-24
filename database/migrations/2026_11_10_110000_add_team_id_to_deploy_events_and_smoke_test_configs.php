<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Team ownership of deployments and smoke test configurations.
 *
 * Both tables were instance-wide: every team could read, overwrite and delete the
 * rows of the others. team_id is nullable: a row whose owner cannot be told apart
 * stays NULL, and a NULL row is shown to nobody.
 *
 * Backfill, same rule as App\Services\DeployTeamResolver (kept as plain queries so
 * the migration does not depend on code that may change): a single-team instance
 * owns every row; otherwise a row goes to the team only when exactly one team has a
 * site whose dokploy_app_id or alias equals the row's application_id (or, for a
 * deploy event, its application_name).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deploy_events', function (Blueprint $table): void {
            $table->foreignId('team_id')->nullable()->after('id')->index()->constrained()->nullOnDelete();
        });

        Schema::table('smoke_test_configs', function (Blueprint $table): void {
            $table->foreignId('team_id')->nullable()->after('id')->index()->constrained()->nullOnDelete();
            $table->dropUnique(['application_id']);
            $table->unique(['team_id', 'application_id']);
        });

        $this->backfill();
    }

    public function down(): void
    {
        Schema::table('smoke_test_configs', function (Blueprint $table): void {
            $table->dropUnique(['team_id', 'application_id']);
            $table->dropConstrainedForeignId('team_id');
            $table->unique('application_id');
        });

        Schema::table('deploy_events', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('team_id');
        });
    }

    private function backfill(): void
    {
        $teamIds = DB::table('teams')->orderBy('id')->limit(2)->pluck('id');

        if ($teamIds->isEmpty()) {
            return;
        }

        if ($teamIds->count() === 1) {
            DB::table('deploy_events')->update(['team_id' => $teamIds->first()]);
            DB::table('smoke_test_configs')->update(['team_id' => $teamIds->first()]);

            return;
        }

        $pairs = DB::table('deploy_events')->select('application_id', 'application_name')->distinct()->get();

        foreach ($pairs as $pair) {
            $teamId = $this->soleOwner([$pair->application_id, $pair->application_name]);

            if ($teamId !== null) {
                DB::table('deploy_events')
                    ->where('application_id', $pair->application_id)
                    ->where('application_name', $pair->application_name)
                    ->update(['team_id' => $teamId]);
            }
        }

        foreach (DB::table('smoke_test_configs')->pluck('application_id')->unique() as $applicationId) {
            $teamId = $this->soleOwner([$applicationId]);

            if ($teamId !== null) {
                DB::table('smoke_test_configs')
                    ->where('application_id', $applicationId)
                    ->update(['team_id' => $teamId]);
            }
        }
    }

    /** @param array<int, string|null> $keys */
    private function soleOwner(array $keys): ?int
    {
        $keys = array_values(array_unique(array_filter($keys, fn ($key) => $key !== null && $key !== '')));

        if ($keys === []) {
            return null;
        }

        $owners = DB::table('sites')
            ->where(fn ($q) => $q->whereIn('dokploy_app_id', $keys)->orWhereIn('alias', $keys))
            ->distinct()
            ->limit(2)
            ->pluck('team_id');

        return $owners->count() === 1 ? (int) $owners->first() : null;
    }
};
