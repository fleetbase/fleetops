<?php

/*
 * Shared harness for the sample data, page count and getting started tests in this
 * directory: the manifest harness's in-memory database (tables built from the models'
 * own columns), the organization, a logger that keeps what it was told, and a cache
 * that can be made to fail.
 *
 * Every declaration is guarded: the test runner loads each .php file under
 * server/tests, and the tests here load this file too.
 */

require_once __DIR__ . '/../Manifests/covManifestsHarness.php';
require_once __DIR__ . '/../DriverTime/CovDriverTimeHarness.php';

use Fleetbase\Models\Company;
use Fleetbase\Models\User;
use Illuminate\Http\Request;

// The foundation's event() helper, absent from this package's test bootstrap: the sample's
// broadcasts go through the bound dispatcher (the manifest harness fakes broadcasting).
if (!function_exists('Fleetbase\\FleetOps\\Support\\event')) {
    eval('namespace Fleetbase\\FleetOps\\Support; function event(...$arguments) { return app("events")->dispatch(...$arguments); }');
}

if (!class_exists('covSampleData_Db')) {
    /** A cache store that fails every read and write. */
    class covSampleData_BrokenStore extends Illuminate\Cache\ArrayStore
    {
        public function get($key)
        {
            throw new RuntimeException('cache is down');
        }

        public function put($key, $value, $seconds)
        {
            throw new RuntimeException('cache is down');
        }

        public function increment($key, $value = 1)
        {
            throw new RuntimeException('cache is down');
        }
    }

    /** A user whose roles a test sets, so no role tables are needed. */
    class covSampleData_User extends User
    {
        public array $testRoles = [];

        public function hasRole($roles, ?string $guard = null): bool
        {
            return in_array($roles, $this->testRoles, true);
        }
    }

    class covSampleData_Db
    {
        /** Exceptions handed to the bound exception handler. */
        public static array $reported = [];

        public static function boot(): Illuminate\Database\SQLiteConnection
        {
            $db     = covManifests_Db::boot();
            $schema = $db->getSchemaBuilder();

            foreach (['places' => ['type'], 'companies' => ['country'], 'drivers' => ['heading', 'speed', 'current_status'], 'vehicles' => ['type', 'heading', 'speed'], 'tracking_statuses' => ['location']] as $table => $columns) {
                foreach ($columns as $column) {
                    if (!$schema->hasColumn($table, $column)) {
                        $schema->table($table, fn ($blueprint) => $blueprint->text($column)->nullable());
                    }
                }
            }
            if (!$schema->hasTable('positions')) {
                $schema->create('positions', function ($table) {
                    $table->increments('id');
                    $table->string('uuid')->nullable();
                    $table->string('subject_uuid')->nullable();
                });
            }
            $schema->create('personal_access_tokens', function ($table) {
                $table->increments('id');
                $table->string('tokenable_type')->nullable();
                $table->integer('tokenable_id')->nullable();
                $table->timestamp('last_used_at')->nullable();
            });

            static::$reported = [];
            app()->instance(Illuminate\Contracts\Debug\ExceptionHandler::class, new class implements Illuminate\Contracts\Debug\ExceptionHandler {
                public function report(Throwable $e)
                {
                    covSampleData_Db::$reported[] = $e;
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

            static::fakeRoads([]);
            session(['company' => null, 'user' => null]);

            return $db;
        }

        /** The organization the sample is for. */
        public static function company(array $row = []): Company
        {
            covManifests_Db::insert('companies', array_merge(['uuid' => 'company-1', 'public_id' => 'company_one', 'name' => 'Acme Haulage', 'country' => 'SG', 'owner_uuid' => 'owner-1', 'created_at' => covManifests_Db::now()], $row));

            return Company::where('uuid', $row['uuid'] ?? 'company-1')->first();
        }

        /** A console user of the organization, its row id given back. */
        public static function user(string $uuid, array $row = []): int
        {
            covManifests_Db::insert('users', array_merge(['uuid' => $uuid, 'public_id' => 'user_' . $uuid, 'company_uuid' => 'company-1', 'name' => 'User ' . $uuid, 'type' => 'user', 'created_at' => covManifests_Db::now()], $row));

            return (int) covManifests_Db::$connection->table('users')->where('uuid', $uuid)->value('id');
        }

        /** Answers road route lookups with these responses, in order (an empty list answers nothing). */
        public static function fakeRoads(array $responses): Illuminate\Http\Client\Factory
        {
            $factory = new Illuminate\Http\Client\Factory();
            $factory->fake(['*' => $responses ? $factory->sequence($responses) : $factory->response(['code' => 'NoRoute', 'routes' => []])]);
            app()->instance(Illuminate\Http\Client\Factory::class, $factory);
            Illuminate\Support\Facades\Http::clearResolvedInstance(Illuminate\Http\Client\Factory::class);

            return $factory;
        }

        public static function breakCache(): void
        {
            Illuminate\Support\Facades\Cache::swap(new Illuminate\Cache\Repository(new covSampleData_BrokenStore()));
        }

        /** A request signed in as this user. */
        public static function request(?User $user, array $input = [], string $method = 'GET'): Request
        {
            $request = Request::create('/int/v1/fleet-ops/sample-data', $method, $input);
            $request->setUserResolver(fn () => $user);
            app()->instance('request', $request);

            return $request;
        }

        public static function warnings(): array
        {
            return covManifests_Db::$log->messages('warning');
        }

        /** [status, body] of a JSON response. */
        public static function out($response): array
        {
            return [$response->getStatusCode(), json_decode($response->getContent(), true)];
        }
    }
}

if (!function_exists('covSampleData_polyline')) {
    /** The encoded polyline of [lat, lng] points, in the lng-first order Polyline::decode() reads. */
    function covSampleData_polyline(array $points): string
    {
        $encoded = '';
        $last    = [0, 0];
        foreach ($points as $point) {
            $point = [$point[1], $point[0]];
            foreach ([0, 1] as $i) {
                $value    = (int) round($point[$i] * 1e5);
                $delta    = $value - $last[$i];
                $last[$i] = $value;
                $delta    = $delta < 0 ? ~($delta << 1) : ($delta << 1);
                while ($delta >= 0x20) {
                    $encoded .= chr((0x20 | ($delta & 0x1F)) + 63);
                    $delta >>= 5;
                }
                $encoded .= chr($delta + 63);
            }
        }

        return $encoded;
    }
}
