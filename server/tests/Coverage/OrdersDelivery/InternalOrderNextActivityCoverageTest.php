<?php

require_once __DIR__ . '/covOrdersHarness.php';

use Fleetbase\FleetOps\Http\Controllers\Internal\v1\OrderController;
use Illuminate\Http\Request;

test('the console\'s next steps name the inspection a step needs, by the config\'s own definition', function () {
    covOrders_db(['categories' => ['for', 'owner_uuid', 'owner_type', 'order', 'name']]);
    covOrders_insert('order_configs', ['uuid' => 'config-1', 'public_id' => 'order_config_one', 'company_uuid' => 'company-1', 'name' => 'Parcel', 'key' => 'parcel', 'namespace' => 'company:parcel', 'flow' => json_encode([
        'started'   => ['key' => 'started', 'code' => 'started', 'status' => 'Started', 'activities' => ['check', 'completed'], 'events' => []],
        'check'     => ['key' => 'check', 'code' => 'check', 'status' => 'Pre-trip check', 'require_inspection' => true, 'inspection_form' => 'form_pretrip', 'activities' => ['completed'], 'events' => []],
        'completed' => ['key' => 'completed', 'code' => 'completed', 'status' => 'Completed', 'complete' => true, 'activities' => [], 'events' => []],
    ])]);
    covOrders_insert('inspection_forms', ['uuid' => 'form-1', 'public_id' => 'form_pretrip', 'company_uuid' => 'company-1', 'name' => 'Pre-trip']);
    covOrders_insert('orders', ['uuid' => 'order-1', 'public_id' => 'order_one', 'company_uuid' => 'company-1', 'order_config_uuid' => 'config-1', 'status' => 'started', 'started' => 1]);

    $response = (new OrderController())->nextActivity('order_one', Request::create('/'));
    $steps    = collect(covOrders_apiBody($response))->keyBy('code');

    expect($response->getStatusCode())->toBe(200)
        ->and($steps->keys()->sort()->values()->all())->toBe(['check', 'completed'])
        ->and($steps['check']['require_inspection'])->toBeTrue()
        ->and($steps['check']['inspection_form'])->toBe('form_pretrip')
        ->and($steps['check']['inspection_form_name'] ?? null)->toBe('Pre-trip')
        ->and($steps['completed']['require_inspection'] ?? false)->toBeFalse();
});
