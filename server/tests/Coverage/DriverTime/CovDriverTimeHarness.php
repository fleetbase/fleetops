<?php

/*
 * Shared harness for the driver time, inbox and document tests in this directory.
 *
 * Every declaration is guarded: the test runner loads each .php file under
 * server/tests, and the tests here load this file too.
 */

use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\Eloquent\Model as EloquentModel;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Http\Request;

if (!function_exists('Fleetbase\Observers\event')) {
    eval('namespace Fleetbase\Observers; function event($event = null, $payload = []) { return []; }');
}

// The platform's report(), which this package's test bootstrap does not define: the
// exception goes to whichever handler is bound, as Laravel's helper does.
foreach (['Fleetbase\FleetOps\Support', 'Fleetbase\FleetOps\Console\Commands', 'Fleetbase\FleetOps\Observers', 'Fleetbase\FleetOps\Http\Controllers\Api\v1', 'Fleetbase\FleetOps\Listeners'] as $covDriverTimeNamespace) {
    if (!function_exists($covDriverTimeNamespace . '\report')) {
        eval('namespace ' . $covDriverTimeNamespace . '; function report($exception) { if (function_exists("report")) { return \report($exception); } app(\Illuminate\Contracts\Debug\ExceptionHandler::class)->report($exception); }');
    }
}
unset($covDriverTimeNamespace);

if (!function_exists('Fleetbase\FleetOps\Observers\auth')) {
    eval('namespace Fleetbase\FleetOps\Observers; function auth() { return new class { public function id() { return null; } public function user() { return null; } }; }');
}

// Core's request filters read the signed-in user through its own namespace's helpers.
if (!function_exists('Fleetbase\Support\session')) {
    eval('namespace Fleetbase\Support; function session($key = null, $default = null) { if ($key === null) { return new class { public function has($k) { return \session($k) !== null; } public function get($k, $d = null) { return \session($k, $d); } }; } return \session($key, $default); }');
}

if (!function_exists('Fleetbase\Support\auth')) {
    eval('namespace Fleetbase\Support; function auth() { return new class { public function user() { return null; } public function id() { return null; } }; }');
}

if (!Illuminate\Support\Str::hasMacro('humanize')) {
    Illuminate\Support\Str::macro('humanize', fn ($value, $uppercase = true) => str_replace('_', ' ', Illuminate\Support\Str::snake((string) $value)));
}

if (!class_exists('covDriverTime_Db')) {
    /** An in-memory database with the tables the driver's time, inbox and documents read and write. */
    class covDriverTime_Db
    {
        public static ?SQLiteConnection $connection = null;

        /** Notifications sent through a fake notification channel manager. */
        public static array $notified = [];

        /** Reported exceptions. */
        public static array $reported = [];

        public const TABLES = [
            'users'                 => ['uuid', 'public_id', '_key', 'company_uuid', 'avatar_uuid', 'name', 'email', 'phone', 'timezone', 'type', 'status', 'last_login', 'meta', 'options'],
            'companies'             => ['uuid', 'public_id', '_key', 'name', 'timezone', 'logo_uuid', 'owner_uuid', 'options', 'meta', 'phone', 'website_url'],
            'drivers'               => ['uuid', 'public_id', 'internal_id', '_key', 'company_uuid', 'user_uuid', 'vehicle_uuid', 'vendor_uuid', 'current_job_uuid', 'photo_uuid', 'status', 'online', 'online_since', 'break_started_at', 'location', 'slug', 'meta', 'auth_token'],
            'vehicles'              => ['uuid', 'public_id', 'internal_id', '_key', 'company_uuid', 'vendor_uuid', 'photo_uuid', 'name', 'make', 'model', 'year', 'trim', 'plate_number', 'vin', 'status', 'slug', 'online', 'location', 'meta', 'avatar_url', 'speed', 'heading', 'altitude', 'class', 'color', 'call_sign', 'specs', 'vin_data', 'telematics'],
            'schedules'             => ['uuid', 'public_id', '_key', 'company_uuid', 'subject_uuid', 'subject_type', 'name', 'description', 'start_date', 'end_date', 'timezone', 'status', 'meta', 'hos_daily_limit', 'hos_weekly_limit', 'hos_source', 'last_materialized_at', 'materialization_horizon'],
            'schedule_items'        => ['uuid', 'public_id', '_key', 'company_uuid', 'schedule_uuid', 'template_uuid', 'assignee_uuid', 'assignee_type', 'resource_uuid', 'resource_type', 'start_at', 'end_at', 'duration', 'break_start_at', 'break_end_at', 'status', 'is_exception', 'exception_for_date', 'meta'],
            'schedule_availability' => ['uuid', '_key', 'subject_uuid', 'subject_type', 'start_at', 'end_at', 'is_available', 'preference_level', 'rrule', 'reason', 'notes', 'meta'],
            'schedule_exceptions'   => ['uuid', 'public_id', '_key', 'company_uuid', 'subject_uuid', 'subject_type', 'schedule_uuid', 'start_at', 'end_at', 'type', 'status', 'reason', 'notes', 'reviewed_by_uuid', 'reviewed_at', 'meta'],
            'orders'                => ['uuid', 'public_id', '_key', 'company_uuid', 'payload_uuid', 'tracking_number_uuid', 'driver_assigned_uuid', 'vehicle_assigned_uuid', 'customer_uuid', 'customer_type', 'status', 'started', 'dispatched', 'adhoc', 'scheduled_at', 'meta'],
            'payloads'              => ['uuid', 'public_id', '_key', 'company_uuid', 'pickup_uuid', 'dropoff_uuid', 'return_uuid', 'cod_amount', 'cod_currency', 'cod_payment_method', 'meta'],
            'waypoints'             => ['uuid', 'public_id', '_key', 'company_uuid', 'payload_uuid', 'place_uuid', 'tracking_number_uuid', 'order', 'meta'],
            'entities'              => ['uuid', 'public_id', '_key', 'company_uuid', 'payload_uuid', 'destination_uuid', 'tracking_number_uuid', 'customer_uuid', 'customer_type', 'photo_uuid', 'name', 'description', 'price', 'currency', 'meta'],
            'places'                => ['uuid', 'public_id', '_key', 'company_uuid', 'name', 'street1', 'city', 'location', 'meta'],
            'tracking_numbers'      => ['uuid', 'public_id', '_key', 'company_uuid', 'tracking_number', 'owner_uuid', 'owner_type', 'status_uuid', 'region', 'qr_code', 'barcode'],
            'tracking_statuses'     => ['uuid', 'public_id', '_key', 'company_uuid', 'tracking_number_uuid', 'status', 'details', 'code', 'complete', 'meta'],
            'manifests'             => ['uuid', 'public_id', '_key', 'company_uuid', 'driver_uuid', 'vehicle_uuid', 'scheduled_date', 'status', 'started_at', 'completed_at', 'total_distance_m', 'meta'],
            'manifest_stops'        => ['uuid', 'public_id', '_key', 'company_uuid', 'manifest_uuid', 'order_uuid', 'status', 'actual_arrival', 'meta'],
            'driver_duty_periods'   => ['uuid', 'company_uuid', 'driver_uuid', 'started_at', 'ended_at'],
            'driver_breaks'         => ['uuid', 'company_uuid', 'driver_uuid', 'started_at', 'ended_at', 'planned_minutes'],
            'settings'              => ['key', 'value'],
            'files'                 => ['uuid', 'public_id', '_key', 'company_uuid', 'uploader_uuid', 'subject_uuid', 'subject_type', 'path', 'disk', 'bucket', 'folder', 'etag', 'meta', 'original_filename', 'type', 'content_type', 'file_size', 'slug', 'caption', 'extension'],
            'issues'                => ['uuid', 'public_id', '_key', 'company_uuid', 'reported_by_uuid', 'assigned_to_uuid', 'vehicle_uuid', 'driver_uuid', 'order_uuid', 'issue_id', 'location', 'category', 'type', 'report', 'title', 'tags', 'priority', 'meta', 'resolved_at', 'status'],
            'comments'              => ['uuid', 'public_id', '_key', 'company_uuid', 'author_uuid', 'parent_comment_uuid', 'subject_uuid', 'subject_type', 'content', 'tags', 'meta', 'visibility'],
            'activity_log'          => ['uuid', 'company_uuid', 'log_name', 'description', 'subject_type', 'subject_id', 'causer_type', 'causer_id', 'properties', 'event', 'batch_uuid'],
            'verification_codes'    => ['uuid', 'subject_uuid', 'subject_type', 'code', 'for', 'meta', 'status', 'expires_at', 'attempts'],
            'vendors'               => ['uuid', 'public_id', '_key', 'company_uuid', 'name'],
            'directives'            => ['uuid', 'company_uuid', 'permission_uuid', 'subject_type', 'subject_uuid', 'rules'],
            'company_users'         => ['uuid', '_key', 'company_uuid', 'user_uuid', 'role_uuid', 'status'],
        ];

        public static function boot(): SQLiteConnection
        {
            $pdo = new PDO('sqlite::memory:');
            // The MySQL functions the hours clocks read positions with.
            $pdo->sqliteCreateFunction('UNIX_TIMESTAMP', fn ($value) => $value === null ? null : strtotime($value . ' UTC'));
            $pdo->sqliteCreateFunction('ST_X', fn ($blob) => covDriverTime_Db::pointPart($blob, 'X'));
            $pdo->sqliteCreateFunction('ST_Y', fn ($blob) => covDriverTime_Db::pointPart($blob, 'Y'));
            $pdo->sqliteCreateFunction('CONCAT', fn (...$parts) => implode('', array_map(fn ($part) => (string) $part, $parts)));
            $pdo->sqliteCreateFunction('ST_PointFromText', fn ($wkt, $srid = 0, $axisOrder = null) => $wkt);
            $pdo->sqliteCreateFunction('ST_GeomFromText', fn ($wkt, $srid = 0, $axisOrder = null) => $wkt);

            $connection = new SQLiteConnection($pdo);
            $resolver   = new ConnectionResolver(['default' => $connection, 'mysql' => $connection, 'testing' => $connection]);
            $resolver->setDefaultConnection('mysql');
            EloquentModel::setConnectionResolver($resolver);
            EloquentModel::setEventDispatcher(new Illuminate\Events\Dispatcher(app()));
            EloquentModel::clearBootedModels();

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
            app()->instance('responsecache', new class {
                public function __call($method, $arguments)
                {
                    return null;
                }
            });
            config()->set('activitylog.enabled', false);
            config()->set('activitylog.table_name', 'activity_log');
            config()->set('api.cache.enabled', false);
            config()->set('app.timezone', 'UTC');
            app()->bind(Illuminate\Contracts\Config\Repository::class, fn () => config());
            Illuminate\Support\Facades\Cache::swap(new Illuminate\Cache\Repository(new Illuminate\Cache\ArrayStore()));
            app()->instance('request', Request::create('/'));
            app()->instance(Illuminate\Contracts\Debug\ExceptionHandler::class, new class implements Illuminate\Contracts\Debug\ExceptionHandler {
                public function report(Throwable $e)
                {
                    covDriverTime_Db::$reported[] = $e;
                }

                public function shouldReport(Throwable $e)
                {
                    return true;
                }

                public function render($request, Throwable $e)
                {
                    throw $e;
                }

                public function renderForConsole($output, Throwable $e)
                {
                }
            });

            $schema = $connection->getSchemaBuilder();
            foreach (static::TABLES as $table => $columns) {
                $schema->create($table, function ($blueprint) use ($columns, $table) {
                    if ($table === 'settings') {
                        $blueprint->increments('id');
                    } else {
                        $blueprint->increments('id');
                    }
                    foreach ($columns as $column) {
                        $blueprint->string($column)->nullable();
                    }
                    $blueprint->timestamp('created_at')->nullable();
                    $blueprint->timestamp('updated_at')->nullable();
                    $blueprint->timestamp('deleted_at')->nullable();
                });
            }
            $schema->create('positions', function ($blueprint) {
                $blueprint->increments('id');
                foreach (['uuid', 'public_id', '_key', 'company_uuid', 'order_uuid', 'destination_uuid', 'subject_uuid', 'subject_type', 'heading', 'bearing', 'speed', 'altitude', 'meta'] as $column) {
                    $blueprint->string($column)->nullable();
                }
                $blueprint->binary('coordinates')->nullable();
                $blueprint->timestamp('created_at')->nullable();
                $blueprint->timestamp('updated_at')->nullable();
                $blueprint->timestamp('deleted_at')->nullable();
            });
            $schema->create('notifications', function ($blueprint) {
                $blueprint->string('id')->primary();
                $blueprint->string('type')->nullable();
                $blueprint->string('notifiable_type')->nullable();
                $blueprint->string('notifiable_id')->nullable();
                $blueprint->text('data')->nullable();
                $blueprint->timestamp('read_at')->nullable();
                $blueprint->timestamp('created_at')->nullable();
                $blueprint->timestamp('updated_at')->nullable();
            });

            static::$connection = $connection;
            static::$notified   = [];
            static::$reported   = [];

            return $connection;
        }

        /** A MySQL point as the driver's positions store it (SRID, then WKB). */
        public static function point(float $lat, float $lng): string
        {
            return pack('lCLdd', 4326, 1, 1, $lng, $lat);
        }

        public static function pointPart($blob, string $part): ?float
        {
            if (!is_string($blob) || strlen($blob) < 25) {
                return null;
            }
            $values = unpack('lSRID/CByteOrder/lTypeInfo/dX/dY', $blob);

            return (float) $values[$part];
        }

        public static function insert(string $table, array $row): void
        {
            static::$connection->table($table)->insert($row);
        }

        /** A company, its driver's user and the driver, signed in to the company. */
        public static function seedDriver(array $driver = [], array $user = [], array $company = []): Fleetbase\FleetOps\Models\Driver
        {
            static::insert('companies', array_merge(['uuid' => 'company-1', 'public_id' => 'company_one', 'name' => 'Acme Haulage', 'timezone' => 'Europe/London'], $company));
            static::insert('users', array_merge(['uuid' => 'user-1', 'public_id' => 'user_one', 'company_uuid' => 'company-1', 'name' => 'Dana Driver', 'phone' => '+447700900001', 'email' => 'dana@example.com', 'timezone' => null, 'type' => 'driver'], $user));
            static::insert('drivers', array_merge(['uuid' => 'driver-1', 'public_id' => 'driver_one', 'company_uuid' => 'company-1', 'user_uuid' => 'user-1', 'status' => 'active', 'online' => 0], $driver));
            session(['company' => 'company-1', 'user' => 'user-1']);

            return static::driver('driver-1');
        }

        public static function driver(string $uuid): Fleetbase\FleetOps\Models\Driver
        {
            return Fleetbase\FleetOps\Models\Driver::withoutGlobalScopes()->where('uuid', $uuid)->first();
        }

        /** Navigator settings for a company, as the console stores them. */
        public static function navigatorSettings(string $companyUuid, array $settings): void
        {
            static::$connection->table('settings')->where('key', Fleetbase\FleetOps\Support\NavigatorSettings::PREFIX . $companyUuid)->delete();
            static::insert('settings', ['key' => Fleetbase\FleetOps\Support\NavigatorSettings::PREFIX . $companyUuid, 'value' => json_encode($settings)]);
        }

        /** Run a call as the driver's own token (the Navigator app). */
        public static function asPerson(callable $call, string $userUuid = 'user-1')
        {
            $previous = app('request');
            $request  = Request::create('/x', 'POST');
            $request->attributes->set('fleetops.person_token', true);
            app()->instance('request', $request);
            session(['user' => $userUuid]);

            try {
                return $call();
            } finally {
                app()->instance('request', $previous);
            }
        }

        /** Binds a notification dispatcher that records what is sent instead of sending it. */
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
                        covDriverTime_Db::$notified[] = ['notifiable' => $notifiable, 'notification' => $notification];
                    }
                }
            };
            app()->instance(Illuminate\Contracts\Notifications\Dispatcher::class, $fake);
            app()->instance(Illuminate\Notifications\ChannelManager::class, $fake);
        }

        /** What a call returned, or what it threw. */
        public static function attempt(callable $call): mixed
        {
            try {
                return $call();
            } catch (Throwable $e) {
                return $e;
            }
        }

        public static function reset(): void
        {
            Illuminate\Support\Carbon::setTestNow();
            Carbon\Carbon::setTestNow();
            session(['company' => null, 'user' => null]);
        }
    }
}
