<?php

require_once __DIR__ . '/../../../Coverage/Manifests/covManifestsHarness.php';

use Fleetbase\FleetOps\Http\Controllers\Internal\v1\OrderEditController;
use Fleetbase\FleetOps\Models\Entity;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\Place;
use Fleetbase\FleetOps\Models\Waypoint;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * The order's edit form saves everything it changed at once, and the order's status decides
 * what may be in it.
 */
beforeEach(function () {
    covManifests_Db::boot();
    Carbon::setTestNow('2026-08-05 09:00:00');
    covManifests_Db::driver(['vehicle_uuid' => 'v-1']);
    covManifests_Db::driver(['uuid' => 'driver-2', 'public_id' => 'driver_two', 'user_uuid' => 'user-2'], ['uuid' => 'user-2', 'public_id' => 'user_two', 'name' => 'Sam Second']);
    covManifests_Db::driver(['uuid' => 'driver-x', 'public_id' => 'driver_x', 'user_uuid' => 'user-x', 'company_uuid' => 'company-2'], ['uuid' => 'user-x', 'public_id' => 'user_x', 'company_uuid' => 'company-2']);
    covManifests_Db::insert('contacts', ['uuid' => 'c-1', 'public_id' => 'contact_one', 'company_uuid' => 'company-1', 'name' => 'Meridian Foods', 'created_at' => covManifests_Db::now()]);
    covManifests_Db::insert('order_configs', ['uuid' => 'config-1', 'public_id' => 'order_config_one', 'company_uuid' => 'company-1', 'name' => 'Chilled', 'key' => 'chilled', 'created_at' => covManifests_Db::now()]);
});

afterEach(function () {
    covManifests_Db::reset();
    Carbon::setTestNow();
});

if (!function_exists('orderEdit_order')) {
    /** An order with three stops, an item to the second and one to the third. */
    function orderEdit_order(array $attributes = []): Order
    {
        foreach (['a' => 51.50, 'b' => 51.52, 'c' => 51.54, 'd' => 51.56] as $key => $lat) {
            covManifests_Db::place($key, $lat, -0.12);
        }
        $order = covManifests_Db::order('o', array_merge(['status' => 'created', 'started' => 0, 'dispatched' => 0, 'internal_id' => 'MF-1', 'notes' => 'Ring the bell', 'scheduled_at' => '2026-08-06 09:00:00'], $attributes), [], [
            'w-a' => ['place_uuid' => 'a', 'type' => 'pickup'],
            'w-b' => ['place_uuid' => 'b', 'type' => 'dropoff'],
            'w-c' => ['place_uuid' => 'c', 'type' => 'dropoff'],
        ]);
        foreach (['i-b' => 'b', 'i-c' => 'c'] as $item => $place) {
            covManifests_Db::insert('entities', ['uuid' => $item, 'public_id' => 'entity_' . $item, 'company_uuid' => 'company-1', 'payload_uuid' => 'payload-o', 'destination_uuid' => $place, 'name' => 'Crate ' . $place, 'type' => 'item', 'created_at' => covManifests_Db::now()]);
        }

        return $order;
    }

    function orderEdit_save(array $input): array
    {
        $response = (new OrderEditController())->save('order_o', new Request($input));

        return [$response->getStatusCode(), $response->getData(true)];
    }

    function orderEdit_stop(string $id, array $more = []): array
    {
        return ['waypoint_public_id' => 'waypoint_w-' . $id, 'place_uuid' => $id, 'type' => $id === 'a' ? 'pickup' : 'dropoff', ...$more];
    }

    function orderEdit_route(): array
    {
        return Waypoint::where('payload_uuid', 'payload-o')->orderBy('order')->pluck('place_uuid')->all();
    }

    function orderEdit_items(): array
    {
        return Entity::where('payload_uuid', 'payload-o')->orderBy('name')->pluck('destination_uuid', 'name')->all();
    }
}

test('the order, its route, items and custom fields are saved together', function () {
    orderEdit_order();

    [$status, $body] = orderEdit_save([
        'order' => ['internal_id' => 'MF-1-B', 'notes' => 'Call Lucas', 'customer_uuid' => 'c-1', 'orchestrator_priority' => 80, 'required_vehicle_type' => 'van', 'driver_assigned_uuid' => 'driver-2', 'order_config_uuid' => 'config-1', 'payload_uuid' => 'other'],
        'route' => ['pickup' => null, 'dropoff' => null, 'return' => null, 'waypoints' => [
            orderEdit_stop('a'),
            orderEdit_stop('c', ['time_window_end' => '2026-08-06T10:45:00.000Z', 'notes' => 'Back door']),
            ['type' => 'dropoff', 'place' => ['name' => 'New Kitchen', 'street1' => '1 New Street', 'location' => ['type' => 'Point', 'coordinates' => [-0.1, 51.6]], '_import_id' => 'new-1']],
        ]],
        'entities'            => [['uuid' => 'i-c', 'name' => 'Crate c', 'destination_uuid' => 'c'], ['name' => 'Crate new', 'type' => 'item', '_import_id' => 'new-1']],
        'custom_field_values' => [['custom_field_uuid' => 'cf-1', 'value' => '4 °C', 'value_type' => 'text']],
    ]);

    expect($body)->toMatchArray(['status' => 'ok'])->and($status)->toBe(200)
        ->and($body['changes'])->toEqualCanonicalizing(['waypoints', 'items', 'notes', 'contact']);

    $order = Order::where('uuid', 'o')->first();
    expect($order->only(['internal_id', 'notes', 'customer_uuid', 'orchestrator_priority', 'required_vehicle_type', 'driver_assigned_uuid', 'type', 'order_config_uuid', 'payload_uuid']))
        ->toBe(['internal_id' => 'MF-1-B', 'notes' => 'Call Lucas', 'customer_uuid' => 'c-1', 'orchestrator_priority' => 80, 'required_vehicle_type' => 'van', 'driver_assigned_uuid' => 'driver-2', 'type' => 'chilled', 'order_config_uuid' => 'config-1', 'payload_uuid' => 'payload-o']);

    $new = Place::where('name', 'New Kitchen')->value('uuid');
    expect(orderEdit_route())->toBe(['a', 'c', $new])
        ->and(orderEdit_items())->toBe(['Crate c' => 'c', 'Crate new' => $new])
        ->and(Waypoint::where('uuid', 'w-c')->first()->notes)->toBe('Back door')
        ->and(covManifests_Db::$connection->table('custom_field_values')->where('subject_uuid', 'o')->pluck('value')->all())->toBe(['4 °C']);
});

test('only what is sent is changed, and items follow a stop that is moved', function () {
    orderEdit_order();

    orderEdit_save(['order' => ['internal_id' => 'MF-2']]);
    expect(orderEdit_route())->toBe(['a', 'b', 'c'])->and(orderEdit_items())->toBe(['Crate b' => 'b', 'Crate c' => 'c']);

    [, $body] = orderEdit_save(['route' => ['waypoints' => [orderEdit_stop('a'), orderEdit_stop('b', ['place_uuid' => 'd']), orderEdit_stop('c')]]]);
    expect($body['changes'])->toContain('waypoints')
        ->and(orderEdit_route())->toBe(['a', 'd', 'c'])
        ->and(orderEdit_items())->toBe(['Crate b' => 'd', 'Crate c' => 'c'])
        ->and(Order::where('uuid', 'o')->value('notes'))->toBe('Ring the bell');

    // A stop's own note is news to the driver; the same route sent again is not.
    $route = ['waypoints' => [orderEdit_stop('a'), orderEdit_stop('b', ['place_uuid' => 'd', 'notes' => 'Back door']), orderEdit_stop('c')]];
    expect(orderEdit_save(['route' => $route])[1]['changes'])->toBe(['waypoints'])
        ->and(orderEdit_save(['route' => $route])[1]['changes'])->toBe([]);
});

test('with a driver on the road, items, the schedule and the order type stay as they are', function () {
    orderEdit_order(['status' => 'started', 'started' => 1, 'dispatched' => 1]);

    $rules = (new OrderEditController())->show('order_o')->getData(true);
    expect($rules['stage'])->toBe('in_transit')
        ->and(array_keys($rules['locked']))->toBe(['items', 'schedule'])
        ->and($rules['type_locked'])->toBeString();

    [$status, $body] = orderEdit_save(['order' => ['internal_id' => 'MF-9', 'order_config_uuid' => 'config-1', 'time_window_end' => '2026-08-06T12:00:00Z', 'scheduled_at' => '2026-08-07T09:00:00Z'], 'entities' => []]);
    expect($status)->toBe(422)
        ->and(array_keys($body['locked']))->toEqualCanonicalizing(['type', 'schedule', 'items'])
        ->and(Order::where('uuid', 'o')->value('internal_id'))->toBe('MF-1')
        ->and(orderEdit_items())->toHaveCount(2);

    [$status] = orderEdit_save(['order' => ['notes' => 'Gate 3'], 'route' => ['waypoints' => [orderEdit_stop('a'), orderEdit_stop('c'), orderEdit_stop('b')]]]);
    expect($status)->toBe(200)->and(orderEdit_route())->toBe(['a', 'c', 'b']);
});

test('a finished order keeps everything but its metadata', function () {
    orderEdit_order(['status' => 'completed', 'started' => 1, 'dispatched' => 1]);

    expect(orderEdit_save(['order' => ['meta' => ['gate' => '3'], 'notes' => 'Late']])[0])->toBe(422)
        ->and(orderEdit_save(['service_quote_uuid' => 'q'])[0])->toBe(422)
        ->and(orderEdit_save(['order' => ['meta' => ['gate' => '3']]])[0])->toBe(200)
        ->and(Order::where('uuid', 'o')->first()->meta)->toBe(['gate' => '3']);
});

test('nothing is saved when part of it is another organization\'s or missing', function () {
    orderEdit_order();
    covManifests_Db::$connection->getSchemaBuilder()->create('service_quotes', function ($table) {
        $table->increments('id');
        foreach (['uuid', 'company_uuid', 'expired_at', 'deleted_at'] as $column) {
            $table->string($column)->nullable();
        }
    });
    covManifests_Db::insert('service_quotes', ['uuid' => 'q-x', 'company_uuid' => 'company-2']);

    $refused = fn (array $input) => orderEdit_save(['order' => ['internal_id' => 'MF-9', ...($input['order'] ?? [])], ...array_diff_key($input, ['order' => 1])]);
    foreach ([['order' => ['driver_assigned_uuid' => 'driver-x']], ['order' => ['customer_uuid' => 'nobody']], ['order' => ['order_config_uuid' => 'nope']], ['order' => ['pod_required' => true, 'pod_method' => null]], ['service_quote_uuid' => 'q-x']] as $input) {
        [$status, $body] = $refused($input);
        expect($status)->toBe(422)->and($body['error'])->toBeString();
    }

    expect(Order::where('uuid', 'o')->value('internal_id'))->toBe('MF-1');
});
