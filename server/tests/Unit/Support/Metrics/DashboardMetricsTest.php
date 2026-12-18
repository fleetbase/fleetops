<?php

use Fleetbase\FleetOps\Support\Metrics\DriversSignedOnMetric;
use Fleetbase\FleetOps\Support\Metrics\OrdersCreatedMetric;
use Fleetbase\FleetOps\Support\Metrics\OrdersUnscheduledMetric;
use Fleetbase\FleetOps\Support\Metrics\StaleGpsMetric;
use Fleetbase\Models\Company;
use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\Eloquent\Model as EloquentModel;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Support\Carbon;

/*
 * The S2 dashboard tiles: orders created in the period, orders waiting for a
 * slot, and online drivers whose position has gone quiet.
 */

class FleetOpsOrdersCreatedMetricProbe extends OrdersCreatedMetric
{
    public function countBetween(?DateTimeInterface $start, ?DateTimeInterface $end): int
    {
        return $this->aggregate($this->query($start, $end));
    }
}

class FleetOpsOrdersUnscheduledMetricProbe extends OrdersUnscheduledMetric
{
    public function countBetween(?DateTimeInterface $start, ?DateTimeInterface $end): int
    {
        return $this->aggregate($this->query($start, $end));
    }
}

class FleetOpsStaleGpsMetricProbe extends StaleGpsMetric
{
    protected function staleAfterSeconds(): int
    {
        return 300;
    }

    public function count(): int
    {
        return $this->aggregate($this->query(null, null));
    }
}

class FleetOpsStaleGpsMetricThresholdProbe extends StaleGpsMetric
{
    public function threshold(): int
    {
        return $this->staleAfterSeconds();
    }
}

class FleetOpsDriversSignedOnMetricProbe extends DriversSignedOnMetric
{
    public function count(): int
    {
        return $this->aggregate($this->query(null, null));
    }
}

class FleetOpsDashboardMetricsDatabaseProbe
{
    public function __construct(private SQLiteConnection $connection)
    {
    }

    public function connection(): SQLiteConnection
    {
        return $this->connection;
    }
}

function fleetopsDashboardMetricsConnection(): SQLiteConnection
{
    $connection = new SQLiteConnection(new PDO('sqlite::memory:'));
    $connection->statement('create table orders (uuid varchar(64), company_uuid varchar(64), status varchar(64), scheduled_at datetime null, created_at datetime null, deleted_at datetime null)');
    // Driver's global scope only counts drivers that have a user.
    $connection->statement('create table users (uuid varchar(64), deleted_at datetime null)');
    $connection->statement('create table drivers (uuid varchar(64), company_uuid varchar(64), user_uuid varchar(64), online boolean, updated_at datetime null, deleted_at datetime null)');

    $resolver = new ConnectionResolver(['default' => $connection, 'mysql' => $connection]);
    $resolver->setDefaultConnection('mysql');
    EloquentModel::setConnectionResolver($resolver);
    app()->instance('db', new FleetOpsDashboardMetricsDatabaseProbe($connection));

    return $connection;
}

function fleetopsDashboardMetricsCompany(): Company
{
    $company = new Company();
    $company->setRawAttributes(['uuid' => 'company-dash'], true);

    return $company;
}

function fleetopsDashboardOrder(string $uuid, array $attributes = []): array
{
    return array_merge([
        'uuid'         => $uuid,
        'company_uuid' => 'company-dash',
        'status'       => 'created',
        'scheduled_at' => null,
        'created_at'   => '2026-07-20 09:00:00',
        'deleted_at'   => null,
    ], $attributes);
}

test('orders created counts the company\'s orders created in the period, or all of them without one', function () {
    Carbon::setTestNow('2026-07-20 12:00:00');
    fleetopsDashboardMetricsConnection()->table('orders')->insert([
        fleetopsDashboardOrder('today'),
        fleetopsDashboardOrder('today-dispatched', ['status' => 'dispatched']),
        fleetopsDashboardOrder('yesterday', ['created_at' => '2026-07-19 22:00:00']),
        fleetopsDashboardOrder('other-company', ['company_uuid' => 'other']),
    ]);

    $metric = FleetOpsOrdersCreatedMetricProbe::forCompany(fleetopsDashboardMetricsCompany());

    expect(OrdersCreatedMetric::slug())->toBe('orders_created')
        ->and($metric->format())->toBe('count')
        ->and($metric->countBetween(Carbon::now()->startOfDay(), Carbon::now()))->toBe(2)
        ->and($metric->countBetween(null, null))->toBe(3);

    Carbon::setTestNow();
});

test('orders unscheduled counts created orders with no slot, whatever the period', function () {
    fleetopsDashboardMetricsConnection()->table('orders')->insert([
        fleetopsDashboardOrder('needs-slot'),
        fleetopsDashboardOrder('old-needs-slot', ['created_at' => '2026-01-01 09:00:00']),
        fleetopsDashboardOrder('scheduled', ['scheduled_at' => '2026-07-21 09:00:00']),
        fleetopsDashboardOrder('dispatched', ['status' => 'dispatched']),
        fleetopsDashboardOrder('other-company', ['company_uuid' => 'other']),
    ]);

    $metric = FleetOpsOrdersUnscheduledMetricProbe::forCompany(fleetopsDashboardMetricsCompany());

    expect(OrdersUnscheduledMetric::slug())->toBe('orders_unscheduled')
        ->and($metric->format())->toBe('count')
        ->and($metric->countBetween(Carbon::parse('2026-07-20'), Carbon::parse('2026-07-21')))->toBe(2);
});

test('stale gps counts online drivers not updated within the threshold', function () {
    Carbon::setTestNow('2026-07-20 12:00:00');
    $connection = fleetopsDashboardMetricsConnection();
    $connection->table('users')->insert([['uuid' => 'user-1', 'deleted_at' => null]]);
    $connection->table('drivers')->insert([
        ['uuid' => 'stale', 'user_uuid' => 'user-1', 'company_uuid' => 'company-dash', 'online' => true, 'updated_at' => '2026-07-20 11:50:00', 'deleted_at' => null],
        ['uuid' => 'fresh', 'user_uuid' => 'user-1', 'company_uuid' => 'company-dash', 'online' => true, 'updated_at' => '2026-07-20 11:58:00', 'deleted_at' => null],
        ['uuid' => 'offline', 'user_uuid' => 'user-1', 'company_uuid' => 'company-dash', 'online' => false, 'updated_at' => '2026-07-20 10:00:00', 'deleted_at' => null],
        ['uuid' => 'other-company', 'user_uuid' => 'user-1', 'company_uuid' => 'other', 'online' => true, 'updated_at' => '2026-07-20 10:00:00', 'deleted_at' => null],
    ]);

    $metric = FleetOpsStaleGpsMetricProbe::forCompany(fleetopsDashboardMetricsCompany());

    expect(StaleGpsMetric::slug())->toBe('stale_gps')
        ->and($metric->format())->toBe('count')
        ->and($metric->count())->toBe(1);

    Carbon::setTestNow();
});

test('stale gps takes its threshold from the company\'s tracking options', function () {
    fleetopsDashboardMetricsConnection();

    $metric = FleetOpsStaleGpsMetricThresholdProbe::forCompany(fleetopsDashboardMetricsCompany());

    expect($metric->threshold())->toBe(300);
});

test('drivers signed on counts the company\'s online drivers, on a job or not', function () {
    $connection = fleetopsDashboardMetricsConnection();
    $connection->table('users')->insert([['uuid' => 'user-1', 'deleted_at' => null]]);
    $driver = fn (string $uuid, bool $online, string $company = 'company-dash') => ['uuid' => $uuid, 'user_uuid' => 'user-1', 'company_uuid' => $company, 'online' => $online, 'updated_at' => '2026-07-20 11:50:00', 'deleted_at' => null];
    $connection->table('drivers')->insert([$driver('a', true), $driver('b', true), $driver('offline', false), $driver('other', true, 'other')]);

    $metric = FleetOpsDriversSignedOnMetricProbe::forCompany(fleetopsDashboardMetricsCompany());

    expect(DriversSignedOnMetric::slug())->toBe('drivers_signed_on')
        ->and($metric->format())->toBe('count')
        ->and($metric->count())->toBe(2);
});
