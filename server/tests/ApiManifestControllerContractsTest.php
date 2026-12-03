<?php

/*
 * Locally `illuminate/foundation` is not installed, so the controller's base
 * class cannot load. CI installs it and these guards do nothing there; here
 * they let the controller's own logic be exercised, which is what the file is
 * about. Same approach the driver contracts test already takes for
 * Illuminate\Foundation\Auth\User.
 */
if (!trait_exists('Illuminate\Foundation\Auth\Access\AuthorizesRequests')) {
    eval('namespace Illuminate\Foundation\Auth\Access; trait AuthorizesRequests {}');
}
if (!trait_exists('Illuminate\Foundation\Bus\DispatchesJobs')) {
    eval('namespace Illuminate\Foundation\Bus; trait DispatchesJobs {}');
}
if (!trait_exists('Illuminate\Foundation\Validation\ValidatesRequests')) {
    eval('namespace Illuminate\Foundation\Validation; trait ValidatesRequests {}');
}

/* Model connection resolution reaches for these; absent locally. */
if (!function_exists('Fleetbase\Traits\app')) {
    eval('namespace Fleetbase\\Traits; function app($abstract = null) { return new class { public function hasDebugModeEnabled() { return false; } public function environment() { return "testing"; } }; }');
}

if (!function_exists('Fleetbase\Traits\config')) {
    eval('namespace Fleetbase\\Traits; function config($key = null, $default = null) { return $key === "api.cache.enabled" ? false : $default; }');
}

if (!function_exists('Fleetbase\Models\config')) {
    eval('namespace Fleetbase\\Models; function config($key = null, $default = null) { return $default; }');
}

if (!function_exists('Fleetbase\FleetOps\Models\config')) {
    eval('namespace Fleetbase\\FleetOps\\Models; function config($key = null, $default = null) { return $default; }');
}

/**
 * `response()` is a foundation helper, absent locally for the same reason. The
 * stub answers the two shapes this controller uses — `apiError()` and `json()`
 * — so a refusal can be asserted on its status code.
 */
if (!class_exists('FleetOpsTestResponse')) {
    class FleetOpsTestResponse
    {
        public function __construct(public mixed $payload = null, public int $status = 200)
        {
        }

        public function getStatusCode(): int
        {
            return $this->status;
        }

        public function getData(): mixed
        {
            return $this->payload;
        }
    }

    class FleetOpsTestResponseFactory
    {
        public function apiError(string $message, int $status = 400): FleetOpsTestResponse
        {
            return new FleetOpsTestResponse(['error' => $message], $status);
        }

        public function json(mixed $payload = null, int $status = 200): FleetOpsTestResponse
        {
            return new FleetOpsTestResponse($payload, $status);
        }
    }
}

if (!function_exists('Fleetbase\FleetOps\Http\Controllers\Api\v1\response')) {
    eval('namespace Fleetbase\\FleetOps\\Http\\Controllers\\Api\\v1; function response() { return new \\FleetOpsTestResponseFactory(); }');
}

use Fleetbase\FleetOps\Http\Controllers\Api\v1\ManifestController;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Manifest;
use Fleetbase\FleetOps\Models\ManifestStop;
use Fleetbase\FleetOps\Support\Manifests\ManifestSequencer;
use Fleetbase\FleetOps\Support\Manifests\ManifestStopSync;
use Fleetbase\LaravelMysqlSpatial\Types\Point;
use Illuminate\Http\Request;

/** A stop that records what was done to it instead of touching a database. */
class FleetOpsManifestStopFake extends ManifestStop
{
    public array $marks          = [];
    public array $updates        = [];
    public ?object $placeForTest = null;

    public function markArrived(): ManifestStop
    {
        $this->marks[] = 'arrived';

        return $this;
    }

    public function markCompleted(): ManifestStop
    {
        $this->marks[] = 'completed';

        return $this;
    }

    public function markSkipped(): ManifestStop
    {
        $this->marks[] = 'skipped';

        return $this;
    }

    public function update(array $attributes = [], array $options = []): bool
    {
        $this->updates[] = $attributes;
        foreach ($attributes as $key => $value) {
            $this->attributes[$key] = $value;
        }

        return true;
    }

    public function load($relations): self
    {
        return $this;
    }

    /** `attributes` is protected, so tests read the sequence through here. */
    public function currentSequence(): ?int
    {
        return $this->attributes['sequence'] ?? null;
    }

    public function getAttribute($key)
    {
        if ($key === 'place') {
            return $this->placeForTest;
        }

        return parent::getAttribute($key);
    }

    public function relationLoaded($key): bool
    {
        return false;
    }
}

/** A manifest whose stops and appended counts are supplied, not queried. */
class FleetOpsManifestFakeRecord extends Manifest
{
    public $stopsForTest;

    public function getCompletedStopsAttribute(): int
    {
        return 0;
    }

    public function getPendingStopsAttribute(): int
    {
        return 0;
    }

    public function getDriverNameAttribute(): ?string
    {
        return null;
    }

    public function getVehicleNameAttribute(): ?string
    {
        return null;
    }

    public function load($relations): self
    {
        return $this;
    }

    public function getAttribute($key)
    {
        if ($key === 'stops') {
            return $this->stopsForTest;
        }

        return parent::getAttribute($key);
    }

    public function relationLoaded($key): bool
    {
        return false;
    }
}

/** Replaces every database and routing seam with something inspectable. */
class FleetOpsManifestControllerProbe extends ManifestController
{
    public static ?Driver $driver          = null;
    public static ?Manifest $manifest      = null;
    public static ?ManifestStop $stop      = null;

    protected static function findDriverRecord(string $id): ?Driver
    {
        return static::$driver;
    }

    protected static function findManifest(string $id): ?Manifest
    {
        return static::$manifest;
    }

    protected static function findStop(string $id): ?ManifestStop
    {
        return static::$stop;
    }

    protected static function manifestsFor(Driver $driver)
    {
        return static::$query;
    }

    public static ?FleetOpsManifestQueryFake $query = null;
}

/**
 * A stop's status goes through ManifestStopSync, which holds an order's waypoint
 * to the order's flow. That is its own unit; here it answers with the model
 * transition, or with the refusal a test supplies.
 */
class FleetOpsManifestStopSyncFake extends ManifestStopSync
{
    public array $applied   = [];
    public ?array $refusal  = null;

    public function __construct()
    {
    }

    public function applyStopStatus(ManifestStop $stop, string $status, ?string $source = null): array
    {
        $this->applied[] = $status;
        if ($this->refusal) {
            return [$stop, $this->refusal];
        }

        match ($status) {
            'arrived'   => $stop->markArrived(),
            'completed' => $stop->markCompleted(),
            'skipped'   => $stop->markSkipped(),
        };

        return [$stop, null];
    }
}

/**
 * The driver's optimise hands the route to ManifestSequencer (VROOM or the
 * built-in solver on a road matrix). This records what it was asked and what
 * was applied, and answers with the plan a test supplies.
 */
class FleetOpsManifestSequencerFake extends ManifestSequencer
{
    public array $plans      = [];
    public array $applied    = [];
    public ?array $plan      = null;
    public bool $planThrows  = false;

    public function __construct()
    {
    }

    public function plan(Manifest $manifest, array $options = []): array
    {
        $this->plans[] = $options;
        if ($this->planThrows) {
            throw new RuntimeException('routing service down');
        }

        return $this->plan ?? ['unchanged' => true, 'stop_ids' => [], 'proposal_token' => null];
    }

    public function validate(Manifest $manifest, array $stopIds, array $options = []): array
    {
        return [$stopIds, null];
    }

    public function proposal(?string $token, Manifest $manifest): ?array
    {
        return null;
    }

    public function apply(Manifest $manifest, array $ordered, string $by, string $source, ?Point $from = null, array $meta = [], ?array $proposal = null): Manifest
    {
        $this->applied[] = ['ordered' => $ordered, 'source' => $source];

        return $manifest;
    }
}

/** Records the filters applied, and answers with whatever the test supplied. */
class FleetOpsManifestQueryFake
{
    public array $calls = [];

    public function __construct(private array $results = [])
    {
    }

    public function whereIn(string $column, $values): self
    {
        $this->calls[] = ['whereIn', $column, $values];

        return $this;
    }

    public function whereDate(string $column, $value): self
    {
        $this->calls[] = ['whereDate', $column, $value];

        return $this;
    }

    public function limit(int $limit): self
    {
        $this->calls[] = ['limit', $limit];

        return $this;
    }

    public function get(): Illuminate\Support\Collection
    {
        return collect($this->results);
    }
}

/**
 * A stand-in for a Place. The coordinate lives on `location`, as a Point does
 * on the real model — the controller reads `place.location`, and a fixture that
 * exposed getLat()/getLng() at the top level silently produced null coordinates
 * and an unmeasured route.
 */
function fleetopsManifestPlace(float $lat, float $lon): object
{
    $point = new class($lat, $lon) {
        public function __construct(private float $lat, private float $lon)
        {
        }

        public function getLat(): float
        {
            return $this->lat;
        }

        public function getLng(): float
        {
            return $this->lon;
        }
    };

    return new class($point) {
        public function __construct(public object $location)
        {
        }
    };
}

function fleetopsManifestStop(string $publicId, string $status, int $sequence, ?object $place = null): FleetOpsManifestStopFake
{
    $stop = new FleetOpsManifestStopFake();
    $stop->setRawAttributes([
        'uuid'      => $publicId . '-uuid',
        'public_id' => $publicId,
        'status'    => $status,
        'sequence'  => $sequence,
    ], true);
    $stop->placeForTest = $place;

    return $stop;
}

beforeEach(function () {
    FleetOpsManifestControllerProbe::$driver        = null;
    FleetOpsManifestControllerProbe::$manifest      = null;
    FleetOpsManifestControllerProbe::$stop          = null;
    FleetOpsManifestControllerProbe::$query         = null;

    app()->instance(ManifestStopSync::class, new FleetOpsManifestStopSyncFake());
    app()->instance(ManifestSequencer::class, new FleetOpsManifestSequencerFake());
});

test('manifest controller reports a missing driver', function () {
    $controller = new FleetOpsManifestControllerProbe();
    $response   = $controller->forDriver(new Request(), 'driver_missing');

    expect($response->getStatusCode())->toBe(404);
});

test('manifest controller reports a missing manifest stop', function () {
    $controller = new FleetOpsManifestControllerProbe();
    $response   = $controller->updateStop(new Request(), 'stop_missing');

    expect($response->getStatusCode())->toBe(404);
});

test('manifest controller refuses a status it does not recognise, and changes nothing', function () {
    $stop                                  = fleetopsManifestStop('stop_a', 'pending', 1);
    FleetOpsManifestControllerProbe::$stop = $stop;
    $controller                            = new FleetOpsManifestControllerProbe();

    $response = $controller->updateStop(new Request(['status' => 'teleported']), 'stop_a');

    expect($response->getStatusCode())->toBe(422)
        ->and($stop->marks)->toBeEmpty();
});

test('manifest controller routes each status through the model transition', function (string $status, string $expected) {
    $stop                                  = fleetopsManifestStop('stop_a', 'pending', 1);
    FleetOpsManifestControllerProbe::$stop = $stop;
    $controller                            = new FleetOpsManifestControllerProbe();

    $controller->updateStop(new Request(['status' => $status]), 'stop_a');

    expect(app(ManifestStopSync::class)->applied)->toBe([$status])
        ->and($stop->marks)->toBe([$expected]);
})->with([
    'arrived'   => ['arrived', 'arrived'],
    'completed' => ['completed', 'completed'],
    'skipped'   => ['skipped', 'skipped'],
]);

test('manifest controller answers 409 with the order flow\'s refusal, and stores nothing', function () {
    /*
     * Completing an order's waypoint runs the order's next step; when that step
     * needs proof or the order is not dispatched yet, the stop stays as it was.
     */
    $stop                                  = fleetopsManifestStop('stop_a', 'pending', 1);
    FleetOpsManifestControllerProbe::$stop = $stop;
    $sync                                  = app(ManifestStopSync::class);
    $sync->refusal                         = ['error' => 'Order has not been dispatched yet.', 'code' => 'order_not_dispatched'];

    $response = (new FleetOpsManifestControllerProbe())->updateStop(new Request(['status' => 'completed', 'meta' => ['note' => 'left at door']]), 'stop_a');

    expect($response->getStatusCode())->toBe(409)
        ->and($response->getData()['code'])->toBe('order_not_dispatched')
        ->and($stop->marks)->toBeEmpty()
        ->and($stop->updates)->toBeEmpty();
});

test('manifest controller stores meta when it is sent, and leaves the stop alone when it is not', function () {
    $stop                                  = fleetopsManifestStop('stop_a', 'pending', 1);
    FleetOpsManifestControllerProbe::$stop = $stop;
    $controller                            = new FleetOpsManifestControllerProbe();

    $controller->updateStop(new Request(['meta' => ['note' => 'gate code 4821']]), 'stop_a');
    expect($stop->updates)->toContain(['meta' => ['note' => 'gate code 4821']]);

    $stop->updates = [];
    $controller->updateStop(new Request(), 'stop_a');
    expect($stop->updates)->toBeEmpty();
});

test('manifest controller lists a driver\'s manifests, newest first, capped', function () {
    $manifest = new FleetOpsManifestFakeRecord();
    $manifest->setRawAttributes(['uuid' => 'm-uuid', 'public_id' => 'manifest_a', 'status' => 'pending'], true);

    FleetOpsManifestControllerProbe::$driver = new Driver();
    FleetOpsManifestControllerProbe::$query  = new FleetOpsManifestQueryFake([$manifest]);

    $controller = new FleetOpsManifestControllerProbe();
    $controller->forDriver(new Request(), 'driver_a');

    // Default cap rather than a driver's whole history.
    expect(collect(FleetOpsManifestControllerProbe::$query->calls)->firstWhere(0, 'limit'))->toBe(['limit', 30]);
});

test('manifest controller applies the status and date filters only when asked', function () {
    FleetOpsManifestControllerProbe::$driver = new Driver();
    FleetOpsManifestControllerProbe::$query  = new FleetOpsManifestQueryFake([]);
    $controller                              = new FleetOpsManifestControllerProbe();

    $controller->forDriver(new Request(), 'driver_a');
    expect(collect(FleetOpsManifestControllerProbe::$query->calls)->where(0, 'whereIn'))->toBeEmpty();
    expect(collect(FleetOpsManifestControllerProbe::$query->calls)->where(0, 'whereDate'))->toBeEmpty();

    FleetOpsManifestControllerProbe::$query = new FleetOpsManifestQueryFake([]);
    $controller->forDriver(new Request(['status' => 'pending,in_progress', 'on' => '2026-08-23', 'limit' => 5]), 'driver_a');

    $calls = collect(FleetOpsManifestControllerProbe::$query->calls);
    expect($calls->firstWhere(0, 'whereIn')[2])->toBe(['pending', 'in_progress'])
        ->and($calls->firstWhere(0, 'whereDate')[2])->toBe('2026-08-23')
        ->and($calls->firstWhere(0, 'limit'))->toBe(['limit', 5]);
});

test('manifest controller returns the route when the manifest exists', function () {
    $manifest = new FleetOpsManifestFakeRecord();
    $manifest->setRawAttributes(['uuid' => 'm-uuid', 'public_id' => 'manifest_a', 'status' => 'in_progress'], true);
    FleetOpsManifestControllerProbe::$manifest = $manifest;

    $controller = new FleetOpsManifestControllerProbe();
    $resource   = $controller->show('manifest_a');

    expect($resource->resource)->toBe($manifest);
});

function fleetopsManifestForOptimise(): FleetOpsManifestFakeRecord
{
    $manifest = new FleetOpsManifestFakeRecord();
    $manifest->setRawAttributes(['uuid' => 'm-uuid', 'public_id' => 'manifest_a', 'company_uuid' => 'company-a'], true);
    $manifest->stopsForTest                    = collect();
    FleetOpsManifestControllerProbe::$manifest = $manifest;

    return $manifest;
}

test('manifest controller hands the route to the sequencer from where the driver is, and applies its order', function () {
    fleetopsManifestForOptimise();
    $sequencer       = app(ManifestSequencer::class);
    $sequencer->plan = ['unchanged' => false, 'stop_ids' => ['stop_near', 'stop_mid', 'stop_far'], 'proposal_token' => 'token-1'];

    (new FleetOpsManifestControllerProbe())->optimize(new Request([
        'latitude'  => 1.30,
        'longitude' => 103.80,
        'objective' => 'distance',
        'keep_next' => true,
    ]), 'manifest_a');

    $options = $sequencer->plans[0];
    expect($options['from'])->toBeInstanceOf(Point::class)
        ->and([$options['from']->getLat(), $options['from']->getLng()])->toBe([1.30, 103.80])
        ->and($options['objective'])->toBe('distance')
        ->and($options['scope'])->toBe('all')
        ->and($options['keep_next'])->toBeTrue()
        ->and($options['include_matrix'])->toBeFalse()
        ->and($sequencer->applied)->toBe([['ordered' => ['stop_near', 'stop_mid', 'stop_far'], 'source' => ManifestSequencer::SOURCE_OPTIMISE]]);
});

test('manifest controller optimises for time from no position when the request names neither', function () {
    fleetopsManifestForOptimise();
    $sequencer = app(ManifestSequencer::class);

    (new FleetOpsManifestControllerProbe())->optimize(new Request(['objective' => 'shortest-please']), 'manifest_a');

    expect($sequencer->plans[0]['from'])->toBeNull()
        ->and($sequencer->plans[0]['objective'])->toBe('time')
        // An unchanged plan has nothing to apply.
        ->and($sequencer->applied)->toBeEmpty();
});

test('manifest controller previews a dry run without writing the route', function () {
    fleetopsManifestForOptimise();
    $sequencer       = app(ManifestSequencer::class);
    $sequencer->plan = ['unchanged' => false, 'stop_ids' => ['stop_b', 'stop_a'], 'proposal_token' => 'token-1', 'engine' => 'builtin'];

    $response = (new FleetOpsManifestControllerProbe())->optimize(new Request(['dry_run' => 1]), 'manifest_a');

    expect($response->getStatusCode())->toBe(200)
        ->and($response->getData())->toBe(['unchanged' => false, 'proposal_token' => 'token-1', 'engine' => 'builtin'])
        ->and($sequencer->plans[0]['include_matrix'])->toBeTrue()
        ->and($sequencer->applied)->toBeEmpty();
});

test('manifest controller refuses a scope it cannot honour before asking the sequencer', function (array $input) {
    fleetopsManifestForOptimise();

    $response = (new FleetOpsManifestControllerProbe())->optimize(new Request($input), 'manifest_a');

    expect($response->getStatusCode())->toBe(422)
        ->and(app(ManifestSequencer::class)->plans)->toBeEmpty();
})->with([
    'unknown scope'      => [['scope' => 'everything']],
    'from without stop'  => [['scope' => 'from']],
    'next without count' => [['scope' => 'next', 'count' => 0]],
]);

test('manifest controller answers 503 when the route cannot be optimised, and leaves it alone', function () {
    fleetopsManifestForOptimise();
    $sequencer             = app(ManifestSequencer::class);
    $sequencer->planThrows = true;

    $response = (new FleetOpsManifestControllerProbe())->optimize(new Request(), 'manifest_a');

    expect($response->getStatusCode())->toBe(503)
        ->and($sequencer->applied)->toBeEmpty();
});

test('manifest controller reports a missing manifest on both read and optimise', function () {
    $controller = new FleetOpsManifestControllerProbe();

    expect($controller->show('nope')->getStatusCode())->toBe(404)
        ->and($controller->optimize(new Request(), 'nope')->getStatusCode())->toBe(404);
});

/**
 * Reaches the real lookups, which the probe above replaces.
 *
 * They are one-line delegations to Eloquent, and the property worth asserting
 * is that they *go to the database* — a lookup that swallowed a connection
 * failure and returned null would make a broken database indistinguishable
 * from a missing record, and the endpoint would answer 404 for both.
 */
class FleetOpsManifestRealLookupProbe extends ManifestController
{
    public static function callFindManifest(string $id)
    {
        return parent::findManifest($id);
    }

    public static function callFindStop(string $id)
    {
        return parent::findStop($id);
    }

    public static function callFindDriverRecord(string $id)
    {
        return parent::findDriverRecord($id);
    }

    public static function callManifestsFor(Driver $driver)
    {
        return parent::manifestsFor($driver);
    }
}

/**
 * An in-memory database holding two companies' manifests, stops and drivers,
 * so the lookups are asserted against real queries rather than a stub.
 */
function fleetopsManifestTenantDatabase(): Illuminate\Database\SQLiteConnection
{
    $connection = new Illuminate\Database\SQLiteConnection(new PDO('sqlite::memory:'), ':memory:', '', ['driver' => 'sqlite']);
    $resolver   = new Illuminate\Database\ConnectionResolver(['default' => $connection, 'mysql' => $connection]);
    $resolver->setDefaultConnection('mysql');
    Illuminate\Database\Eloquent\Model::setConnectionResolver($resolver);

    $schema = $connection->getSchemaBuilder();
    $tables = [
        'manifests'      => ['uuid', 'public_id', 'company_uuid', 'driver_uuid', 'vehicle_uuid', 'status', 'scheduled_date', 'published_at'],
        'manifest_stops' => ['uuid', 'public_id', 'manifest_uuid', 'status', 'sequence'],
        'drivers'        => ['uuid', 'public_id', 'company_uuid', 'user_uuid'],
        'users'          => ['uuid', 'public_id', 'company_uuid', 'name'],
    ];
    foreach ($tables as $table => $columns) {
        $schema->create($table, function ($blueprint) use ($columns) {
            $blueprint->increments('id');
            foreach ($columns as $column) {
                $blueprint->string($column)->nullable();
            }
            $blueprint->timestamps();
            $blueprint->timestamp('deleted_at')->nullable();
        });
    }

    foreach (['a', 'b'] as $tenant) {
        $connection->table('users')->insert(['uuid' => "user-{$tenant}", 'company_uuid' => "company-{$tenant}", 'name' => "Driver {$tenant}"]);
        $connection->table('drivers')->insert(['uuid' => "driver-{$tenant}-uuid", 'public_id' => "driver_{$tenant}", 'company_uuid' => "company-{$tenant}", 'user_uuid' => "user-{$tenant}"]);
        $connection->table('manifests')->insert(['uuid' => "manifest-{$tenant}-uuid", 'public_id' => "manifest_{$tenant}", 'company_uuid' => "company-{$tenant}", 'driver_uuid' => "driver-{$tenant}-uuid", 'status' => 'published', 'published_at' => '2026-11-27 06:00:00']);
        $connection->table('manifest_stops')->insert(['uuid' => "stop-{$tenant}-uuid", 'public_id' => "stop_{$tenant}", 'manifest_uuid' => "manifest-{$tenant}-uuid", 'status' => 'pending', 'sequence' => '1']);
    }

    return $connection;
}

test('manifest controller lookups resolve the caller\'s own records by public id or uuid', function () {
    fleetopsManifestTenantDatabase();
    session(['company' => 'company-a']);

    $driver = FleetOpsManifestRealLookupProbe::callFindDriverRecord('driver_a');

    expect(FleetOpsManifestRealLookupProbe::callFindManifest('manifest_a')?->uuid)->toBe('manifest-a-uuid')
        ->and(FleetOpsManifestRealLookupProbe::callFindManifest('manifest-a-uuid')?->public_id)->toBe('manifest_a')
        ->and(FleetOpsManifestRealLookupProbe::callFindStop('stop_a')?->uuid)->toBe('stop-a-uuid')
        ->and(FleetOpsManifestRealLookupProbe::callFindStop('stop-a-uuid')?->public_id)->toBe('stop_a')
        ->and($driver?->uuid)->toBe('driver-a-uuid')
        ->and(FleetOpsManifestRealLookupProbe::callFindDriverRecord('driver-a-uuid')?->public_id)->toBe('driver_a')
        ->and(FleetOpsManifestRealLookupProbe::callManifestsFor($driver)->pluck('uuid')->all())->toBe(['manifest-a-uuid']);
});

test('manifest controller lookups never resolve another organization\'s records', function () {
    /*
     * GHSA-m8m5-5qhf-94rv: every lookup used to be a bare `public_id OR uuid`
     * match, so company A could read company B's manifests and write to its
     * stops. Both identifier forms are tried, because an ungrouped OR would
     * let one of them slip past the company constraint.
     */
    fleetopsManifestTenantDatabase();
    session(['company' => 'company-a']);

    $foreignDriver = new Driver();
    $foreignDriver->setRawAttributes(['uuid' => 'driver-b-uuid', 'public_id' => 'driver_b'], true);

    expect(FleetOpsManifestRealLookupProbe::callFindManifest('manifest_b'))->toBeNull()
        ->and(FleetOpsManifestRealLookupProbe::callFindManifest('manifest-b-uuid'))->toBeNull()
        ->and(FleetOpsManifestRealLookupProbe::callFindStop('stop_b'))->toBeNull()
        ->and(FleetOpsManifestRealLookupProbe::callFindStop('stop-b-uuid'))->toBeNull()
        ->and(FleetOpsManifestRealLookupProbe::callFindDriverRecord('driver_b'))->toBeNull()
        ->and(FleetOpsManifestRealLookupProbe::callFindDriverRecord('driver-b-uuid'))->toBeNull()
        ->and(FleetOpsManifestRealLookupProbe::callManifestsFor($foreignDriver)->get())->toBeEmpty();
});

test('manifest controller refuses another organization\'s manifest and stop at the endpoints', function () {
    fleetopsManifestTenantDatabase();
    session(['company' => 'company-a']);

    $controller = new ManifestController();

    expect($controller->show('manifest_b')->getStatusCode())->toBe(404)
        ->and($controller->optimize(new Request(), 'manifest_b')->getStatusCode())->toBe(404)
        ->and($controller->forDriver(new Request(), 'driver_b')->getStatusCode())->toBe(404)
        ->and($controller->updateStop(new Request(['status' => 'completed', 'meta' => ['tampered' => true]]), 'stop_b')->getStatusCode())->toBe(404);
});

test('manifest controller lookups resolve nothing without a company session', function () {
    fleetopsManifestTenantDatabase();
    session(['company' => null]);

    expect(FleetOpsManifestRealLookupProbe::callFindManifest('manifest_a'))->toBeNull()
        ->and(FleetOpsManifestRealLookupProbe::callFindStop('stop_a'))->toBeNull()
        ->and(FleetOpsManifestRealLookupProbe::callFindDriverRecord('driver_a'))->toBeNull();
});

test('a driver\'s own token sees published routes and never a draft; the organisation\'s key sees them all', function () {
    $connection = fleetopsManifestTenantDatabase();
    session(['company' => 'company-a']);

    $connection->table('manifests')->insert([
        ['uuid' => 'draft-uuid', 'public_id' => 'manifest_draft', 'company_uuid' => 'company-a', 'driver_uuid' => 'driver-a-uuid', 'status' => 'draft', 'published_at' => null],
        ['uuid' => 'active-uuid', 'public_id' => 'manifest_active', 'company_uuid' => 'company-a', 'driver_uuid' => 'driver-a-uuid', 'status' => 'active', 'published_at' => '2026-11-27 06:00:00'],
        ['uuid' => 'done-uuid', 'public_id' => 'manifest_done', 'company_uuid' => 'company-a', 'driver_uuid' => 'driver-a-uuid', 'status' => 'completed', 'published_at' => '2026-11-27 06:00:00'],
        ['uuid' => 'legacy-uuid', 'public_id' => 'manifest_legacy', 'company_uuid' => 'company-a', 'driver_uuid' => 'driver-a-uuid', 'status' => 'in_progress', 'published_at' => null],
        ['uuid' => 'called-off-uuid', 'public_id' => 'manifest_called_off', 'company_uuid' => 'company-a', 'driver_uuid' => 'driver-a-uuid', 'status' => 'cancelled', 'published_at' => '2026-11-27 06:00:00'],
        ['uuid' => 'dropped-draft-uuid', 'public_id' => 'manifest_dropped_draft', 'company_uuid' => 'company-a', 'driver_uuid' => 'driver-a-uuid', 'status' => 'cancelled', 'published_at' => null],
    ]);
    $connection->table('manifest_stops')->insert(['uuid' => 'draft-stop-uuid', 'public_id' => 'stop_draft', 'manifest_uuid' => 'draft-uuid', 'status' => 'pending', 'sequence' => '1']);

    $driver = FleetOpsManifestRealLookupProbe::callFindDriverRecord('driver_a');

    // The organisation's own key (dispatch, the Orchestrator API that made it) reads the draft.
    expect(FleetOpsManifestRealLookupProbe::callManifestsFor($driver)->count())->toBe(7)
        ->and(FleetOpsManifestRealLookupProbe::callFindManifest('manifest_draft')?->public_id)->toBe('manifest_draft');

    // The driver's own token does not.
    $request = Request::create('/v1/drivers/driver_a/manifests');
    $request->attributes->set('fleetops.person_token', true);
    $request->attributes->set('fleetops.token_driver', $driver);
    app()->instance('request', $request);

    $listed = FleetOpsManifestRealLookupProbe::callManifestsFor($driver)->pluck('public_id')->sort()->values()->all();

    expect($listed)->toBe(['manifest_a', 'manifest_active', 'manifest_called_off', 'manifest_done', 'manifest_legacy'])
        ->and(FleetOpsManifestRealLookupProbe::callFindManifest('manifest_draft'))->toBeNull()
        ->and(FleetOpsManifestRealLookupProbe::callFindManifest('manifest_dropped_draft'))->toBeNull()
        ->and(FleetOpsManifestRealLookupProbe::callFindManifest('manifest_called_off')?->public_id)->toBe('manifest_called_off')
        ->and(FleetOpsManifestRealLookupProbe::callFindStop('stop_draft'))->toBeNull()
        ->and((new ManifestController())->show('manifest_draft')->getStatusCode())->toBe(404);

    app()->instance('request', Request::create('/'));
});

test('the route endpoint answers with the road line, or no line when routing fails', function () {
    $manifest = new Manifest();
    $manifest->setRawAttributes(['uuid' => 'manifest-uuid', 'public_id' => 'manifest_route'], true);
    FleetOpsManifestControllerProbe::$manifest = null;

    expect((new FleetOpsManifestControllerProbe())->route(new Request(), 'missing')->getStatusCode())->toBe(404);

    FleetOpsManifestControllerProbe::$manifest = $manifest;
    $service                                   = new class extends Fleetbase\FleetOps\Tracking\ManifestRouteService {
        public bool $fail   = false;
        public array $calls = [];

        public function __construct()
        {
        }

        public function route(Manifest $manifest, bool $remaining = false): array
        {
            $this->calls[] = [$manifest->public_id, $remaining];
            if ($this->fail) {
                throw new RuntimeException('engine down');
            }

            return ['polyline' => 'abc'];
        }
    };
    app()->instance(Fleetbase\FleetOps\Tracking\ManifestRouteService::class, $service);
    app()->instance('log', new class {
        public function __call($method, $arguments)
        {
            return null;
        }
    });
    Illuminate\Support\Facades\Log::clearResolvedInstance('log');

    $line          = (new FleetOpsManifestControllerProbe())->route(new Request(['remaining' => '1']), 'manifest_route');
    $service->fail = true;
    $none          = (new FleetOpsManifestControllerProbe())->route(new Request(), 'manifest_route');

    expect($line->getData())->toBe(['polyline' => 'abc'])
        ->and($none->getData()['polyline'])->toBeNull()
        ->and($none->getData()['provider'])->toBe('none')
        ->and($service->calls)->toBe([['manifest_route', true], ['manifest_route', false]]);

    app()->forgetInstance(Fleetbase\FleetOps\Tracking\ManifestRouteService::class);
    FleetOpsManifestControllerProbe::$manifest = null;
});
