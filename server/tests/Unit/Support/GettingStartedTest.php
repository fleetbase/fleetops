<?php

use Fleetbase\FleetOps\Support\GettingStarted;
use Fleetbase\FleetOps\Support\SampleData;
use Fleetbase\Models\Company;
use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\Eloquent\Model as EloquentModel;
use Illuminate\Database\SQLiteConnection;

class FleetOpsGettingStartedUnitDatabaseProbe
{
    public function __construct(private SQLiteConnection $connection)
    {
    }

    public function connection(): SQLiteConnection
    {
        return $this->connection;
    }

    public function __call(string $method, array $arguments)
    {
        return $this->connection->{$method}(...$arguments);
    }
}

function fleetopsGettingStartedUnitUseInMemoryConnection(): SQLiteConnection
{
    $connection = new SQLiteConnection(new PDO('sqlite::memory:'));
    $connection->statement('create table users (uuid varchar(64), company_uuid varchar(64) null, meta text null, deleted_at datetime null)');
    $connection->statement('create table drivers (uuid varchar(64), company_uuid varchar(64), user_uuid varchar(64), online integer default 0, meta text null, deleted_at datetime null)');
    $connection->statement('create table vehicles (uuid varchar(64), company_uuid varchar(64), meta text null, deleted_at datetime null)');
    $connection->statement('create table contacts (uuid varchar(64), company_uuid varchar(64), meta text null, deleted_at datetime null)');
    $connection->statement('create table places (uuid varchar(64), company_uuid varchar(64), meta text null, deleted_at datetime null)');
    $connection->statement('create table orders (uuid varchar(64), company_uuid varchar(64), driver_assigned_uuid varchar(64) null, payload_uuid varchar(64) null, tracking_number_uuid varchar(64) null, meta text null, deleted_at datetime null)');
    $connection->statement('create table payloads (uuid varchar(64), company_uuid varchar(64) null, deleted_at datetime null)');
    $connection->statement('create table waypoints (uuid varchar(64), payload_uuid varchar(64) null)');
    $connection->statement('create table entities (uuid varchar(64), payload_uuid varchar(64) null)');
    $connection->statement('create table tracking_numbers (uuid varchar(64), deleted_at datetime null)');
    $connection->statement('create table tracking_statuses (uuid varchar(64), company_uuid varchar(64), tracking_number_uuid varchar(64) null, code varchar(64) null, deleted_at datetime null)');
    $connection->statement('create table positions (uuid varchar(64), subject_uuid varchar(64) null)');
    $connection->statement('create table user_devices (uuid varchar(64), user_uuid varchar(64) null)');
    $connection->statement('create table registry_extension_installs (uuid varchar(64), company_uuid varchar(64), deleted_at datetime null)');
    $resolver = new ConnectionResolver([
        'default' => $connection,
        'mysql'   => $connection,
    ]);
    $resolver->setDefaultConnection('mysql');
    EloquentModel::setConnectionResolver($resolver);
    app()->instance('db', new FleetOpsGettingStartedUnitDatabaseProbe($connection));
    Illuminate\Support\Facades\DB::clearResolvedInstance('db');

    return $connection;
}

function fleetopsGettingStartedUnitCompany(): Company
{
    $company = new Company();
    $company->setRawAttributes(['uuid' => 'company-onboarding'], true);

    return $company;
}

test('getting started checklist reports empty onboarding state', function () {
    fleetopsGettingStartedUnitUseInMemoryConnection();

    $status = GettingStarted::forCompany(fleetopsGettingStartedUnitCompany())->get();

    expect($status)->toMatchArray([
        'profile_source' => 'generic',
        'profile'        => null,
        'is_completed'   => false,
        'progress'       => [
            'completed' => 0,
            'total'     => 4,
            'percent'   => 0,
        ],
        'next_step' => 'add_driver',
    ])
        ->and(array_column($status['steps'], 'key'))->toBe([
            'add_driver',
            'driver_app',
            'create_order',
            'add_extensions',
        ])
        ->and(array_column($status['steps'], 'completed'))->toBe([false, false, false, false])
        ->and($status['steps'][0])->toMatchArray([
            'title'    => 'Add a driver',
            'estimate' => '1 min',
            'icon'     => 'id-card',
            'route'    => 'console.fleet-ops.management.drivers.index.new',
        ])
        ->and(array_column($status['recommendations'], 'key'))->toBe([
            'route_optimization',
            'live_fleet',
            'service_rates',
            'customer_portal',
        ])
        ->and($status['sample'])->toBe([
            'added'  => false,
            'counts' => ['drivers' => 0, 'vehicles' => 0, 'orders' => 0, 'customers' => 0],
        ]);
});

function fleetopsGettingStartedUnitSample(SQLiteConnection $connection): void
{
    $sample = json_encode(['sample' => true]);
    $connection->table('users')->insert(['uuid' => 'sample-user', 'company_uuid' => 'company-onboarding', 'meta' => $sample]);
    $connection->table('drivers')->insert(['uuid' => 'sample-driver', 'company_uuid' => 'company-onboarding', 'user_uuid' => 'sample-user', 'online' => 1, 'meta' => $sample]);
    $connection->table('vehicles')->insert(['uuid' => 'sample-vehicle', 'company_uuid' => 'company-onboarding', 'meta' => $sample]);
    $connection->table('contacts')->insert(['uuid' => 'sample-customer', 'company_uuid' => 'company-onboarding', 'meta' => $sample]);
    $connection->table('places')->insert(['uuid' => 'sample-place', 'company_uuid' => 'company-onboarding', 'meta' => $sample]);
    $connection->table('payloads')->insert(['uuid' => 'sample-payload', 'company_uuid' => 'company-onboarding']);
    $connection->table('waypoints')->insert(['uuid' => 'sample-waypoint', 'payload_uuid' => 'sample-payload']);
    $connection->table('tracking_numbers')->insert(['uuid' => 'sample-tracking']);
    $connection->table('tracking_statuses')->insert(['uuid' => 'sample-status', 'company_uuid' => 'company-onboarding', 'tracking_number_uuid' => 'sample-tracking', 'code' => 'STARTED']);
    $connection->table('orders')->insert(['uuid' => 'sample-order', 'company_uuid' => 'company-onboarding', 'driver_assigned_uuid' => 'sample-driver', 'payload_uuid' => 'sample-payload', 'tracking_number_uuid' => 'sample-tracking', 'meta' => $sample]);
    $connection->table('positions')->insert(['uuid' => 'sample-position', 'subject_uuid' => 'sample-driver']);
}

test('sample data does not tick any step, and is reported', function () {
    $connection = fleetopsGettingStartedUnitUseInMemoryConnection();
    fleetopsGettingStartedUnitSample($connection);

    $status = GettingStarted::forCompany(fleetopsGettingStartedUnitCompany())->get();

    expect(array_column($status['steps'], 'completed'))->toBe([false, false, false, false])
        ->and($status['sample'])->toBe([
            'added'  => true,
            'counts' => ['drivers' => 1, 'vehicles' => 1, 'orders' => 1, 'customers' => 1],
        ]);
});

test('removing sample data leaves the organization\'s own records', function () {
    $connection = fleetopsGettingStartedUnitUseInMemoryConnection();
    fleetopsGettingStartedUnitSample($connection);
    $connection->table('users')->insert(['uuid' => 'own-user', 'company_uuid' => 'company-onboarding']);
    $connection->table('drivers')->insert(['uuid' => 'own-driver', 'company_uuid' => 'company-onboarding', 'user_uuid' => 'own-user', 'meta' => json_encode(['skills' => []])]);
    $connection->table('orders')->insert(['uuid' => 'own-order', 'company_uuid' => 'company-onboarding']);
    $connection->table('places')->insert(['uuid' => 'other-company-sample', 'company_uuid' => 'company-other', 'meta' => json_encode(['sample' => true])]);

    $status = SampleData::forCompany(fleetopsGettingStartedUnitCompany())->remove();

    expect($status['added'])->toBeFalse()
        ->and($connection->table('drivers')->pluck('uuid')->all())->toBe(['own-driver'])
        ->and($connection->table('users')->pluck('uuid')->all())->toBe(['own-user'])
        ->and($connection->table('orders')->pluck('uuid')->all())->toBe(['own-order'])
        ->and($connection->table('places')->pluck('uuid')->all())->toBe(['other-company-sample'])
        ->and($connection->table('vehicles')->count())->toBe(0)
        ->and($connection->table('contacts')->count())->toBe(0)
        ->and($connection->table('payloads')->count())->toBe(0)
        ->and($connection->table('waypoints')->count())->toBe(0)
        ->and($connection->table('tracking_numbers')->count())->toBe(0)
        ->and($connection->table('tracking_statuses')->count())->toBe(0)
        ->and($connection->table('positions')->count())->toBe(0);
});

test('getting started checklist tracks the organization\'s own drivers, phones, orders and extensions', function () {
    $connection = fleetopsGettingStartedUnitUseInMemoryConnection();
    $connection->table('users')->insert(['uuid' => 'user-uuid', 'company_uuid' => 'company-onboarding']);
    $connection->table('drivers')->insert(['uuid' => 'driver-uuid', 'company_uuid' => 'company-onboarding', 'user_uuid' => 'user-uuid']);

    $checklist = fn () => array_column(GettingStarted::forCompany(fleetopsGettingStartedUnitCompany())->get()['steps'], 'completed');

    expect($checklist())->toBe([true, false, false, false]);

    $connection->table('user_devices')->insert(['uuid' => 'device-uuid', 'user_uuid' => 'user-uuid']);
    $connection->table('orders')->insert(['uuid' => 'order-uuid', 'company_uuid' => 'company-onboarding']);
    expect($checklist())->toBe([true, true, true, false]);

    $connection->table('registry_extension_installs')->insert(['uuid' => 'install-uuid', 'company_uuid' => 'company-onboarding']);
    $status = GettingStarted::forCompany(fleetopsGettingStartedUnitCompany())->get();
    expect($status)->toMatchArray([
        'is_completed' => true,
        'next_step'    => null,
        'progress'     => ['completed' => 4, 'total' => 4, 'percent' => 100],
    ])
        ->and($status['recommendations'][1])->toMatchArray([
            'title'  => 'Live Fleet Map',
            'accent' => 'green',
        ]);
});

test('a driver who is online counts as signed in on a phone', function () {
    $connection = fleetopsGettingStartedUnitUseInMemoryConnection();
    $connection->table('users')->insert(['uuid' => 'user-uuid', 'company_uuid' => 'company-onboarding']);
    $connection->table('drivers')->insert(['uuid' => 'driver-uuid', 'company_uuid' => 'company-onboarding', 'user_uuid' => 'user-uuid', 'online' => 1]);

    $status = GettingStarted::forCompany(fleetopsGettingStartedUnitCompany())->get();

    expect($status['next_step'])->toBe('create_order')
        ->and(array_column($status['steps'], 'completed'))->toBe([true, true, false, false]);
});
