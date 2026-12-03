<?php

require_once __DIR__ . '/covOrdersHarness.php';

use Fleetbase\FleetOps\Jobs\SendTrackingLinkOnStart;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Observers\OrderObserver;
use Fleetbase\FleetOps\Support\NavigatorSettings;
use Fleetbase\Models\Setting;
use Fleetbase\TestSupport\DispatchRecorder;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Support\Facades\Cache;

if (!function_exists('covOrders_obWorld')) {
    /** An order of an organisation that sends the tracking link when an order starts. */
    function covOrders_obWorld(bool $sendsLink = true): Order
    {
        covOrders_db();
        app()->instance('cache', new Repository(new ArrayStore()));
        Cache::clearResolvedInstances();
        Setting::withoutEvents(fn () => NavigatorSettings::save('company-1', ['autoSendTrackingLink' => $sendsLink]));
        covOrders_insert('orders', ['uuid' => 'order-1', 'public_id' => 'order_one', 'company_uuid' => 'company-1', 'status' => 'dispatched', 'started' => 0]);

        return Order::where('uuid', 'order-1')->first();
    }
}

if (!function_exists('covOrders_obChange')) {
    /** The order as the observer sees it after an update that changed these attributes. */
    function covOrders_obChange(Order $order, array $attributes): Order
    {
        $order->forceFill($attributes);
        $order->syncChanges();

        return $order;
    }
}

if (!function_exists('covOrders_obLinks')) {
    function covOrders_obLinks(): array
    {
        return array_values(array_filter(DispatchRecorder::$dispatched, fn ($job) => $job['job'] === SendTrackingLinkOnStart::class));
    }
}

afterEach(function () {
    DispatchRecorder::$failure = null;
});

test('the time an order was given to its driver is stamped when the driver changes, and cleared without one', function () {
    $order = covOrders_obWorld();
    $order->forceFill(['driver_assigned_uuid' => 'driver-1']);
    (new OrderObserver())->saving($order);
    expect($order->driver_assigned_at->toDateString())->toBe(now()->toDateString());

    $order->syncOriginal();
    $order->forceFill(['driver_assigned_uuid' => null]);
    (new OrderObserver())->saving($order);
    expect($order->driver_assigned_at)->toBeNull();

    // Nothing else stamps it.
    $order->syncOriginal();
    $order->forceFill(['driver_assigned_at' => '2026-12-01 09:00:00', 'status' => 'started']);
    (new OrderObserver())->saving($order);
    expect($order->driver_assigned_at->toDateTimeString())->toBe('2026-12-01 09:00:00');
});

test('a started order queues the customer\'s tracking link once, when the organisation asks for it', function () {
    $order                        = covOrders_obWorld();
    DispatchRecorder::$dispatched = [];

    (new OrderObserver())->updated(covOrders_obChange($order, ['started' => 1]));
    expect(covOrders_obLinks())->toBe([['job' => SendTrackingLinkOnStart::class, 'arguments' => ['order-1']]]);

    // Not on an update that does not start it.
    $order->syncOriginal();
    (new OrderObserver())->updated(covOrders_obChange($order, ['notes' => 'x']));
    expect(covOrders_obLinks())->toHaveCount(1);

    $quiet                        = covOrders_obWorld(false);
    DispatchRecorder::$dispatched = [];
    (new OrderObserver())->updated(covOrders_obChange($quiet, ['started' => 1]));
    expect(covOrders_obLinks())->toBe([]);
});

test('a link that cannot be queued never fails the start', function () {
    $order                        = covOrders_obWorld();
    DispatchRecorder::$dispatched = [];
    DispatchRecorder::$failure    = new RuntimeException('Queue is down.');

    (new OrderObserver())->updated(covOrders_obChange($order, ['started' => 1]));
    DispatchRecorder::$failure = null;
    expect(covOrders_obLinks())->toBe([])
        ->and($order->started)->toBeTruthy();
});

test('a chat that cannot be marked finished never fails the finish', function () {
    $order = covOrders_obWorld();
    covOrders_insert('chat_channels', ['uuid' => 'channel-1', 'company_uuid' => 'company-1', 'name' => 'Order order_one']);
    $order->forceFill(['chat_channel_uuid' => 'channel-1']);
    Illuminate\Database\Eloquent\Model::resolveConnection()->getSchemaBuilder()->drop('chat_channels');

    (new OrderObserver())->updated(covOrders_obChange($order, ['status' => 'canceled']));
    expect($order->status)->toBe('canceled');
});
