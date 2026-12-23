<?php

require_once __DIR__ . '/../Manifests/covManifestsHarness.php';

use Fleetbase\FleetOps\Http\Controllers\Internal\v1\OrderEditController;
use Fleetbase\FleetOps\Models\Entity;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\Place;
use Fleetbase\FleetOps\Support\OrderEditor;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * The order edit form's less travelled answers: a finished order's type, a done stop taken
 * off, an unknown way of offering, a type that is never dispatched, items going to a new
 * pickup or drop-off, a Service Quote bought with the edit, and an emptied customer.
 */
beforeEach(function () {
    covManifests_Db::boot();
    Carbon::setTestNow('2026-08-05 09:00:00');
    covManifests_Db::driver();
    foreach (['a' => 51.50, 'b' => 51.52, 'c' => 51.54] as $key => $lat) {
        covManifests_Db::place($key, $lat, -0.12, ['name' => 'Stop ' . strtoupper($key)]);
    }
    covManifests_Db::insert('contacts', ['uuid' => 'c-1', 'public_id' => 'contact_one', 'company_uuid' => 'company-1', 'name' => 'Meridian Foods', 'created_at' => covManifests_Db::now()]);
});

afterEach(function () {
    covManifests_Db::reset();
    Carbon::setTestNow();
});

if (!function_exists('covAssign_editOrder')) {
    function covAssign_editOrder(array $attributes = []): Order
    {
        return covManifests_Db::order('o', array_merge(['status' => 'created', 'started' => 0, 'dispatched' => 0, 'internal_id' => 'MF-1', 'customer_uuid' => 'c-1', 'customer_type' => Fleetbase\FleetOps\Models\Contact::class], $attributes), [], [
            'w-a' => ['place_uuid' => 'a', 'type' => 'pickup', 'tracking_number_uuid' => 'tn-a'],
            'w-b' => ['place_uuid' => 'b', 'type' => 'dropoff'],
        ]);
    }

    function covAssign_editSave(array $input): array
    {
        $response = (new OrderEditController())->save('order_o', new Request($input));

        return [$response->getStatusCode(), $response->getData(true)];
    }
}

test('a finished order says its type stays for the reason everything else does', function () {
    covAssign_editOrder(['status' => 'completed', 'started' => 1, 'dispatched' => 1]);

    $rules = (new OrderEditController())->show('order_o')->getData(true);

    expect($rules['stage'])->toBe('terminal')
        ->and($rules['type_locked'])->toBe('The order is completed and can no longer be changed.')
        ->and(OrderEditor::for(Order::where('uuid', 'o')->first())->typeLocked())->toBe('The order is completed and can no longer be changed.');
});

test('a stop that is done cannot be taken off the route', function () {
    covAssign_editOrder(['status' => 'started', 'started' => 1, 'dispatched' => 1]);
    covManifests_Db::insert('tracking_numbers', ['uuid' => 'tn-a', 'public_id' => 'tracking_a', 'company_uuid' => 'company-1', 'tracking_number' => 'TRK-A', 'created_at' => covManifests_Db::now()]);
    covManifests_Db::insert('tracking_statuses', ['uuid' => 'ts-a', 'public_id' => 'status_a', 'company_uuid' => 'company-1', 'tracking_number_uuid' => 'tn-a', 'code' => 'COMPLETED', 'status' => 'Completed', 'complete' => 1, 'created_at' => covManifests_Db::now()]);

    [$status, $body] = covAssign_editSave(['route' => ['waypoints' => [
        ['waypoint_public_id' => 'waypoint_w-b', 'place_uuid' => 'b', 'type' => 'dropoff'],
        ['place_uuid' => 'c', 'type' => 'dropoff'],
    ]]]);

    expect($status)->toBe(422)
        ->and(json_encode($body))->toContain('Stop A is done, so it cannot be taken off the route.')
        ->and(covManifests_Db::$connection->table('waypoints')->where('payload_uuid', 'payload-o')->orderBy('order')->pluck('place_uuid')->all())->toBe(['a', 'b']);
});

test('an unknown way of offering the order is refused', function () {
    covAssign_editOrder();

    [$status, $body] = covAssign_editSave(['order' => ['adhoc_strategy' => 'carrier-pigeon']]);

    expect($status)->toBe(422)
        ->and(json_encode($body))->toContain('Choose another way to offer the order.')
        ->and(Order::where('uuid', 'o')->value('adhoc_strategy'))->toBeNull();
});

test('a type whose orders are never dispatched turns offering to nearby drivers off', function () {
    covAssign_editOrder(['adhoc' => 1]);
    covManifests_Db::insert('order_configs', ['uuid' => 'config-desk', 'public_id' => 'order_config_desk', 'company_uuid' => 'company-1', 'name' => 'Counter pickup', 'key' => 'counter', 'meta' => json_encode(['lifecycle' => ['dispatch' => false]]), 'created_at' => covManifests_Db::now()]);

    [$status] = covAssign_editSave(['order' => ['order_config_uuid' => 'config-desk']]);

    $order = Order::where('uuid', 'o')->first();
    expect($status)->toBe(200)
        ->and($order->order_config_uuid)->toBe('config-desk')
        ->and($order->type)->toBe('counter')
        ->and((bool) $order->adhoc)->toBeFalse();
});

test('items sent for a new pickup and drop-off go to the places made for them', function () {
    covAssign_editOrder();

    [$status] = covAssign_editSave([
        'route' => [
            'pickup'  => ['name' => 'New Depot', 'street1' => '1 Depot Way', 'location' => ['type' => 'Point', 'coordinates' => [-0.1, 51.6]], '_import_id' => 'depot'],
            'dropoff' => ['name' => 'New Kitchen', 'street1' => '2 Kitchen Row', 'location' => ['type' => 'Point', 'coordinates' => [-0.2, 51.7]], '_import_id' => 'kitchen'],
        ],
        'entities' => [['name' => 'Crate in', 'type' => 'item', '_import_id' => 'kitchen'], ['name' => 'Crate out', 'type' => 'item', '_import_id' => 'depot']],
    ]);

    $kitchen = Place::where('name', 'New Kitchen')->value('uuid');
    $depot   = Place::where('name', 'New Depot')->value('uuid');
    expect($status)->toBe(200)
        ->and($kitchen)->toBeString()
        ->and(Entity::where('payload_uuid', 'payload-o')->orderBy('name')->pluck('destination_uuid', 'name')->all())->toBe(['Crate in' => $kitchen, 'Crate out' => $depot]);
});

test('a Service Quote of the organization is bought with the edit', function () {
    covAssign_editOrder();
    $schema = covManifests_Db::$connection->getSchemaBuilder();
    $schema->create('service_quotes', function ($table) {
        $table->increments('id');
        foreach (['uuid', 'public_id', 'company_uuid', 'amount', 'currency', 'expired_at', 'created_at', 'updated_at', 'deleted_at'] as $column) {
            $table->string($column)->nullable();
        }
    });
    $schema->create('purchase_rates', function ($table) {
        $table->increments('id');
        foreach (['_key', 'uuid', 'public_id', 'customer_uuid', 'customer_type', 'company_uuid', 'service_quote_uuid', 'transaction_uuid', 'payload_uuid', 'status', 'meta', 'created_at', 'updated_at', 'deleted_at'] as $column) {
            $table->string($column)->nullable();
        }
    });
    covManifests_Db::insert('service_quotes', ['uuid' => 'q-1', 'public_id' => 'quote_one', 'company_uuid' => 'company-1', 'amount' => '1500', 'currency' => 'GBP']);

    [$status] = covAssign_editSave(['service_quote_uuid' => 'q-1']);

    $rate = covManifests_Db::$connection->table('purchase_rates')->first();
    expect($status)->toBe(200)
        ->and($rate->service_quote_uuid)->toBe('q-1')
        ->and($rate->payload_uuid)->toBe('payload-o')
        ->and(Order::where('uuid', 'o')->value('purchase_rate_uuid'))->toBe($rate->uuid);
});

test('a customer emptied in the form is taken off the order', function () {
    covAssign_editOrder();

    [$status] = covAssign_editSave(['order' => ['customer_uuid' => '']]);

    $order = Order::where('uuid', 'o')->first();
    expect($status)->toBe(200)
        ->and($order->customer_uuid)->toBeNull();
});

test('a stop for a vendor customer keeps the vendor, and an emptied window is taken off', function () {
    covAssign_editOrder();
    covManifests_Db::insert('vendors', ['uuid' => 'vendor-1', 'public_id' => 'vendor_one', 'company_uuid' => 'company-1', 'name' => 'Harbour Wholesale', 'created_at' => covManifests_Db::now()]);
    covManifests_Db::$connection->table('waypoints')->where('uuid', 'w-b')->update(['time_window_start' => '2026-08-06 09:00:00']);

    [$status] = covAssign_editSave(['route' => ['waypoints' => [
        ['waypoint_public_id' => 'waypoint_w-a', 'place_uuid' => 'a', 'type' => 'pickup'],
        ['waypoint_public_id' => 'waypoint_w-b', 'place_uuid' => 'b', 'type' => 'dropoff', 'customer_type' => 'customer-vendor', 'customer_uuid' => 'vendor-1', 'time_window_start' => '', 'time_window_end' => '2026-08-06T11:00:00Z'],
    ]]]);

    $stop = covManifests_Db::$connection->table('waypoints')->where('payload_uuid', 'payload-o')->where('place_uuid', 'b')->first();
    expect($status)->toBe(200)
        ->and($stop->customer_uuid)->toBe('vendor-1')
        ->and($stop->customer_type)->toBe(Fleetbase\FleetOps\Models\Vendor::class)
        ->and($stop->time_window_start)->toBeNull()
        ->and($stop->time_window_end)->toBe('2026-08-06 11:00:00');
});
