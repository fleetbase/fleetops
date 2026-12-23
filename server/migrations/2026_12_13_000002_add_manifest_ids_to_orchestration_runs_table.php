<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The routes a committed plan run made or updated: the public ids of the
 * manifests the Orchestrator's commit wrote the run's plan onto, so a plan
 * can be followed to its routes. Null for runs never committed (and for runs
 * committed before this column existed).
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('orchestration_runs')) {
            return;
        }

        Schema::table('orchestration_runs', function (Blueprint $table) {
            if (!Schema::hasColumn('orchestration_runs', 'manifest_ids')) {
                $table->json('manifest_ids')->nullable()->after('summary');
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('orchestration_runs')) {
            return;
        }

        Schema::table('orchestration_runs', function (Blueprint $table) {
            if (Schema::hasColumn('orchestration_runs', 'manifest_ids')) {
                $table->dropColumn('manifest_ids');
            }
        });
    }
};
