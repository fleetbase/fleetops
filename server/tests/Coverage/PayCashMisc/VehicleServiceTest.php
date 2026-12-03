<?php

require_once __DIR__ . '/CovPaySupport.php';

use Fleetbase\FleetOps\Http\Controllers\Api\v1\VehicleServiceController;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

afterEach(function () {
    covPay_events(false);
    Carbon::setTestNow();
    app()->instance('request', Request::create('/'));
});

if (!function_exists('covPay_serviceWorld')) {
    function covPay_serviceWorld(): Illuminate\Database\SQLiteConnection
    {
        Carbon::setTestNow(Carbon::parse('2026-12-02 12:00:00', 'UTC'));
        $db = covPay_boot([
            'maintenance_schedules' => ['public_id', 'company_uuid', 'subject_type', 'subject_uuid', 'default_assignee_type', 'default_assignee_uuid', 'name', 'type', 'status', 'interval_method', 'interval_value', 'interval_unit', 'interval_distance', 'interval_engine_hours', 'last_service_date', 'last_service_odometer', 'next_due_date', 'next_due_odometer', 'next_due_engine_hours', 'reminder_offsets', 'meta'],
        ]);
        covPay_driver($db, 'ann', ['vehicle_uuid' => 'vehicle-1']);
        $db->table('vehicles')->insert([
            ['uuid' => 'vehicle-1', 'public_id' => 'vehicle_one', 'company_uuid' => covPay_COMPANY, 'odometer' => '50000', 'odometer_unit' => 'mi'],
            ['uuid' => 'vehicle-2', 'public_id' => 'vehicle_two', 'company_uuid' => covPay_COMPANY, 'odometer' => null, 'odometer_unit' => null],
        ]);
        $schedule = fn (string $key, string $vehicle, array $values) => array_merge([
            'uuid'              => 'ms-' . $key, 'public_id' => 'ms_' . $key, 'company_uuid' => covPay_COMPANY, 'subject_type' => 'fleet-ops:vehicle', 'subject_uuid' => $vehicle,
            'name'              => 'Service ' . strtoupper($key), 'type' => 'preventive', 'status' => 'active', 'interval_method' => 'time', 'interval_value' => '3', 'interval_unit' => 'months',
            'interval_distance' => null, 'interval_engine_hours' => null, 'last_service_date' => null, 'last_service_odometer' => null,
            'next_due_date'     => null, 'next_due_odometer' => null, 'next_due_engine_hours' => null,
        ], $values);
        $db->table('maintenance_schedules')->insert([
            $schedule('far', 'vehicle-1', ['next_due_odometer' => '90000', 'interval_method' => 'distance', 'interval_distance' => '10000']),
            $schedule('b', 'vehicle-1', ['next_due_date' => '2026-12-12 00:00:00', 'next_due_odometer' => '55000']),
            $schedule('overdue', 'vehicle-1', ['next_due_date' => '2026-11-30 00:00:00', 'last_service_date' => '2026-08-30 09:00:00', 'last_service_odometer' => '41000']),
            $schedule('c', 'vehicle-1', ['next_due_date' => '2026-12-12 00:00:00', 'next_due_odometer' => '52000']),
            $schedule('miles', 'vehicle-1', ['next_due_odometer' => '49000', 'interval_method' => 'distance']),
            $schedule('paused', 'vehicle-1', ['status' => 'paused', 'next_due_date' => '2026-11-01 00:00:00']),
            $schedule('other', 'vehicle-2', ['next_due_date' => '2027-01-01 00:00:00', 'next_due_odometer' => '1000']),
        ]);

        return $db;
    }
}

test('a vehicle\'s active schedules come soonest due first, with how far off each is', function () {
    covPay_serviceWorld();

    $body = covPay_json((new VehicleServiceController())->index('vehicle_one'));
    $rows = array_map(fn ($s) => [$s['id'], $s['is_due'], $s['due_in_days'], $s['due_in_distance']], $body['schedules']);

    // Due now first (by date before by distance alone), then the nearer date, then the nearer distance.
    expect($rows)->toBe([
        ['ms_overdue', true, -2, null],
        ['ms_miles', true, null, -1000],
        ['ms_c', false, 10, 2000],
        ['ms_b', false, 10, 5000],
        ['ms_far', false, null, 40000],
    ])
        ->and($body['next']['id'])->toBe('ms_overdue')
        ->and($body['next'])->toMatchArray([
            'name'                  => 'Service OVERDUE',
            'type'                  => 'preventive',
            'status'                => 'active',
            'interval_method'       => 'time',
            'interval_value'        => '3',
            'interval_unit'         => 'months',
            'last_service_date'     => '2026-08-30',
            'last_service_odometer' => '41000',
            'next_due_date'         => '2026-11-30',
            'odometer'              => 50000,
            'odometer_unit'         => 'mi',
        ])
        ->and($body['schedules'][4]['next_due_date'])->toBeNull()
        ->and($body['schedules'][4]['last_service_date'])->toBeNull();
});

test('a vehicle with no reading counts no distance, and an unknown or someone else\'s vehicle is not found', function () {
    covPay_serviceWorld();

    $other = covPay_json((new VehicleServiceController())->index('vehicle-2'));
    expect($other['schedules'])->toHaveCount(1)
        ->and($other['next'])->toMatchArray(['id' => 'ms_other', 'odometer' => null, 'odometer_unit' => 'km', 'due_in_days' => 30, 'due_in_distance' => null, 'is_due' => false]);

    expect((new VehicleServiceController())->index('vehicle_nope')->getStatusCode())->toBe(404);

    session(['user' => 'user-ann']);
    covPay_personRequest();
    expect((new VehicleServiceController())->index('vehicle_two')->getStatusCode())->toBe(404)
        ->and((new VehicleServiceController())->index('vehicle_one')->getStatusCode())->toBe(200);
});
