<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Breaks a driver takes while on duty, and whether they are on one now.
 *
 * `driver_breaks` holds one row per break, so the hours a driver has driven
 * since their last break can be worked out on the server and survive a phone
 * change. `drivers.break_started_at` says a driver is on a break right now: it
 * is what dispatch sees and what keeps new offers from being sent to them.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('driver_breaks')) {
            Schema::create('driver_breaks', function (Blueprint $table) {
                $table->increments('id');
                $table->uuid('uuid')->unique();
                $table->uuid('company_uuid')->nullable()->index();
                $table->uuid('driver_uuid');
                $table->timestamp('started_at')->nullable();
                $table->timestamp('ended_at')->nullable();
                $table->unsignedSmallInteger('planned_minutes')->nullable();
                $table->timestamps();
                $table->softDeletes();

                $table->index(['driver_uuid', 'started_at'], 'driver_breaks_driver_started_index');
            });
        }

        Schema::table('drivers', function (Blueprint $table) {
            if (!Schema::hasColumn('drivers', 'break_started_at')) {
                $table->timestamp('break_started_at')->nullable()->after('online_since');
            }
        });
    }

    public function down(): void
    {
        Schema::table('drivers', function (Blueprint $table) {
            if (Schema::hasColumn('drivers', 'break_started_at')) {
                $table->dropColumn('break_started_at');
            }
        });
        Schema::dropIfExists('driver_breaks');
    }
};
