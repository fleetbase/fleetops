<?php

// Auth::getUserFromSession() asks auth() for the signed-in user; the harness has no guard.
if (!function_exists('Fleetbase\Support\auth')) {
    eval('namespace Fleetbase\Support; function auth() { return new class { public function user() { return $GLOBALS["fleetopsLiveCacheUser"] ?? null; } public function id() { return null; } }; }');
}

// A cache outage is reported, never thrown.
if (!function_exists('Fleetbase\FleetOps\Support\report')) {
    eval('namespace Fleetbase\FleetOps\Support; function report($exception) { $GLOBALS["fleetopsLiveCacheReported"][] = $exception; }');
}

use Fleetbase\FleetOps\Support\LiveCacheService;
use Fleetbase\Models\User;
use Fleetbase\Support\PermissionIndex;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\Eloquent\Model as EloquentModel;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Support\Facades\Cache;

/*
 * Live endpoint answers are kept per company, database connection (live or
 * sandbox) and endpoint version. A write retires them by advancing the version
 * of the written record's company; nothing is flushed. An answer narrowed by the
 * user's authorization directives is never cached, since the key knows the
 * company and not the user.
 */

/** A user whose roles and policies the directives below are assigned to. */
class FleetOpsLiveCacheUser extends User
{
    public function hasRole($roles, ?string $guard = null): bool
    {
        return true;
    }
}

/** The permissions and directives tables the directive check reads. */
function fleetopsLiveCacheDatabase(): SQLiteConnection
{
    $connection = new SQLiteConnection(new PDO('sqlite::memory:'));
    $resolver   = new ConnectionResolver(['mysql' => $connection, 'default' => $connection]);
    $resolver->setDefaultConnection('mysql');
    EloquentModel::setConnectionResolver($resolver);

    $schema = $connection->getSchemaBuilder();
    $schema->create('permissions', function ($table) {
        $table->string('id');
        $table->string('name');
        $table->string('guard_name')->nullable();
        $table->timestamps();
    });
    $schema->create('roles', function ($table) {
        $table->string('id');
        $table->string('name');
        $table->string('guard_name')->nullable();
        $table->string('company_uuid')->nullable();
        $table->timestamps();
        $table->timestamp('deleted_at')->nullable();
    });
    $schema->create('directives', function ($table) {
        $table->increments('id');
        foreach (['uuid', 'company_uuid', 'permission_uuid', 'subject_type', 'subject_uuid', 'key', 'rules'] as $column) {
            $table->string($column)->nullable();
        }
        $table->timestamps();
        $table->timestamp('deleted_at')->nullable();
    });

    $connection->table('permissions')->insert([
        ['id' => 'permission-list-driver', 'name' => 'fleet-ops list driver', 'guard_name' => 'sanctum'],
        ['id' => 'permission-list-order', 'name' => 'fleet-ops list order', 'guard_name' => 'sanctum'],
    ]);

    return $connection;
}

function fleetopsLiveCacheSignIn(): void
{
    $user = new FleetOpsLiveCacheUser();
    $user->setRawAttributes(['uuid' => 'user-1', 'company_uuid' => 'company-1'], true);
    $GLOBALS['fleetopsLiveCacheUser'] = $user;
}

beforeEach(function () {
    Cache::swap(new Repository(new ArrayStore()));
    PermissionIndex::flush();
    fleetopsLiveCacheDatabase();
    fleetopsLiveCacheSignIn();
    $GLOBALS['fleetopsLiveCacheReported'] = [];
    session(['company' => 'company-1']);
    // spatie's permission and role models read the default guard when built
    config(['fleetbase.connection.db' => 'mysql', 'auth.defaults.guard' => 'sanctum', 'auth.guards.sanctum' => ['driver' => 'sanctum']]);
});

afterEach(function () {
    unset($GLOBALS['fleetopsLiveCacheUser']);
    config(['fleetbase.connection.db' => null]);
});

test('keys carry the company, the database connection and the endpoint version', function () {
    $params = ['active' => true, 'bounds' => [1, 2, 3, 4]];
    $hash   = md5(json_encode($params));

    $live = LiveCacheService::getCacheKey('orders', $params);
    LiveCacheService::incrementVersion('orders');
    $bumped  = LiveCacheService::getCacheKey('orders', $params);
    $another = LiveCacheService::getCacheKey('orders', $params, 'company-2');

    config(['fleetbase.connection.db' => 'sandbox']);
    $sandbox = LiveCacheService::getCacheKey('orders', $params);

    config(['fleetbase.connection.db' => null, 'database.default' => null]);
    $fallback = LiveCacheService::connectionName();

    expect($live)->toBe('live:company-1:mysql:orders:v0:' . $hash)
        ->and($bumped)->toBe('live:company-1:mysql:orders:v1:' . $hash)
        ->and($another)->toBe('live:company-2:mysql:orders:v0:' . $hash)
        // Live and sandbox answers never share a key
        ->and($sandbox)->toBe('live:company-1:sandbox:orders:v1:' . $hash)
        ->and($fallback)->toBe('default')
        ->and(LiveCacheService::getVersion('orders'))->toBe(1)
        ->and(LiveCacheService::getVersion('orders', 'company-2'))->toBe(0);
});

test('a write retires the written record company entries only, by version', function () {
    $calls   = 0;
    $compute = function () use (&$calls) {
        $calls++;

        return ['answer' => $calls];
    };

    $first  = LiveCacheService::remember('drivers', ['limit' => 25], $compute, 45);
    $cached = LiveCacheService::remember('drivers', ['limit' => 25], $compute, 45);

    // Another company's write leaves this company's entry in place
    LiveCacheService::invalidate('drivers', 'company-2');
    $stillCached = LiveCacheService::remember('drivers', ['limit' => 25], $compute);

    // A queue worker's write has no session company: it names the record's
    session(['company' => null]);
    LiveCacheService::invalidateMultiple(['drivers', 'operations-monitor'], 'company-1');
    // Without any company there is nothing to retire
    LiveCacheService::invalidate();
    session(['company' => 'company-1']);

    $fresh = LiveCacheService::remember('drivers', ['limit' => 25], $compute);

    expect($first)->toBe(['answer' => 1])
        ->and($cached)->toBe(['answer' => 1])
        ->and($stillCached)->toBe(['answer' => 1])
        ->and($fresh)->toBe(['answer' => 2])
        ->and(LiveCacheService::getVersion('drivers'))->toBe(1)
        ->and(LiveCacheService::getVersion('operations-monitor'))->toBe(1)
        ->and(LiveCacheService::getVersion('drivers', 'company-2'))->toBe(1);
});

test('invalidating without an endpoint retires every live endpoint of the company', function () {
    LiveCacheService::invalidate();

    expect(array_map(fn ($endpoint) => LiveCacheService::getVersion($endpoint), LiveCacheService::ENDPOINTS))
        ->toBe(array_fill(0, count(LiveCacheService::ENDPOINTS), 1));
});

test('a cache outage never fails the write', function () {
    Cache::swap(new class {
        public function increment($key, $value = 1)
        {
            throw new RuntimeException('cache is down');
        }
    });

    LiveCacheService::invalidate('orders', 'company-1');

    expect($GLOBALS['fleetopsLiveCacheReported'])->toHaveCount(1)
        ->and($GLOBALS['fleetopsLiveCacheReported'][0]->getMessage())->toBe('cache is down');
});

/** A role subject loads through spatie's models, which need their registrar and tables. */
function fleetopsLiveCacheRoles(SQLiteConnection $connection): void
{
    config()->set('cache.default', 'array');
    config()->set('cache.stores.array', ['driver' => 'array']);
    config()->set('permission.cache.expiration_time', 60);
    config()->set('permission.cache.key', 'spatie.permission.cache');
    config()->set('permission.cache.store', 'default');
    config()->set('permission.models.permission', Fleetbase\Models\Permission::class);
    config()->set('permission.models.role', Fleetbase\Models\Role::class);
    config()->set('permission.table_names', ['roles' => 'roles', 'permissions' => 'permissions', 'model_has_permissions' => 'model_has_permissions', 'model_has_roles' => 'model_has_roles', 'role_has_permissions' => 'role_has_permissions']);
    config()->set('permission.column_names', ['role_pivot_key' => null, 'permission_pivot_key' => null, 'model_morph_key' => 'model_uuid', 'team_foreign_key' => 'team_id']);
    config()->set('permission.teams', false);
    config()->set('permission.events_enabled', false);
    $cacheManager = new Illuminate\Cache\CacheManager(app());
    app()->instance(Illuminate\Cache\CacheManager::class, $cacheManager);
    app()->instance(Spatie\Permission\PermissionRegistrar::class, new Spatie\Permission\PermissionRegistrar($cacheManager));

    $connection->getSchemaBuilder()->create('model_has_permissions', function ($table) {
        $table->string('permission_id');
        $table->string('model_type');
        $table->string('model_uuid');
    });
}

test('an answer narrowed by the user directives is computed every time and never cached', function () {
    $connection = EloquentModel::getConnectionResolver()->connection();
    fleetopsLiveCacheRoles($connection);
    $connection->table('roles')->insert(['id' => 'role-own-jobs', 'name' => 'Driver', 'guard_name' => 'sanctum']);
    $connection->table('directives')->insert([
        'uuid'            => 'directive-1',
        'permission_uuid' => 'permission-list-driver',
        'subject_type'    => Fleetbase\Models\Role::class,
        'subject_uuid'    => 'role-own-jobs',
        'rules'           => '[]',
    ]);

    $calls   = 0;
    $compute = function () use (&$calls) {
        return ['answer' => ++$calls];
    };

    $narrowed      = LiveCacheService::remember('drivers', [], $compute, null, ['fleet-ops list driver']);
    $narrowedAgain = LiveCacheService::remember('drivers', [], $compute, null, ['fleet-ops list driver']);
    // A permission without directives for the user is cached as usual
    $shared       = LiveCacheService::remember('orders', [], $compute, null, ['fleet-ops list order']);
    $sharedCached = LiveCacheService::remember('orders', [], $compute, null, ['fleet-ops list order']);

    expect($narrowed)->toBe(['answer' => 1])
        ->and($narrowedAgain)->toBe(['answer' => 2])
        ->and(Cache::has(LiveCacheService::getCacheKey('drivers', [])))->toBeFalse()
        ->and($shared)->toBe(['answer' => 3])
        ->and($sharedCached)->toBe(['answer' => 3]);
});
