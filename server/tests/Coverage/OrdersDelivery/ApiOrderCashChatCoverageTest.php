<?php

require_once __DIR__ . '/covOrdersHarness.php';

use Fleetbase\FleetOps\Events\CashCollected;
use Fleetbase\FleetOps\Http\Controllers\Api\v1\OrderController;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Entity;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\Waypoint;
use Fleetbase\FleetOps\Support\NavigatorSettings;
use Fleetbase\Models\Setting;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Http\Request;

if (!function_exists('Fleetbase\\FleetOps\\Http\\Controllers\\Api\\v1\\report')) {
    // report() is a foundation helper; what failed is recorded here instead.
    eval('namespace Fleetbase\\FleetOps\\Http\\Controllers\\Api\\v1; function report($e) { \\covOrders_Recorder::$reported[] = $e; }');
}

if (!function_exists('covOrders_acWorld')) {
    /** A cash-on-delivery order of the driver's, an order of another driver's, and one without a driver or cash. */
    function covOrders_acWorld(): object
    {
        covOrders_db(['payloads' => ['cod_amount', 'cod_currency'], 'entities' => ['payload_uuid', 'tracking_number_uuid'], 'tracking_numbers' => ['tracking_number', 'owner_uuid']]);
        app()->instance('cache', new Repository(new ArrayStore()));
        Illuminate\Support\Facades\Cache::clearResolvedInstances();
        covOrders_insert('companies', ['uuid' => 'company-1', 'public_id' => 'company_one', 'name' => 'Purbeck Couriers', 'owner_uuid' => 'user-1']);
        covOrders_insert('users', ['uuid' => 'user-1', 'public_id' => 'user_one', 'company_uuid' => 'company-1', 'name' => 'Dana Admin', 'type' => 'admin']);
        foreach (['1' => 'Jamie Driver', '2' => 'Sam Other'] as $id => $name) {
            covOrders_insert('users', ['uuid' => 'user-driver-' . $id, 'public_id' => 'user_driver_' . $id, 'company_uuid' => 'company-1', 'name' => $name, 'type' => 'driver']);
            covOrders_insert('drivers', ['uuid' => 'driver-' . $id, 'public_id' => 'driver_' . $id, 'company_uuid' => 'company-1', 'user_uuid' => 'user-driver-' . $id]);
        }
        covOrders_insert('payloads', ['uuid' => 'payload-cod', 'company_uuid' => 'company-1', 'cod_amount' => 2500, 'cod_currency' => 'GBP']);
        covOrders_insert('payloads', ['uuid' => 'payload-free', 'company_uuid' => 'company-1']);
        covOrders_insert('orders', ['uuid' => 'order-1', 'public_id' => 'order_one', 'company_uuid' => 'company-1', 'payload_uuid' => 'payload-cod', 'driver_assigned_uuid' => 'driver-1', 'meta' => json_encode(['note' => 'keep'])]);
        covOrders_insert('orders', ['uuid' => 'order-2', 'public_id' => 'order_two', 'company_uuid' => 'company-1', 'payload_uuid' => 'payload-cod', 'driver_assigned_uuid' => 'driver-2']);
        covOrders_insert('orders', ['uuid' => 'order-3', 'public_id' => 'order_three', 'company_uuid' => 'company-1', 'payload_uuid' => 'payload-free']);

        return (object) ['driver' => Driver::where('uuid', 'driver-1')->first()];
    }
}

if (!function_exists('covOrders_acAsk')) {
    /** The status and body of a call, as the driver's own token when given one (false: a person token with no driver). */
    function covOrders_acAsk(string $method, string $id, array $input = [], Driver|false|null $driver = null): array
    {
        $request = Request::create('/v1/orders/' . $id, 'POST', $input);
        $request->attributes->set('fleetops.person_token', $driver !== null);
        $request->attributes->set('fleetops.token_driver', $driver ?: false);
        app()->instance('request', $request);
        $response = (new OrderController())->{$method}($id, $request);
        if ($response instanceof Illuminate\Http\Resources\Json\JsonResource) {
            return [200, $response];
        }

        return [$response->getStatusCode(), covOrders_apiBody($response)];
    }
}

test('cash is recorded only on an order with cash due, and by its own driver', function () {
    $w = covOrders_acWorld();

    expect(covOrders_acAsk('cashCollected', 'order_missing'))->toBe([404, ['error' => 'Order resource not found.']])
        ->and(covOrders_acAsk('cashCollected', 'order_three'))->toBe([422, ['error' => 'This order has no cash to collect.']])
        ->and(covOrders_acAsk('cashCollected', 'order_two', [], $w->driver))->toBe([403, ['error' => 'This order is not assigned to you.']])
        ->and(covOrders_acAsk('cashCollected', 'order_one', [], false))->toBe([403, ['error' => 'This order is not assigned to you.']])
        ->and(covOrders_acAsk('cashCollected', 'order_one', ['amount' => '-5'], $w->driver))->toBe([422, ['error' => 'The amount collected cannot be negative.']]);
});

test('the driver records what they took and the change given; dispatch can record or withdraw it', function () {
    $w = covOrders_acWorld();

    [$status, $body] = covOrders_acAsk('cashCollected', 'order_one', ['amount' => '£20.00', 'tendered' => 5000], $w->driver);
    expect($status)->toBe(200)
        ->and($body['id'])->toBe('order_one')
        ->and($body['cash_collected'])->toMatchArray(['amount' => 2000, 'due' => 2500, 'currency' => 'GBP', 'by' => 'driver_1', 'by_name' => 'Jamie Driver', 'tendered' => 5000, 'change' => 3000])
        ->and(Order::where('uuid', 'order-1')->first()->meta['note'])->toBe('keep')
        ->and(Order::where('uuid', 'order-1')->first()->meta['cash_collected']['amount'])->toBe(2000);
    if (defined('COVORDERS_OWNS_EVENT_FLEETBASE_FLEETOPS_HTTP_CONTROLLERS_API_V1')) {
        $event = collect(covOrders_Recorder::$events)->last(fn ($e) => $e instanceof CashCollected);
        expect($event)->not->toBeNull();
    }

    // Dispatch's key, the amount due, and what was tendered when it was not a number.
    [, $body] = covOrders_acAsk('cashCollected', 'order_two', ['tendered' => 'lots']);
    expect($body['cash_collected']['amount'])->toBe(2500)
        ->and($body['cash_collected']['by'])->toBeNull()
        ->and($body['cash_collected'])->not->toHaveKey('tendered');

    // Withdrawn, while whoever keeps the books cannot be told.
    covOrders_Recorder::$failEvents = true;
    [$status, $body]                = covOrders_acAsk('cashCollected', 'order_one', ['collected' => 'false'], $w->driver);
    covOrders_Recorder::$failEvents = false;
    expect($status)->toBe(200)
        ->and($body)->toBe(['id' => 'order_one', 'cash_collected' => null])
        ->and(Order::where('uuid', 'order-1')->first()->meta)->toBe(['note' => 'keep']);
});

test('the dispatch chat of an order is for its driver, once it has one', function () {
    $w = covOrders_acWorld();

    expect(covOrders_acAsk('chatChannel', 'order_missing'))->toBe([404, ['error' => 'Order resource not found.']])
        ->and(covOrders_acAsk('chatChannel', 'order_two', [], $w->driver))->toBe([403, ['error' => 'This order is not assigned to you.']])
        ->and(covOrders_acAsk('chatChannel', 'order_three'))->toBe([409, ['error' => 'This order has no driver to chat with yet.']]);

    [$status, $resource] = covOrders_acAsk('chatChannel', 'order_one', [], $w->driver);
    expect($status)->toBe(200)
        ->and($resource->resource->meta['order_public_id'])->toBe('order_one')
        ->and($resource->resource->meta['kind'])->toBe('driver');

    // Dispatch's key opens the same thread, as the order's driver.
    [, $again] = covOrders_acAsk('chatChannel', 'order_one');
    expect($again->resource->uuid)->toBe($resource->resource->uuid);
});

test('a scanned code names the item or waypoint of this order it is on, and nothing of another', function () {
    covOrders_acWorld();
    covOrders_insert('entities', ['uuid' => 'entity-1', 'public_id' => 'entity_one', 'company_uuid' => 'company-1', 'payload_uuid' => 'payload-cod']);
    covOrders_insert('entities', ['uuid' => 'entity-gone', 'public_id' => 'entity_gone', 'company_uuid' => 'company-1', 'payload_uuid' => 'payload-cod', 'deleted_at' => '2026-12-01 00:00:00']);
    covOrders_insert('entities', ['uuid' => 'entity-other', 'public_id' => 'entity_other', 'company_uuid' => 'company-1', 'payload_uuid' => 'payload-free']);
    covOrders_insert('waypoints', ['uuid' => 'waypoint-1', 'public_id' => 'waypoint_one', 'company_uuid' => 'company-1', 'payload_uuid' => 'payload-cod']);
    $order      = Order::where('uuid', 'order-1')->first();
    $controller = new OrderController();

    expect(covOrders_call($controller, 'scannedSubjectOnOrder', $order, 'entity-1'))->toBeInstanceOf(Entity::class)
        ->and(covOrders_call($controller, 'scannedSubjectOnOrder', $order, 'entity-1')->uuid)->toBe('entity-1')
        ->and(covOrders_call($controller, 'scannedSubjectOnOrder', $order, 'waypoint-1'))->toBeInstanceOf(Waypoint::class)
        ->and(covOrders_call($controller, 'scannedSubjectOnOrder', $order, 'entity-gone'))->toBeNull()
        ->and(covOrders_call($controller, 'scannedSubjectOnOrder', $order, 'entity-other'))->toBeNull()
        ->and(covOrders_call($controller, 'scannedSubjectOnOrder', $order, ['entity-1']))->toBeNull()
        ->and(covOrders_call($controller, 'scannedSubjectOnOrder', Order::where('uuid', 'order-3')->first()->forceFill(['payload_uuid' => null]), 'entity-1'))->toBeNull();
});

test('the order type\'s name, and whether a driver\'s own token may dispatch', function () {
    $w = covOrders_acWorld();
    covOrders_insert('order_configs', ['uuid' => 'config-1', 'public_id' => 'order_config_one', 'company_uuid' => 'company-1', 'name' => 'Parcel', 'key' => 'parcel']);
    $controller = new OrderController();

    expect(covOrders_call($controller, 'orderConfigName', (new Order())->forceFill(['order_config_uuid' => 'config-1'])))->toBe('Parcel')
        ->and(covOrders_call($controller, 'orderConfigName', new Order()))->toBeNull();

    $as = function (?Driver $driver) {
        $request = Request::create('/');
        $request->attributes->set('fleetops.person_token', $driver !== null);
        $request->attributes->set('fleetops.token_driver', $driver ?: false);
        app()->instance('request', $request);
    };

    $as($w->driver);
    Setting::withoutEvents(fn () => NavigatorSettings::save('company-1', ['allowDriverDispatch' => false]));
    expect(covOrders_call($controller, 'driverMayNotDispatch', 'company-1'))->toBeTrue()
        ->and(covOrders_call($controller, 'driverMayNotDispatch', null))->toBeTrue();
    Setting::withoutEvents(fn () => NavigatorSettings::save('company-1', ['allowDriverDispatch' => true]));
    expect(covOrders_call($controller, 'driverMayNotDispatch', 'company-1'))->toBeFalse();

    $as(null);
    expect(covOrders_call($controller, 'driverMayNotDispatch', 'company-1'))->toBeFalse();
});
