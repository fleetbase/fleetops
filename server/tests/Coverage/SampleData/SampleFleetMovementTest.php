<?php

/*
 * SampleFleetMovement: planning a driver's loop, the road lookup failing, which
 * organizations' samples move, and a tick moving each driver and its van one step.
 */

require_once __DIR__ . '/CovSampleDataHarness.php';

use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Vehicle;
use Fleetbase\FleetOps\Support\SampleData;
use Fleetbase\FleetOps\Support\SampleFleetMovement;
use Fleetbase\LaravelMysqlSpatial\Types\Point;
use Illuminate\Support\Carbon;

beforeEach(function () {
    covSampleData_Db::boot();
    Carbon::setTestNow(Carbon::parse('2026-12-22 09:00:00'));
});

afterEach(function () {
    covManifests_Db::reset();
});

if (!function_exists('covSampleData_routedDriver')) {
    /** A sample driver of a company on a loop of the given points, at the given step. */
    function covSampleData_routedDriver(string $uuid, string $company, array $route, int $step = 0, array $row = []): Driver
    {
        // A driver is listed only while its user is there.
        covSampleData_Db::user('user-' . $uuid, ['company_uuid' => $company, 'type' => 'driver']);
        covManifests_Db::insert('drivers', array_merge([
            'uuid'         => $uuid,
            'public_id'    => 'driver_' . $uuid,
            'company_uuid' => $company,
            'user_uuid'    => 'user-' . $uuid,
            'meta'         => json_encode(['sample' => true, 'sample_route' => $route, 'sample_step' => $step]),
            'created_at'   => covManifests_Db::now(),
        ], $row));

        return Driver::where('uuid', $uuid)->first();
    }
}

test('a short path is kept as it is', function () {
    expect(SampleFleetMovement::resample([[1.0, 103.0]], 85, 360))->toBe([[1.0, 103.0]])
        ->and(SampleFleetMovement::resample([], 85, 360))->toBe([]);
});

test('a driver whose stop or depot is missing is left without a route', function () {
    covSampleData_Db::company();
    covManifests_Db::place('stop', 1.30, 103.85, ['meta' => json_encode(['sample' => true])]);
    covSampleData_Db::user('user-1', ['type' => 'driver']);
    covManifests_Db::insert('drivers', ['uuid' => 'driver-1', 'public_id' => 'driver_one', 'company_uuid' => 'company-1', 'user_uuid' => 'user-1', 'meta' => json_encode(['sample' => true, 'sample_stop' => 'stop'])]);
    $driver = Driver::where('uuid', 'driver-1')->first();

    // No depot yet.
    SampleFleetMovement::plan($driver);
    expect(Driver::where('uuid', 'driver-1')->first()->meta)->toBe(['sample' => true, 'sample_stop' => 'stop']);

    // A depot with no location.
    covManifests_Db::place('depot', null, null, ['type' => 'depot', 'meta' => json_encode(['sample' => true])]);
    SampleFleetMovement::plan($driver);
    expect(Driver::where('uuid', 'driver-1')->first()->meta)->not->toHaveKey('sample_route');
});

test('a road lookup that fails is logged and leaves a straight line', function () {
    covSampleData_Db::breakCache();

    expect(SampleFleetMovement::roadPath(new Point(1.28, 103.85), new Point(1.30, 103.86)))->toBeNull()
        ->and(covSampleData_Db::warnings())->toContain('[FleetOps] Sample data: route lookup failed');
});

test('a road route of one point is no route', function () {
    covSampleData_Db::fakeRoads([['code' => 'Ok', 'routes' => [['geometry' => covSampleData_polyline([[1.28, 103.85]])]]]]);

    expect(SampleFleetMovement::roadPath(new Point(1.28, 103.85), new Point(1.30, 103.86)))->toBeNull();
});

test('only organizations with a moving sample and someone at the console move', function () {
    covSampleData_Db::company();
    // company-1: a routed sample driver, and a user whose token was used five minutes ago.
    covSampleData_routedDriver('d1', 'company-1', [[1.0, 103.0], [1.1, 103.0]]);
    $active = covSampleData_Db::user('active');
    covManifests_Db::insert('personal_access_tokens', ['tokenable_type' => 'Fleetbase\\Models\\User', 'tokenable_id' => $active, 'last_used_at' => '2026-12-22 08:55:00']);
    // company-2: a routed sample driver, but its user was last seen an hour ago.
    covSampleData_routedDriver('d2', 'company-2', [[1.0, 103.0], [1.1, 103.0]]);
    $idle = covSampleData_Db::user('idle', ['company_uuid' => 'company-2']);
    covManifests_Db::insert('personal_access_tokens', ['tokenable_type' => 'Fleetbase\\Models\\User', 'tokenable_id' => $idle, 'last_used_at' => '2026-12-22 08:00:00']);
    // company-3: someone at the console, but its own drivers have no route.
    $busy = covSampleData_Db::user('busy', ['company_uuid' => 'company-3']);
    covManifests_Db::insert('drivers', ['uuid' => 'd3', 'public_id' => 'driver_d3', 'company_uuid' => 'company-3', 'user_uuid' => 'busy', 'meta' => json_encode(['sample' => true])]);
    covManifests_Db::insert('personal_access_tokens', ['tokenable_type' => 'Fleetbase\\Models\\User', 'tokenable_id' => $busy, 'last_used_at' => '2026-12-22 08:59:00']);

    expect(SampleFleetMovement::activeCompanies())->toBe(['company-1']);
});

test('with no moving sample anywhere no organization moves', function () {
    covSampleData_Db::user('own');
    covManifests_Db::insert('drivers', ['uuid' => 'own', 'public_id' => 'driver_own', 'company_uuid' => 'company-1', 'user_uuid' => 'own', 'meta' => json_encode(['skills' => []])]);

    expect(SampleFleetMovement::activeCompanies())->toBe([]);
});

test('when activity cannot be read every organization with a moving sample moves', function () {
    covSampleData_routedDriver('d1', 'company-1', [[1.0, 103.0], [1.1, 103.0]]);
    covSampleData_routedDriver('d2', 'company-2', [[1.0, 103.0], [1.1, 103.0]]);
    covManifests_Db::$connection->getSchemaBuilder()->drop('personal_access_tokens');

    expect(SampleFleetMovement::activeCompanies())->toEqualCanonicalizing(['company-1', 'company-2'])
        ->and(covSampleData_Db::warnings())->toContain('[FleetOps] Sample data: activity check failed');
});

test('a tick with no organizations moves nobody', function () {
    expect(SampleFleetMovement::tick([]))->toBe(0);
});

test('a tick moves each sample driver and its van one step along its loop', function () {
    covSampleData_Db::company();
    covManifests_Db::insert('vehicles', ['uuid' => 'van-1', 'public_id' => 'vehicle_van_1', 'company_uuid' => 'company-1', 'meta' => json_encode(['sample' => true])]);
    $route = [[1.0, 103.0], [1.001, 103.0], [1.001, 103.001]];
    covSampleData_routedDriver('d1', 'company-1', $route, 2, ['vehicle_uuid' => 'van-1']);
    // A driver with no van, and one whose loop is too short to drive.
    covSampleData_routedDriver('d2', 'company-1', $route, 0);
    covSampleData_routedDriver('d3', 'company-1', [[1.0, 103.0]], 0);
    // Another organization's sample is not moved.
    covSampleData_routedDriver('d4', 'company-2', $route, 0);
    session(['company' => 'console-company']);

    expect(SampleFleetMovement::tick(['company-1']))->toBe(2)
        ->and(session('company'))->toBe('console-company')
        ->and(covSampleData_Db::warnings())->not->toContain('[FleetOps] Sample data: broadcast failed');

    // d1 was at the last step: it wraps round to the start, heading north to the next.
    $d1 = Driver::where('uuid', 'd1')->first();
    expect($d1->meta['sample_step'])->toBe(0)
        ->and([$d1->location->getLat(), $d1->location->getLng()])->toBe([1.0, 103.0])
        ->and((float) $d1->heading)->toBe(0.0)
        ->and((float) $d1->speed)->toBe(SampleFleetMovement::SPEED)
        ->and((bool) $d1->online)->toBeTrue();

    $van = Vehicle::where('uuid', 'van-1')->first();
    expect([$van->location->getLat(), $van->location->getLng()])->toBe([1.0, 103.0])
        ->and((float) $van->heading)->toBe(0.0);

    $d2 = Driver::where('uuid', 'd2')->first();
    expect($d2->meta['sample_step'])->toBe(1)
        ->and((float) $d2->heading)->toBe(90.0);

    expect(Driver::where('uuid', 'd3')->first()->meta['sample_step'])->toBe(0)
        ->and(Driver::where('uuid', 'd4')->first()->meta['sample_step'])->toBe(0);
});

test('a broadcast that fails is logged and the driver still moves', function () {
    covSampleData_routedDriver('d1', 'company-1', [[1.0, 103.0], [1.001, 103.0]]);
    // The broadcast reads the driver's name from its user, and reading users fails.
    app('events')->listen('eloquent.retrieved: ' . Fleetbase\Models\User::class, function () {
        throw new RuntimeException('directory down');
    });

    expect(SampleFleetMovement::tick(['company-1']))->toBe(1)
        ->and(Driver::where('uuid', 'd1')->first()->meta['sample_step'])->toBe(1)
        ->and(covSampleData_Db::warnings())->toContain('[FleetOps] Sample data: broadcast failed');
});

test('planning gives each driver a loop out to its stop and back, starting part way round', function () {
    $company = covSampleData_Db::company();
    SampleData::forCompany($company)->add(1.2868, 103.8545);

    foreach (SampleData::forCompany($company)->movingDrivers() as $driver) {
        $route = $driver->meta['sample_route'];
        $half  = intdiv(count($route), 2);
        // Out and back: the way back retraces the way out, without repeating either end.
        expect($route[0])->toBe([1.2868, 103.8545])
            ->and(array_slice($route, $half + 1))->toBe(array_slice(array_reverse(array_slice($route, 0, $half + 1)), 1, -1))
            ->and($driver->meta['sample_step'])->toBe((int) floor(count($route) * ((crc32($driver->uuid) % 100) / 100)));
    }
});
