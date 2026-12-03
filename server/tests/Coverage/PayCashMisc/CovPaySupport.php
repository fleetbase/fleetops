<?php

/*
 * Shared harness for the PayCashMisc coverage tests: an in-memory SQLite
 * database bound as Eloquent's connection and as the `db` service, with the
 * tables the driver pay, cash hand-over and driver-token code reads.
 *
 * Every column is a nullable string unless named below; SQLite compares the
 * values the code writes the same way MySQL does for what these tests check.
 */

use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\Eloquent\Model as EloquentModel;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Http\Request;

// Core's webhook observer fires the platform's event() helper, which this package's test
// bootstrap does not define; nothing listens for webhooks here.
if (!function_exists('Fleetbase\Observers\event')) {
    eval('namespace Fleetbase\Observers; function event($event = null, $payload = []) { return []; }');
}

// Core's File model reads env() for a default disk; there is no .env here.
if (!function_exists('Fleetbase\Models\env')) {
    eval('namespace Fleetbase\Models; function env($key = null, $default = null) { return $default; }');
}

// Core's lifecycle event names a resource with Str::humanize(), a macro the platform registers.
if (!Illuminate\Support\Str::hasMacro('humanize')) {
    Illuminate\Support\Str::macro('humanize', fn ($value) => str_replace('_', ' ', Illuminate\Support\Str::snake((string) $value)));
}

if (!defined('covPay_COMPANY')) {
    define('covPay_COMPANY', 'covpay-company-1');
}

if (!function_exists('covPay_tables')) {
    function covPay_tables(): array
    {
        return [
            'companies'           => ['public_id', 'name', 'timezone', 'currency', 'owner_uuid', 'status'],
            'users'               => ['public_id', 'company_uuid', 'name', 'email', 'phone', 'timezone', 'type', 'status', 'avatar_uuid', 'last_login', 'username', 'password', 'slug', 'meta'],
            'company_users'       => ['company_uuid', 'user_uuid', 'status', 'external'],
            'drivers'             => ['public_id', 'internal_id', 'company_uuid', 'user_uuid', 'vehicle_uuid', 'vendor_uuid', 'status', 'online', 'driver_pay_plan_uuid', 'meta', 'location', 'slug'],
            'driver_pay_plans'    => ['public_id', 'company_uuid', 'name', 'description', 'is_default', 'pays_per_job', 'shows_pay', 'rule', 'updated_by_uuid'],
            'orders'              => ['public_id', 'internal_id', 'company_uuid', 'driver_assigned_uuid', 'payload_uuid', 'tracking_number_uuid', 'purchase_rate_uuid', 'transaction_uuid', 'order_config_uuid', 'status', 'adhoc', 'distance', 'meta', 'started_at', 'started', 'type'],
            'purchase_rates'      => ['public_id', 'company_uuid', 'service_quote_uuid', 'transaction_uuid', 'payload_uuid'],
            'service_quotes'      => ['public_id', 'company_uuid', 'amount', 'currency', 'payload_uuid', 'expired_at'],
            'transactions'        => ['public_id', 'company_uuid', 'amount', 'tax_amount', 'currency'],
            'payloads'            => ['public_id', 'company_uuid', 'pickup_uuid', 'dropoff_uuid', 'return_uuid', 'cod_amount', 'cod_currency', 'cod_payment_method', 'payment_method', 'meta'],
            'waypoints'           => ['public_id', 'company_uuid', 'payload_uuid', 'place_uuid', 'type', 'tracking_number_uuid', 'order'],
            'entities'            => ['public_id', 'internal_id', 'company_uuid', 'payload_uuid', 'tracking_number_uuid', 'name'],
            'tracking_numbers'    => ['public_id', 'company_uuid', 'tracking_number', 'owner_uuid', 'owner_type'],
            'tracking_statuses'   => ['public_id', 'company_uuid', 'tracking_number_uuid', 'code', 'status'],
            'places'              => ['public_id', 'company_uuid', 'name', 'street1', 'location'],
            'settings'            => ['key', 'value'],
            'driver_duty_periods' => ['public_id', 'company_uuid', 'driver_uuid', 'started_at', 'ended_at'],
            'cash_handovers'      => ['public_id', 'company_uuid', 'driver_uuid', 'received_by_uuid', 'received_by_name', 'method', 'status', 'currency', 'amount_expected', 'amount_counted', 'difference', 'orders', 'signature_file_uuid', 'note', 'depot_note', 'handed_at', 'confirmed_at', 'meta'],
            'files'               => ['public_id', 'company_uuid', 'uploader_uuid', 'subject_uuid', 'subject_type', 'name', 'original_filename', 'extension', 'content_type', 'path', 'bucket', 'folder', 'type', 'size', 'disk', 'slug', 'caption', 'meta'],
            'vehicles'            => ['public_id', 'internal_id', 'company_uuid', 'vendor_uuid', 'name', 'plate_number', 'status', 'odometer', 'odometer_unit', 'location', 'meta', 'slug', 'make', 'model', 'year'],
        ];
    }
}

if (!function_exists('covPay_boot')) {
    /**
     * A fresh database with the given tables (all of covPay_tables() when none are
     * named), plus extra tables as `name => [columns]`. Returns the connection.
     */
    function covPay_boot(array $extra = []): SQLiteConnection
    {
        $connection = new SQLiteConnection(new PDO('sqlite::memory:'));
        $resolver   = new ConnectionResolver(['default' => $connection, 'mysql' => $connection, 'sqlite' => $connection]);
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

        // Activity logging off (files and other core models log their writes), and
        // the API model cache off.
        config(['activitylog' => ['enabled' => false, 'default_auth_driver' => null, 'default_log_name' => 'default'], 'api.cache.enabled' => false]);
        app()->instance(Illuminate\Contracts\Config\Repository::class, app('config'));

        // What the model events reach: the response cache and core's cache() helper.
        app()->instance('responsecache', new class {
            public int $cleared = 0;

            public function clear(...$arguments)
            {
                $this->cleared++;

                return true;
            }

            public function __call($method, $arguments)
            {
                return null;
            }
        });
        Spatie\ResponseCache\Facades\ResponseCache::clearResolvedInstance('responsecache');
        if (!function_exists('Fleetbase\Models\cache')) {
            eval('namespace Fleetbase\Models; function cache($key = null, $default = null) { return \app("cache"); }');
        }

        // Model events on, so uuids and public ids are made and `saved` events dispatched.
        covPay_events(true);

        $schema = $connection->getSchemaBuilder();
        app()->instance('db.schema', $schema);
        Illuminate\Support\Facades\Schema::clearResolvedInstance('db.schema');

        foreach (array_merge(covPay_tables(), $extra) as $table => $columns) {
            $schema->create($table, function ($blueprint) use ($columns) {
                $blueprint->increments('id');
                $blueprint->string('uuid')->nullable();
                foreach ($columns as $column) {
                    if ($column === 'uuid') {
                        continue;
                    }
                    $blueprint->text($column)->nullable();
                }
                $blueprint->timestamp('created_at')->nullable();
                $blueprint->timestamp('updated_at')->nullable();
                $blueprint->timestamp('deleted_at')->nullable();
            });
        }

        // A fresh cache per test: hand-over codes and counts live there.
        $cache = new Illuminate\Cache\Repository(new Illuminate\Cache\ArrayStore());
        app()->instance('cache.store', $cache);
        app()->instance('cache', $cache);
        Illuminate\Support\Facades\Cache::clearResolvedInstance('cache');

        session(['company' => covPay_COMPANY, 'user' => null]);
        app()->instance('request', Request::create('/'));

        $connection->table('companies')->insert(['uuid' => covPay_COMPANY, 'public_id' => 'company_covpay', 'name' => 'Cov Pay Co', 'timezone' => 'UTC']);

        return $connection;
    }
}

if (!function_exists('covPay_events')) {
    /**
     * Turn model events on for this file's tests, or put back what was there
     * before (call it with false after each test, so other files see no change).
     */
    function covPay_events(bool $on): void
    {
        static $previous = false;
        static $saved    = false;

        if ($on) {
            if (!$saved) {
                $previous = EloquentModel::getEventDispatcher();
                $saved    = true;
            }
            EloquentModel::setEventDispatcher(new Illuminate\Events\Dispatcher(app()));
        } elseif ($saved) {
            $previous ? EloquentModel::setEventDispatcher($previous) : EloquentModel::unsetEventDispatcher();
            $saved = false;
        }
        EloquentModel::clearBootedModels();
    }
}

if (!function_exists('covPay_driver')) {
    /** A user and their driver profile in the test company; returns the driver uuid. */
    function covPay_driver(SQLiteConnection $db, string $key, array $driver = [], array $user = []): string
    {
        $db->table('users')->insert(array_merge([
            'uuid'         => 'user-' . $key,
            'public_id'    => 'user_' . $key,
            'company_uuid' => covPay_COMPANY,
            'name'         => 'Driver ' . ucfirst($key),
            'type'         => 'driver',
            'status'       => 'active',
        ], $user));
        $db->table('drivers')->insert(array_merge([
            'uuid'         => 'driver-' . $key,
            'public_id'    => 'driver_' . $key,
            'company_uuid' => covPay_COMPANY,
            'user_uuid'    => 'user-' . $key,
            'status'       => 'active',
        ], $driver));

        return 'driver-' . $key;
    }
}

if (!function_exists('covPay_json')) {
    function covPay_json($response): array
    {
        return json_decode($response->getContent(), true) ?? [];
    }
}

if (!function_exists('covPay_personRequest')) {
    /** A request signed (as far as DriverToken can tell) with a person's own token. */
    function covPay_personRequest(string $uri = '/', string $method = 'GET', array $input = [], bool $person = true): Request
    {
        $request = Request::create($uri, $method, $input);
        $request->attributes->set('fleetops.person_token', $person);
        app()->instance('request', $request);

        return $request;
    }
}
