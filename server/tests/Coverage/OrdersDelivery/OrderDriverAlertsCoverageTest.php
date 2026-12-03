<?php

require_once __DIR__ . '/covOrdersHarness.php';

use Fleetbase\FleetOps\Events\OrderDriverAssigned;
use Fleetbase\FleetOps\Http\Resources\v1\WorkOrder as WorkOrderResource;
use Fleetbase\FleetOps\Listeners\HandleOrderDriverAssigned;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\WorkOrder;
use Fleetbase\FleetOps\Notifications\OrderAssigned;
use Fleetbase\FleetOps\Notifications\OrderDispatched;
use Fleetbase\FleetOps\Notifications\OrderPing;
use Fleetbase\FleetOps\Support\OrderDriverPushes;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Support\Facades\Cache;

if (!function_exists('covOrders_alWorld')) {
    /** An order assigned to a driver, with a pickup and two items, and pushes remembered in memory. */
    function covOrders_alWorld(): object
    {
        covOrders_db(['entities' => ['payload_uuid'], 'orders' => ['adhoc']]);
        app()->instance('cache', new Repository(new ArrayStore()));
        Cache::clearResolvedInstances();
        covOrders_insert('users', ['uuid' => 'user-driver', 'public_id' => 'user_driver', 'company_uuid' => 'company-1', 'name' => 'Jamie Driver', 'type' => 'driver']);
        covOrders_insert('drivers', ['uuid' => 'driver-1', 'public_id' => 'driver_one', 'company_uuid' => 'company-1', 'user_uuid' => 'user-driver']);
        covOrders_insert('tracking_numbers', ['uuid' => 'tn-1', 'public_id' => 'tracking_one', 'company_uuid' => 'company-1', 'tracking_number' => 'PB123']);
        covOrders_place(['uuid' => 'place-1', 'public_id' => 'place_one', 'name' => 'Poole Depot', 'street1' => '1 Quay Street']);
        covOrders_insert('payloads', ['uuid' => 'payload-1', 'company_uuid' => 'company-1', 'pickup_uuid' => 'place-1']);
        covOrders_insert('entities', ['uuid' => 'entity-1', 'company_uuid' => 'company-1', 'payload_uuid' => 'payload-1']);
        covOrders_insert('entities', ['uuid' => 'entity-2', 'company_uuid' => 'company-1', 'payload_uuid' => 'payload-1']);
        covOrders_insert('orders', ['uuid' => 'order-1', 'public_id' => 'order_one', 'company_uuid' => 'company-1', 'payload_uuid' => 'payload-1', 'tracking_number_uuid' => 'tn-1', 'driver_assigned_uuid' => 'driver-1', 'adhoc' => 0, 'status' => 'created']);

        return (object) ['order' => Order::where('uuid', 'order-1')->first(), 'driver' => Driver::where('uuid', 'driver-1')->first()];
    }
}

afterEach(function () {
    app()->instance('cache', new Repository(new ArrayStore()));
    Cache::clearResolvedInstances();
});

test('the driver hears that an order was assigned or dispatched once, however many roads it comes by', function () {
    $w = covOrders_alWorld();

    $assigned = new OrderAssigned($w->order);
    expect($assigned->via($w->driver))->not->toBe([])
        ->and($assigned->via($w->driver))->toBe([]);

    $dispatched = new OrderDispatched($w->order);
    expect($dispatched->via($w->driver))->not->toBe([])
        ->and($dispatched->via($w->driver))->toBe([]);
});

test('an assignment that goes out with its dispatch leaves the telling to the dispatch', function () {
    $w        = covOrders_alWorld();
    $listener = new class extends HandleOrderDriverAssigned {
        public array $told = [];

        protected function notifyAssignedDriver(Driver $driver, Order $order): void
        {
            $this->told[] = [$driver->uuid, $order->uuid];
        }
    };
    $event = (new ReflectionClass(OrderDriverAssigned::class))->newInstanceWithoutConstructor();
    foreach (['modelClassNamespace' => Order::class, 'modelUuid' => 'order-1'] as $property => $value) {
        $reflection = new ReflectionProperty($event, $property);
        $reflection->setValue($event, $value);
    }

    $listener->handle($event);
    expect($listener->told)->toBe([['driver-1', 'order-1']]);

    $listener->told = [];
    OrderDriverPushes::dispatching($w->order);
    $listener->handle($event);
    expect($listener->told)->toBe([]);
});

test('an offer says where it starts and how many items it carries, or neither when it cannot say', function () {
    $w    = covOrders_alWorld();
    $ping = new OrderPing($w->order, 1500);
    expect($ping->title)->toBe('New order at Poole Depot')
        ->and($ping->message)->toEndWith(' · 2 items');

    Fleetbase\FleetOps\Models\Entity::where('uuid', 'entity-2')->delete();
    expect((new OrderPing(Order::where('uuid', 'order-1')->first()))->message)->toBe('New order is available for pickup. · 1 item');

    $bare = (new Order())->forceFill(['uuid' => 'order-bare', 'public_id' => 'order_bare']);
    $ping = new OrderPing($bare);
    expect($ping->title)->toBe('New incoming order!')
        ->and($ping->message)->toBe('New order is available for pickup.');
});

test('a work order\'s issue that has gone is not linked', function () {
    covOrders_alWorld();
    $workOrder = new WorkOrder();
    $workOrder->forceFill(['uuid' => 'wo-1', 'meta' => ['issue_uuid' => 'issue-gone']]);

    expect(covOrders_call(new WorkOrderResource($workOrder), 'issueLink'))->toBeNull();
});
