<?php

use Fleetbase\FleetOps\Support\SampleData;
use Fleetbase\FleetOps\Support\SampleFleetMovement;

test('the sample fleet is three drivers, two customers and six orders around one depot', function () {
    expect(SampleData::DRIVERS)->toHaveCount(3)
        ->and(SampleData::CUSTOMERS)->toHaveCount(2)
        ->and(SampleData::ORDERS)->toHaveCount(6)
        ->and(array_column(SampleData::ORDERS, 'code'))->toBe(['SMP-0001', 'SMP-0002', 'SMP-0003', 'SMP-0004', 'SMP-0005', 'SMP-0006'])
        ->and(array_unique(array_column(SampleData::ORDERS, 'status')))->toEqualCanonicalizing(['completed', 'started', 'dispatched', 'created']);

    foreach (SampleData::ORDERS as $order) {
        expect(SampleData::STOPS)->toHaveKey($order['stop'])
            ->and(SampleData::CUSTOMERS)->toHaveKey($order['customer']);
        if ($order['driver'] !== null) {
            expect(SampleData::DRIVERS)->toHaveKey($order['driver']);
        }
    }

    foreach (SampleData::ROUTES as $driver => $stop) {
        expect(SampleData::DRIVERS)->toHaveKey($driver)->and(SampleData::STOPS)->toHaveKey($stop);
    }
});

test('stops are placed in metres from the depot, wherever it is', function () {
    foreach ([[1.2868, 103.8545], [51.5072, -0.1276], [-33.8688, 151.2093], [64.1466, -21.9426]] as $center) {
        $stop = SampleData::offset($center, 1800, 2400);

        expect(SampleFleetMovement::distance($center, $stop))->toBeGreaterThan(2950)->toBeLessThan(3050);
    }
});

test('a route is cut into even steps and keeps both ends', function () {
    $path  = [[1.30, 103.80], [1.30, 103.81], [1.31, 103.81]];
    $steps = SampleFleetMovement::resample($path, 85, 360);

    expect($steps[0])->toBe([1.3, 103.8])
        ->and(end($steps))->toBe([1.31, 103.81]);

    // 85 m along the path; the step that cuts across the corner is a little shorter.
    for ($i = 1; $i < count($steps) - 1; $i++) {
        expect(SampleFleetMovement::distance($steps[$i - 1], $steps[$i]))->toBeGreaterThan(55)->toBeLessThan(86);
    }
});

test('a long route is cut into at most the most steps', function () {
    $steps = SampleFleetMovement::resample([[1.0, 103.0], [1.5, 103.5]], 85, 360);

    expect(count($steps))->toBeLessThanOrEqual(362);
});

test('headings follow the compass', function () {
    expect(SampleFleetMovement::heading([1.0, 103.0], [1.1, 103.0]))->toBe(0.0)
        ->and(SampleFleetMovement::heading([1.0, 103.0], [1.0, 103.1]))->toBe(90.0)
        ->and(SampleFleetMovement::heading([1.0, 103.0], [0.9, 103.0]))->toBe(180.0)
        ->and(SampleFleetMovement::heading([1.0, 103.0], [1.0, 102.9]))->toBe(270.0);
});

test('sample data has its routes, command and schedule', function () {
    $routes   = file_get_contents(dirname(__DIR__, 3) . '/src/routes.php');
    $provider = file_get_contents(dirname(__DIR__, 3) . '/src/Providers/FleetOpsServiceProvider.php');

    expect($routes)->toContain("['prefix' => 'sample-data']")
        ->toContain("\$router->get('/', 'SampleDataController@status');")
        ->toContain("\$router->post('/', 'SampleDataController@add');")
        ->toContain("\$router->delete('/', 'SampleDataController@remove');")
        ->and($provider)->toContain('MoveSampleFleet::class')
        ->toContain("command('fleetops:move-sample-fleet')->everyMinute()->withoutOverlapping(2)->runInBackground()");
});

test('every sample order has a history to its status, so the orders list shows it', function () {
    foreach (SampleData::ORDERS as $order) {
        expect(SampleData::HISTORY)->toHaveKey($order['status']);
        $steps = SampleData::HISTORY[$order['status']];
        expect($steps[0])->toBe('CREATED');
        expect($steps[count($steps) - 1])->toBe($order['status'] === 'created' ? 'CREATED' : strtoupper($order['status']));
    }
});
