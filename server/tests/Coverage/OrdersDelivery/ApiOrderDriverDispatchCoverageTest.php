<?php

require_once __DIR__ . '/covOrdersHarness.php';

use Fleetbase\FleetOps\Http\Controllers\Api\v1\OrderController;
use Fleetbase\FleetOps\Http\Requests\UpdateOrderRequest;
use Fleetbase\FleetOps\Models\DeliveryAttempt;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Support\NavigatorSettings;
use Fleetbase\Models\Setting;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Http\Request;

// Core's request expansion, which its service provider would add.
if (!Request::hasMacro('or')) {
    Request::macro('or', (new Fleetbase\Expansions\Request())->or());
}

if (!function_exists('covOrders_odFlow')) {
    function covOrders_odFlow(): array
    {
        return [
            'created'    => ['key' => 'created', 'code' => 'created', 'status' => 'Created', 'activities' => ['dispatched', 'started'], 'events' => []],
            'dispatched' => ['key' => 'dispatched', 'code' => 'dispatched', 'status' => 'Dispatched', 'activities' => ['started'], 'events' => []],
            'started'    => ['key' => 'started', 'code' => 'started', 'status' => 'Started', 'activities' => ['check', 'completed'], 'events' => []],
            'check'      => ['key' => 'check', 'code' => 'check', 'status' => 'Pre-trip check', 'require_inspection' => true, 'inspection_form' => 'form_pretrip', 'activities' => ['completed'], 'events' => []],
            'completed'  => ['key' => 'completed', 'code' => 'completed', 'status' => 'Completed', 'complete' => true, 'activities' => [], 'events' => []],
        ];
    }
}

if (!function_exists('covOrders_odWorld')) {
    /** The driver's orders of an organisation whose drivers may not dispatch: one waiting for dispatch, one under way, one being returned. */
    function covOrders_odWorld(bool $driversDispatch = false): object
    {
        covOrders_db([
            'purchase_rates'      => ['service_quote_uuid'],
            'service_quotes'      => [],
            'service_quote_items' => ['service_quote_uuid'],
            'entities'            => ['payload_uuid', 'tracking_number_uuid'],
            'delivery_attempts'   => ['order_uuid', 'outcome', 'status', 'number', 'reason', 'returned_at'],
            'categories'          => ['for', 'owner_uuid', 'owner_type', 'order', 'name'],
        ]);
        app()->instance('cache', new Repository(new ArrayStore()));
        Illuminate\Support\Facades\Cache::clearResolvedInstances();
        Setting::withoutEvents(fn () => NavigatorSettings::save('company-1', ['allowDriverDispatch' => $driversDispatch]));
        covOrders_insert('companies', ['uuid' => 'company-1', 'public_id' => 'company_one', 'name' => 'Purbeck Couriers']);
        covOrders_insert('users', ['uuid' => 'user-driver', 'public_id' => 'user_driver', 'company_uuid' => 'company-1', 'name' => 'Jamie Driver', 'type' => 'driver']);
        covOrders_insert('drivers', ['uuid' => 'driver-1', 'public_id' => 'driver_one', 'company_uuid' => 'company-1', 'user_uuid' => 'user-driver']);
        covOrders_insert('order_configs', ['uuid' => 'config-1', 'public_id' => 'order_config_one', 'company_uuid' => 'company-1', 'name' => 'Parcel', 'key' => 'parcel', 'namespace' => 'company:parcel', 'flow' => json_encode(covOrders_odFlow())]);
        covOrders_insert('inspection_forms', ['uuid' => 'form-1', 'public_id' => 'form_pretrip', 'company_uuid' => 'company-1', 'name' => 'Pre-trip', 'status' => 'published', 'published_at' => '2026-11-01 00:00:00']);
        covOrders_insert('payloads', ['uuid' => 'payload-1', 'company_uuid' => 'company-1']);
        covOrders_insert('payloads', ['uuid' => 'payload-2', 'company_uuid' => 'company-1']);
        $order = fn (string $id, array $more) => covOrders_insert('orders', array_merge(['uuid' => 'order-' . $id, 'public_id' => 'order_' . $id, 'company_uuid' => 'company-1', 'order_config_uuid' => 'config-1', 'driver_assigned_uuid' => 'driver-1', 'payload_uuid' => 'payload-1', 'status' => 'created'], $more));
        $order('waiting', []);
        $order('moving', ['status' => 'started', 'started' => 1, 'started_at' => '2026-12-02 08:00:00', 'dispatched' => 1, 'dispatched_at' => '2026-12-02 07:00:00']);
        $order('returning', ['status' => 'returning', 'started' => 1, 'started_at' => '2026-12-02 08:00:00', 'dispatched' => 1, 'dispatched_at' => '2026-12-02 07:00:00']);
        covOrders_insert('entities', ['uuid' => 'entity-1', 'public_id' => 'entity_one', 'company_uuid' => 'company-1', 'payload_uuid' => 'payload-1']);
        covOrders_insert('entities', ['uuid' => 'entity-other', 'public_id' => 'entity_other', 'company_uuid' => 'company-1', 'payload_uuid' => 'payload-2']);

        return (object) ['driver' => Driver::where('uuid', 'driver-1')->first()];
    }
}

if (!function_exists('covOrders_odRequest')) {
    function covOrders_odRequest(array $input = [], ?Driver $driver = null, string $class = Request::class): Request
    {
        $request = $class::create('/v1/orders', 'POST', $input);
        $request->attributes->set('fleetops.person_token', $driver !== null);
        $request->attributes->set('fleetops.token_driver', $driver ?: false);
        app()->instance('request', $request);

        return $request;
    }
}

if (!function_exists('covOrders_odAnswer')) {
    function covOrders_odAnswer($response): array
    {
        if ($response instanceof Illuminate\Http\Resources\Json\JsonResource) {
            return [200, $response->resource];
        }

        return [$response->getStatusCode(), covOrders_apiBody($response)];
    }
}

test('a driver\'s own token does not dispatch, nor start or move an order past dispatch, where drivers may not dispatch', function () {
    $w          = covOrders_odWorld();
    $controller = new OrderController();
    $refusal    = OrderController::DRIVER_DISPATCH_REFUSAL;

    covOrders_odRequest([], $w->driver);
    expect(covOrders_odAnswer($controller->dispatchOrder('order_waiting')))->toBe(covOrders_apiSame([403, ['error' => $refusal]]));

    $request = covOrders_odRequest(['dispatch' => true], $w->driver, UpdateOrderRequest::class);
    expect(covOrders_odAnswer($controller->update('order_waiting', $request)))->toBe(covOrders_apiSame([403, ['error' => $refusal]]));

    $request = covOrders_odRequest(['skip_dispatch' => true], $w->driver);
    expect(covOrders_odAnswer($controller->startOrder('order_waiting', $request)))->toBe(covOrders_apiSame([403, ['error' => $refusal]]));

    // Stepping to dispatched, or past it on an order still waiting for it.
    $request = covOrders_odRequest(['activity' => ['code' => 'dispatched']], $w->driver);
    expect(covOrders_odAnswer($controller->updateActivity('order_moving', $request)))->toBe(covOrders_apiSame([403, ['error' => $refusal, 'code' => 'order_not_dispatched']]));
    $request = covOrders_odRequest(['activity' => ['code' => 'started']], $w->driver);
    expect(covOrders_odAnswer($controller->updateActivity('order_waiting', $request)))->toBe(covOrders_apiSame([403, ['error' => $refusal, 'code' => 'order_not_dispatched']]))
        ->and(Order::where('uuid', 'order-waiting')->first()->status)->toBe('created');

    // An order still waiting for dispatch is not completed from the app.
    covOrders_odRequest([], $w->driver);
    expect(covOrders_odAnswer($controller->completeOrder('order_waiting')))->toBe(covOrders_apiSame([409, ['error' => 'This order has not been dispatched yet.', 'code' => 'order_not_dispatched']]));
});

test('the next steps a driver is offered leave out dispatch, and name the inspection a step needs', function () {
    $w          = covOrders_odWorld();
    $controller = new OrderController();

    // Waiting for dispatch: no step for the driver at all.
    $request = covOrders_odRequest([], $w->driver);
    expect(covOrders_odAnswer($controller->getNextActivity('order_waiting', $request)))->toBe([200, []]);

    // Under way: the check names its form.
    [$status, $steps] = covOrders_odAnswer($controller->getNextActivity('order_moving', covOrders_odRequest([], $w->driver)));
    $check            = collect($steps)->firstWhere('code', 'check');
    expect($status)->toBe(200)
        ->and(array_column($steps, 'code'))->toContain('check', 'completed')
        ->and($check['require_inspection'])->toBeTrue()
        ->and($check['inspection_form'])->toBe('form_pretrip');

    // A created order whose config dispatches offers its next steps without dispatched.
    Order::where('uuid', 'order-waiting')->update(['status' => 'created', 'dispatched_at' => null, 'started' => 0]);
    Fleetbase\FleetOps\Models\OrderConfig::where('uuid', 'config-1')->update(['meta' => json_encode(['lifecycle' => ['dispatch' => false]])]);
    [, $steps] = covOrders_odAnswer($controller->getNextActivity('order_waiting', covOrders_odRequest([], $w->driver)));
    expect(array_column($steps, 'code'))->not->toContain('dispatched');
});

test('the parcel handed in at the depot closes the attempt with the order', function () {
    $w = covOrders_odWorld(true);
    covOrders_insert('delivery_attempts', ['uuid' => 'attempt-1', 'public_id' => 'attempt_one', 'company_uuid' => 'company-1', 'order_uuid' => 'order-returning', 'outcome' => 'depot', 'status' => 'applied', 'number' => 1, 'reason' => 'not_home', 'created_at' => '2026-12-02 09:00:00']);

    [$status, $order] = covOrders_odAnswer((new OrderController())->updateActivity('order_returning', covOrders_odRequest(['activity' => ['code' => 'returned']], $w->driver)));
    expect($status)->toBe(200)
        ->and($order->status)->toBe('returned')
        ->and(DeliveryAttempt::where('uuid', 'attempt-1')->first()->status)->toBe('returned');
});

test('a scan of another order\'s item proves nothing; one of the order\'s own item is that item\'s', function () {
    $w          = covOrders_odWorld();
    $controller = new OrderController();

    $request = covOrders_odRequest(['code' => 'entity-other'], $w->driver);
    expect(covOrders_odAnswer($controller->captureQrScan($request, 'order_moving', 'entity_other')))->toBe(covOrders_apiSame([400, ['error' => 'Unable to capture QR code data.']]));

    [$status, $proof] = covOrders_odAnswer($controller->captureQrScan(covOrders_odRequest(['code' => 'entity-1'], $w->driver), 'order_moving'));
    expect($status)->toBe(200)
        ->and($proof->subject_uuid)->toBe('entity-1')
        ->and($proof->remarks)->toBe('Verified by QR Code Scan');
});

test('on an order of several stops, each step offered names the stop it is for', function () {
    $w = covOrders_odWorld();
    foreach (['pickup', 'dropoff', 'return'] as $role) {
        covOrders_place(['uuid' => 'place-' . $role, 'public_id' => 'place_' . $role, 'company_uuid' => 'company-1', 'name' => ucfirst($role), 'street1' => '1 ' . ucfirst($role) . ' Road']);
    }
    covOrders_insert('payloads', ['uuid' => 'payload-3', 'company_uuid' => 'company-1', 'pickup_uuid' => 'place-pickup', 'dropoff_uuid' => 'place-dropoff', 'return_uuid' => 'place-return']);
    covOrders_insert('waypoints', ['uuid' => 'waypoint-1', 'public_id' => 'waypoint_one', 'company_uuid' => 'company-1', 'payload_uuid' => 'payload-3', 'place_uuid' => 'place-return', 'order' => 0]);
    covOrders_insert('orders', ['uuid' => 'order-stops', 'public_id' => 'order_stops', 'company_uuid' => 'company-1', 'order_config_uuid' => 'config-1', 'driver_assigned_uuid' => 'driver-1', 'payload_uuid' => 'payload-3', 'status' => 'started', 'started' => 1, 'started_at' => '2026-12-02 08:00:00', 'dispatched' => 1, 'dispatched_at' => '2026-12-02 07:00:00']);

    [$status, $steps] = covOrders_odAnswer((new OrderController())->getNextActivity('order_stops', covOrders_odRequest([], $w->driver)));
    expect($status)->toBe(200)
        ->and($steps)->not->toBe([])
        ->and(collect($steps)->every(fn ($step) => is_array($step['_stop'] ?? null)))->toBeTrue()
        // The pickup comes first, and has no waypoint of its own to read a status from.
        ->and($steps[0]['_stop'])->toMatchArray(['status' => null]);
});
