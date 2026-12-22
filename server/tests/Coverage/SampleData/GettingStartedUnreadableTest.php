<?php

/*
 * GettingStarted: where the phone and extension steps' tables cannot be read (an
 * install without the registry or device tables), the steps stay open instead of
 * failing the checklist.
 */

require_once __DIR__ . '/CovSampleDataHarness.php';

use Fleetbase\FleetOps\Support\GettingStarted;

beforeEach(function () {
    covSampleData_Db::boot();
});

afterEach(function () {
    covManifests_Db::reset();
});

test('steps whose tables cannot be read stay open', function () {
    $company = covSampleData_Db::company();
    // An offline driver of the organization's own: the phone step looks for a registered device.
    covSampleData_Db::user('user-1', ['type' => 'driver']);
    covManifests_Db::insert('drivers', ['uuid' => 'driver-1', 'public_id' => 'driver_one', 'company_uuid' => 'company-1', 'user_uuid' => 'user-1', 'online' => 0]);
    $schema = covManifests_Db::$connection->getSchemaBuilder();

    expect($schema->hasTable('user_devices'))->toBeFalse()
        ->and($schema->hasTable('registry_extension_installs'))->toBeFalse();

    $status = GettingStarted::forCompany($company)->get();

    expect(array_column($status['steps'], 'completed', 'key'))->toBe([
        'add_driver'     => true,
        'driver_app'     => false,
        'create_order'   => false,
        'add_extensions' => false,
    ])
        ->and($status['next_step'])->toBe('driver_app')
        ->and($status['progress'])->toBe(['completed' => 1, 'total' => 4, 'percent' => 25]);
});
