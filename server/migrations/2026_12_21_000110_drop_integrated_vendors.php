<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Integrated vendors are gone: a carrier is connected as a carrier account
 * and an order sent to one is a carrier booking. The table and the service
 * quotes' pointer to it are removed; nothing is carried over.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('service_quotes') && Schema::hasColumn('service_quotes', 'integrated_vendor_uuid')) {
            try {
                Schema::table('service_quotes', function (Blueprint $table) {
                    $table->dropForeign('service_quotes_integrated_vendor_uuid_foreign');
                });
            } catch (\Throwable) {
                // an install whose key was never made, or was named otherwise
            }
            Schema::table('service_quotes', function (Blueprint $table) {
                $table->dropColumn('integrated_vendor_uuid');
            });
        }

        Schema::dropIfExists('integrated_vendors');
    }

    public function down(): void
    {
        // nothing to bring back: the feature that read them is gone
    }
};
