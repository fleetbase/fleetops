<?php

/*
 * Shared harness for the manifest tests in this directory: an in-memory database built from
 * the models' own columns, fakes for the routing, the notifications and the broadcasts, and
 * helpers that seed a driver's day.
 *
 * Every declaration is guarded: the runner loads every .php file under server/tests, and the
 * tests here require this file too.
 */

use Fleetbase\LaravelMysqlSpatial\Types\Point;
use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\Eloquent\Model as EloquentModel;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Http\Request;

// The foundation's event() helper, absent from this package's test bootstrap.
foreach (['Fleetbase\FleetOps\Support\Manifests', 'Fleetbase\FleetOps\Models', 'Fleetbase\FleetOps\Http\Controllers\Api\v1', 'Fleetbase\FleetOps\Http\Controllers\Internal\v1'] as $covManifestsNamespace) {
    if (!function_exists($covManifestsNamespace . '\event')) {
        eval('namespace ' . $covManifestsNamespace . '; function event(...$arguments) { return app("events")->dispatch(...$arguments); }');
    }
}
unset($covManifestsNamespace);

// The VROOM engine reads its defaults with env(), which needs phpdotenv; not installed here.
if (!function_exists('Fleetbase\FleetOps\Orchestration\Engines\env')) {
    eval('namespace Fleetbase\FleetOps\Orchestration\Engines; function env($key = null, $default = null) { return $default; }');
}

// The platform's webhook observer fires lifecycle events nobody listens to here.
if (!function_exists('Fleetbase\Observers\event')) {
    eval('namespace Fleetbase\Observers; function event($event = null, $payload = []) { return []; }');
}

if (!Illuminate\Support\Str::hasMacro('humanize')) {
    Illuminate\Support\Str::macro('humanize', fn ($value, $uppercase = true) => str_replace('_', ' ', Illuminate\Support\Str::snake((string) $value)));
}

if (!class_exists('covManifests_Db')) {
    /** A logger that keeps what it was told. */
    class covManifests_Log extends Psr\Log\AbstractLogger
    {
        public array $records = [];

        public function log($level, string|Stringable $message, array $context = []): void
        {
            $this->records[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
        }

        public function channel(?string $name = null): self
        {
            return $this;
        }

        public function messages(?string $level = null): array
        {
            return array_values(array_map(fn ($r) => $r['message'], array_filter($this->records, fn ($r) => $level === null || $r['level'] === $level)));
        }
    }

    /** The road route through stops, as a test says it is. */
    class covManifests_RouteFake extends Fleetbase\FleetOps\Tracking\ManifestRouteService
    {
        /** @var callable|null */
        public $through;

        /** @var callable|null */
        public $whole;

        public array $calls = [];

        public function __construct()
        {
        }

        public function routeThrough(Fleetbase\FleetOps\Models\Manifest $manifest, array $stops, ?Point $from = null): array
        {
            $this->calls[] = ['through', array_map(fn ($stop) => $stop->public_id, $stops), $from];
            if ($this->through) {
                return ($this->through)($manifest, $stops, $from);
            }

            return static::unavailable(['fake']);
        }

        public function route(Fleetbase\FleetOps\Models\Manifest $manifest, bool $remaining = false): array
        {
            $this->calls[] = ['route', $manifest->public_id, $remaining];
            if ($this->whole) {
                return ($this->whole)($manifest, $remaining);
            }

            return static::unavailable(['fake'], $remaining);
        }
    }

    class covManifests_Db
    {
        public static ?SQLiteConnection $connection = null;

        public static ?covManifests_Log $log = null;

        public static array $notified = [];

        public static array $broadcast = [];

        public static array $events = [];

        public static ?covManifests_RouteFake $routes = null;

        /** Models whose tables are built from their own fillable columns and casts. */
        public const MODELS = [
            Fleetbase\FleetOps\Models\Manifest::class,
            Fleetbase\FleetOps\Models\ManifestStop::class,
            Fleetbase\FleetOps\Models\ManifestEvent::class,
            Fleetbase\FleetOps\Models\Order::class,
            Fleetbase\FleetOps\Models\Payload::class,
            Fleetbase\FleetOps\Models\Waypoint::class,
            Fleetbase\FleetOps\Models\Place::class,
            Fleetbase\FleetOps\Models\Entity::class,
            Fleetbase\FleetOps\Models\Driver::class,
            Fleetbase\FleetOps\Models\Vehicle::class,
            Fleetbase\FleetOps\Models\Contact::class,
            Fleetbase\FleetOps\Models\Vendor::class,
            Fleetbase\FleetOps\Models\ServiceArea::class,
            Fleetbase\FleetOps\Models\Zone::class,
            Fleetbase\FleetOps\Models\FuelReport::class,
            Fleetbase\FleetOps\Models\DriverBreak::class,
            Fleetbase\FleetOps\Models\TrackingNumber::class,
            Fleetbase\FleetOps\Models\TrackingStatus::class,
            Fleetbase\FleetOps\Models\OrderConfig::class,
            Fleetbase\Models\User::class,
            Fleetbase\Models\Company::class,
            Fleetbase\Models\ScheduleItem::class,
        ];

        /** Columns a model reads that are neither fillable nor cast. */
        public const EXTRA_COLUMNS = [
            'users'     => ['type', 'timezone', 'name', 'email', 'phone', 'status'],
            'companies' => ['timezone', 'name', 'owner_uuid'],
            'orders'    => ['manifest_uuid', 'started_at', 'dispatched_at', 'order_config_uuid', 'pod_required', 'time_window_start', 'time_window_end'],
        ];

        /** Columns stored as numbers although the model does not cast them. */
        public const INTEGER_COLUMNS = ['stop_count', 'total_distance_m', 'total_duration_s', 'service_time', 'order', 'pod_required', 'started', 'dispatched', 'online', 'planned_duration_s'];

        public const INTEGER_CASTS = ['int', 'integer', 'bool', 'boolean', 'timestamp'];
        public const REAL_CASTS    = ['float', 'double', 'real', 'decimal'];

        public static function boot(): SQLiteConnection
        {
            $pdo = new PDO('sqlite::memory:');
            $pdo->sqliteCreateFunction('FIELD', function ($value, ...$list) {
                $index = array_search($value, $list, false);

                return $index === false ? 0 : $index + 1;
            });
            $pdo->sqliteCreateFunction('ST_GeomFromText', fn ($wkt, $srid = 0, $axis = null) => covManifests_Db::wkbFromWkt((string) $wkt));
            $pdo->sqliteCreateFunction('ST_PointFromText', fn ($wkt, $srid = 0, $axis = null) => covManifests_Db::wkbFromWkt((string) $wkt));
            $pdo->sqliteCreateFunction('ST_Contains', fn ($border, $point) => covManifests_Db::contains($border, $point) ? 1 : 0);
            $pdo->sqliteCreateFunction('CONCAT', fn (...$parts) => implode('', array_map(fn ($part) => (string) $part, $parts)));

            $connection = new SQLiteConnection($pdo);
            $resolver   = new ConnectionResolver(['default' => $connection, 'mysql' => $connection, 'sqlite' => $connection]);
            $resolver->setDefaultConnection('mysql');
            EloquentModel::setConnectionResolver($resolver);
            EloquentModel::clearBootedModels();

            $events = new Illuminate\Events\Dispatcher(app());
            EloquentModel::setEventDispatcher($events);
            app()->instance('events', $events);
            app()->instance(Illuminate\Contracts\Events\Dispatcher::class, $events);
            Illuminate\Support\Facades\Event::clearResolvedInstance('events');
            $events->listen(Fleetbase\FleetOps\Events\ManifestChanged::class, function ($event) {
                covManifests_Db::$events[] = $event;
            });
            app()->instance(Illuminate\Contracts\Broadcasting\Factory::class, new class {
                public function queue($event)
                {
                    covManifests_Db::$broadcast[] = $event;
                }

                public function __call($method, $arguments)
                {
                    return null;
                }
            });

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
            app()->instance('db.schema', $connection->getSchemaBuilder());
            Illuminate\Support\Facades\DB::clearResolvedInstance('db');

            config()->set('activitylog.enabled', false);
            config()->set('api.cache.enabled', false);
            config()->set('app.timezone', 'UTC');
            config()->set('fleetbase.connection.db', 'mysql');
            config()->set('fleetops.valhalla.host', null);
            config()->set('fleetops.osrm.host', null);
            config()->set('services.google_maps.api_key', null);
            app()->bind(Illuminate\Contracts\Config\Repository::class, fn () => config());

            Illuminate\Support\Facades\Cache::swap(new Illuminate\Cache\Repository(new Illuminate\Cache\ArrayStore()));
            static::$log = new covManifests_Log();
            app()->instance('log', static::$log);
            Illuminate\Support\Facades\Log::clearResolvedInstance('log');
            app()->instance('responsecache', new class {
                public function __call($method, $arguments)
                {
                    return null;
                }
            });
            app()->instance('request', Request::create('/'));
            Illuminate\Support\Facades\Http::clearResolvedInstance(Illuminate\Http\Client\Factory::class);
            app()->instance(Illuminate\Http\Client\Factory::class, new Illuminate\Http\Client\Factory());

            // Barcodes and QR codes of new tracking numbers and items.
            foreach (['DNS2D', 'DNS1D'] as $facade) {
                app()->instance($facade, new class($facade) {
                    public function __construct(private string $facade)
                    {
                    }

                    public function getBarcodePNG($code, $type, ...$size)
                    {
                        return $this->facade . ':' . $type . ':' . $code;
                    }
                });
                Illuminate\Support\Facades\Facade::clearResolvedInstance($facade);
            }

            static::fakeNotifications();
            static::$routes = new covManifests_RouteFake();
            app()->instance(Fleetbase\FleetOps\Tracking\ManifestRouteService::class, static::$routes);

            $schema = $connection->getSchemaBuilder();
            foreach (static::MODELS as $class) {
                static::createTableFor($schema, new $class());
            }
            $schema->create('settings', function ($table) {
                $table->increments('id');
                $table->string('key')->nullable();
                $table->text('value')->nullable();
            });
            // Driver avatars are files of the platform; none are uploaded here.
            $schema->create('files', function ($table) {
                $table->increments('id');
                foreach (['uuid', 'type', 'original_filename', 'path', 'disk', 'company_uuid', 'created_at', 'updated_at', 'deleted_at'] as $column) {
                    $table->string($column)->nullable();
                }
            });
            // Places carry custom field values when they are rendered; none are set here.
            $schema->create('custom_field_values', function ($table) {
                $table->increments('id');
                foreach (['uuid', 'company_uuid', 'custom_field_uuid', 'subject_uuid', 'subject_type', 'value', 'value_type', 'created_at', 'updated_at', 'deleted_at'] as $column) {
                    $table->string($column)->nullable();
                }
            });
            $schema->create('notifications', function ($table) {
                $table->string('id')->primary();
                foreach (['type', 'notifiable_type', 'notifiable_id', 'data', 'read_at', 'created_at', 'updated_at'] as $column) {
                    $table->text($column)->nullable();
                }
            });

            Fleetbase\FleetOps\Support\Manifests\ManifestBroadcasts::$enabled = false;
            static::resetStatics();
            Fleetbase\FleetOps\Support\ManifestStopRole::flush();
            Fleetbase\FleetOps\Support\Routing\RoutingProviderPolicy::resolveVroomInstalledUsing(fn () => false);

            static::$connection = $connection;
            static::$notified   = [];
            static::$broadcast  = [];
            static::$events     = [];

            session(['company' => 'company-1', 'user' => null, 'api_key' => null]);

            return $connection;
        }

        protected static function createTableFor($schema, EloquentModel $model): void
        {
            $table   = $model->getTable();
            $casts   = $model->getCasts();
            $spatial = method_exists($model, 'getSpatialFields') ? $model->getSpatialFields() : [];
            $columns = array_unique(array_merge(['uuid', 'public_id', 'internal_id', '_key', 'company_uuid'], $model->getFillable(), array_keys($casts), $spatial, static::EXTRA_COLUMNS[$table] ?? []));
            $columns = array_values(array_diff($columns, ['id', 'created_at', 'updated_at', 'deleted_at']));

            $schema->create($table, function ($blueprint) use ($columns, $casts, $spatial) {
                $blueprint->increments('id');
                foreach ($columns as $column) {
                    $cast = strtolower(explode(':', (string) ($casts[$column] ?? ''))[0]);
                    if (in_array($column, $spatial, true)) {
                        $blueprint->binary($column)->nullable();
                    } elseif (in_array($cast, static::INTEGER_CASTS, true) || in_array($column, static::INTEGER_COLUMNS, true)) {
                        $blueprint->integer($column)->nullable();
                    } elseif (in_array($cast, static::REAL_CASTS, true)) {
                        $blueprint->float($column)->nullable();
                    } else {
                        $blueprint->text($column)->nullable();
                    }
                }
                $blueprint->timestamp('created_at')->nullable();
                $blueprint->timestamp('updated_at')->nullable();
                $blueprint->timestamp('deleted_at')->nullable();
            });
        }

        /** Statics the support classes keep between calls in one request. */
        public static function resetStatics(): void
        {
            foreach ([
                [Fleetbase\FleetOps\Support\Manifests\ManifestBuilder::class, 'placing', []],
                [Fleetbase\FleetOps\Support\Manifests\ManifestStopSync::class, 'syncing', []],
                [Fleetbase\FleetOps\Support\Manifests\ManifestBroadcasts::class, 'pending', []],
                [Fleetbase\FleetOps\Support\Manifests\ManifestBroadcasts::class, 'hookedApp', null],
            ] as [$class, $property, $value]) {
                $reflection = new ReflectionProperty($class, $property);
                $reflection->setValue(null, $value);
            }
        }

        public static function fakeNotifications(?Throwable $failure = null): void
        {
            $fake = new class($failure) implements Illuminate\Contracts\Notifications\Dispatcher {
                public function __construct(public ?Throwable $failure)
                {
                }

                public function send($notifiables, $notification)
                {
                    $this->sendNow($notifiables, $notification);
                }

                public function sendNow($notifiables, $notification, ?array $channels = null)
                {
                    if ($this->failure) {
                        throw $this->failure;
                    }
                    foreach (is_iterable($notifiables) && !$notifiables instanceof EloquentModel ? $notifiables : [$notifiables] as $notifiable) {
                        covManifests_Db::$notified[] = ['notifiable' => $notifiable, 'notification' => $notification];
                    }
                }
            };
            app()->instance(Illuminate\Contracts\Notifications\Dispatcher::class, $fake);
            app()->instance(Illuminate\Notifications\ChannelManager::class, $fake);
        }

        /* -- Geometry --------------------------------------------------------------------- */

        /** A point as MySQL stores it: SRID, then WKB. */
        public static function wkb(float $lat, float $lng): string
        {
            return pack('lCLdd', 4326, 1, 1, $lng, $lat);
        }

        public static function wkbFromWkt(string $wkt): ?string
        {
            if (preg_match('/^POINT\s*\(\s*([-0-9.eE]+)\s+([-0-9.eE]+)\s*\)$/i', trim($wkt), $m)) {
                return static::wkb((float) $m[2], (float) $m[1]);
            }

            // Anything else (a polygon) is kept as text for ST_Contains to read.
            return $wkt;
        }

        /** Whether a POLYGON((lng lat, ...)) border holds a POINT(lng lat). */
        public static function contains($border, $point): bool
        {
            if (!is_string($border) || !preg_match('/POLYGON\s*\(\((.*)\)\)/i', $border, $m)) {
                return false;
            }
            $ring = array_map(fn ($pair) => array_map('floatval', preg_split('/\s+/', trim($pair))), explode(',', $m[1]));
            if (is_string($point) && strlen($point) === 25) {
                $values  = unpack('lsrid/Corder/Ltype/dx/dy', $point);
                [$x, $y] = [$values['x'], $values['y']];
            } elseif (is_string($point) && preg_match('/POINT\s*\(\s*([-0-9.]+)\s+([-0-9.]+)\s*\)/i', $point, $p)) {
                [$x, $y] = [(float) $p[1], (float) $p[2]];
            } else {
                return false;
            }
            $xs = array_column($ring, 0);
            $ys = array_column($ring, 1);

            return $x >= min($xs) && $x <= max($xs) && $y >= min($ys) && $y <= max($ys);
        }

        /* -- Seeding ------------------------------------------------------------------------ */

        public static function insert(string $table, array $row): void
        {
            static::$connection->table($table)->insert($row);
        }

        public static function now(): string
        {
            return Illuminate\Support\Carbon::now()->toDateTimeString();
        }

        public static function place(string $uuid, ?float $lat, ?float $lng, array $extra = []): void
        {
            static::insert('places', array_merge([
                'uuid'         => $uuid,
                'public_id'    => 'place_' . $uuid,
                'company_uuid' => 'company-1',
                'name'         => 'Place ' . $uuid,
                'street1'      => $uuid . ' Street',
                'location'     => $lat === null ? null : static::wkb($lat, $lng),
                'created_at'   => static::now(),
            ], $extra));
        }

        public static function driver(array $driver = [], array $user = []): Fleetbase\FleetOps\Models\Driver
        {
            static::insert('users', array_merge(['uuid' => 'user-1', 'public_id' => 'user_one', 'company_uuid' => 'company-1', 'name' => 'Dana Driver', 'timezone' => 'UTC', 'type' => 'driver', 'created_at' => static::now()], $user));
            static::insert('drivers', array_merge(['uuid' => 'driver-1', 'public_id' => 'driver_one', 'company_uuid' => 'company-1', 'user_uuid' => 'user-1', 'status' => 'active', 'online' => 1, 'location' => static::wkb(51.5, -0.12), 'created_at' => static::now(), 'updated_at' => static::now()], $driver));

            return Fleetbase\FleetOps\Models\Driver::withoutGlobalScopes()->where('uuid', $driver['uuid'] ?? 'driver-1')->first();
        }

        public static function manifest(array $attributes = []): Fleetbase\FleetOps\Models\Manifest
        {
            static::insert('manifests', array_merge([
                'uuid'           => 'manifest-1',
                'public_id'      => 'manifest_one',
                'company_uuid'   => 'company-1',
                'driver_uuid'    => 'driver-1',
                'status'         => 'active',
                'revision'       => 1,
                'scheduled_date' => Illuminate\Support\Carbon::now()->toDateString(),
                'stop_count'     => 0,
                'created_at'     => static::now(),
                'updated_at'     => static::now(),
            ], $attributes));

            return Fleetbase\FleetOps\Models\Manifest::where('uuid', $attributes['uuid'] ?? 'manifest-1')->first();
        }

        public static function stop(string $uuid, int $sequence, array $attributes = []): Fleetbase\FleetOps\Models\ManifestStop
        {
            static::insert('manifest_stops', array_merge([
                'uuid'          => $uuid,
                'public_id'     => 'stop_' . $uuid,
                'manifest_uuid' => 'manifest-1',
                'kind'          => 'custom',
                'status'        => 'pending',
                'sequence'      => $sequence,
                'locked'        => 0,
                'created_at'    => static::now(),
                'updated_at'    => static::now(),
            ], $attributes));

            return Fleetbase\FleetOps\Models\ManifestStop::where('uuid', $uuid)->first();
        }

        /**
         * An order with a payload: pickup and drop-off places, and waypoints (uuid => place uuid).
         */
        public static function order(string $uuid, array $attributes = [], ?array $payload = [], array $waypoints = []): Fleetbase\FleetOps\Models\Order
        {
            $payloadUuid = $payload === null ? null : ($payload['uuid'] ?? 'payload-' . $uuid);
            if ($payload !== null) {
                static::insert('payloads', array_merge(['uuid' => $payloadUuid, 'public_id' => 'payload_' . $uuid, 'company_uuid' => 'company-1', 'created_at' => static::now()], $payload));
            }
            $index = 0;
            foreach ($waypoints as $waypointUuid => $row) {
                $row = is_array($row) ? $row : ['place_uuid' => $row];
                static::insert('waypoints', array_merge(['uuid' => $waypointUuid, 'public_id' => 'waypoint_' . $waypointUuid, 'company_uuid' => 'company-1', 'payload_uuid' => $payloadUuid, 'order' => $index++, 'created_at' => static::now()], $row));
            }
            static::insert('orders', array_merge([
                'uuid'                 => $uuid,
                'public_id'            => 'order_' . $uuid,
                'company_uuid'         => 'company-1',
                'payload_uuid'         => $payloadUuid,
                'driver_assigned_uuid' => 'driver-1',
                'status'               => 'started',
                'started'              => 1,
                'dispatched'           => 1,
                'created_at'           => static::now(),
                'updated_at'           => static::now(),
            ], $attributes));

            return Fleetbase\FleetOps\Models\Order::where('uuid', $uuid)->first();
        }

        public static function setting(string $key, $value): void
        {
            static::$connection->table('settings')->where('key', $key)->delete();
            static::insert('settings', ['key' => $key, 'value' => json_encode($value)]);
        }

        public static function navigator(array $settings, string $companyUuid = 'company-1'): void
        {
            static::setting(Fleetbase\FleetOps\Support\NavigatorSettings::PREFIX . $companyUuid, $settings);
        }

        /** Make the request one signed with the driver's own token (the Navigator app). */
        public static function asDriver(?Fleetbase\FleetOps\Models\Driver $driver, string $userUuid = 'user-1', bool $route = true): Request
        {
            $request = Request::create('/v1/x', 'POST');
            $request->attributes->set('fleetops.person_token', true);
            $request->attributes->set('fleetops.token_driver', $driver ?: false);
            if ($route) {
                $request->setRouteResolver(fn () => new Illuminate\Routing\Route('POST', 'v1/x', []));
            }
            app()->instance('request', $request);
            session(['user' => $userUuid]);

            return $request;
        }

        /** Make the request one signed with the organisation's key (dispatch). */
        public static function asDispatch(string $userUuid = 'user-dispatch'): Request
        {
            $request = Request::create('/v1/x', 'POST');
            $request->attributes->set('fleetops.person_token', false);
            $request->setRouteResolver(fn () => new Illuminate\Routing\Route('POST', 'v1/x', []));
            app()->instance('request', $request);
            session(['user' => $userUuid]);

            return $request;
        }

        public static function events(?string $type = null): array
        {
            $query = Fleetbase\FleetOps\Models\ManifestEvent::query()->orderBy('id');
            if ($type) {
                $query->where('type', $type);
            }

            return $query->get()->all();
        }

        public static function sequenceOf(string $manifestUuid = 'manifest-1'): array
        {
            return Fleetbase\FleetOps\Models\ManifestStop::where('manifest_uuid', $manifestUuid)->orderBy('sequence')->pluck('public_id')->all();
        }

        public static function reset(): void
        {
            Illuminate\Support\Facades\Cache::swap(new Illuminate\Cache\Repository(new Illuminate\Cache\ArrayStore()));
            Illuminate\Support\Carbon::setTestNow();
            Carbon\Carbon::setTestNow();
            session(['company' => null, 'user' => null]);
            Fleetbase\FleetOps\Support\Manifests\ManifestBroadcasts::$enabled = true;
            static::resetStatics();
            Fleetbase\FleetOps\Support\ManifestStopRole::flush();
            Fleetbase\FleetOps\Support\Routing\RoutingProviderPolicy::resolveVroomInstalledUsing(null);
            app()->instance('request', Request::create('/'));
            // A test that swapped one of the manifest services for a probe leaves the next one the real thing.
            foreach (['ManifestSequencer', 'ManifestStops', 'ManifestStopSync', 'ManifestRevert', 'ManifestApprovals', 'ManifestBuilder', 'ManifestPins', 'OrderWaypoints'] as $service) {
                app()->forgetInstance('Fleetbase\\FleetOps\\Support\\Manifests\\' . $service);
            }
        }
    }
}

if (!function_exists('covManifests_apiOut')) {
    /**
     * [status, body] of what a driver API controller answered: a resource, a JSON response, or
     * the stand-in another suite's `response()` for that namespace returns when the whole
     * suite runs in one process.
     */
    function covManifests_apiOut($response): array
    {
        if ($response instanceof Illuminate\Http\Resources\Json\JsonResource) {
            $response = $response->response();
        }
        if ($response instanceof Illuminate\Http\JsonResponse) {
            return [$response->getStatusCode(), $response->getData(true)];
        }

        return [$response->getStatusCode(), json_decode(json_encode($response->getData()), true)];
    }

    /**
     * A refusal: its status and message, and its `code` when the response helper in use keeps
     * the extra fields (the platform's does; some suites' stand-ins drop them).
     */
    function covManifests_apiRefused($response, int $status, string $error, ?string $code = null): array
    {
        [$actual, $body] = covManifests_apiOut($response);
        expect($actual)->toBe($status)
            ->and($body['error'] ?? null)->toBe($error);
        if ($code !== null && array_key_exists('code', $body)) {
            expect($body['code'])->toBe($code);
        }

        return $body;
    }
}
