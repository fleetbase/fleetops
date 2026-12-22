<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Overflow rules: which orders go to a carrier when nobody of one's own
 * took them, to which accounts, and how much a rule may spend without
 * asking.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('carrier_rules')) {
            return;
        }

        Schema::create('carrier_rules', function (Blueprint $table) {
            $table->increments('id');
            $table->uuid('uuid')->unique();
            $table->string('public_id')->nullable()->unique();
            $table->uuid('company_uuid')->index();
            $table->string('name');
            $table->boolean('is_enabled')->default(true);
            $table->integer('sort')->default(0);
            // minutes an order waits for a driver of one's own before the rule looks at it
            $table->integer('wait_minutes')->default(15);
            $table->json('conditions')->nullable();
            // carrier account ids in the order they are tried; empty: every account that is on
            $table->json('accounts')->nullable();
            $table->string('pick', 16)->default('cheapest');
            // minor units; null: every booking is asked about
            $table->integer('approval_limit')->nullable();
            // minor units; null: no ceiling
            $table->integer('daily_budget')->nullable();
            $table->string('currency', 3)->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('carrier_rules');
    }
};
