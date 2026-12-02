<?php

require_once __DIR__ . '/covOrdersHarness.php';

use Fleetbase\FleetOps\Http\Controllers\Api\v1\DriverOrderController;
use Fleetbase\FleetOps\Http\Controllers\Api\v1\OrderWorkOrderController;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Support\WorkOrderSteps;
use Illuminate\Http\Request;

// The same order and step flow as WorkOrderStepsCoverageTest (whichever file loads first defines them).
if (!function_exists('covOrders_woFlow')) {
    function covOrders_woFlow(): array
    {
        return [
            'started'  => ['key' => 'started', 'code' => 'started', 'status' => 'Started', 'activities' => [], 'events' => []],
            'check_wo' => ['key' => 'check_wo', 'code' => 'check_wo', 'status' => 'Vehicle check', 'raise_work_order' => true, 'require_inspection' => true, 'work_order_answers' => ['carry_on', 'fixed_on_site', 'bogus'], 'work_order_rule' => 'fixed', 'work_order_priority' => 'high', 'work_order_target' => 'trailer', 'work_order_assignee' => 'vendor_fix', 'work_order_assignee_name' => 'Fix Co', 'activities' => [], 'events' => []],
            'stop_wo'  => ['key' => 'stop_wo', 'code' => 'stop_wo', 'status' => 'Stop check', 'raise_work_order' => true, 'require_inspection' => true, 'activities' => [], 'events' => []],
            'raise_wo' => ['key' => 'raise_wo', 'code' => 'raise_wo', 'status' => 'Report a fault', 'raise_work_order' => 'true', 'work_order_assignee' => 'vendor_missing', 'activities' => [], 'events' => []],
            'equip_wo' => ['key' => 'equip_wo', 'code' => 'equip_wo', 'status' => 'Equipment', 'raise_work_order' => true, 'work_order_target' => 'equipment', 'activities' => [], 'events' => []],
        ];
    }
}

if (!function_exists('covOrders_woWorld')) {
    function covOrders_woWorld(): object
    {
        covOrders_db();
        covOrders_insert('order_configs', ['uuid' => 'config-1', 'public_id' => 'order_config_one', 'company_uuid' => 'company-1', 'name' => 'Parcel', 'key' => 'parcel', 'namespace' => 'company:parcel', 'flow' => json_encode(covOrders_woFlow())]);
        covOrders_insert('users', ['uuid' => 'user-driver', 'public_id' => 'user_driver', 'company_uuid' => 'company-1', 'name' => 'Jamie Driver', 'type' => 'driver']);
        covOrders_insert('vehicles', ['uuid' => 'vehicle-1', 'public_id' => 'vehicle_one', 'company_uuid' => 'company-1', 'name' => 'Van 1', 'plate_number' => 'VAN 1']);
        covOrders_insert('vehicles', ['uuid' => 'vehicle-2', 'public_id' => 'vehicle_two', 'company_uuid' => 'company-1', 'name' => 'Van 2']);
        covOrders_insert('equipments', ['uuid' => 'equip-1', 'public_id' => 'equipment_one', 'company_uuid' => 'company-1', 'name' => 'Pallet jack']);
        covOrders_insert('vendors', ['uuid' => 'vendor-1', 'public_id' => 'vendor_fix', 'company_uuid' => 'company-1', 'name' => 'Fix Co']);
        covOrders_insert('drivers', ['uuid' => 'driver-1', 'public_id' => 'driver_one', 'company_uuid' => 'company-1', 'user_uuid' => 'user-driver', 'vehicle_uuid' => 'vehicle-1']);
        covOrders_insert('orders', ['uuid' => 'order-1', 'public_id' => 'order_one', 'company_uuid' => 'company-1', 'order_config_uuid' => 'config-1', 'driver_assigned_uuid' => 'driver-1', 'vehicle_assigned_uuid' => 'vehicle-2', 'status' => 'started', 'meta' => json_encode(['note' => 'keep me'])]);
        covOrders_insert('inspection_submissions', ['uuid' => 'sub-failed', 'public_id' => 'inspection_failed', 'company_uuid' => 'company-1', 'vehicle_uuid' => 'vehicle-1', 'issue_uuid' => 'issue-1', 'failed_items' => 2, 'result' => 'failed', 'meta' => json_encode(['order_uuid' => 'order-1'])]);
        covOrders_insert('inspection_submissions', ['uuid' => 'sub-passed', 'public_id' => 'inspection_passed', 'company_uuid' => 'company-1', 'failed_items' => 0, 'result' => 'passed', 'meta' => json_encode(['order_uuid' => 'order-1'])]);
        covOrders_insert('inspection_submissions', ['uuid' => 'sub-elsewhere', 'public_id' => 'inspection_elsewhere', 'company_uuid' => 'company-1', 'failed_items' => 1, 'meta' => json_encode(['order_uuid' => 'order-9'])]);
        covOrders_insert('inspection_item_results', ['uuid' => 'item-1', 'company_uuid' => 'company-1', 'inspection_submission_uuid' => 'sub-failed', 'item_key' => 'tyres', 'label' => 'Tyres', 'severity' => 'high', 'passed' => 0, 'comments' => 'Bald']);
        covOrders_insert('inspection_item_results', ['uuid' => 'item-2', 'company_uuid' => 'company-1', 'inspection_submission_uuid' => 'sub-failed', 'item_key' => 'lights', 'label' => 'Lights', 'passed' => 0]);
        covOrders_insert('inspection_item_results', ['uuid' => 'item-3', 'company_uuid' => 'company-1', 'inspection_submission_uuid' => 'sub-failed', 'item_key' => 'horn', 'label' => 'Horn', 'passed' => 1]);

        return (object) [
            'order'  => Order::where('uuid', 'order-1')->first(),
            'driver' => Driver::where('uuid', 'driver-1')->first(),
        ];
    }
}

if (!function_exists('covOrders_owcAsk')) {
    /** The status and body of a call to the order's work order steps, as the driver when given. */
    function covOrders_owcAsk(string $method, string $id, array $input = [], $driver = null): array
    {
        $request = Request::create('/v1/orders/' . $id . '/work-orders', $method === 'create' ? 'POST' : 'GET', $input);
        $request->attributes->set('fleetops.person_token', $driver !== null);
        $request->attributes->set('fleetops.token_driver', $driver ?: false);
        app()->instance('request', $request);
        $controller = new OrderWorkOrderController();
        $response   = $method === 'create' ? $controller->create($id, $request) : $controller->index($id);

        return [$response->getStatusCode(), covOrders_apiBody($response)];
    }
}

if (!function_exists('covOrders_owcPreview')) {
    function covOrders_owcPreview(array $input): array
    {
        $response = (new DriverOrderController())->preview(Request::create('/v1/navigator/order-preview', 'POST', $input));

        return [$response->getStatusCode(), covOrders_apiBody($response)];
    }
}

test('an order that is not found has no work order steps to answer or read', function () {
    covOrders_woWorld();

    expect(covOrders_owcAsk('create', 'order_missing', ['activity' => 'raise_wo']))->toBe(covOrders_apiSame([404, ['error' => 'Order resource not found.']]))
        ->and(covOrders_owcAsk('index', 'order_missing'))->toBe(covOrders_apiSame([404, ['error' => 'Order resource not found.']]));
});

test('a step is answered for the order and read back with the order\'s other steps', function () {
    $w = covOrders_woWorld();
    session(['user' => 'user-console']);

    [$status, $body] = covOrders_owcAsk('create', 'order_one', ['activity' => 'raise_wo', 'outcome' => 'skipped', 'reason' => 'nothing_wrong', 'ignored' => 'x'], $w->driver);
    expect($status)->toBe(201)
        ->and($body['step']['activity'])->toBe('raise_wo')
        ->and($body['step']['outcome'])->toBe('skipped')
        ->and($body['step']['reason'])->toBe('nothing_wrong')
        ->and($body['step']['satisfied'])->toBeTrue()
        ->and(WorkOrderSteps::record(Order::where('uuid', 'order-1')->first(), 'raise_wo')['outcome'])->toBe('skipped');

    [$status, $body] = covOrders_owcAsk('index', 'order_one');
    expect($status)->toBe(200)
        ->and(array_column($body['steps'], 'activity'))->toBe(['raise_wo']);

    // An actor that is not a user's id is not recorded as the uploader.
    session(['user' => ['not', 'an', 'id']]);
    [$status, $body] = covOrders_owcAsk('create', 'order_one', ['activity' => 'check_wo', 'outcome' => 'fixed_on_site', 'note' => 'Swapped the bulb']);
    expect($status)->toBe(201)->and($body['step']['note'])->toBe('Swapped the bulb');
});

test('the route preview needs two to twenty-five points, each with a location', function () {
    covOrders_db();

    expect(covOrders_owcPreview([]))->toBe(covOrders_apiSame([422, ['error' => 'Send at least two points.']]))
        ->and(covOrders_owcPreview(['points' => 'two']))->toBe(covOrders_apiSame([422, ['error' => 'Send at least two points.']]))
        ->and(covOrders_owcPreview(['points' => [['latitude' => 51.5, 'longitude' => -0.1]]]))->toBe(covOrders_apiSame([422, ['error' => 'Send at least two points.']]))
        ->and(covOrders_owcPreview(['points' => array_fill(0, 26, ['latitude' => 51.5, 'longitude' => -0.1])]))->toBe(covOrders_apiSame([422, ['error' => 'Send at most 25 points.']]))
        ->and(covOrders_owcPreview(['points' => [['latitude' => 51.5, 'longitude' => -0.1], ['latitude' => 'north']]]))->toBe(covOrders_apiSame([422, ['error' => 'Every waypoint needs a location.']]));

    [$status, $body] = covOrders_owcPreview(['optimise' => '1', 'points' => [
        ['latitude' => 51.50, 'longitude' => -0.10],
        ['latitude' => 51.60, 'longitude' => -0.10],
        ['latitude' => 51.51, 'longitude' => -0.10],
    ]]);
    expect($status)->toBe(200)
        ->and($body['order'])->toBe([0, 2, 1])
        ->and($body['measured'])->toBe('straight_line')
        ->and($body['distance_m'])->toBeGreaterThan(10000);
});
