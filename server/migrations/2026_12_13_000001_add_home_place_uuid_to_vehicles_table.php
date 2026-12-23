<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A vehicle's home hub: the place (depot, warehouse) its routes start from
 * when the orchestrator is asked to start routes at the home hub
 * (`start_at = home_hub`). Nullable: a vehicle without one keeps starting
 * from its current location, as every vehicle did before.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('vehicles', function (Blueprint $table) {
            if (!Schema::hasColumn('vehicles', 'home_place_uuid')) {
                $table->uuid('home_place_uuid')->nullable()->index()->after('vendor_uuid');
            }
        });
    }

    public function down(): void
    {
        Schema::table('vehicles', function (Blueprint $table) {
            if (Schema::hasColumn('vehicles', 'home_place_uuid')) {
                $table->dropIndex(['home_place_uuid']);
                $table->dropColumn('home_place_uuid');
            }
        });
    }
};
