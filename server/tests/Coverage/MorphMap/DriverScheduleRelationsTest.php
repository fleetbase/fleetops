<?php

require_once __DIR__ . '/../DriverTime/CovDriverTimeHarness.php';

use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Relations\MorphManyEveryName;
use Fleetbase\FleetOps\Models\Relations\MorphOneEveryName;
use Fleetbase\FleetOps\Providers\FleetOpsServiceProvider;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Carbon;

/*
 * The platform stores a driver's schedules under the class, while a driver writes
 * under its first alias, so Laravel's single-name match found none of them. Each
 * of the driver's schedule relations now finds rows under any of its names.
 */

beforeEach(function () {
    covDriverTime_Db::boot();
    Relation::morphMap([], false);
    (new FleetOpsServiceProvider(app()))->registerMorphMap();
    Carbon::setTestNow(Carbon::parse('2026-12-03 10:00:00'));

    covDriverTime_Db::insert('drivers', ['uuid' => 'driver-1', 'public_id' => 'driver_one', 'company_uuid' => 'company-1', 'status' => 'active', 'online' => 0]);
    covDriverTime_Db::insert('drivers', ['uuid' => 'driver-2', 'public_id' => 'driver_two', 'company_uuid' => 'company-1', 'status' => 'active', 'online' => 0]);

    // One driver's rows under each name it can be stored under, and another driver's row.
    foreach (['Fleetbase\\FleetOps\\Models\\Driver', 'Fleetbase\\Models\\Driver', 'fleet-ops:driver'] as $i => $type) {
        covDriverTime_Db::insert('schedules', ['uuid' => "schedule-{$i}", 'public_id' => "schedule_{$i}", 'company_uuid' => 'company-1', 'subject_uuid' => 'driver-1', 'subject_type' => $type, 'name' => "Rota {$i}", 'status' => 'active']);
        covDriverTime_Db::insert('schedule_availability', ['uuid' => "availability-{$i}", 'subject_uuid' => 'driver-1', 'subject_type' => $type, 'start_at' => '2026-12-04 08:00:00', 'end_at' => '2026-12-04 17:00:00', 'is_available' => 1]);
    }
    covDriverTime_Db::insert('schedules', ['uuid' => 'schedule-other', 'public_id' => 'schedule_other', 'company_uuid' => 'company-1', 'subject_uuid' => 'driver-2', 'subject_type' => 'Fleetbase\\FleetOps\\Models\\Driver', 'name' => 'Not theirs', 'status' => 'active']);
    covDriverTime_Db::insert('schedules', ['uuid' => 'schedule-vehicle', 'public_id' => 'schedule_vehicle', 'company_uuid' => 'company-1', 'subject_uuid' => 'driver-1', 'subject_type' => 'Fleetbase\\FleetOps\\Models\\Vehicle', 'name' => 'A vehicle with the same uuid', 'status' => 'active']);

    covDriverTime_Db::insert('schedule_items', ['uuid' => 'item-now', 'public_id' => 'item_now', 'company_uuid' => 'company-1', 'assignee_uuid' => 'driver-1', 'assignee_type' => 'Fleetbase\\FleetOps\\Models\\Driver', 'start_at' => '2026-12-03 08:00:00', 'end_at' => '2026-12-03 16:00:00', 'status' => 'scheduled']);
    covDriverTime_Db::insert('schedule_items', ['uuid' => 'item-later', 'public_id' => 'item_later', 'company_uuid' => 'company-1', 'assignee_uuid' => 'driver-1', 'assignee_type' => 'fleet-ops:driver', 'start_at' => '2026-12-05 08:00:00', 'end_at' => '2026-12-05 16:00:00', 'status' => 'scheduled']);
});

afterEach(function () {
    Carbon::setTestNow();
});

function driverScheduleRelations_driver(string $uuid = 'driver-1'): Driver
{
    return Driver::withoutGlobalScopes()->where('uuid', $uuid)->firstOrFail();
}

test('a driver finds its schedules, shifts and availability under every name they are stored under', function () {
    $driver = driverScheduleRelations_driver();

    expect($driver->schedules())->toBeInstanceOf(MorphManyEveryName::class)
        ->and($driver->schedules()->pluck('uuid')->sort()->values()->all())->toBe(['schedule-0', 'schedule-1', 'schedule-2'])
        ->and($driver->availabilities()->count())->toBe(3)
        ->and($driver->scheduleItems()->pluck('uuid')->sort()->values()->all())->toBe(['item-later', 'item-now'])
        ->and($driver->currentShift())->toBeInstanceOf(MorphOneEveryName::class)
        ->and($driver->currentShift()->first()?->uuid)->toBe('item-now')
        ->and($driver->activeShiftFor(Carbon::parse('2026-12-05'))?->uuid)->toBe('item-later')
        ->and($driver->schedules()->morphNames())->toBe(['Fleetbase\\Models\\Driver', 'Fleetbase\\FleetOps\\Models\\Driver', '\\Fleetbase\\Models\\Driver', 'fleet-ops:driver']);
});

test('eager loading and whereHas match every name too, and only the driver\'s own rows', function () {
    $drivers = Driver::withoutGlobalScopes()->with(['schedules', 'currentShift'])->orderBy('uuid')->get();

    expect($drivers->firstWhere('uuid', 'driver-1')->schedules->pluck('uuid')->sort()->values()->all())->toBe(['schedule-0', 'schedule-1', 'schedule-2'])
        ->and($drivers->firstWhere('uuid', 'driver-1')->currentShift?->uuid)->toBe('item-now')
        ->and($drivers->firstWhere('uuid', 'driver-2')->schedules->pluck('uuid')->all())->toBe(['schedule-other'])
        ->and($drivers->firstWhere('uuid', 'driver-2')->currentShift)->toBeNull()
        ->and(Driver::withoutGlobalScopes()->whereHas('scheduleItems')->pluck('uuid')->all())->toBe(['driver-1'])
        ->and(Driver::withoutGlobalScopes()->whereHas('schedules', fn ($query) => $query->where('name', 'Rota 2'))->pluck('uuid')->all())->toBe(['driver-1']);
});

test('a row made through the relation is written under the name the driver writes under', function () {
    $driver = driverScheduleRelations_driver('driver-2');
    $made   = $driver->availabilities()->make(['start_at' => '2026-12-06 08:00:00', 'end_at' => '2026-12-06 12:00:00']);

    expect($made->subject_type)->toBe('Fleetbase\\Models\\Driver')
        ->and($made->subject_uuid)->toBe('driver-2');
});
