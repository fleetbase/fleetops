<?php

require_once __DIR__ . '/CovPaySupport.php';

use Fleetbase\FleetOps\Http\Controllers\Api\v1\Concerns\ResolvesOwnDriver;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Entity;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\Vehicle;
use Fleetbase\FleetOps\Support\DriverToken;
use Illuminate\Http\Request;

afterEach(function () {
    covPay_events(false);
    app()->instance('request', Request::create('/'));
});

if (!class_exists('covPay_OwnDriverProbe')) {
    class covPay_OwnDriverProbe
    {
        use ResolvesOwnDriver;

        public function own(string $id)
        {
            return $this->ownDriver($id);
        }

        public static function mayUse(Vehicle $vehicle): bool
        {
            return static::callerMayUseVehicle($vehicle);
        }

        public static function vehicle(string $id)
        {
            return static::companyVehicle($id);
        }
    }
}

if (!function_exists('covPay_tokenWorld')) {
    function covPay_tokenWorld(): Illuminate\Database\SQLiteConnection
    {
        $db = covPay_boot();
        covPay_driver($db, 'ann', ['vehicle_uuid' => 'vehicle-1']);
        covPay_driver($db, 'bob');
        $db->table('vehicles')->insert([
            ['uuid' => 'vehicle-1', 'public_id' => 'vehicle_one', 'company_uuid' => covPay_COMPANY],
            ['uuid' => 'vehicle-2', 'public_id' => 'vehicle_two', 'company_uuid' => covPay_COMPANY],
            ['uuid' => 'vehicle-x', 'public_id' => 'vehicle_x', 'company_uuid' => 'other-co'],
        ]);
        $db->table('orders')->insert(['uuid' => 'order-1', 'public_id' => 'order_one', 'company_uuid' => covPay_COMPANY, 'driver_assigned_uuid' => 'driver-ann', 'payload_uuid' => 'payload-1', 'status' => 'started']);

        return $db;
    }
}

test('a request is a person\'s token when core marks it, and the answer is kept on the request', function () {
    covPay_tokenWorld();

    // An organization's API key: core marks nothing, so no person and no driver.
    $key = Request::create('/');
    expect(DriverToken::isPersonToken($key))->toBeFalse()
        ->and($key->attributes->get('fleetops.person_token'))->toBeFalse()
        ->and(DriverToken::driver($key))->toBeNull()
        ->and(DriverToken::isDriver($key))->toBeFalse();

    // Something other than a request is never a person's token.
    app()->instance('request', new stdClass());
    expect(DriverToken::isPersonToken())->toBeFalse()
        ->and(DriverToken::driver())->toBeNull();
});

test('the driver is the person\'s profile in the organization signed in to', function () {
    covPay_tokenWorld();
    session(['user' => 'user-ann']);

    $request = covPay_personRequest();
    $driver  = DriverToken::driver($request);
    expect($driver->uuid)->toBe('driver-ann')
        ->and($request->attributes->get('fleetops.token_driver')->uuid)->toBe('driver-ann')
        ->and(DriverToken::driver($request))->toBe($driver)
        ->and(DriverToken::isDriver($request))->toBeTrue();

    // A person who is not a driver here, or with no session: no driver, remembered as such.
    session(['user' => 'user-nobody']);
    $other = covPay_personRequest();
    expect(DriverToken::driver($other))->toBeNull()
        ->and($other->attributes->get('fleetops.token_driver'))->toBeFalse()
        ->and(DriverToken::driver($other))->toBeNull();

    session(['user' => null]);
    expect(DriverToken::driver(covPay_personRequest()))->toBeNull();
});

test('ownership: names, orders, offers, items and the vehicle', function () {
    $db  = covPay_tokenWorld();
    $ann = Driver::where('uuid', 'driver-ann')->first();
    $db->table('entities')->insert([
        ['uuid' => 'entity-1', 'public_id' => 'entity_one', 'company_uuid' => covPay_COMPANY, 'payload_uuid' => 'payload-1'],
        ['uuid' => 'entity-2', 'public_id' => 'entity_two', 'company_uuid' => covPay_COMPANY, 'payload_uuid' => 'payload-2'],
    ]);
    $order = fn (array $attributes) => tap(new Order(), fn ($o) => $o->forceFill($attributes));

    expect(DriverToken::names($ann, 'driver_ann'))->toBeTrue()
        ->and(DriverToken::names($ann, 'driver-ann'))->toBeTrue()
        ->and(DriverToken::names($ann, ''))->toBeFalse()
        ->and(DriverToken::names($ann, null))->toBeFalse()
        ->and(DriverToken::ownsOrder($ann, $order(['driver_assigned_uuid' => 'driver-ann'])))->toBeTrue()
        ->and(DriverToken::ownsOrder($ann, $order(['driver_assigned_uuid' => null])))->toBeFalse()
        ->and(DriverToken::ownsOrder($ann, null))->toBeFalse()
        ->and(DriverToken::isOpenOffer($order(['adhoc' => 1, 'driver_assigned_uuid' => null, 'status' => 'created'])))->toBeTrue()
        ->and(DriverToken::isOpenOffer($order(['adhoc' => 1, 'driver_assigned_uuid' => null, 'status' => 'canceled'])))->toBeFalse()
        ->and(DriverToken::isOpenOffer($order(['adhoc' => 0])))->toBeFalse()
        ->and(DriverToken::isOpenOffer(null))->toBeFalse()
        ->and(DriverToken::ownsEntity($ann, Entity::where('uuid', 'entity-1')->first()))->toBeTrue()
        ->and(DriverToken::ownsEntity($ann, Entity::where('uuid', 'entity-2')->first()))->toBeFalse()
        ->and(DriverToken::ownsEntity($ann, new Entity()))->toBeFalse()
        ->and(DriverToken::ownsEntity($ann, null))->toBeFalse()
        ->and(DriverToken::ownsVehicle($ann, Vehicle::where('uuid', 'vehicle-1')->first()))->toBeTrue()
        ->and(DriverToken::ownsVehicle($ann, Vehicle::where('uuid', 'vehicle-2')->first()))->toBeFalse()
        ->and(DriverToken::ownsVehicle($ann, null))->toBeFalse();
});

test('ownDriver, the caller\'s vehicle and the company\'s vehicles', function () {
    $db    = covPay_tokenWorld();
    $probe = new covPay_OwnDriverProbe();

    // An organization's key: any of its drivers, any of its vehicles.
    expect($probe->own('driver_bob')->uuid)->toBe('driver-bob')
        ->and($probe->own('driver_nobody'))->toBeNull()
        ->and(covPay_OwnDriverProbe::mayUse(Vehicle::where('uuid', 'vehicle-2')->first()))->toBeTrue()
        ->and(covPay_OwnDriverProbe::vehicle('vehicle_one')->uuid)->toBe('vehicle-1')
        ->and(covPay_OwnDriverProbe::vehicle('vehicle-2')->uuid)->toBe('vehicle-2')
        ->and(covPay_OwnDriverProbe::vehicle('vehicle-x'))->toBeNull();

    // Found outside the organization (the lookup could not scope itself to it): still refused.
    $db->table('drivers')->where('uuid', 'driver-bob')->update(['company_uuid' => 'other-co']);
    $schema = app('db.schema');
    app()->instance('db.schema', new class($schema) {
        public function __construct(public $schema)
        {
        }

        public function hasColumn($table, $column)
        {
            return false;
        }

        public function __call($method, $arguments)
        {
            return $this->schema->{$method}(...$arguments);
        }
    });
    Illuminate\Support\Facades\Schema::clearResolvedInstance('db.schema');
    expect($probe->own('driver_bob'))->toBeNull();
    app()->instance('db.schema', $schema);
    Illuminate\Support\Facades\Schema::clearResolvedInstance('db.schema');
    $db->table('drivers')->where('uuid', 'driver-bob')->update(['company_uuid' => covPay_COMPANY]);

    // Ann's own token: herself and her vehicle only.
    session(['user' => 'user-ann']);
    covPay_personRequest();
    expect($probe->own('driver_ann')->uuid)->toBe('driver-ann')
        ->and($probe->own('driver_bob'))->toBeNull()
        ->and(covPay_OwnDriverProbe::mayUse(Vehicle::where('uuid', 'vehicle-1')->first()))->toBeTrue()
        ->and(covPay_OwnDriverProbe::mayUse(Vehicle::where('uuid', 'vehicle-2')->first()))->toBeFalse();

    // A driver with no vehicle uses none.
    session(['user' => 'user-bob']);
    covPay_personRequest();
    expect(covPay_OwnDriverProbe::mayUse(Vehicle::where('uuid', 'vehicle-1')->first()))->toBeFalse();
});

test('ownDriver refuses a driver of another organization that an unscoped lookup returned', function () {
    $db = covPay_tokenWorld();
    $db->table('drivers')->where('uuid', 'driver-bob')->update(['company_uuid' => 'other-co']);
    $probe = new covPay_OwnDriverProbe();

    // The column list remembered for drivers has no company_uuid, so findRecordOrFail cannot
    // scope itself to the organization and hands back Bob of the other one.
    $tables = new ReflectionProperty(Fleetbase\Support\SchemaColumns::class, 'tables');
    Fleetbase\Support\SchemaColumns::flush();
    $tables->setValue(null, [config('database.default') . '|drivers' => ['columns' => ['uuid' => true, 'public_id' => true], 'at' => time()]]);
    try {
        expect(Driver::findRecordOrFail('driver_bob')->company_uuid)->toBe('other-co')
            ->and($probe->own('driver_bob'))->toBeNull()
            ->and($probe->own('driver_ann')->uuid)->toBe('driver-ann');
    } finally {
        Fleetbase\Support\SchemaColumns::flush();
    }
});
