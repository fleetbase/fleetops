<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Splits a pay plan's one switch in two.
 *
 * `pays_per_job`: whether finished jobs are paid by the plan's rule (off for
 * drivers paid a salary outside Fleetbase). `shows_pay` now means only whether
 * drivers on the plan see their pay in the app.
 *
 * Until now `shows_pay` false meant both "no pay per job" and "not shown", so
 * existing plans get `pays_per_job = shows_pay`.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('driver_pay_plans') || Schema::hasColumn('driver_pay_plans', 'pays_per_job')) {
            return;
        }

        Schema::table('driver_pay_plans', function (Blueprint $table) {
            $table->boolean('pays_per_job')->default(true)->after('is_default');
        });

        DB::table('driver_pay_plans')->update(['pays_per_job' => DB::raw('shows_pay')]);
    }

    public function down(): void
    {
        if (Schema::hasTable('driver_pay_plans') && Schema::hasColumn('driver_pay_plans', 'pays_per_job')) {
            Schema::table('driver_pay_plans', function (Blueprint $table) {
                $table->dropColumn('pays_per_job');
            });
        }
    }
};
