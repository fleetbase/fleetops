<?php

/*
 * The internal order controller's activity world (after Feature/Http/Internal/OrderControllerActivityFlowsTest):
 * SQLite tables for an order of the transport flow, its payload, stops and tracking numbers.
 * Every declaration is guarded, as the runner loads every file under server/tests.
 */

use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\Eloquent\Model as EloquentModel;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Support\Str;

if (!function_exists('Fleetbase\Support\session')) {
    eval('namespace Fleetbase\Support; function session($key = null, $default = null) { if ($key === null) { return new class { public function has($k) { return \session($k) !== null; } public function get($k, $d = null) { return \session($k, $d); } }; } return \session($key, $default); }');
}

if (!function_exists('Fleetbase\Support\auth')) {
    eval('namespace Fleetbase\Support; function auth() { return new class { public function user() { return null; } public function id() { return null; } }; }');
}

if (!function_exists('Fleetbase\FleetOps\Http\Controllers\Internal\v1\event')) {
    eval('namespace Fleetbase\FleetOps\Http\Controllers\Internal\v1; function event($event = null) { \covAssign_ActivityRecorder::$events[] = $event; return $event; }');
}

if (!function_exists('Fleetbase\FleetOps\Models\event')) {
    eval('namespace Fleetbase\FleetOps\Models; function event($event = null) { \covAssign_ActivityRecorder::$events[] = $event; return $event; }');
}

if (!function_exists('Fleetbase\FleetOps\Models\dispatch')) {
    eval('namespace Fleetbase\FleetOps\Models; function dispatch($job = null) { \covAssign_ActivityRecorder::$dispatched[] = $job; return new \Fleetbase\TestSupport\PendingDispatch(); }');
}

if (!function_exists('Fleetbase\FleetOps\Support\event')) {
    eval('namespace Fleetbase\FleetOps\Support; function event($event = null) { \covAssign_ActivityRecorder::$events[] = $event; return $event; }');
}

if (!class_exists('covAssign_ActivityRecorder')) {
    class covAssign_ActivityRecorder
    {
        public static array $events     = [];
        public static array $dispatched = [];
    }
}

if (!function_exists('covAssign_activityBoot')) {
    function covAssign_activityBoot(): SQLiteConnection
    {
        if (!Str::hasMacro('humanize')) {
            Str::macro('humanize', fn ($value, $uppercase = true) => str_replace('_', ' ', Str::snake((string) $value)));
        }

        $pdo = new PDO('sqlite::memory:');
        $pdo->sqliteCreateFunction('ST_PointFromText', function ($wkt, $srid = 0, $axisOrder = null) {
            if (is_string($wkt) && sscanf($wkt, 'POINT(%f %f)', $lng, $lat) === 2) {
                return pack('V', 0) . pack('C', 1) . pack('V', 1) . pack('d', $lng) . pack('d', $lat);
            }

            return $wkt;
        });
        $pdo->sqliteCreateFunction('ST_GeomFromText', fn ($wkt, $srid = 0, $axisOrder = null) => $wkt);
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

        $barcodeFake = new class {
            public function __call($method, $arguments)
            {
                return 'barcode';
            }
        };
        app()->instance('DNS2D', $barcodeFake);
        app()->instance('DNS1D', $barcodeFake);

        $schema = $connection->getSchemaBuilder();
        app()->instance('db.schema', $schema);
        $tables = [
            'orders'            => ['uuid', 'public_id', 'internal_id', 'company_uuid', 'payload_uuid', 'order_config_uuid', 'tracking_number_uuid', 'driver_assigned_uuid', 'status', 'type', 'adhoc', 'dispatched', 'dispatched_at', 'started', 'started_at', 'scheduled_at', 'meta', 'distance', 'time', 'pod_required', 'pod_method'],
            'payloads'          => ['uuid', 'public_id', 'company_uuid', 'pickup_uuid', 'dropoff_uuid', 'return_uuid', 'current_waypoint_uuid', 'pickup_tracking_number_uuid', 'dropoff_tracking_number_uuid', 'meta', 'type'],
            'places'            => ['uuid', 'public_id', 'company_uuid', 'name', 'street1', 'city', 'country', 'location', 'meta'],
            'waypoints'         => ['uuid', 'public_id', 'company_uuid', 'payload_uuid', 'place_uuid', 'tracking_number_uuid', 'customer_uuid', 'customer_type', 'order', 'type', '_key', '_import_id'],
            'drivers'           => ['uuid', 'public_id', 'company_uuid', 'user_uuid', 'vehicle_uuid', 'status', 'online', 'location', 'current_job_uuid'],
            'users'             => ['uuid', 'public_id', 'company_uuid', 'name', 'status', 'type'],
            'order_configs'     => ['uuid', 'public_id', 'company_uuid', 'name', 'key', 'namespace', 'description', 'flow', 'entities', 'meta', 'tags', 'version', 'core_service', 'status', 'type', '_key'],
            'tracking_numbers'  => ['uuid', 'public_id', 'company_uuid', 'tracking_number', 'region', 'location', 'status_uuid', 'owner_uuid', 'owner_type', 'qr_code', 'barcode', '_key'],
            'tracking_statuses' => ['uuid', 'public_id', 'company_uuid', 'tracking_number_uuid', 'proof_uuid', 'status', 'details', 'location', 'code', 'complete', '_key'],
            'entities'          => ['uuid', 'public_id', 'company_uuid', 'payload_uuid', 'destination_uuid', 'tracking_number_uuid', 'name', 'type'],
            'proofs'            => ['uuid', 'public_id', 'company_uuid', 'order_uuid', 'subject_uuid', 'subject_type', 'remarks', 'raw_data', 'data'],
            'companies'         => ['uuid', 'public_id', 'name', 'country'],
            'positions'         => ['uuid', 'public_id', 'company_uuid', 'subject_uuid', 'subject_type', 'destination_uuid', 'coordinates', 'heading', 'bearing', 'speed', 'altitude', 'order_uuid', '_key'],
        ];
        foreach ($tables as $table => $columns) {
            $schema->create($table, function ($blueprint) use ($columns) {
                $blueprint->increments('id');
                foreach ($columns as $column) {
                    if (in_array($column, ['core_service', 'started', 'adhoc', 'dispatched', 'pod_required'], true)) {
                        $blueprint->integer($column)->nullable();
                        continue;
                    }
                    $blueprint->string($column)->nullable();
                }
                $blueprint->timestamps();
                $blueprint->timestamp('deleted_at')->nullable();
            });
        }

        session(['company' => 'company-1']);
        $connection->table('companies')->insert(['uuid' => 'company-1', 'name' => 'Acme', 'country' => 'SG']);
        $connection->table('order_configs')->insert([
            'uuid'         => 'config-1',
            'public_id'    => 'order_config_transport',
            'company_uuid' => 'company-1',
            'name'         => 'Transport',
            'key'          => 'transport',
            'namespace'    => 'system:order-config:transport',
            'core_service' => 1,
            'status'       => 'active',
            'version'      => '0.0.1',
            'flow'         => json_encode([
                'order_created' => [
                    'key'        => 'order_created',
                    'code'       => 'created',
                    'status'     => 'Created',
                    'details'    => 'Order created',
                    'activities' => ['order_dispatched'],
                ],
                'order_dispatched' => [
                    'key'        => 'order_dispatched',
                    'code'       => 'dispatched',
                    'status'     => 'Dispatched',
                    'details'    => 'Order dispatched',
                    'activities' => ['order_started'],
                ],
                'order_started' => [
                    'key'        => 'order_started',
                    'code'       => 'started',
                    'status'     => 'Started',
                    'details'    => 'Order started',
                    'activities' => ['order_completed'],
                ],
                'order_completed' => [
                    'key'        => 'order_completed',
                    'code'       => 'completed',
                    'status'     => 'Completed',
                    'details'    => 'Order completed',
                    'complete'   => true,
                    'activities' => [],
                ],
            ]),
        ]);
        covAssign_ActivityRecorder::$events     = [];
        covAssign_ActivityRecorder::$dispatched = [];

        return $connection;
    }

    function covAssign_activitySeedOrder(SQLiteConnection $connection, array $attributes = []): void
    {
        $connection->table('users')->insert(['uuid' => 'user-1', 'company_uuid' => 'company-1', 'name' => 'Driver One']);
        $connection->table('drivers')->insert(['uuid' => 'driver-1', 'public_id' => 'driver_one', 'company_uuid' => 'company-1', 'user_uuid' => 'user-1']);
        $connection->table('places')->insert([
            ['uuid' => 'place-p', 'company_uuid' => 'company-1', 'name' => 'Pickup'],
            ['uuid' => 'place-d', 'company_uuid' => 'company-1', 'name' => 'Dropoff'],
        ]);
        $connection->table('payloads')->insert(['uuid' => 'payload-1', 'company_uuid' => 'company-1', 'pickup_uuid' => 'place-p', 'dropoff_uuid' => 'place-d']);
        $connection->table('tracking_numbers')->insert(['uuid' => 'tn-1', 'company_uuid' => 'company-1', 'tracking_number' => 'TRK-1', 'owner_uuid' => 'order-1']);
        $connection->table('orders')->insert(array_merge([
            'uuid'                 => 'order-1',
            'public_id'            => 'order_internal',
            'company_uuid'         => 'company-1',
            'payload_uuid'         => 'payload-1',
            'order_config_uuid'    => 'config-1',
            'tracking_number_uuid' => 'tn-1',
            'status'               => 'created',
            'type'                 => 'transport',
            'adhoc'                => 0,
            'dispatched'           => 0,
            'started'              => 0,
        ], $attributes));
    }

    function covAssign_activitySeedWaypoints(SQLiteConnection $connection): void
    {
        $connection->table('places')->insert([
            ['uuid' => 'place-w1', 'company_uuid' => 'company-1', 'name' => 'Stop One'],
            ['uuid' => 'place-w2', 'company_uuid' => 'company-1', 'name' => 'Stop Two'],
        ]);
        $connection->table('tracking_numbers')->insert([
            ['uuid' => 'tn-w1', 'company_uuid' => 'company-1', 'tracking_number' => 'TRKW1', 'owner_uuid' => 'wp-1'],
            ['uuid' => 'tn-w2', 'company_uuid' => 'company-1', 'tracking_number' => 'TRKW2', 'owner_uuid' => 'wp-2'],
        ]);
        $connection->table('waypoints')->insert([
            ['uuid' => 'wp-1', 'public_id' => 'waypoint_stopone', 'company_uuid' => 'company-1', 'payload_uuid' => 'payload-1', 'place_uuid' => 'place-w1', 'tracking_number_uuid' => 'tn-w1', 'order' => '0'],
            ['uuid' => 'wp-2', 'public_id' => 'waypoint_stoptwo', 'company_uuid' => 'company-1', 'payload_uuid' => 'payload-1', 'place_uuid' => 'place-w2', 'tracking_number_uuid' => 'tn-w2', 'order' => '1'],
        ]);
    }
}
