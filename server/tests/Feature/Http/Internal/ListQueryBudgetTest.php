<?php

// Auth::getUserFromSession() asks auth() for the signed-in user; the harness has no guard.
if (!function_exists('Fleetbase\Support\auth')) {
    eval('namespace Fleetbase\Support; function auth() { return new class { public function user() { return new \\Fleetbase\\Models\\User(); } public function id() { return null; } }; }');
}

use Fleetbase\FleetOps\Http\Controllers\Internal\v1\LiveController;
use Fleetbase\FleetOps\Http\Resources\Internal\v1\Vehicle as InternalVehicleResource;
use Fleetbase\FleetOps\Http\Resources\v1\Driver as DriverResource;
use Fleetbase\FleetOps\Http\Resources\v1\Index\Order as IndexOrderResource;
use Fleetbase\FleetOps\Http\Resources\v1\Index\Vehicle as IndexVehicleResource;
use Fleetbase\FleetOps\Http\Resources\v1\Place as PlaceResource;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\Place;
use Fleetbase\FleetOps\Models\Vehicle;
use Fleetbase\FleetOps\Support\ListPreload;
use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\Eloquent\Model as EloquentModel;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/*
 * A list reads what its rows show for the whole page at once (Support\ListPreload): the number
 * of queries must not depend on the number of rows. Each list is built with 2 rows and with 20.
 */

class FleetOpsListBudgetCacheFake
{
    public function tags(array $tags): self
    {
        return $this;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return is_callable($default) ? $default() : $default;
    }

    public function remember(string $key, $ttl, Closure $callback): mixed
    {
        return $callback();
    }

    public function __call($method, $arguments)
    {
        return true;
    }
}

function fleetopsListBudgetRequest(array $query = []): Request
{
    $uri     = 'int/v1/fleet-ops/list';
    $request = Request::create('/' . $uri, 'GET', $query);
    $request->setLaravelSession(app('session.store'));
    $request->setRouteResolver(fn () => new class($uri) {
        public array $action = [];

        public function __construct(private string $uri)
        {
        }

        public function uri(): string
        {
            return $this->uri;
        }
    });
    app()->instance('request', $request);

    return $request;
}

/** A company with that many orders, each with its own driver, vehicle, stops and tracking number. */
function fleetopsListBudgetSeed(int $rows): SQLiteConnection
{
    $pdo = new PDO('sqlite::memory:');
    $pdo->sqliteCreateFunction('CONCAT', fn (...$values) => implode('', array_map(fn ($value) => $value ?? '', $values)));
    $pdo->sqliteCreateFunction('ST_X', fn ($value) => 0.5);
    $pdo->sqliteCreateFunction('ST_Y', fn ($value) => 0.5);
    $connection = new SQLiteConnection($pdo);
    $resolver   = new ConnectionResolver(['default' => $connection, 'mysql' => $connection]);
    $resolver->setDefaultConnection('mysql');
    EloquentModel::setConnectionResolver($resolver);
    app()->instance('db', new class($connection) {
        public function __construct(public SQLiteConnection $c)
        {
        }

        public function connection($name = null): SQLiteConnection
        {
            return $this->c;
        }

        public function __call($method, $arguments)
        {
            return $this->c->{$method}(...$arguments);
        }
    });
    Illuminate\Support\Facades\DB::clearResolvedInstance('db');
    Cache::swap(new FleetOpsListBudgetCacheFake());

    $macros = (new ReflectionClass(Illuminate\Database\Eloquent\Builder::class))->getProperty('macros');
    $macros->setValue(null, array_merge($macros->getValue(), ['applyDirectivesForPermissions' => function () {
        return $this;
    }]));

    $tables = [
        'orders'              => ['public_id', 'internal_id', 'payload_uuid', 'tracking_number_uuid', 'driver_assigned_uuid', 'vehicle_assigned_uuid', 'customer_uuid', 'customer_type', 'facilitator_uuid', 'facilitator_type', 'order_config_uuid', 'created_by_uuid', 'updated_by_uuid', 'transaction_uuid', 'status', 'type', 'meta', 'options', 'scheduled_at', 'dispatched', 'adhoc'],
        'payloads'            => ['public_id', 'pickup_uuid', 'dropoff_uuid', 'return_uuid', 'current_waypoint_uuid', 'meta'],
        'places'              => ['public_id', 'name', 'street1', 'city', 'country', 'location', 'meta', 'type', 'owner_uuid', 'owner_type'],
        'waypoints'           => ['public_id', 'payload_uuid', 'place_uuid', 'tracking_number_uuid', 'order', 'type'],
        'entities'            => ['public_id', 'payload_uuid', 'name', 'type'],
        'tracking_numbers'    => ['public_id', 'tracking_number', 'owner_uuid', 'owner_type', 'status_uuid'],
        'tracking_statuses'   => ['public_id', 'code', 'tracking_number_uuid', 'status', 'details'],
        'drivers'             => ['public_id', 'user_uuid', 'vehicle_uuid', 'vendor_uuid', 'current_job_uuid', 'avatar_url', 'status', 'online', 'location', 'heading', 'speed', 'altitude', 'meta'],
        'users'               => ['public_id', 'name', 'phone', 'email', 'status', 'type', 'avatar_uuid', 'timezone', 'last_login'],
        'vehicles'            => ['public_id', 'vendor_uuid', 'photo_uuid', 'telematic_uuid', 'internal_id', 'avatar_url', 'name', 'plate_number', 'serial_number', 'call_sign', 'vin', 'vin_data', 'make', 'model', 'year', 'trim', 'class', 'color', 'specs', 'details', 'status', 'online', 'location', 'heading', 'speed', 'altitude', 'meta'],
        'vendors'             => ['public_id', 'name'],
        'contacts'            => ['public_id', 'name', 'phone', 'email', 'type', 'photo_uuid', 'user_uuid'],
        'devices'             => ['public_id', 'name', 'device_id', 'serial_number', 'imei', 'provider', 'attachable_uuid', 'attachable_type', 'telematic_uuid', 'warranty_uuid', 'photo_uuid', 'status', 'meta', 'last_online_at'],
        'telematics'          => ['public_id', 'name'],
        'warranties'          => ['public_id', 'name'],
        'assets'              => ['public_id', 'asset_class', 'name', 'type', 'plate_number', 'status', 'online'],
        'asset_connections'   => ['connector_type', 'connector_uuid', 'connected_type', 'connected_uuid', 'connected_at', 'disconnected_at'],
        'files'               => ['public_id', 'type', 'path', 'disk', 'url'],
        'positions'           => ['subject_uuid', 'subject_type', 'order_uuid', 'coordinates', 'heading', 'speed', 'altitude'],
        'custom_field_values' => ['custom_field_uuid', 'subject_uuid', 'subject_type', 'value', 'value_type'],
        'custom_fields'       => ['name', 'label', 'type', 'subject_type'],
        'companies'           => ['public_id', 'name', 'currency', 'timezone', 'options'],
        'company_users'       => ['user_uuid', 'status', 'external'],
        'settings'            => ['key', 'value'],
        'order_configs'       => ['public_id', 'name', 'key', 'flow', 'entities'],
        'permissions'         => ['name', 'guard_name'],
        'directives'          => ['permission_uuid', 'subject_type', 'subject_uuid', 'key', 'rules'],
    ];
    foreach ($tables as $table => $columns) {
        $connection->getSchemaBuilder()->create($table, function ($blueprint) use ($columns) {
            $blueprint->increments('id');
            foreach (array_merge(['uuid', 'company_uuid'], $columns) as $column) {
                $blueprint->string($column)->nullable();
            }
            $blueprint->timestamps();
            $blueprint->timestamp('deleted_at')->nullable();
        });
    }

    $insert = fn (string $table, array $values) => $connection->table($table)->insert($values + ['company_uuid' => 'company-1', 'created_at' => '2026-12-20 08:00:00']);
    $insert('companies', ['uuid' => 'company-1', 'name' => 'Budget Co']);
    $insert('custom_fields', ['uuid' => 'field-1', 'name' => 'bay', 'label' => 'Bay']);
    for ($n = 1; $n <= $rows; $n++) {
        $insert('users', ['uuid' => "user-$n", 'name' => "Driver $n", 'avatar_uuid' => "file-$n"]);
        $insert('vendors', ['uuid' => "vendor-$n", 'name' => "Vendor $n"]);
        $insert('contacts', ['uuid' => "contact-$n", 'name' => "Customer $n"]);
        $insert('vehicles', ['uuid' => "vehicle-$n", 'public_id' => "vehicle_$n", 'name' => "Van $n", 'photo_uuid' => "file-$n", 'vendor_uuid' => "vendor-$n", 'location' => 'POINT(1 1)', 'meta' => '{"kept":true}']);
        $insert('drivers', ['uuid' => "driver-$n", 'public_id' => "driver_$n", 'user_uuid' => "user-$n", 'vehicle_uuid' => "vehicle-$n", 'vendor_uuid' => "vendor-$n", 'current_job_uuid' => "order-$n", 'online' => '1', 'location' => 'POINT(1 1)']);
        $insert('devices', ['uuid' => "device-$n", 'name' => "Tracker $n", 'attachable_uuid' => "vehicle-$n", 'attachable_type' => Vehicle::class, 'telematic_uuid' => "telematic-$n", 'meta' => '{"reading":"long"}']);
        $insert('telematics', ['uuid' => "telematic-$n", 'name' => "Provider $n"]);
        foreach (['pickup', 'dropoff', 'stop'] as $kind) {
            $insert('places', ['uuid' => "$kind-$n", 'name' => "$kind $n", 'location' => 'POINT(1 1)', 'owner_uuid' => "contact-$n", 'owner_type' => 'Fleetbase\\FleetOps\\Models\\Contact']);
            $insert('custom_field_values', ['uuid' => "value-$kind-$n", 'custom_field_uuid' => 'field-1', 'subject_uuid' => "$kind-$n", 'subject_type' => Place::class, 'value' => 'B' . $n]);
        }
        $insert('payloads', ['uuid' => "payload-$n", 'pickup_uuid' => "pickup-$n", 'dropoff_uuid' => "dropoff-$n"]);
        $insert('waypoints', ['uuid' => "waypoint-$n", 'payload_uuid' => "payload-$n", 'place_uuid' => "stop-$n"]);
        $insert('entities', ['uuid' => "entity-$n", 'payload_uuid' => "payload-$n", 'name' => "Box $n"]);
        $insert('tracking_numbers', ['uuid' => "tracking-$n", 'tracking_number' => "TRK-$n", 'owner_uuid' => "order-$n"]);
        $insert('tracking_statuses', ['uuid' => "status-$n", 'code' => 'CREATED', 'tracking_number_uuid' => "tracking-$n"]);
        $insert('orders', ['uuid' => "order-$n", 'public_id' => "order_$n", 'payload_uuid' => "payload-$n", 'tracking_number_uuid' => "tracking-$n", 'driver_assigned_uuid' => "driver-$n", 'vehicle_assigned_uuid' => "vehicle-$n", 'status' => 'dispatched']);
        $insert('orders', ['uuid' => "old-order-$n", 'public_id' => "old_order_$n", 'tracking_number_uuid' => "tracking-$n", 'vehicle_assigned_uuid' => "vehicle-$n", 'status' => 'completed', 'created_at' => '2026-12-21 08:00:00']);
        $insert('positions', ['uuid' => "position-$n", 'subject_uuid' => "vehicle-$n", 'order_uuid' => "order-$n", 'speed' => '40']);
        $insert('positions', ['uuid' => "old-position-$n", 'subject_uuid' => "vehicle-$n", 'speed' => '10', 'created_at' => '2026-12-19 08:00:00']);
    }

    session(['company' => 'company-1']);
    config(['auth.defaults.guard' => 'sanctum']);
    Fleetbase\Support\PermissionIndex::flush();
    Illuminate\Support\Arr::macro('insertAfterKey', fn (array $array, array $values, string $key) => $array + $values);

    return $connection;
}

/**
 * Build a list with that many rows.
 *
 * @return array{0: int, 1: array} the number of queries and the rows
 */
function fleetopsListBudget(int $rows, Closure $build): array
{
    $connection = fleetopsListBudgetSeed($rows);
    $connection->enableQueryLog();
    $connection->flushQueryLog();
    $answer = $build();
    $answer = is_string($answer) ? json_decode($answer, true) : $answer;
    $answer = $answer['data'] ?? $answer;

    return [count($connection->getQueryLog()), $answer];
}

dataset('lists', [
    'live orders'   => [fn () => (new LiveController())->orders(fleetopsListBudgetRequest(['active' => '1']))->getContent()],
    'live drivers'  => [fn () => (new LiveController())->drivers(fleetopsListBudgetRequest(['compact' => '1']))->getContent()],
    'live vehicles' => [fn () => (new LiveController())->vehicles(fleetopsListBudgetRequest())->getContent()],
    'orders'        => [function () {
        $orders = Order::with(['payload' => fn ($query) => $query->withCount('waypoints'), 'payload.entities', 'payload.pickup', 'payload.dropoff', 'trackingNumber', 'driverAssigned', 'vehicleAssigned'])->whereNotNull('payload_uuid')->get();
        ListPreload::orders($orders);

        return IndexOrderResource::collection($orders)->toJson();
    }],
    'compact drivers' => [function () {
        fleetopsListBudgetRequest(['compact' => '1']);
        $drivers = Driver::get();
        ListPreload::drivers($drivers);

        return DriverResource::collection($drivers)->toJson();
    }],
    'vehicles' => [function () {
        fleetopsListBudgetRequest(['compact' => '1']);
        $vehicles = Vehicle::with('devices')->get();
        ListPreload::vehicles($vehicles);

        return InternalVehicleResource::collection($vehicles)->toJson();
    }],
    'places' => [function () {
        fleetopsListBudgetRequest();
        $places = Place::where('uuid', 'like', 'stop-%')->get();
        ListPreload::places($places);

        return PlaceResource::collection($places)->toJson();
    }],
]);

test('a list runs the same number of queries for 2 rows and for 20', function (Closure $build) {
    [$few, $fewRows]   = fleetopsListBudget(2, $build);
    [$many, $manyRows] = fleetopsListBudget(20, $build);

    expect($fewRows)->toHaveCount(2)
        ->and($manyRows)->toHaveCount(20)
        ->and($many)->toBe($few);
})->with('lists');

test('a vehicle row read with the others says what it says by itself', function () {
    fleetopsListBudgetSeed(3);
    // Newest position deleted, none at all, newest one of another company
    $db = EloquentModel::getConnectionResolver()->connection();
    $db->table('positions')->where('uuid', 'position-1')->update(['deleted_at' => '2026-12-20 09:00:00']);
    $db->table('positions')->where('subject_uuid', 'vehicle-2')->delete();
    $db->table('positions')->where('uuid', 'position-3')->update(['company_uuid' => 'company-2']);
    $db->table('orders')->where('uuid', 'order-3')->update(['status' => 'completed']);

    fleetopsListBudgetRequest();
    $rows   = fn ($vehicles) => json_decode(IndexVehicleResource::collection($vehicles)->toJson(), true);
    $single = $rows(Vehicle::get());
    $listed = Vehicle::get();
    ListPreload::indexVehicles($listed);

    expect($rows($listed))->toBe($single)
        ->and(array_column(array_column($single, 'meta'), 'current_order_id'))->not->toBeEmpty();
});

test('a compact driver has a short vehicle, flagged to be loaded in full, and no user', function () {
    fleetopsListBudgetSeed(1);
    $rows = fn (array $query) => json_decode(DriverResource::collection(Driver::with(['user', 'vehicle.devices'])->get()->each(fn () => fleetopsListBudgetRequest($query)))->toJson(), true)[0];

    $compact = $rows(['compact' => '1']);
    expect($compact)->not->toHaveKey('user')
        ->and($compact['name'])->toBe('Driver 1')
        ->and($compact['meta'])->not->toHaveKey('_index_resource')
        ->and($compact['vehicle']['uuid'])->toBe('vehicle-1')
        ->and($compact['vehicle']['meta'])->toBe(['kept' => true, '_index_resource' => true])
        ->and($compact['vehicle']['devices'][0]['name'])->toBe('Tracker 1')
        ->and($compact['vehicle']['devices'][0])->not->toHaveKey('meta')
        ->and($compact['vehicle'])->not->toHaveKey('specs')
        // Not read by the driver's query, so not sent: null would blank it on a vehicle already loaded.
        ->and($compact['vehicle'])->not->toHaveKey('vin');
});

test('a listed vehicle whose driver has no job shows the order its last position was recorded for', function () {
    $db = fleetopsListBudgetSeed(2);
    $db->table('drivers')->update(['current_job_uuid' => null]);

    fleetopsListBudgetRequest();
    $listed = Vehicle::orderBy('id')->get();
    ListPreload::indexVehicles($listed);

    // The preload hands each vehicle its newest position's order, so the row reads it from there
    expect($listed[0]->relationLoaded('last_position_order'))->toBeTrue();
    $db->enableQueryLog();
    $db->flushQueryLog();
    $rows = json_decode(IndexVehicleResource::collection($listed)->toJson(), true);

    expect(array_column(array_column($rows, 'meta'), 'current_order_id'))->toBe(['order-1', 'order-2'])
        ->and(collect($db->getQueryLog())->pluck('query')->filter(fn ($sql) => str_contains($sql, 'from "orders"'))->all())->toBe([]);
});

test('a vehicle row of a preloaded list reads its assigned order count from the page count', function () {
    $db = fleetopsListBudgetSeed(2);
    $db->table('vehicles')->update(['vendor_uuid' => null]);

    fleetopsListBudgetRequest();
    $vehicles = Vehicle::orderBy('id')->get();
    ListPreload::vehicles($vehicles);
    // The count read for the page wins over the table, which now says otherwise
    $db->table('orders')->delete();

    $rows = json_decode(Fleetbase\FleetOps\Http\Resources\v1\Vehicle::collection($vehicles)->toJson(), true);

    expect(array_column($rows, 'assigned_orders_count'))->toBe([2, 2]);
});

test('the driver, vehicle and place lists preload their rows through the controller hook', function () {
    $db = fleetopsListBudgetSeed(2);
    fleetopsListBudgetRequest();
    $preload = fn (string $controller, $records) => Closure::bind(
        fn () => $this->preloadList($records),
        (new ReflectionClass($controller))->newInstanceWithoutConstructor(),
        $controller
    )();

    $drivers = Driver::orderBy('id')->get();
    $preload(Fleetbase\FleetOps\Http\Controllers\Internal\v1\DriverController::class, $drivers);
    expect($drivers->pluck('orders_count')->all())->toBe([1, 1])
        ->and($drivers[0]->getRelation('vendor_name_record')->name)->toBe('Vendor 1');

    $vehicles = Vehicle::orderBy('id')->get();
    $preload(Fleetbase\FleetOps\Http\Controllers\Internal\v1\VehicleController::class, $vehicles);
    expect($vehicles->pluck('orders_count')->all())->toBe([2, 2])
        ->and($vehicles[1]->relationLoaded('vendor'))->toBeTrue();

    $places = Place::where('uuid', 'like', 'stop-%')->orderBy('id')->get();
    $preload(Fleetbase\FleetOps\Http\Controllers\Internal\v1\PlaceController::class, $places);
    expect($places[0]->relationLoaded('owner'))->toBeTrue()
        ->and($places[0]->relationLoaded('customFieldValues'))->toBeTrue()
        ->and($places[0]->getRelation('customFieldValues')->pluck('value')->all())->toBe(['B1']);
});
