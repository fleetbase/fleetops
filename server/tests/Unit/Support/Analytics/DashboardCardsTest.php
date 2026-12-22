<?php

use Fleetbase\FleetOps\Support\Analytics\DashboardActivity;
use Fleetbase\FleetOps\Support\Analytics\DashboardAttention;
use Fleetbase\FleetOps\Support\Analytics\DashboardSchedule;
use Fleetbase\FleetOps\Support\Analytics\DashboardStatusBars;
use Fleetbase\Models\Company;
use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\Eloquent\Model as EloquentModel;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Support\Carbon;

/*
 * The S2 dashboard cards: orders by status, needs attention, today's schedule
 * and activity, each against an in-memory database.
 */

class FleetOpsDashboardCardsDatabaseProbe
{
    public function __construct(private SQLiteConnection $connection)
    {
    }

    public function connection(): SQLiteConnection
    {
        return $this->connection;
    }
}

class FleetOpsDashboardAttentionProbe extends DashboardAttention
{
    protected function staleAfterSeconds(): int
    {
        return 300;
    }
}

class FleetOpsDashboardAttentionThresholdProbe extends DashboardAttention
{
    public function threshold(): int
    {
        return $this->staleAfterSeconds();
    }
}

function fleetopsDashboardCardsConnection(): SQLiteConnection
{
    $connection = new SQLiteConnection(new PDO('sqlite::memory:'));
    $connection->statement('create table orders (uuid varchar(64), public_id varchar(64), company_uuid varchar(64), payload_uuid varchar(64) null, driver_assigned_uuid varchar(64) null, status varchar(64), scheduled_at datetime null, created_at datetime null, updated_at datetime null, deleted_at datetime null)');
    $connection->statement('create table users (uuid varchar(64), company_uuid varchar(64), public_id varchar(64), avatar_uuid varchar(64), name varchar(64), phone varchar(64), email varchar(64), timezone varchar(64), type varchar(64), status varchar(64), last_login datetime null, deleted_at datetime null)');
    $connection->statement('create table drivers (uuid varchar(64), public_id varchar(64), company_uuid varchar(64), user_uuid varchar(64), current_job_uuid varchar(64) null, online boolean, updated_at datetime null, deleted_at datetime null)');
    $connection->statement('create table tracking_numbers (uuid varchar(64), tracking_number varchar(64), deleted_at datetime null)');
    $connection->statement('create table tracking_statuses (uuid varchar(64), company_uuid varchar(64), tracking_number_uuid varchar(64), status varchar(64), code varchar(64), details varchar(255), created_at datetime null, updated_at datetime null, deleted_at datetime null)');

    $resolver = new ConnectionResolver(['default' => $connection, 'mysql' => $connection]);
    $resolver->setDefaultConnection('mysql');
    EloquentModel::setConnectionResolver($resolver);
    app()->instance('db', new FleetOpsDashboardCardsDatabaseProbe($connection));

    return $connection;
}

function fleetopsDashboardCardsCompany(): Company
{
    $company = new Company();
    $company->setRawAttributes(['uuid' => 'company-cards'], true);

    return $company;
}

function fleetopsDashboardCardsOrder(string $id, array $attributes = []): array
{
    return array_merge([
        'uuid'                 => 'uuid-' . $id,
        'public_id'            => $id,
        'company_uuid'         => 'company-cards',
        'payload_uuid'         => null,
        'driver_assigned_uuid' => null,
        'status'               => 'created',
        'scheduled_at'         => null,
        'created_at'           => '2026-07-20 09:00:00',
        'updated_at'           => '2026-07-20 09:00:00',
        'deleted_at'           => null,
    ], $attributes);
}

function fleetopsDashboardCardsUser(string $uuid, string $name, ?string $phone = null): array
{
    return ['uuid' => $uuid, 'company_uuid' => 'company-cards', 'public_id' => 'pub-' . $uuid, 'avatar_uuid' => null, 'name' => $name, 'phone' => $phone, 'email' => null, 'timezone' => null, 'type' => 'driver', 'status' => 'active', 'last_login' => null, 'deleted_at' => null];
}

test('orders by status puts the period\'s orders into four bars scaled to the largest', function () {
    Carbon::setTestNow('2026-07-20 12:00:00');
    fleetopsDashboardCardsConnection()->table('orders')->insert([
        fleetopsDashboardCardsOrder('a'),
        fleetopsDashboardCardsOrder('b', ['status' => 'dispatched']),
        fleetopsDashboardCardsOrder('c', ['status' => 'driver_enroute']),
        fleetopsDashboardCardsOrder('d', ['status' => 'started']),
        fleetopsDashboardCardsOrder('e', ['status' => 'completed']),
        fleetopsDashboardCardsOrder('f', ['status' => 'completed']),
        fleetopsDashboardCardsOrder('g', ['status' => 'completed']),
        fleetopsDashboardCardsOrder('h', ['status' => 'completed']),
        fleetopsDashboardCardsOrder('i', ['status' => 'canceled']),
        fleetopsDashboardCardsOrder('old', ['created_at' => '2026-07-19 09:00:00']),
        fleetopsDashboardCardsOrder('elsewhere', ['company_uuid' => 'other']),
    ]);

    $result = DashboardStatusBars::forCompany(fleetopsDashboardCardsCompany())->get();

    expect($result['total'])->toBe(9)
        ->and($result['bars'])->toBe([
            ['key' => 'created', 'count' => 1, 'percent' => 25],
            ['key' => 'dispatched', 'count' => 1, 'percent' => 25],
            ['key' => 'en_route', 'count' => 2, 'percent' => 50],
            ['key' => 'completed', 'count' => 4, 'percent' => 100],
        ]);

    $empty = DashboardStatusBars::forCompany(fleetopsDashboardCardsCompany())
        ->between(Carbon::parse('2026-01-01')->toDateTime(), Carbon::parse('2026-01-02')->toDateTime())
        ->get();

    expect($empty['total'])->toBe(0)
        ->and(array_column($empty['bars'], 'percent'))->toBe([0, 0, 0, 0]);

    Carbon::setTestNow();
});

test('needs attention lists quiet drivers, orders without a driver and orders without a slot', function () {
    Carbon::setTestNow('2026-07-20 12:00:00');
    $connection = fleetopsDashboardCardsConnection();
    $connection->table('users')->insert([
        fleetopsDashboardCardsUser('user-mira', 'Mira Rahman', '+6590000000'),
        fleetopsDashboardCardsUser('user-shiv', 'Shiv Thakker'),
    ]);
    $connection->table('drivers')->insert([
        ['uuid' => 'driver-mira', 'public_id' => 'driver_mira', 'company_uuid' => 'company-cards', 'user_uuid' => 'user-mira', 'current_job_uuid' => 'uuid-ORD1', 'online' => true, 'updated_at' => '2026-07-20 11:50:00', 'deleted_at' => null],
        ['uuid' => 'driver-shiv', 'public_id' => 'driver_shiv', 'company_uuid' => 'company-cards', 'user_uuid' => 'user-shiv', 'current_job_uuid' => null, 'online' => true, 'updated_at' => '2026-07-20 11:58:00', 'deleted_at' => null],
    ]);
    $connection->table('orders')->insert([
        fleetopsDashboardCardsOrder('ORD1', ['status' => 'started', 'driver_assigned_uuid' => 'driver-mira']),
        fleetopsDashboardCardsOrder('ORD2', ['status' => 'dispatched', 'created_at' => '2026-07-20 08:00:00']),
        fleetopsDashboardCardsOrder('ORD3', ['scheduled_at' => '2026-07-20 18:00:00']),
        fleetopsDashboardCardsOrder('ORD4'),
        fleetopsDashboardCardsOrder('ORD5', ['status' => 'completed']),
    ]);

    $result = FleetOpsDashboardAttentionProbe::forCompany(fleetopsDashboardCardsCompany())->get();

    expect($result['count'])->toBe(3)
        ->and($result['items'])->toBe([
            ['type' => 'stale_gps', 'driver' => 'Mira Rahman', 'driver_id' => 'driver_mira', 'phone' => '+6590000000', 'order' => 'ORD1', 'minutes' => 10],
            ['type' => 'unassigned', 'count' => 3, 'orders' => ['ORD2', 'ORD3']],
            ['type' => 'unscheduled', 'count' => 1],
        ]);

    Carbon::setTestNow();
});

test('needs attention is empty when all is well, and takes its threshold from tracking options', function () {
    fleetopsDashboardCardsConnection();

    expect(FleetOpsDashboardAttentionProbe::forCompany(fleetopsDashboardCardsCompany())->get())->toBe(['count' => 0, 'items' => []])
        ->and(FleetOpsDashboardAttentionThresholdProbe::forCompany(fleetopsDashboardCardsCompany())->threshold())->toBe(300);
});

test('today\'s schedule lists the next unfinished orders through the night, with their drivers', function () {
    Carbon::setTestNow('2026-07-20 21:00:00');
    $connection = fleetopsDashboardCardsConnection();
    $connection->table('users')->insert([fleetopsDashboardCardsUser('user-megha', 'Megha')]);
    $connection->table('drivers')->insert([
        ['uuid' => 'driver-megha', 'public_id' => 'driver_megha', 'company_uuid' => 'company-cards', 'user_uuid' => 'user-megha', 'current_job_uuid' => null, 'online' => true, 'updated_at' => '2026-07-20 21:00:00', 'deleted_at' => null],
    ]);
    $connection->table('orders')->insert([
        fleetopsDashboardCardsOrder('LATE', ['scheduled_at' => '2026-07-21 00:40:00']),
        fleetopsDashboardCardsOrder('SOON', ['scheduled_at' => '2026-07-20 22:30:00', 'driver_assigned_uuid' => 'driver-megha', 'status' => 'dispatched']),
        fleetopsDashboardCardsOrder('TOMORROW', ['scheduled_at' => '2026-07-21 09:00:00']),
        fleetopsDashboardCardsOrder('PAST', ['scheduled_at' => '2026-07-20 20:00:00']),
        fleetopsDashboardCardsOrder('DONE', ['scheduled_at' => '2026-07-20 23:00:00', 'status' => 'completed']),
        fleetopsDashboardCardsOrder('NOSLOT'),
    ]);

    $result = DashboardSchedule::forCompany(fleetopsDashboardCardsCompany())->get();

    expect(array_column($result['items'], 'id'))->toBe(['SOON', 'LATE'])
        ->and($result['items'][0]['driver'])->toBe('Megha')
        ->and($result['items'][0]['route'])->toBeNull()
        ->and($result['items'][1]['driver'])->toBeNull()
        ->and($result['items'][0]['scheduled_at'])->toBe(Carbon::parse('2026-07-20 22:30:00')->toIso8601String())
        ->and($result['unscheduled'])->toBe(1);

    Carbon::setTestNow();
});

test('a schedule row names its route by its ends, or by its stops', function () {
    $place = fn (?string $name) => (object) ['name' => $name];

    expect(DashboardSchedule::route(null))->toBeNull()
        ->and(DashboardSchedule::route((object) ['waypoints' => [], 'pickup' => $place('Mandai'), 'dropoff' => $place('MT Gym')]))->toBe('Mandai → MT Gym')
        ->and(DashboardSchedule::route((object) ['waypoints' => null, 'pickup' => null, 'dropoff' => $place('Bayfront Pharmacy')]))->toBe('Bayfront Pharmacy')
        ->and(DashboardSchedule::route((object) ['waypoints' => [1, 2, 3], 'pickup' => null, 'dropoff' => null]))->toBe('3 stops')
        ->and(DashboardSchedule::route((object) ['waypoints' => [1], 'pickup' => null, 'dropoff' => null]))->toBe('1 stop')
        ->and(DashboardSchedule::route((object) ['waypoints' => [], 'pickup' => null, 'dropoff' => null]))->toBeNull();
});

test('activity lists the company\'s latest tracking statuses, newest first', function () {
    $connection = fleetopsDashboardCardsConnection();
    $connection->table('tracking_numbers')->insert([
        ['uuid' => 'tn-1', 'tracking_number' => 'FLE5203318874SG', 'deleted_at' => null],
    ]);
    $connection->table('tracking_statuses')->insert([
        ['uuid' => 's1', 'company_uuid' => 'company-cards', 'tracking_number_uuid' => 'tn-1', 'status' => 'Order dispatched', 'code' => 'DISPATCHED', 'details' => 'Order was dispatched', 'created_at' => '2026-07-20 10:00:00', 'updated_at' => null, 'deleted_at' => null],
        ['uuid' => 's2', 'company_uuid' => 'company-cards', 'tracking_number_uuid' => 'tn-1', 'status' => 'Order completed', 'code' => 'COMPLETED', 'details' => 'Delivered with photo proof', 'created_at' => '2026-07-20 11:00:00', 'updated_at' => null, 'deleted_at' => null],
        ['uuid' => 's3', 'company_uuid' => 'company-cards', 'tracking_number_uuid' => 'tn-missing', 'status' => 'Order created', 'code' => 'CREATED', 'details' => null, 'created_at' => '2026-07-20 09:00:00', 'updated_at' => null, 'deleted_at' => null],
        ['uuid' => 's4', 'company_uuid' => 'other', 'tracking_number_uuid' => 'tn-1', 'status' => 'Elsewhere', 'code' => 'X', 'details' => null, 'created_at' => '2026-07-20 12:00:00', 'updated_at' => null, 'deleted_at' => null],
    ]);

    $items = DashboardActivity::forCompany(fleetopsDashboardCardsCompany())->get()['items'];

    expect(array_column($items, 'code'))->toBe(['COMPLETED', 'DISPATCHED', 'CREATED'])
        ->and($items[0])->toMatchArray(['status' => 'Order completed', 'details' => 'Delivered with photo proof', 'tracking' => 'FLE5203318874SG'])
        ->and($items[2]['tracking'])->toBeNull()
        ->and($items[0]['created_at'])->toBe(Carbon::parse('2026-07-20 11:00:00')->toIso8601String());
});

test('an order goes by its tracking number, or its id without one', function () {
    $order = new Fleetbase\FleetOps\Models\Order();
    $order->setRawAttributes(['public_id' => 'order_a'], true);
    $order->setRelation('trackingNumber', null);
    expect(DashboardAttention::orderLabel(null))->toBeNull()
        ->and(DashboardAttention::orderLabel($order))->toBe('order_a');

    $order->setRelation('trackingNumber', (object) ['tracking_number' => 'FLE5203318874SG']);
    expect(DashboardAttention::orderLabel($order))->toBe('FLE5203318874SG');
});
