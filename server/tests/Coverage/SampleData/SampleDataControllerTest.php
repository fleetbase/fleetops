<?php

/*
 * GET/POST/DELETE fleet-ops/sample-data: anyone in the organization sees what the sample
 * holds; only its administrators add or remove it.
 */

require_once __DIR__ . '/CovSampleDataHarness.php';

use Fleetbase\FleetOps\Http\Controllers\Internal\v1\SampleDataController;
use Fleetbase\FleetOps\Models\Place;
use Illuminate\Support\Carbon;

beforeEach(function () {
    covSampleData_Db::boot();
    Carbon::setTestNow(Carbon::parse('2026-12-22 09:00:00'));
    covSampleData_Db::company();
});

afterEach(function () {
    covManifests_Db::reset();
});

if (!function_exists('covSampleData_consoleUser')) {
    /** A console user of company-1 (owned by owner-1), with these roles. */
    function covSampleData_consoleUser(string $uuid, string $type = 'user', array $roles = []): covSampleData_User
    {
        covSampleData_Db::user($uuid, ['type' => $type]);
        $user            = covSampleData_User::where('uuid', $uuid)->first();
        $user->testRoles = $roles;

        return $user;
    }

    function covSampleData_depot(): ?array
    {
        $depot = Place::where('type', 'depot')->first();

        return $depot ? [$depot->location->getLat(), $depot->location->getLng()] : null;
    }
}

test('anyone in the organization sees what the sample holds', function () {
    $user = covSampleData_consoleUser('member');

    [$status, $body] = covSampleData_Db::out((new SampleDataController())->status(covSampleData_Db::request($user)));

    expect($status)->toBe(200)
        ->and($body)->toBe(['added' => false, 'counts' => ['drivers' => 0, 'vehicles' => 0, 'orders' => 0, 'customers' => 0]]);
});

test('a member who is not an administrator may neither add nor remove the sample', function () {
    $user       = covSampleData_consoleUser('member', 'user', ['Dispatcher']);
    $controller = new SampleDataController();
    $refusal    = ['errors' => ['Ask an administrator of your organization to change the sample data.']];

    expect(covSampleData_Db::out($controller->add(covSampleData_Db::request($user, ['latitude' => 1.3, 'longitude' => 103.8], 'POST'))))->toBe([403, $refusal])
        ->and(covSampleData_Db::out($controller->remove(covSampleData_Db::request($user, [], 'DELETE'))))->toBe([403, $refusal])
        // Nobody signed in is refused too.
        ->and(covSampleData_Db::out($controller->remove(covSampleData_Db::request(null, [], 'DELETE'))))->toBe([403, $refusal])
        ->and(Place::query()->count())->toBe(0);
});

test('a system administrator adds the sample around the map\'s centre', function () {
    $admin = covSampleData_consoleUser('admin', 'admin');

    [$status, $body] = covSampleData_Db::out((new SampleDataController())->add(covSampleData_Db::request($admin, ['latitude' => '51.5072', 'longitude' => '-0.1276'], 'POST')));

    expect($status)->toBe(200)
        ->and($body)->toBe(['added' => true, 'counts' => ['drivers' => 3, 'vehicles' => 3, 'orders' => 6, 'customers' => 2]])
        ->and(covSampleData_depot())->toBe([51.5072, -0.1276]);
});

test('the organization\'s owner adds it with no centre, at the fallback', function () {
    $owner = covSampleData_consoleUser('owner-1');

    [$status, $body] = covSampleData_Db::out((new SampleDataController())->add(covSampleData_Db::request($owner, [], 'POST')));

    expect($status)->toBe(200)
        ->and($body['added'])->toBeTrue()
        ->and(covSampleData_depot())->toBe(Fleetbase\FleetOps\Support\SampleData::FALLBACK_CENTER);
});

test('an administrator removes the sample', function () {
    $administrator = covSampleData_consoleUser('administrator', 'user', ['Administrator']);
    $controller    = new SampleDataController();
    $controller->add(covSampleData_Db::request($administrator, [], 'POST'));

    [$status, $body] = covSampleData_Db::out($controller->remove(covSampleData_Db::request($administrator, [], 'DELETE')));

    expect($status)->toBe(200)
        ->and($body['added'])->toBeFalse()
        ->and(Place::query()->count())->toBe(0);
});

test('a sample that fails to load adds nothing and says so', function () {
    $admin = covSampleData_consoleUser('admin', 'admin');
    // The tracking numbers cannot be written: the whole sample is rolled back.
    covManifests_Db::$connection->getSchemaBuilder()->drop('tracking_numbers');

    [$status, $body] = covSampleData_Db::out((new SampleDataController())->add(covSampleData_Db::request($admin, [], 'POST')));

    expect($status)->toBe(500)
        ->and($body)->toBe(['errors' => ['The sample data did not load. Nothing was added.']])
        ->and(Place::query()->count())->toBe(0)
        ->and(covSampleData_Db::warnings())->toContain('[FleetOps] Sample data: adding failed');
});
