<?php

require_once __DIR__ . '/CovDriverTimeHarness.php';

use Fleetbase\FleetOps\Support\DriverDaySummary;
use Illuminate\Support\Carbon;

afterEach(fn () => covDriverTime_Db::reset());

if (!function_exists('covDriverTime_dayWorld')) {
    /** Wednesday 3 June 2026 of a driver in London: two routes, loose orders, cash, duty and positions. */
    function covDriverTime_dayWorld(): Fleetbase\FleetOps\Models\Driver
    {
        covDriverTime_Db::boot();
        Carbon::setTestNow(Carbon::parse('2026-06-03 20:00:00'));
        $driver = covDriverTime_Db::seedDriver(['online' => 1, 'online_since' => '2026-06-03 06:30:00']);
        $insert = fn (string $table, array $row) => covDriverTime_Db::insert($table, $row);

        $insert('manifests', ['uuid' => 'm-1', 'company_uuid' => 'company-1', 'driver_uuid' => 'driver-1', 'scheduled_date' => '2026-06-03', 'status' => 'active', 'started_at' => '2026-06-03 07:00:00', 'total_distance_m' => 12000]);
        $insert('manifests', ['uuid' => 'm-2', 'company_uuid' => 'company-1', 'driver_uuid' => 'driver-1', 'scheduled_date' => '2026-06-03', 'status' => 'completed', 'completed_at' => '2026-06-03 15:00:00']);
        $insert('manifests', ['uuid' => 'm-3', 'company_uuid' => 'company-1', 'driver_uuid' => 'driver-1', 'scheduled_date' => '2026-06-03', 'status' => 'cancelled', 'total_distance_m' => 999]);
        $insert('manifests', ['uuid' => 'm-4', 'company_uuid' => 'company-1', 'driver_uuid' => 'driver-1', 'scheduled_date' => '2026-06-04', 'status' => 'active', 'total_distance_m' => 999]);

        $insert('manifest_stops', ['uuid' => 's-1', 'manifest_uuid' => 'm-1', 'order_uuid' => 'order-1', 'status' => 'completed', 'actual_arrival' => '2026-06-03 08:00:00']);
        $insert('manifest_stops', ['uuid' => 's-2', 'manifest_uuid' => 'm-1', 'order_uuid' => 'order-2', 'status' => 'skipped']);
        $insert('manifest_stops', ['uuid' => 's-3', 'manifest_uuid' => 'm-1', 'status' => 'pending']);

        $order = fn (string $uuid, array $row) => $insert('orders', array_merge(['uuid' => $uuid, 'company_uuid' => 'company-1', 'driver_assigned_uuid' => 'driver-1', 'status' => 'completed', 'updated_at' => '2026-06-03 12:00:00', 'tracking_number_uuid' => 'tn-' . $uuid], $row));
        $order('order-1', ['meta' => json_encode(['cash_collected' => ['amount' => 200]])]);
        $order('order-5', ['payload_uuid' => 'p-5', 'meta' => json_encode(['cash_collected' => ['amount' => 1500, 'currency' => 'GBP']])]);
        $order('order-8', ['payload_uuid' => 'p-8', 'meta' => json_encode(['cash_collected' => ['amount' => 0, 'currency' => 'GBP']])]);
        // Completed yesterday evening, touched today.
        $order('order-6', ['payload_uuid' => 'p-5']);
        // No completing status was recorded.
        $order('order-7', ['payload_uuid' => 'p-5']);
        // Still open.
        $order('order-2', ['status' => 'started']);

        $status = fn (string $tracking, array $row) => $insert('tracking_statuses', array_merge(['tracking_number_uuid' => $tracking], $row));
        $status('tn-order-1', ['complete' => 1, 'code' => 'DELIVERED', 'created_at' => '2026-06-03 08:05:00']);
        $status('tn-order-5', ['complete' => 0, 'code' => 'COMPLETED', 'created_at' => '2026-06-03 09:00:00']);
        $status('tn-order-8', ['complete' => 1, 'created_at' => '2026-06-03 10:00:00']);
        $status('tn-order-6', ['complete' => 1, 'created_at' => '2026-06-02 20:00:00']);
        $status('tn-order-7', ['complete' => 0, 'code' => 'STARTED', 'created_at' => '2026-06-03 09:00:00']);

        $insert('payloads', ['uuid' => 'p-5', 'pickup_uuid' => 'place-a', 'dropoff_uuid' => 'place-b', 'cod_payment_method' => 'cash', 'cod_amount' => 1500, 'cod_currency' => 'GBP']);
        $insert('payloads', ['uuid' => 'p-8', 'cod_payment_method' => 'cash', 'cod_amount' => 500, 'cod_currency' => '']);
        $insert('waypoints', ['uuid' => 'wp-1', 'payload_uuid' => 'p-5']);

        $insert('driver_duty_periods', ['uuid' => 'duty-1', 'driver_uuid' => 'driver-1', 'started_at' => '2026-06-03 06:30:00', 'ended_at' => '2026-06-03 16:30:00']);

        $position = fn (string $at, float $lat, float $lng) => $insert('positions', ['uuid' => 'pos-' . $at, 'subject_uuid' => 'driver-1', 'coordinates' => covDriverTime_Db::point($lat, $lng), 'created_at' => $at]);
        $position('2026-06-03 06:40:00', 51.0, -0.1);
        // Drift at the bay: under fifty metres.
        $position('2026-06-03 06:50:00', 51.0001, -0.1);
        $position('2026-06-03 07:00:00', 51.01, -0.1);
        $position('2026-06-03 07:05:00', 0.0, 0.0);
        $insert('positions', ['uuid' => 'pos-blank', 'subject_uuid' => 'driver-1', 'coordinates' => null, 'created_at' => '2026-06-03 07:07:00']);
        $position('2026-06-03 07:10:00', 51.02, -0.1);

        return $driver;
    }
}

test('a driver\'s day counts the routes, the loose orders, cash, time on duty and distance from stored records', function () {
    $driver = covDriverTime_dayWorld();

    $day = DriverDaySummary::for($driver, '2026-06-03', 'Europe/London');

    expect($day['driver'])->toBe('driver_one')
        ->and($day['date'])->toBe('2026-06-03')
        ->and($day['timezone'])->toBe('Europe/London')
        ->and($day['from']->toDateTimeString())->toBe('2026-06-02 23:00:00')
        ->and($day['to']->toDateTimeString())->toBe('2026-06-03 23:00:00')
        ->and($day['online'])->toBeTrue()
        ->and($day['online_since']->toDateTimeString())->toBe('2026-06-03 06:30:00')
        ->and($day['seconds_on_duty'])->toBe(36000)
        // One stop done on the route, plus the loose orders' two ends and one waypoint.
        ->and($day['waypoints'])->toBe(['completed' => 4, 'skipped' => 1, 'total' => 6])
        ->and($day['orders_completed'])->toBe(3)
        ->and($day['planned_distance_m'])->toBe(12000)
        ->and($day['distance_driven_m'])->toBeGreaterThan(2200)->toBeLessThan(2250)
        ->and($day['cash_on_delivery_due'])->toBe([
            ['currency' => 'GBP', 'amount' => 1500, 'orders' => 1],
            ['currency' => null, 'amount' => 500, 'orders' => 1],
        ])
        ->and($day['cash_on_delivery_collected'])->toBe([
            ['currency' => null, 'amount' => 200, 'orders' => 1],
            ['currency' => 'GBP', 'amount' => 1500, 'orders' => 1],
        ])
        ->and($day['first_activity_at']->toDateTimeString())->toBe('2026-06-03 06:30:00')
        ->and($day['last_activity_at']->toDateTimeString())->toBe('2026-06-03 16:30:00');
});

test('a day with nothing recorded says so with nulls and zeros, not estimates', function () {
    covDriverTime_Db::boot();
    Carbon::setTestNow(Carbon::parse('2026-06-03 20:00:00'));
    $driver = covDriverTime_Db::seedDriver([], ['timezone' => 'Asia/Tokyo']);
    covDriverTime_Db::insert('positions', ['subject_uuid' => 'driver-1', 'coordinates' => covDriverTime_Db::point(51, 0), 'created_at' => '2026-06-03 20:00:00']);

    // No date: today, in the driver's own timezone.
    $day = DriverDaySummary::for($driver, null, 'Not/AZone');

    expect($day['timezone'])->toBe('Asia/Tokyo')
        ->and($day['date'])->toBe('2026-06-04')
        ->and($day['seconds_on_duty'])->toBeNull()
        ->and($day['waypoints'])->toBe(['completed' => 0, 'skipped' => 0, 'total' => 0])
        ->and($day['orders_completed'])->toBe(0)
        ->and($day['planned_distance_m'])->toBeNull()
        ->and($day['distance_driven_m'])->toBeNull()
        ->and($day['cash_on_delivery_due'])->toBe([])
        ->and($day['cash_on_delivery_collected'])->toBe([])
        ->and($day['first_activity_at'])->toBeNull()
        ->and($day['last_activity_at'])->toBeNull();
});

test('orders completed with no payload count no waypoints and no cash due', function () {
    covDriverTime_Db::boot();
    Carbon::setTestNow(Carbon::parse('2026-06-03 20:00:00'));
    $driver = covDriverTime_Db::seedDriver();
    covDriverTime_Db::insert('orders', ['uuid' => 'order-1', 'company_uuid' => 'company-1', 'driver_assigned_uuid' => 'driver-1', 'status' => 'completed', 'updated_at' => '2026-06-03 12:00:00', 'tracking_number_uuid' => 'tn-1']);
    covDriverTime_Db::insert('tracking_statuses', ['tracking_number_uuid' => 'tn-1', 'complete' => 1, 'created_at' => '2026-06-03 12:00:00']);
    // Two fixes at the same spot: there, but no distance.
    covDriverTime_Db::insert('positions', ['subject_uuid' => 'driver-1', 'coordinates' => covDriverTime_Db::point(51, 0), 'created_at' => '2026-06-03 10:00:00']);
    covDriverTime_Db::insert('positions', ['subject_uuid' => 'driver-1', 'coordinates' => covDriverTime_Db::point(51, 0), 'created_at' => '2026-06-03 10:00:00']);

    $day = DriverDaySummary::for($driver, '2026-06-03', 'UTC');

    expect($day['orders_completed'])->toBe(1)
        ->and($day['waypoints'])->toBe(['completed' => 0, 'skipped' => 0, 'total' => 0])
        ->and($day['cash_on_delivery_due'])->toBe([])
        ->and($day['distance_driven_m'])->toBeNull()
        ->and($day['first_activity_at']->toDateTimeString())->toBe('2026-06-03 10:00:00');
});

test('the day is cut in the driver\'s timezone, else the organization\'s, the server\'s, else UTC', function () {
    covDriverTime_Db::boot();
    $driver   = covDriverTime_Db::seedDriver();
    $timezone = new ReflectionMethod(DriverDaySummary::class, 'timezoneOf');

    expect($timezone->invoke(null, $driver))->toBe('Europe/London');

    covDriverTime_Db::$connection->table('companies')->update(['timezone' => null]);
    config()->set('app.timezone', 'Europe/Paris');
    expect($timezone->invoke(null, covDriverTime_Db::driver('driver-1')))->toBe('Europe/Paris');

    config()->set('app.timezone', 'Nowhere');
    expect($timezone->invoke(null, covDriverTime_Db::driver('driver-1')))->toBe('UTC');
    config()->set('app.timezone', 'UTC');

    expect(DriverDaySummary::isTimezone(''))->toBeFalse()
        ->and(DriverDaySummary::isTimezone(null))->toBeFalse()
        ->and(DriverDaySummary::isTimezone('Europe/London'))->toBeTrue();
});
