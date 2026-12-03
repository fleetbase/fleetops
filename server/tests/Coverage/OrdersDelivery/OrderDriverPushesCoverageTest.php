<?php

require_once __DIR__ . '/covOrdersHarness.php';

use Fleetbase\FleetOps\Models\Contact;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Support\OrderDriverPushes;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Support\Facades\Cache;

if (!function_exists('covOrders_dpCache')) {
    /** The cache the pushes are remembered in: a working one, or one that is down. */
    function covOrders_dpCache(bool $down = false): void
    {
        app()->instance('cache', $down ? new class {
            public function __call($method, $arguments)
            {
                throw new RuntimeException('Cache is down.');
            }
        } : new Repository(new ArrayStore()));
        Cache::clearResolvedInstances();
    }
}

if (!function_exists('covOrders_dpOrder')) {
    function covOrders_dpOrder(): Order
    {
        $order = new Order();
        $order->forceFill(['uuid' => 'order-1', 'driver_assigned_uuid' => 'driver-1']);

        return $order;
    }
}

if (!function_exists('covOrders_dpDriver')) {
    function covOrders_dpDriver(string $uuid): Driver
    {
        $driver = new Driver();
        $driver->forceFill(['uuid' => $uuid]);

        return $driver;
    }
}

afterEach(function () {
    covOrders_dpCache();
});

test('a dispatch covers telling the driver it is going to, and only them', function () {
    covOrders_dpCache();
    $order = covOrders_dpOrder();

    expect(OrderDriverPushes::dispatchCovers($order, covOrders_dpDriver('driver-1')))->toBeFalse();
    OrderDriverPushes::dispatching($order);
    expect(OrderDriverPushes::dispatchCovers($order, covOrders_dpDriver('driver-1')))->toBeTrue()
        ->and(OrderDriverPushes::dispatchCovers($order, covOrders_dpDriver('driver-2')))->toBeFalse()
        ->and(Cache::get('fleetops:order_driver_push:dispatching:order-1'))->toBe('driver-1');
});

test('the same push goes to a driver once in the window; everyone else always hears', function () {
    covOrders_dpCache();
    $order  = covOrders_dpOrder();
    $driver = covOrders_dpDriver('driver-1');

    expect(OrderDriverPushes::firstFor('assigned', $order, $driver))->toBeTrue()
        ->and(OrderDriverPushes::firstFor('assigned', $order, $driver))->toBeFalse()
        ->and(OrderDriverPushes::firstFor('dispatched', $order, $driver))->toBeTrue()
        ->and(OrderDriverPushes::firstFor('assigned', $order, covOrders_dpDriver('driver-2')))->toBeTrue()
        ->and(OrderDriverPushes::firstFor('assigned', $order, new Contact()))->toBeTrue()
        ->and(OrderDriverPushes::firstFor('assigned', $order, new Contact()))->toBeTrue();
});

test('without the cache everything is sent and nothing fails', function () {
    covOrders_dpCache(true);
    $order  = covOrders_dpOrder();
    $driver = covOrders_dpDriver('driver-1');

    OrderDriverPushes::dispatching($order);
    expect(OrderDriverPushes::dispatchCovers($order, $driver))->toBeFalse()
        ->and(OrderDriverPushes::firstFor('assigned', $order, $driver))->toBeTrue()
        ->and(OrderDriverPushes::firstFor('assigned', $order, $driver))->toBeTrue();
});
