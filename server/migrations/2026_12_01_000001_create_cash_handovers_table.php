<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per time a driver hands the cash they collected in at the depot.
 *
 * Until now the only record of cash on delivery was the driver's own word on
 * each order (`orders.meta.cash_collected`); nothing said the money reached the
 * company. A hand-over names the driver, the orders it covers, what the app
 * says they collected (`amount_expected`), what the depot counted, who took it
 * and how they confirmed it (their one-time code, their signature on the
 * driver's phone, or later in the console).
 *
 * `status`: `waiting` (handed over, the depot has not confirmed), `confirmed`
 * (counted as expected), `short` / `over` (counted a different amount; the
 * difference is recorded, never settled here), `disputed`.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('cash_handovers')) {
            return;
        }

        Schema::create('cash_handovers', function (Blueprint $table) {
            $table->increments('id');
            $table->uuid('uuid')->unique();
            $table->string('public_id', 191)->nullable()->unique();
            $table->uuid('company_uuid')->nullable()->index();
            $table->uuid('driver_uuid')->index();
            $table->uuid('received_by_uuid')->nullable()->index();
            $table->string('received_by_name')->nullable();
            $table->string('method', 32)->default('code');
            $table->string('status', 32)->default('waiting')->index();
            $table->string('currency', 8)->nullable();
            $table->bigInteger('amount_expected')->default(0);
            $table->bigInteger('amount_counted')->nullable();
            $table->bigInteger('difference')->nullable();
            $table->json('orders')->nullable();
            $table->uuid('signature_file_uuid')->nullable();
            $table->text('note')->nullable();
            $table->text('depot_note')->nullable();
            $table->timestamp('handed_at')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->json('meta')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['company_uuid', 'driver_uuid', 'created_at'], 'cash_handovers_company_driver_created_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cash_handovers');
    }
};
