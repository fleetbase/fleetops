<?php

/*
 * SampleData::add(): the fleet it writes around one depot, where the depot goes, that a
 * second add changes nothing, and that a live map refresh that fails is only logged.
 */

require_once __DIR__ . '/CovSampleDataHarness.php';

use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\Place;
use Fleetbase\FleetOps\Models\TrackingNumber;
use Fleetbase\FleetOps\Models\TrackingStatus;
use Fleetbase\FleetOps\Models\Vehicle;
use Fleetbase\FleetOps\Support\SampleData;
use Fleetbase\LaravelMysqlSpatial\Types\Point;
use Illuminate\Support\Carbon;

beforeEach(function () {
    covSampleData_Db::boot();
    Carbon::setTestNow(Carbon::parse('2026-12-22 09:00:00'));
});

afterEach(function () {
    config(['api.cache.enabled' => false]);
    covManifests_Db::reset();
});

test('adding the sample writes three drivers with vans, two customers and six orders with their history', function () {
    $company = covSampleData_Db::company();
    session(['company' => 'someone-else']);

    $status = SampleData::forCompany($company)->add(51.5072, -0.1276);

    expect($status)->toBe([
        'added'  => true,
        'counts' => ['drivers' => 3, 'vehicles' => 3, 'orders' => 6, 'customers' => 2],
    ])
        // The session's company is put back as it was.
        ->and(session('company'))->toBe('someone-else');

    // The depot sits on the centre given, each stop its metres away.
    $depot = Place::where('type', 'depot')->first();
    expect($depot->name)->toBe('Sample depot')
        ->and($depot->location)->toBeInstanceOf(Point::class)
        ->and([$depot->location->getLat(), $depot->location->getLng()])->toBe([51.5072, -0.1276])
        ->and(Place::query()->count())->toBe(7)
        ->and(SampleData::scope(Place::query())->count())->toBe(7);

    $marina = Place::where('name', 'Harbour Café, Marina')->first();
    expect([$marina->location->getLat(), $marina->location->getLng()])->toBe(SampleData::offset([51.5072, -0.1276], -1200, 3100));

    // Sample drivers cannot sign in: no phone, no password, an address nobody reads.
    $drivers = Driver::orderBy('id')->get();
    expect($drivers)->toHaveCount(3);
    foreach ($drivers as $index => $driver) {
        $user = covManifests_Db::$connection->table('users')->where('uuid', $driver->user_uuid)->first();
        expect($user->name)->toBe(SampleData::DRIVERS[$index]['name'])
            ->and($user->phone)->toBeNull()
            ->and($user->status)->toBe('inactive')
            ->and($user->email)->toEndWith('@sample.fleetbase.invalid')
            ->and(Vehicle::where('uuid', $driver->vehicle_uuid)->value('plate_number'))->toBe(SampleData::DRIVERS[$index]['plate'])
            ->and($driver->meta['sample'])->toBeTrue()
            ->and($driver->meta['sample_stop'])->toBe(Place::where('name', SampleData::STOPS[SampleData::ROUTES[$index]]['name'])->value('uuid'));
    }

    // The road network did not answer: each driver drives a straight line out and back.
    $first = $drivers[0]->fresh();
    $route = $first->meta['sample_route'];
    $stop  = Place::where('uuid', $first->meta['sample_stop'])->first();
    expect($route[0])->toBe([51.5072, -0.1276])
        ->and($route)->toContain([$stop->location->getLat(), $stop->location->getLng()])
        ->and($first->meta['sample_step'])->toBeInt()->toBeLessThan(count($route));

    // Each order carries its status, driver and the steps it went through.
    $orders = Order::orderBy('internal_id')->get();
    expect($orders->pluck('internal_id')->all())->toBe(array_column(SampleData::ORDERS, 'code'))
        ->and($orders->pluck('status')->all())->toBe(array_column(SampleData::ORDERS, 'status'));

    foreach (SampleData::ORDERS as $index => $definition) {
        $order = $orders[$index];
        expect($order->tracking_number_uuid)->not->toBeNull()
            ->and($order->driver_assigned_uuid)->toBe($definition['driver'] === null ? null : $drivers[$definition['driver']]->uuid)
            ->and((bool) $order->dispatched)->toBe($definition['driver'] !== null);

        $codes = TrackingStatus::where('tracking_number_uuid', $order->tracking_number_uuid)->orderBy('created_at')->pluck('code')->all();
        expect($codes)->toBe(SampleData::HISTORY[$definition['status']]);

        $latest = TrackingStatus::where('tracking_number_uuid', $order->tracking_number_uuid)->where('code', end($codes))->value('uuid');
        expect(TrackingNumber::where('uuid', $order->tracking_number_uuid)->value('status_uuid'))->toBe($latest);
    }

    // The completed order's last step is at its stop.
    $completed = TrackingStatus::where('code', 'COMPLETED')->first();
    expect((bool) $completed->complete)->toBeTrue()
        ->and($completed->status)->toBe('Order Completed');

    // Moving drivers are those with a stop to drive to.
    expect(SampleData::forCompany($company)->movingDrivers()->pluck('uuid')->all())->toBe($drivers->pluck('uuid')->all());
});

test('a second add leaves the sample as it is', function () {
    $company = covSampleData_Db::company();
    SampleData::forCompany($company)->add();
    $orders = Order::pluck('uuid')->all();

    expect(SampleData::forCompany($company)->exists())->toBeTrue();

    $status = SampleData::forCompany($company)->add(10.0, 10.0);

    expect($status['counts'])->toBe(['drivers' => 3, 'vehicles' => 3, 'orders' => 6, 'customers' => 2])
        ->and(Order::pluck('uuid')->all())->toBe($orders)
        ->and(Place::where('type', 'depot')->count())->toBe(1);
});

test('an organization with only sample orders already has the sample', function () {
    $company = covSampleData_Db::company();
    covManifests_Db::insert('orders', ['uuid' => 'order-s', 'public_id' => 'order_s', 'company_uuid' => 'company-1', 'meta' => json_encode(['sample' => true])]);

    expect(SampleData::forCompany($company)->exists())->toBeTrue();
});

test('with no centre the depot goes to the organization\'s newest place, else to the fallback', function () {
    $company = covSampleData_Db::company();
    $sample  = SampleData::forCompany($company);

    expect($sample->center())->toBe(SampleData::FALLBACK_CENTER)
        // A centre off the globe, or the null island, is not a centre.
        ->and($sample->center(95.0, 10.0))->toBe(SampleData::FALLBACK_CENTER)
        ->and($sample->center(0.0, 0.0))->toBe(SampleData::FALLBACK_CENTER)
        ->and($sample->center(1.5, null))->toBe(SampleData::FALLBACK_CENTER)
        ->and($sample->center(-33.8688, 151.2093))->toBe([-33.8688, 151.2093]);

    covManifests_Db::place('old', 40.7128, -74.006, ['created_at' => '2026-01-01 00:00:00']);
    covManifests_Db::place('new', 35.6762, 139.6503, ['created_at' => '2026-06-01 00:00:00']);
    // A newer sample place and another organization's place do not count.
    covManifests_Db::place('sample', 1.0, 1.0, ['created_at' => '2026-07-01 00:00:00', 'meta' => json_encode(['sample' => true])]);
    covManifests_Db::place('elsewhere', 2.0, 2.0, ['created_at' => '2026-08-01 00:00:00', 'company_uuid' => 'company-2']);

    expect($sample->center())->toBe([35.6762, 139.6503]);

    SampleData::forCompany($company)->add();
    $depot = Place::where('type', 'depot')->first();

    expect([$depot->location->getLat(), $depot->location->getLng()])->toBe([35.6762, 139.6503]);
});

test('a newest place at the null island leaves the depot at the fallback', function () {
    $company = covSampleData_Db::company();
    covManifests_Db::place('nowhere', 0.0, 0.0);

    expect(SampleData::forCompany($company)->center())->toBe(SampleData::FALLBACK_CENTER);
});

test('a road route found for a driver is the one it drives', function () {
    $company = covSampleData_Db::company();
    // The road bends east on its way north.
    $polyline = covSampleData_polyline([[1.2868, 103.8545], [1.2918, 103.8600], [1.2968, 103.8545]]);
    covSampleData_Db::fakeRoads([['code' => 'Ok', 'routes' => [['geometry' => $polyline]]]]);

    SampleData::forCompany($company)->add();

    $driver = Driver::orderBy('id')->first();
    $route  = $driver->meta['sample_route'];
    // It went through the bend, not straight to the stop.
    $bend = collect($route)->first(fn ($point) => abs($point[0] - 1.2918) < 0.0005 && abs($point[1] - 103.86) < 0.0005);
    expect($bend)->not->toBeNull()
        ->and($route[0])->toBe([1.2868, 103.8545]);
});

test('a cache refresh that fails is logged, and the sample is still removed', function () {
    $company = covSampleData_Db::company();
    covManifests_Db::insert('vehicles', ['uuid' => 'v-s', 'public_id' => 'v_s', 'company_uuid' => 'company-1', 'meta' => json_encode(['sample' => true])]);

    // The live cache is down (LiveCacheService reports that itself); the API list cache is misconfigured.
    covSampleData_Db::breakCache();
    config(['api.cache.enabled' => ['not' => 'a flag']]);

    $status = SampleData::forCompany($company)->remove();

    expect($status['added'])->toBeFalse()
        ->and(Vehicle::query()->count())->toBe(0)
        ->and(covSampleData_Db::warnings())->toContain('[FleetOps] Sample data: refreshing the cached Order lists failed')
        ->toContain('[FleetOps] Sample data: refreshing the cached User lists failed')
        ->toHaveCount(11);
});
