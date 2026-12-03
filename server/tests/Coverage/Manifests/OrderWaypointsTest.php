<?php

require_once __DIR__ . '/covManifestsHarness.php';

use Fleetbase\FleetOps\Models\Contact;
use Fleetbase\FleetOps\Models\Manifest;
use Fleetbase\FleetOps\Models\ManifestStop;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\Place;
use Fleetbase\FleetOps\Models\Vendor;
use Fleetbase\FleetOps\Models\Waypoint;
use Fleetbase\FleetOps\Support\Manifests\ManifestBuilder;
use Fleetbase\FleetOps\Support\Manifests\OrderWaypoints;
use Fleetbase\LaravelMysqlSpatial\Types\Point;
use Illuminate\Support\Carbon;

beforeEach(function () {
    covManifests_Db::boot();
    Carbon::setTestNow('2026-08-05 09:00:00');
    foreach (range(1, 6) as $i) {
        covManifests_Db::place('p' . $i, 51.5, -0.12 + 0.02 * $i);
    }
    covManifests_Db::driver();
    covManifests_Db::manifest();
});

afterEach(function () {
    covManifests_Db::reset();
});

if (!function_exists('covManifests_owOrder')) {
    /** Order o1 on the route: pickup p1, a waypoint w1 at p2 of the given type, drop-off p3; then a stop of no order. */
    function covManifests_owOrder(string $waypointType = 'dropoff', array $attributes = []): Order
    {
        covManifests_Db::order('o1', $attributes, ['pickup_uuid' => 'p1', 'dropoff_uuid' => 'p3'], ['w1' => ['place_uuid' => 'p2', 'type' => $waypointType]]);
        ManifestBuilder::make()->placeOrder(Order::where('uuid', 'o1')->first());
        covManifests_Db::stop('fuel', 9, ['place_uuid' => 'p4', 'kind' => 'fuel']);

        return Order::where('uuid', 'o1')->first();
    }

    function covManifests_owStop(string $role): ManifestStop
    {
        return ManifestStop::where('order_uuid', 'o1')->where('role', $role)->first();
    }
}

test('a new point on an order may go only between the order\'s start and its end', function () {
    $order    = covManifests_owOrder('pickup');
    $manifest = Manifest::where('uuid', 'manifest-1')->first();
    $ways     = OrderWaypoints::make();

    // A drop-off comes after the waypoint where the order collects too.
    expect($ways->bounds($manifest, $order, 'dropoff'))->toMatchArray(['min' => 2, 'max' => 2, 'min_reason' => 'pickup_first', 'max_reason' => 'order_ends_there'])
        ->and($ways->bounds($manifest, $order, 'dropoff')['min_stop']->role)->toBe('waypoint')
        ->and($ways->bounds($manifest, $order, 'pickup'))->toMatchArray(['min' => 1, 'max' => 2]);

    // The drop-off was moved ahead of the pickup: anything after the pickup will do.
    covManifests_owStop('dropoff')->update(['sequence' => 0]);
    expect($ways->bounds($manifest, $order, 'pickup'))->toMatchArray(['min' => 2, 'max' => 4, 'max_stop' => null, 'max_reason' => null]);

    // An order with no payload has no waypoint types.
    expect($ways->bounds($manifest, new Order(['uuid' => 'nobody']), 'dropoff'))->toMatchArray(['min' => 0, 'max' => 4, 'min_reason' => null]);
});

test('an order dispatch locked in place is not to be moved by the driver', function () {
    $order    = covManifests_owOrder();
    $manifest = Manifest::where('uuid', 'manifest-1')->first();
    $ways     = OrderWaypoints::make();

    expect($ways->lockedByDispatch($manifest, $order))->toBeFalse();
    covManifests_owStop('waypoint')->update(['locked' => 1, 'meta' => ['locked_by' => 'driver']]);
    expect($ways->lockedByDispatch($manifest, $order))->toBeFalse();
    covManifests_owStop('dropoff')->update(['locked' => 1]);
    expect($ways->lockedByDispatch($manifest, $order))->toBeTrue();
    covManifests_owStop('dropoff')->update(['status' => 'completed']);
    expect($ways->lockedByDispatch($manifest, $order))->toBeFalse();
});

test('a point outside every service area of the organisation is named with the first area', function () {
    $ways = OrderWaypoints::make();
    $at   = new Point(51.5, -0.1);

    expect($ways->outsideServiceArea($at, 'company-1'))->toBeNull();

    covManifests_Db::insert('service_areas', ['uuid' => 'sa-1', 'public_id' => 'sa_one', 'company_uuid' => 'company-1', 'name' => 'Central', 'status' => 'active', 'border' => 'POLYGON((-1 51, 1 51, 1 52, -1 52, -1 51))', 'created_at' => '2026-08-01 00:00:00']);
    covManifests_Db::insert('service_areas', ['uuid' => 'sa-2', 'public_id' => 'sa_two', 'company_uuid' => 'company-1', 'name' => 'North', 'status' => null, 'border' => 'POLYGON((-1 60, 1 60, 1 61, -1 61, -1 60))', 'created_at' => '2026-08-02 00:00:00']);
    expect($ways->outsideServiceArea($at, 'company-1'))->toBeNull()
        ->and($ways->outsideServiceArea(new Point(40.0, 10.0), 'company-1'))->toBe(['id' => 'sa_one', 'name' => 'Central']);

    covManifests_Db::$connection->getSchemaBuilder()->drop('service_areas');
    expect($ways->outsideServiceArea($at, 'company-1'))->toBeNull()
        ->and(covManifests_Db::$log->messages('info'))->toContain('The service area check could not be made.');
});

test('the items and customer named for a new point must be the order\'s own', function () {
    covManifests_Db::insert('contacts', ['uuid' => 'contact-1', 'public_id' => 'contact_one', 'company_uuid' => 'company-1', 'name' => 'Ana']);
    covManifests_Db::insert('vendors', ['uuid' => 'vendor-1', 'public_id' => 'vendor_one', 'company_uuid' => 'company-1', 'name' => 'Acme']);
    $order = covManifests_Db::order('o1', ['customer_uuid' => 'contact-1', 'customer_type' => Contact::class], ['pickup_uuid' => 'p1'], [
        'w1' => ['place_uuid' => 'p2', 'customer_uuid' => 'vendor-1', 'customer_type' => Vendor::class],
        'w2' => ['place_uuid' => 'p3', 'customer_uuid' => 'odd-1', 'customer_type' => 'stdClass'],
        'w3' => ['place_uuid' => 'p4', 'customer_uuid' => 'contact-1', 'customer_type' => 'No\\Such\\Model'],
    ]);
    covManifests_Db::insert('entities', ['uuid' => 'parcel', 'public_id' => 'entity_parcel', 'company_uuid' => 'company-1', 'payload_uuid' => 'payload-o1']);
    $ways = OrderWaypoints::make();

    expect(array_map(fn ($e) => $e->uuid, $ways->itemsOf($order, ['entity_parcel', 7, 'entity_other'])))->toBe(['parcel'])
        ->and($ways->itemsOf($order, [7]))->toBe([])
        ->and($ways->itemsOf(new Order(), ['entity_parcel']))->toBe([])
        ->and($ways->customerOf($order, null))->toBeNull()
        ->and($ways->customerOf($order, ''))->toBeNull()
        ->and($ways->customerOf($order, 'contact_one'))->toBe(['contact-1', Contact::class])
        ->and($ways->customerOf($order, 'vendor_one'))->toBe(['vendor-1', Vendor::class])
        ->and($ways->customerOf($order, 'odd-1'))->toBeNull()
        ->and($ways->customerOf(new Order(['customer_uuid' => 'contact-1']), 'contact-1'))->toBe(['contact-1', Contact::class]);
});

test('a new drop-off on an order goes on the order and the route, at the gap chosen, with its items', function () {
    $order = covManifests_owOrder();
    covManifests_Db::insert('vendors', ['uuid' => 'vendor-1', 'public_id' => 'vendor_one', 'company_uuid' => 'company-1', 'name' => 'Acme']);
    covManifests_Db::insert('entities', ['uuid' => 'parcel', 'public_id' => 'entity_parcel', 'company_uuid' => 'company-1', 'payload_uuid' => 'payload-o1']);
    covManifests_Db::insert('entities', ['uuid' => 'crate', 'public_id' => 'entity_crate', 'company_uuid' => 'company-1', 'payload_uuid' => 'payload-o1']);
    $manifest = Manifest::where('uuid', 'manifest-1')->first();
    $ways     = OrderWaypoints::make();

    // After the waypoint, ahead of the drop-off.
    $stop = $ways->apply($manifest, $order, Place::where('uuid', 'p5')->first(), [
        'role'      => 'dropoff',
        'items'     => ['entity_parcel'],
        'customer'  => ['vendor-1', Vendor::class],
        'note'      => 'Ring twice',
        'new_items' => ['skip me', ['name' => '  Tyre  ', 'code' => 'T-1'], ['code' => 42], ['photo_uuid' => new stdClass()]],
    ], 2, 'driver', ['why' => 'asked']);

    $waypoint = Waypoint::where('uuid', $stop->waypoint_uuid)->first();
    expect(covManifests_Db::sequenceOf())->toBe([covManifests_owStop('pickup')->public_id, covManifests_owStop('waypoint')->public_id, $stop->public_id, covManifests_owStop('dropoff')->public_id, 'stop_fuel'])
        ->and(Waypoint::where('payload_uuid', 'payload-o1')->orderBy('order')->pluck('place_uuid')->all())->toBe(['p2', 'p5'])
        ->and($waypoint->notes)->toBe('Ring twice')
        ->and($waypoint->getRawOriginal('customer_type'))->toBe(Vendor::class)
        ->and(covManifests_Db::$connection->table('entities')->pluck('destination_uuid', 'uuid')->only(['parcel', 'crate'])->all())->toBe(['parcel' => 'p5', 'crate' => 'p3'])
        ->and(covManifests_Db::$connection->table('entities')->whereNotIn('uuid', ['parcel', 'crate'])->pluck('name')->all())->toBe(['Tyre', 'New item'])
        ->and(covManifests_Db::$log->messages('warning'))->toContain('A new item could not be added to an order.')
        ->and($stop->added_by)->toBe('driver')
        ->and($stop->meta)->toMatchArray(['driver_added' => true, 'waypoint_type' => 'dropoff', 'items' => ['entity_parcel'], 'item_destinations' => ['parcel' => null, 'crate' => null], 'note' => 'Ring twice', 'why' => 'asked'])
        ->and(count($stop->meta['new_items']))->toBe(2)
        ->and(OrderWaypoints::isDriversOwn($stop))->toBeTrue()
        ->and(OrderWaypoints::isDriversOwn(covManifests_owStop('waypoint')))->toBeFalse();

    // A pickup asked for by dispatch, right after the point it follows on the order.
    $pickup = $ways->apply(Manifest::where('uuid', 'manifest-1')->first(), Order::where('uuid', 'o1')->first(), Place::where('uuid', 'p6')->first(), ['role' => 'pickup', 'new_items' => [['name' => 'Bag']]], null, 'dispatch');
    expect($pickup->added_by)->toBe('dispatch')
        ->and($pickup->meta['waypoint_type'])->toBe('pickup')
        ->and(array_search($pickup->public_id, covManifests_Db::sequenceOf(), true))->toBe(3)
        ->and(covManifests_Db::$connection->table('entities')->where('name', 'Bag')->value('meta'))->toContain('collected_at_waypoint');

    // At the start of the route, as the orchestrator asked.
    $first = $ways->apply(Manifest::where('uuid', 'manifest-1')->first(), Order::where('uuid', 'o1')->first(), Place::where('uuid', 'p4')->first(), ['role' => 'sideways'], 0, 'orchestrator');
    expect($first->added_by)->toBe('orchestrator')
        ->and(covManifests_Db::sequenceOf()[0])->toBe(covManifests_owStop('pickup')->public_id);
});

test('a new point the route cannot take where asked stays where the builder put it, and nothing is made from nothing', function () {
    $order    = covManifests_owOrder();
    $manifest = Manifest::where('uuid', 'manifest-1')->first();
    $ways     = OrderWaypoints::make();

    // The driver is at a stop further on: no reorder is possible.
    ManifestStop::where('uuid', 'fuel')->update(['status' => 'arrived']);
    $stop = $ways->apply($manifest, $order, Place::where('uuid', 'p5')->first(), ['role' => 'dropoff'], 1, 'driver');
    expect(end(covManifests_Db::sequenceOf()))->toBe($stop->public_id)
        ->and(covManifests_Db::$log->messages('info'))->toContain('An added order waypoint stays where the builder put it.');

    // No payload; a place that is not stored; an order no driver holds.
    expect($ways->apply($manifest, covManifests_Db::order('bare', [], null), Place::where('uuid', 'p5')->first(), [], null, 'driver'))->toBeNull()
        ->and($ways->apply($manifest, $order, new Place(['uuid' => 'unsaved', 'name' => 'Nowhere', 'location' => new Point(51.0, 0.0)]), [], null, 'driver'))->toBeNull();
    covManifests_Db::$connection->table('orders')->where('uuid', 'o1')->update(['driver_assigned_uuid' => null]);
    expect($ways->apply($manifest, Order::where('uuid', 'o1')->first(), Place::where('uuid', 'p6')->first(), [], null, 'driver'))->toBeNull();
});

test('undoing a driver\'s own point takes it off the order and the route, with its items as they were', function () {
    $order    = covManifests_owOrder();
    $manifest = Manifest::where('uuid', 'manifest-1')->first();
    covManifests_Db::insert('entities', ['uuid' => 'parcel', 'public_id' => 'entity_parcel', 'company_uuid' => 'company-1', 'payload_uuid' => 'payload-o1', 'destination_uuid' => 'p3']);
    $ways = OrderWaypoints::make();
    $stop = $ways->apply($manifest, $order, Place::where('uuid', 'p5')->first(), ['role' => 'dropoff', 'items' => ['entity_parcel'], 'new_items' => [['name' => 'Tyre']]], 2, 'driver');

    $after = $ways->undo($stop, 'driver');

    expect($after->uuid)->toBe('manifest-1')
        ->and(Waypoint::where('payload_uuid', 'payload-o1')->pluck('place_uuid')->all())->toBe(['p2'])
        ->and(ManifestStop::where('uuid', $stop->uuid)->exists())->toBeFalse()
        ->and(covManifests_Db::$connection->table('entities')->where('uuid', 'parcel')->value('destination_uuid'))->toBe('p3')
        ->and(covManifests_Db::$connection->table('entities')->where('name', 'Tyre')->whereNull('deleted_at')->count())->toBe(0);

    // An order that is gone: the stop alone comes off.
    $loose = covManifests_Db::stop('loose', 20, ['order_uuid' => 'gone', 'kind' => 'order_point', 'role' => 'waypoint', 'place_uuid' => 'p6']);
    expect($ways->undo($loose, 'driver')->uuid)->toBe('manifest-1')
        ->and(ManifestStop::where('uuid', 'loose')->exists())->toBeFalse();

    // On a route that is gone, there is nothing to work out again.
    $orphan = covManifests_Db::stop('orphan', 1, ['manifest_uuid' => 'gone', 'order_uuid' => 'o1', 'kind' => 'order_point', 'role' => 'waypoint', 'waypoint_uuid' => 'w1', 'place_uuid' => 'p2']);
    expect($ways->undo($orphan, 'driver'))->toBeNull();
});
