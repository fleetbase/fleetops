<?php

require_once __DIR__ . '/covManifestsHarness.php';

use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Manifest;
use Fleetbase\FleetOps\Models\ManifestStop;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Support\Manifests\ManifestBuilder;
use Fleetbase\FleetOps\Support\Manifests\ManifestEvents;
use Illuminate\Support\Carbon;

beforeEach(function () {
    covManifests_Db::boot();
    Carbon::setTestNow('2026-08-05 09:00:00');
    foreach (['pick' => [51.50, -0.10], 'w1p' => [51.51, -0.11], 'drop' => [51.52, -0.12], 'ret' => [51.53, -0.13]] as $uuid => [$lat, $lng]) {
        covManifests_Db::place($uuid, $lat, $lng);
    }
});

afterEach(function () {
    covManifests_Db::reset();
});

if (!function_exists('covManifests_builderOrder')) {
    /** An order with a pickup, one waypoint (and one without a place) and a drop-off, held by the driver. */
    function covManifests_builderOrder(string $uuid = 'o1', array $attributes = []): Order
    {
        return covManifests_Db::order($uuid, $attributes, ['uuid' => 'payload-' . $uuid, 'pickup_uuid' => 'pick', 'dropoff_uuid' => 'drop', 'return_uuid' => 'ret'], [
            'w1-' . $uuid      => ['place_uuid' => 'w1p', 'service_time' => 120],
            'nowhere-' . $uuid => ['place_uuid' => null],
        ]);
    }
}

test('an order\'s points come in visiting order with their keys and planned times', function () {
    $order   = covManifests_builderOrder('o1', ['meta' => json_encode(['service_time_seconds' => '300'])]);
    $builder = ManifestBuilder::make();

    expect($builder->pointsFor($order))->toBe([
        ['key' => 'pickup:pick', 'kind' => 'order_point', 'role' => 'pickup', 'place_uuid' => 'pick', 'waypoint_uuid' => null, 'planned_duration_s' => null],
        ['key' => 'w:w1-o1', 'kind' => 'order_point', 'role' => 'waypoint', 'place_uuid' => 'w1p', 'waypoint_uuid' => 'w1-o1', 'planned_duration_s' => 120],
        ['key' => 'dropoff:drop', 'kind' => 'order_point', 'role' => 'dropoff', 'place_uuid' => 'drop', 'waypoint_uuid' => null, 'planned_duration_s' => 300],
    ])->and(array_column($builder->pointsFor($order, true), 'key'))->toBe(['pickup:pick', 'w:w1-o1', 'dropoff:drop', 'return:ret']);

    $none = covManifests_Db::order('o2', [], null);
    expect($builder->pointsFor($none))->toBe([])
        ->and(ManifestBuilder::keyOf(null, 'p'))->toBe('dropoff:p')
        ->and(ManifestBuilder::stopKey(covManifests_Db::stop('s', 1, ['role' => 'pickup', 'place_uuid' => 'pick'])))->toBe('pickup:pick');
});

test('a driver\'s day is in their timezone, else the company\'s, else the app\'s', function () {
    $driver = covManifests_Db::driver([], ['timezone' => 'Asia/Tokyo']);
    covManifests_Db::insert('companies', ['uuid' => 'company-1', 'name' => 'Acme', 'timezone' => 'America/New_York']);

    expect(ManifestBuilder::timezoneOf($driver))->toBe('Asia/Tokyo')
        ->and(ManifestBuilder::today($driver))->toBe('2026-08-05');

    covManifests_Db::$connection->table('users')->update(['timezone' => 'Not/AZone']);
    expect(ManifestBuilder::timezoneOf(Driver::where('uuid', 'driver-1')->first()))->toBe('America/New_York');

    config()->set('app.timezone', 'Europe/London');
    expect(ManifestBuilder::timezoneOf(null))->toBe('Europe/London');
    config()->set('app.timezone', '');
    expect(ManifestBuilder::timezoneOf(null))->toBe('UTC');

    covManifests_Db::$connection->getSchemaBuilder()->drop('companies');
    expect(ManifestBuilder::timezoneOf(Driver::where('uuid', 'driver-1')->first()))->toBe('UTC');

    // The day an order is worked on: when it is scheduled, never before today.
    config()->set('app.timezone', 'UTC');
    $order = new Order();
    expect(ManifestBuilder::dayFor($order, null))->toBe('2026-08-05');
    $order->scheduled_at = '2026-08-09 10:00:00';
    expect(ManifestBuilder::dayFor($order, null))->toBe('2026-08-09');
    $order->scheduled_at = '2026-08-01 10:00:00';
    expect(ManifestBuilder::dayFor($order, null))->toBe('2026-08-05');
});

test('the driver\'s manifest for a day is the one being worked, else made and published at once', function () {
    $driver  = covManifests_Db::driver(['vehicle_uuid' => 'vehicle-1']);
    $builder = ManifestBuilder::make();

    expect($builder->openFor($driver, '2026-08-05'))->toBeNull();

    $made = $builder->openFor($driver, '2026-08-05', true, null, ManifestEvents::SOURCE_DISPATCH);
    // Built from orders the driver already holds: there is nothing to release, so it is published.
    expect($made->status)->toBe('published')
        ->and($made->published_at)->not->toBeNull()
        ->and($made->vehicle_uuid)->toBe('vehicle-1')
        ->and($made->meta)->toBe(['origin' => 'auto'])
        ->and(covManifests_Db::events('created')[0]->after)->toBe(['scheduled_date' => '2026-08-05', 'driver' => 'driver_one'])
        ->and(covManifests_Db::events('created')[0]->source)->toBe('dispatch');

    covManifests_Db::manifest(['uuid' => 'working', 'public_id' => 'working', 'status' => 'in_progress', 'scheduled_date' => '2026-08-05']);
    expect($builder->openFor($driver, '2026-08-05')->uuid)->toBe('working');
});

test('an assigned order gets one stop per point on the driver\'s manifest for its day', function () {
    covManifests_Db::driver();
    $order = covManifests_builderOrder();

    $manifest = ManifestBuilder::make()->placeOrder($order, ManifestEvents::SOURCE_DISPATCH);

    $stops = ManifestStop::where('manifest_uuid', $manifest->uuid)->orderBy('sequence')->get();
    expect($stops->pluck('role')->all())->toBe(['pickup', 'waypoint', 'dropoff'])
        ->and($stops->pluck('sequence')->all())->toBe([1, 2, 3])
        ->and($stops->pluck('added_by')->unique()->all())->toBe(['dispatch'])
        ->and(Manifest::where('uuid', $manifest->uuid)->value('stop_count'))->toBe(3)
        ->and((int) Manifest::where('uuid', $manifest->uuid)->value('revision'))->toBe(1)
        ->and(Order::where('uuid', 'o1')->value('manifest_uuid'))->toBe($manifest->uuid)
        ->and(count(covManifests_Db::events('stop_added')))->toBe(3);

    // Placed again: nothing new.
    expect(ManifestBuilder::make()->placeOrder(Order::where('uuid', 'o1')->first())->uuid)->toBe($manifest->uuid)
        ->and(ManifestStop::query()->count())->toBe(3);

    // A point the order no longer has comes off; the rest are renumbered.
    covManifests_Db::$connection->table('waypoints')->where('uuid', 'w1-o1')->delete();
    ManifestBuilder::make()->placeOrder(Order::where('uuid', 'o1')->first());
    expect(covManifests_Db::sequenceOf($manifest->uuid))->toHaveCount(2)
        ->and(end(covManifests_Db::events('stop_removed'))->meta)->toBe(['reason' => 'point_removed']);
});

test('stops come off when the order is canceled, deleted, unassigned or given to someone else', function () {
    covManifests_Db::driver();
    covManifests_Db::driver(['uuid' => 'driver-2', 'public_id' => 'driver_two', 'user_uuid' => 'user-2'], ['uuid' => 'user-2', 'public_id' => 'user_two']);
    $builder = ManifestBuilder::make();

    foreach (['canceled' => ['status' => 'canceled'], 'unassigned' => ['driver_assigned_uuid' => null], 'deleted' => ['deleted_at' => '2026-08-05 08:00:00']] as $case => $change) {
        covManifests_builderOrder($case);
        $manifest = $builder->placeOrder(Order::where('uuid', $case)->first());
        // A stop already done stays.
        ManifestStop::where('order_uuid', $case)->where('role', 'pickup')->update(['status' => 'completed']);
        covManifests_Db::$connection->table('orders')->where('uuid', $case)->update($change);

        expect($builder->placeOrder(Order::withTrashed()->where('uuid', $case)->first()))->toBeNull()
            ->and(ManifestStop::where('order_uuid', $case)->pluck('status')->all())->toBe(['completed'])
            ->and(end(covManifests_Db::events('stop_removed'))->meta['reason'])->toBe('order_' . $case);
    }

    // Reassigned: what is still to do moves to the other driver's route.
    $order = covManifests_builderOrder('moved');
    $first = $builder->placeOrder($order);
    covManifests_Db::$connection->table('orders')->where('uuid', 'moved')->update(['driver_assigned_uuid' => 'driver-2']);
    $second = $builder->placeOrder(Order::where('uuid', 'moved')->first());

    expect($second->driver_uuid)->toBe('driver-2')
        ->and(ManifestStop::where('manifest_uuid', $first->uuid)->where('order_uuid', 'moved')->count())->toBe(0)
        ->and(ManifestStop::where('manifest_uuid', $second->uuid)->count())->toBe(3)
        ->and(end(covManifests_Db::events('stop_removed'))->meta['reason'] ?? null)->not->toBeNull();
});

test('a completed order completes its stops; an order with no points keeps what it has', function () {
    covManifests_Db::driver();
    $order    = covManifests_builderOrder();
    $builder  = ManifestBuilder::make();
    $manifest = $builder->placeOrder($order);

    covManifests_Db::$connection->table('orders')->where('uuid', 'o1')->update(['status' => 'completed']);
    expect($builder->placeOrder(Order::where('uuid', 'o1')->first())->uuid)->toBe($manifest->uuid)
        ->and(ManifestStop::where('order_uuid', 'o1')->pluck('status')->unique()->all())->toBe(['completed']);

    $empty = covManifests_Db::order('empty', [], ['pickup_uuid' => null, 'dropoff_uuid' => null]);
    expect($builder->placeOrder($empty))->toBeNull();
});

test('a finished route of an earlier day is history: today\'s work goes on a new one', function () {
    covManifests_Db::driver();
    covManifests_Db::manifest(['uuid' => 'old', 'public_id' => 'old', 'status' => 'completed', 'scheduled_date' => '2026-08-01']);
    covManifests_builderOrder();
    covManifests_Db::stop('old-pick', 1, ['manifest_uuid' => 'old', 'order_uuid' => 'o1', 'kind' => 'order_point', 'role' => 'pickup', 'place_uuid' => 'pick', 'status' => 'completed']);
    covManifests_Db::$connection->table('orders')->where('uuid', 'o1')->update(['status' => 'dispatched', 'started' => 0]);

    $manifest = ManifestBuilder::make()->placeOrder(Order::where('uuid', 'o1')->first());

    expect($manifest->uuid)->not->toBe('old')
        ->and($manifest->scheduled_date->toDateString())->toBe('2026-08-05')
        ->and(ManifestStop::where('manifest_uuid', $manifest->uuid)->pluck('role')->all())->toBe(['waypoint', 'dropoff']);
});

test('placing an order never fails the save that asked for it, and is not re-entered', function () {
    $builder = ManifestBuilder::make();
    expect($builder->placeOrder(new Order()))->toBeNull();

    $order = covManifests_builderOrder();
    (new ReflectionProperty(ManifestBuilder::class, 'placing'))->setValue(null, ['o1' => true]);
    expect($builder->placeOrder($order))->toBeNull();
    (new ReflectionProperty(ManifestBuilder::class, 'placing'))->setValue(null, []);

    covManifests_Db::$connection->getSchemaBuilder()->drop('manifest_stops');
    expect($builder->placeOrder($order))->toBeNull()
        ->and(covManifests_Db::$log->messages('warning'))->toContain('Manifest stops for an order could not be kept');
});

test('stops added by the driver, the orchestrator or nobody in particular say who added them', function () {
    covManifests_Db::driver();
    $manifest = covManifests_Db::manifest(['status' => 'completed']);
    $builder  = ManifestBuilder::make();
    $point    = ['place_uuid' => 'pick', 'kind' => 'fuel'];

    expect($builder->appendStops($manifest, null, [$point], ManifestEvents::SOURCE_DRIVER)->first()->added_by)->toBe('driver')
        ->and($manifest->status)->toBe('active')
        ->and($builder->appendStops($manifest, null, [$point], ManifestEvents::SOURCE_ORCHESTRATOR)->first()->added_by)->toBe('orchestrator')
        ->and($builder->appendStops($manifest, null, [$point], ManifestEvents::SOURCE_ORDER_FLOW)->first()->added_by)->toBe('system')
        // An order's points are never the driver's own, even when the driver put the order on the route.
        ->and($builder->appendStops($manifest, covManifests_builderOrder(), [$point], ManifestEvents::SOURCE_DRIVER)->first()->added_by)->toBe('system')
        ->and($builder->appendStops($manifest, null, [], ManifestEvents::SOURCE_DRIVER)->isEmpty())->toBeTrue()
        ->and(ManifestStop::where('manifest_uuid', 'manifest-1')->pluck('sequence')->all())->toBe([1, 2, 3, 4]);
});

test('settling a route the builder made and nobody started, left empty, deletes it', function () {
    covManifests_Db::driver();
    $manifest = covManifests_Db::manifest(['status' => 'published', 'meta' => json_encode(['origin' => 'auto'])]);
    $stop     = covManifests_Db::stop('only', 1);
    $stop->load('manifest');

    ManifestBuilder::make()->removeStop($stop, ManifestEvents::SOURCE_DISPATCH, 'removed');

    expect(Manifest::where('uuid', 'manifest-1')->exists())->toBeFalse()
        ->and(end(covManifests_Db::events('status'))->after)->toBe(['status' => 'deleted']);

    // A stop with no manifest is just deleted.
    $loose = covManifests_Db::stop('loose', 1, ['manifest_uuid' => 'gone']);
    ManifestBuilder::make()->removeStop($loose, ManifestEvents::SOURCE_SYSTEM, 'removed');
    expect(ManifestStop::where('uuid', 'loose')->exists())->toBeFalse();
});

test('today\'s manifest is built from the orders the driver holds, and stops of orders gone are taken off', function () {
    $driver = covManifests_Db::driver();
    covManifests_builderOrder('held');
    covManifests_builderOrder('later', ['scheduled_at' => '2026-08-09 10:00:00']);
    covManifests_builderOrder('finished', ['status' => 'completed']);
    $builder = ManifestBuilder::make();

    expect($builder->ensureDay(covManifests_Db::driver(['uuid' => 'driver-x', 'public_id' => 'driver_x', 'user_uuid' => 'user-x'], ['uuid' => 'user-x', 'public_id' => 'user_x'])))->toBeNull();

    $manifest = $builder->ensureDay($driver);
    expect(ManifestStop::where('manifest_uuid', $manifest->uuid)->pluck('order_uuid')->unique()->values()->all())->toBe(['held']);

    // The order went to someone else behind the route's back.
    covManifests_Db::$connection->table('orders')->where('uuid', 'held')->update(['driver_assigned_uuid' => null]);
    $manifest = $builder->ensureDay($driver);
    expect(ManifestStop::where('order_uuid', 'held')->count())->toBe(0);
});

test('the driver going online makes today\'s draft active, and a failure is only logged', function () {
    $driver = covManifests_Db::driver();
    covManifests_builderOrder();
    $builder = ManifestBuilder::make();

    $manifest = $builder->activateToday($driver);
    expect($manifest->status)->toBe('active')
        ->and(end(covManifests_Db::events('status'))->after)->toBe(['status' => 'active']);
    // Already active: no second event.
    $count = count(covManifests_Db::events('status'));
    $builder->activate($manifest);
    expect(count(covManifests_Db::events('status')))->toBe($count);

    expect($builder->activateToday(covManifests_Db::driver(['uuid' => 'driver-x', 'public_id' => 'driver_x', 'user_uuid' => 'user-x'], ['uuid' => 'user-x', 'public_id' => 'user_x'])))->toBeNull();

    covManifests_Db::$connection->getSchemaBuilder()->drop('orders');
    expect($builder->activateToday($driver))->toBeNull()
        ->and(covManifests_Db::$log->messages('warning'))->toContain('Today\'s manifest could not be made active');
});

test('an order going back gets one return stop at the end of its route', function () {
    covManifests_Db::driver();
    $order   = covManifests_builderOrder();
    $builder = ManifestBuilder::make();

    expect($builder->addReturnStop(covManifests_Db::order('nodriver', ['driver_assigned_uuid' => null], ['pickup_uuid' => 'pick'])))->toBeNull()
        ->and($builder->addReturnStop(covManifests_Db::order('noplace', [], null)))->toBeNull();

    // No route yet: today's is made for it.
    $return = $builder->addReturnStop($order);
    expect($return->role)->toBe('return')->and($return->place_uuid)->toBe('ret');
    // Kept once.
    expect($builder->addReturnStop($order)->uuid)->toBe($return->uuid);

    // Back to the pickup when there is no return place, on the route that holds the order.
    $other = covManifests_Db::order('o2', [], ['pickup_uuid' => 'pick', 'dropoff_uuid' => 'drop']);
    $builder->placeOrder($other);
    $back = $builder->addReturnStop($other);
    expect($back->place_uuid)->toBe('pick')->and($back->manifest_uuid)->toBe($return->manifest_uuid);
});

test('a stop sent to the end of the route is still to do, renumbered, with what was said about it', function () {
    covManifests_Db::driver();
    $manifest = covManifests_Db::manifest(['status' => 'completed']);
    covManifests_Db::stop('a', 1, ['status' => 'arrived', 'meta' => json_encode(['note' => 'x'])]);
    covManifests_Db::stop('b', 2);

    $stop = ManifestBuilder::make()->moveToEnd(ManifestStop::where('uuid', 'a')->first(), ManifestEvents::SOURCE_ORDER_FLOW, ['attempt' => 1]);

    expect($stop->status)->toBe('pending')
        ->and($stop->sequence)->toBe(2)
        ->and($stop->meta)->toBe(['note' => 'x', 'attempt' => 1])
        ->and(covManifests_Db::sequenceOf())->toBe(['stop_b', 'stop_a'])
        ->and(Manifest::where('uuid', 'manifest-1')->value('status'))->toBe('active')
        ->and(covManifests_Db::events('stop_moved')[0]->meta)->toBe(['attempt' => 1]);

    $loose = ManifestBuilder::make()->moveToEnd(covManifests_Db::stop('loose', 1, ['manifest_uuid' => 'gone']));
    expect($loose->sequence)->toBe(2);
});

test('a manifest of one drop-off stop per order is rebuilt into one stop per point', function () {
    covManifests_Db::driver();
    $manifest = covManifests_Db::manifest();
    $builder  = ManifestBuilder::make();

    expect($builder->rebuild($manifest))->toBe(0);

    covManifests_builderOrder('o1');
    covManifests_builderOrder('o2');
    covManifests_Db::order('bare', [], null);
    covManifests_Db::stop('legacy-o1', 1, ['order_uuid' => 'o1', 'place_uuid' => 'drop', 'kind' => null, 'role' => null]);
    covManifests_Db::stop('legacy-o1-again', 2, ['order_uuid' => 'o1', 'place_uuid' => 'drop', 'kind' => null, 'role' => null]);
    covManifests_Db::stop('fuel', 3, ['order_uuid' => null, 'kind' => null, 'role' => null]);
    covManifests_Db::stop('legacy-o2', 4, ['order_uuid' => 'o2', 'place_uuid' => 'somewhere-else', 'kind' => null, 'role' => null, 'added_by' => 'dispatch']);
    covManifests_Db::stop('legacy-bare', 5, ['order_uuid' => 'bare', 'kind' => null, 'role' => null]);

    $added = $builder->rebuild($manifest);

    $stops = ManifestStop::where('manifest_uuid', 'manifest-1')->orderBy('sequence')->get();
    expect($added)->toBe(4)
        ->and($stops->map(fn ($s) => [$s->order_uuid, $s->role, $s->kind])->all())->toBe([
            ['o1', 'pickup', 'order_point'],
            ['o1', 'waypoint', 'order_point'],
            ['o1', 'dropoff', 'order_point'],
            ['o1', null, null],
            [null, null, 'custom'],
            ['o2', 'pickup', 'order_point'],
            ['o2', 'waypoint', 'order_point'],
            ['o2', 'dropoff', 'order_point'],
            ['bare', 'dropoff', 'order_point'],
        ])
        ->and(ManifestStop::where('uuid', 'legacy-o1')->value('added_by'))->toBe('orchestrator')
        ->and(ManifestStop::where('uuid', 'legacy-o2')->value('added_by'))->toBe('dispatch')
        ->and(ManifestStop::where('uuid', 'legacy-o2')->value('place_uuid'))->toBe('drop')
        ->and(covManifests_Db::events('rebuilt')[0]->after)->toBe(['stops' => 9]);
});
