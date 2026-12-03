<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Route optimisation, phase 0: one stop per waypoint, a manifest every driver-day.
 *
 * manifests
 *   revision      bumped whenever the stops are added, removed or re-sequenced, so a
 *                 change made against an older list of stops can be refused (409)
 *   optimized_at  when the sequence was last produced by an optimiser
 *   optimized_by  the user who asked for it (null for the system)
 *
 * manifest_stops
 *   order_uuid          nullable: a stop may belong to no order (fuel, break, depot, custom)
 *   kind                order_point | fuel | break | depot | custom
 *   role                pickup | waypoint | dropoff | return (order points only)
 *   locked              pinned in place: an optimiser leaves it where it is
 *   added_by            driver | dispatch | orchestrator | system
 *   label               what to call a stop that has no order
 *   planned_duration_s  time planned at the stop (service time)
 *
 * manifest_events: the history of a manifest, one row per change.
 *
 * The open manifests that hold one drop-off stop per order are rebuilt into one stop
 * per waypoint afterwards (`fleetops:rebuild-manifests`); past days are left as they are.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('manifests', function (Blueprint $table) {
            if (!Schema::hasColumn('manifests', 'revision')) {
                $table->unsignedInteger('revision')->default(0)->after('status');
            }
            if (!Schema::hasColumn('manifests', 'optimized_at')) {
                $table->timestamp('optimized_at')->nullable()->after('completed_at');
            }
            if (!Schema::hasColumn('manifests', 'optimized_by')) {
                $table->char('optimized_by', 36)->nullable()->after('optimized_at');
            }
        });

        Schema::table('manifest_stops', function (Blueprint $table) {
            $table->char('order_uuid', 36)->nullable()->change();

            if (!Schema::hasColumn('manifest_stops', 'kind')) {
                $table->string('kind', 20)->default('order_point')->after('waypoint_uuid')->index();
            }
            if (!Schema::hasColumn('manifest_stops', 'role')) {
                $table->string('role', 20)->nullable()->after('kind');
            }
            if (!Schema::hasColumn('manifest_stops', 'locked')) {
                $table->boolean('locked')->default(false)->after('sequence');
            }
            if (!Schema::hasColumn('manifest_stops', 'added_by')) {
                $table->string('added_by', 20)->nullable()->after('locked');
            }
            if (!Schema::hasColumn('manifest_stops', 'label')) {
                $table->string('label')->nullable()->after('added_by');
            }
            if (!Schema::hasColumn('manifest_stops', 'planned_duration_s')) {
                $table->unsignedInteger('planned_duration_s')->nullable()->after('duration_from_prev_s');
            }
        });

        if (!Schema::hasTable('manifest_events')) {
            Schema::create('manifest_events', function (Blueprint $table) {
                $table->uuid('uuid')->primary();
                $table->char('company_uuid', 36)->nullable()->index();
                $table->char('manifest_uuid', 36)->index();
                $table->char('manifest_stop_uuid', 36)->nullable()->index();
                // stop_added, stop_removed, stop_status, stop_moved, sequenced, status, created, rebuilt
                $table->string('type', 40)->index();
                // driver, dispatch, orchestrator, order_flow, system, backfill
                $table->string('source', 20)->nullable();
                $table->char('user_uuid', 36)->nullable()->index();
                $table->char('driver_uuid', 36)->nullable()->index();
                $table->unsignedInteger('revision')->nullable();
                $table->json('before')->nullable();
                $table->json('after')->nullable();
                $table->integer('distance_delta_m')->nullable();
                $table->integer('duration_delta_s')->nullable();
                $table->json('meta')->nullable();
                $table->timestamp('created_at')->nullable()->index();
                // The base model reads soft deletes; history rows are not deleted otherwise.
                $table->softDeletes();

                $table->foreign('manifest_uuid')->references('uuid')->on('manifests')->onDelete('cascade');
            });
        }

        // Open manifests built with one drop-off stop per order become one stop per waypoint.
        // A failure here must not fail the migration: the command can be run again on its own.
        try {
            Artisan::call('fleetops:rebuild-manifests');
        } catch (\Throwable $e) {
            Log::warning('fleetops:rebuild-manifests did not run from the migration; run it by hand.', ['error' => $e->getMessage()]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('manifest_events');

        Schema::table('manifest_stops', function (Blueprint $table) {
            foreach (['kind', 'role', 'locked', 'added_by', 'label', 'planned_duration_s'] as $column) {
                if (Schema::hasColumn('manifest_stops', $column)) {
                    $table->dropColumn($column);
                }
            }
        });

        Schema::table('manifests', function (Blueprint $table) {
            foreach (['revision', 'optimized_at', 'optimized_by'] as $column) {
                if (Schema::hasColumn('manifests', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
