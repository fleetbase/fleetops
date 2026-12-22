<?php

require_once __DIR__ . '/../Manifests/covManifestsHarness.php';

use Fleetbase\Carriers\BaseCarrier;
use Fleetbase\Carriers\CarrierProfile;
use Fleetbase\Carriers\Carriers;
use Fleetbase\FleetOps\Http\Filter\OrderFilter;
use Fleetbase\FleetOps\Http\Resources\v1\Index\Order as IndexOrder;
use Fleetbase\FleetOps\Http\Resources\v1\Index\Payload as IndexPayload;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\Payload;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * The order list's rows: how many stops a payload has when they were not read with it, the
 * logo of the carrier that has the order, and the list's `open` filter.
 */
beforeEach(function () {
    covManifests_Db::boot();
    Carbon::setTestNow('2026-08-05 09:00:00');
});

afterEach(function () {
    Carriers::forget('covcourier');
    covManifests_Db::reset();
    Carbon::setTestNow();
});

if (!class_exists('covAssign_Courier')) {
    /** A carrier that exists only here, with a logo. */
    class covAssign_Courier extends BaseCarrier
    {
        public function profile(): CarrierProfile
        {
            return new CarrierProfile('covcourier', 'Cov Courier', logo: 'https://logo.test/cov.svg');
        }
    }
}

test('a payload row counts its stops when the list did not read them, from the count read with it when there is one', function () {
    covManifests_Db::place('a', 51.50, -0.12);
    covManifests_Db::place('b', 51.52, -0.12);
    covManifests_Db::place('c', 51.54, -0.12);
    covManifests_Db::order('o', [], [], ['w-a' => 'a', 'w-b' => 'b', 'w-c' => 'c']);
    $request = Request::create('/v1/orders', 'GET');

    // Not read with it (the model reads its stops unless told not to): it is counted.
    $payload = Payload::without('waypoints')->where('uuid', 'payload-o')->first();
    expect((new IndexPayload($payload))->resolve($request)['waypoints_count'])->toBe(3)
        ->and($payload->relationLoaded('waypoints'))->toBeFalse();

    // Read with it, as lists do: that count, not counted again (a stop gone since would show).
    $counted = Payload::without('waypoints')->withCount('waypoints')->where('uuid', 'payload-o')->first();
    covManifests_Db::$connection->table('waypoints')->where('uuid', 'w-c')->delete();
    expect((new IndexPayload($counted))->resolve($request)['waypoints_count'])->toBe(3)
        ->and((new IndexPayload(Payload::without('waypoints')->where('uuid', 'payload-o')->first()))->resolve($request)['waypoints_count'])->toBe(2);
});

test('the carrier that has an order shows with its logo, and one unknown to the platform without', function () {
    Carriers::register(new covAssign_Courier());
    $carrier = new ReflectionMethod(IndexOrder::class, 'carrierForIndex');
    $row     = fn (array $meta) => $carrier->invoke(new IndexOrder((new Order())->forceFill(['meta' => $meta])));

    expect($row(['carrier' => ['name' => 'Cov Courier', 'key' => 'covcourier', 'reference' => 'CC-1']]))
        ->toBe(['name' => 'Cov Courier', 'key' => 'covcourier', 'reference' => 'CC-1', 'logo' => 'https://logo.test/cov.svg'])
        ->and($row(['carrier' => ['name' => 'Gone Courier', 'key' => 'gone']]))->toBe(['name' => 'Gone Courier', 'key' => 'gone', 'logo' => null])
        ->and($row(['carrier' => ['name' => 'By hand']]))->toBe(['name' => 'By hand', 'logo' => null])
        ->and($row(['carrier' => ['key' => 'covcourier']]))->toBeNull();
});

test('open lists the orders that are not finished, with or without a driver', function () {
    foreach (['created', 'started', 'completed', 'expired', 'order_canceled', 'canceled'] as $status) {
        covManifests_Db::order($status, ['status' => $status, 'driver_assigned_uuid' => $status === 'created' ? null : 'driver-1'], null);
    }
    $listed = function ($open) {
        $filter  = new OrderFilter(Request::create('/int/v1/orders', 'GET'));
        $query   = Order::query();
        $builder = (new ReflectionClass($filter))->getParentClass()->getProperty('builder');
        $builder->setValue($filter, $query);
        $filter->open($open);

        return $query->orderBy('id')->pluck('uuid')->all();
    };

    expect($listed('1'))->toBe(['created', 'started'])
        ->and($listed(true))->toBe(['created', 'started'])
        ->and($listed('0'))->toHaveCount(6);
});
