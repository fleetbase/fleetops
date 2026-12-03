<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Named ways of paying drivers ("Contractors", "Employed couriers", "Salaried").
 *
 * Each company has one default plan, which pays every driver who isn't put on
 * another. `rule` is the whole pay rule (base, extras, limits, bonuses; see
 * Support\DriverPayPlans::normalizeRule); `shows_pay` false is a salaried plan:
 * no pay per job, and its drivers don't see Earnings in the app.
 *
 * A driver's plan is `drivers.driver_pay_plan_uuid` (null: the default). Pay a
 * job earned is worked out when it finishes and kept on the order
 * (`orders.meta.driver_pay`), so changing a plan never changes finished jobs.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('driver_pay_plans')) {
            Schema::create('driver_pay_plans', function (Blueprint $table) {
                $table->increments('id');
                $table->uuid('uuid')->unique();
                $table->string('public_id', 191)->nullable()->unique();
                $table->uuid('company_uuid')->nullable()->index();
                $table->string('name');
                $table->text('description')->nullable();
                $table->boolean('is_default')->default(false);
                $table->boolean('shows_pay')->default(true);
                $table->json('rule')->nullable();
                $table->uuid('updated_by_uuid')->nullable();
                $table->timestamps();
                $table->softDeletes();

                $table->index(['company_uuid', 'is_default'], 'driver_pay_plans_company_default_index');
            });
        }

        Schema::table('drivers', function (Blueprint $table) {
            if (!Schema::hasColumn('drivers', 'driver_pay_plan_uuid')) {
                $table->uuid('driver_pay_plan_uuid')->nullable()->index()->after('vendor_type');
            }
        });
    }

    public function down(): void
    {
        Schema::table('drivers', function (Blueprint $table) {
            if (Schema::hasColumn('drivers', 'driver_pay_plan_uuid')) {
                $table->dropIndex(['driver_pay_plan_uuid']);
                $table->dropColumn('driver_pay_plan_uuid');
            }
        });
        Schema::dropIfExists('driver_pay_plans');
    }
};
