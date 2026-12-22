<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An order sent to a carrier: which account took it, the carrier's own
 * reference, what it costs and what the customer pays for it, who the
 * carrier sent, and where the booking stands. An order can have several
 * over its life (a carrier found no driver, another was asked); at most
 * one of them is open.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('carrier_bookings')) {
            return;
        }

        Schema::create('carrier_bookings', function (Blueprint $table) {
            $table->increments('id');
            $table->uuid('uuid')->unique();
            $table->string('public_id')->nullable()->unique();
            $table->uuid('company_uuid')->index();
            $table->uuid('order_uuid')->index();
            $table->uuid('carrier_account_uuid')->nullable()->index();
            $table->string('carrier', 64)->index();
            $table->string('carrier_name')->nullable();
            // ours, the same for every attempt at one booking: the carrier takes it as its idempotency key
            $table->string('request_reference', 64)->unique();
            // the carrier's; null while its answer is not known yet
            $table->string('reference')->nullable()->index();
            $table->string('tracking_number')->nullable();
            $table->string('tracking_url', 1024)->nullable();
            $table->string('service', 64)->nullable();
            $table->string('service_name')->nullable();
            $table->string('status', 32)->default('pending')->index();
            $table->string('status_note', 500)->nullable();
            // minor units
            $table->integer('cost')->nullable();
            $table->integer('customer_price')->nullable();
            $table->string('currency', 3)->nullable();
            $table->string('booked_by', 16)->default('person');
            $table->uuid('booked_by_uuid')->nullable();
            $table->json('driver')->nullable();
            $table->json('position')->nullable();
            $table->json('events')->nullable();
            $table->json('meta')->nullable();
            $table->timestamp('arrives_at')->nullable();
            $table->timestamp('status_at')->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('carrier_bookings');
    }
};
