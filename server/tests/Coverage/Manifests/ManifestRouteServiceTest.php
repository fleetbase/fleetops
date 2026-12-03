<?php

require_once __DIR__ . '/covManifestsHarness.php';

use Fleetbase\FleetOps\Models\Manifest;
use Fleetbase\FleetOps\Models\ManifestStop;
use Fleetbase\FleetOps\Support\Encoding\Polyline;
use Fleetbase\FleetOps\Support\Encoding\Polyline6;
use Fleetbase\FleetOps\Tracking\ManifestRouteService;
use Fleetbase\FleetOps\Tracking\TrackingContext;
use Fleetbase\FleetOps\Tracking\TrackingOptions;
use Fleetbase\FleetOps\Tracking\TrackingProviderManager;
use Fleetbase\FleetOps\Tracking\TrackingProviderResult;
use Fleetbase\LaravelMysqlSpatial\Types\Point;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

beforeEach(function () {
    covManifests_Db::boot();
    Carbon::setTestNow('2026-08-05 09:00:00');
});

afterEach(function () {
    covManifests_Db::reset();
});

if (!class_exists('covManifests_RouteManager')) {
    /** The tracker's provider chain: hands back the results it was given, in turn, and keeps what it was asked. */
    class covManifests_RouteManager extends TrackingProviderManager
    {
        /** @var TrackingContext[] */
        public array $contexts = [];
        public array $results  = [];

        public function __construct()
        {
        }

        public function track(TrackingContext $context, TrackingOptions $options): TrackingProviderResult
        {
            $this->contexts[] = $context;

            return array_shift($this->results) ?? new TrackingProviderResult('calculated');
        }
    }
}

if (!class_exists('covManifests_RouteProbe')) {
    class covManifests_RouteProbe extends ManifestRouteService
    {
        public bool $failEncode = false;

        public function cut(array $vertices, array $nodes, array $legs): ?array
        {
            return $this->cutAtStops($vertices, $nodes, $legs);
        }

        public function legs(TrackingProviderResult $result, array $nodes, ?string $polyline): array
        {
            return $this->legPolylines($result, $nodes, $polyline);
        }

        public function point($subject): ?Point
        {
            return $this->pointOf($subject);
        }

        protected function encode(array $vertices): string
        {
            if ($this->failEncode) {
                throw new RuntimeException('encode failed');
            }

            return parent::encode($vertices);
        }
    }
}

if (!class_exists('covManifests_RouteBrokenPlace')) {
    /** A record whose position cannot be read. */
    class covManifests_RouteBrokenPlace extends Model
    {
        protected $fillable = ['location'];

        public function getLocationAttribute()
        {
            throw new RuntimeException('no position');
        }
    }
}

if (!function_exists('covManifests_rtLine')) {
    /** A line due north from 51.50,-0.10, one vertex every 0.01 degrees (about 1.1 km). */
    function covManifests_rtLine(int $vertices): array
    {
        return array_map(fn ($i) => [round(51.50 + $i * 0.01, 2), -0.10], range(0, $vertices - 1));
    }

    function covManifests_rtNode(float $lat, float $lng, ?string $stop = 'stop'): array
    {
        return ['stop' => $stop, 'uuid' => null, 'status' => null, 'sequence' => null, 'point' => new Point($lat, $lng), 'place' => null];
    }

    /** A route of four stops: two done or skipped, one without a place, three to drive to. */
    function covManifests_rtRoute(): Manifest
    {
        covManifests_Db::driver();
        $manifest = covManifests_Db::manifest();
        foreach (range(0, 4) as $i) {
            covManifests_Db::place('p' . $i, 51.50 + $i * 0.02, -0.10);
        }
        covManifests_Db::place('nowhere', null, null);
        covManifests_Db::place('zero', 0.0, 0.0);
        covManifests_Db::stop('done', 1, ['place_uuid' => 'p0', 'status' => 'completed']);
        covManifests_Db::stop('a', 2, ['place_uuid' => 'p1']);
        covManifests_Db::stop('lost', 3, ['place_uuid' => 'nowhere']);
        covManifests_Db::stop('b', 4, ['place_uuid' => 'p2', 'status' => 'arrived']);
        covManifests_Db::stop('skip', 5, ['place_uuid' => 'zero', 'status' => 'skipped']);
        covManifests_Db::stop('c', 6, ['place_uuid' => 'p4']);

        return $manifest;
    }
}

test('the whole route runs through every stop with a place; one line is cut at the stops', function () {
    $manifest           = covManifests_rtRoute();
    $manager            = new covManifests_RouteManager();
    $line               = covManifests_rtLine(9);
    $manager->results[] = new TrackingProviderResult('osrm', 8800.0, 700.0, 760.0, Polyline::encode($line), [], [['distance_m' => 2200.0, 'duration_s' => 200.0], ['distance_m' => 2200.0, 'duration_in_traffic_s' => 260.0, 'duration_s' => 250.0], ['distance_m' => 4400.0]], ['traffic_estimated']);
    $service            = new ManifestRouteService($manager);

    $route = $service->route($manifest);

    expect($route['polyline'])->toBe(Polyline::encode($line))
        ->and($route['distance_m'])->toBe(8800.0)
        ->and($route['duration_s'])->toBe(760.0)
        ->and($route['provider'])->toBe('osrm')
        ->and($route['remaining'])->toBeFalse()
        ->and($route['leg_geometry'])->toBe('derived')
        ->and($route['generated_at'])->toBe('2026-08-05T09:00:00.000000Z')
        // The skipped stop at 0,0 is left out like the one without a place.
        ->and($route['warnings'])->toBe(['missing_stop_location', 'traffic_estimated'])
        ->and(array_map(fn ($leg) => [$leg['from_stop'], $leg['to_stop'], $leg['duration_s']], $route['legs']))->toBe([
            ['stop_done', 'stop_a', 200.0],
            ['stop_a', 'stop_b', 260.0],
            ['stop_b', 'stop_c', null],
        ])
        ->and($route['legs'][0]['polyline'])->toBe(Polyline::encode(array_slice($line, 0, 3)))
        ->and($route['legs'][1]['polyline'])->toBe(Polyline::encode(array_slice($line, 2, 3)))
        ->and($route['legs'][2]['polyline'])->toBe(Polyline::encode(array_slice($line, 4, 5)));

    $context = $manager->contexts[0];
    expect($context->order->company_uuid)->toBe('company-1')
        ->and($context->order->public_id)->toBe('manifest_one')
        ->and($context->origin->getLat())->toBe(51.5)
        ->and($context->driverLocation)->toBeNull()
        ->and($context->stops->pluck('publicId')->all())->toBe(['stop_a', 'stop_b', 'stop_c'])
        ->and($context->activeStop->publicId)->toBe('stop_a')
        ->and($context->nextStop->publicId)->toBe('stop_b')
        ->and($context->stops->pluck('sequence')->all())->toBe([1, 2, 3]);

    // Asked again a few minutes later: the same answer, the engine not asked.
    Carbon::setTestNow('2026-08-05 09:05:00');
    expect($service->route(Manifest::where('uuid', 'manifest-1')->first()))->toBe($route)
        ->and($manager->contexts)->toHaveCount(1);
});

test('what is left runs from the driver, says when the position is old, and takes the engine\'s own leg shapes', function () {
    $manifest = covManifests_rtRoute();
    covManifests_Db::$connection->table('drivers')->update(['updated_at' => '2026-08-05 08:00:00']);
    $manager            = new covManifests_RouteManager();
    $shapes             = [[[51.5, -0.12], [51.52, -0.1]], [[51.52, -0.1], [51.54, -0.1]], [[51.54, -0.1], [51.58, -0.1]]];
    $manager->results[] = new TrackingProviderResult('valhalla', 9000.0, 800.0, null, Polyline::encode([[51.5, -0.12], [51.58, -0.1]]), [], [], [], 'high', ['legs' => array_map(fn ($shape) => ['shape' => Polyline6::encode($shape)], $shapes)]);
    $service            = new ManifestRouteService($manager);

    $route = $service->route($manifest, true);

    expect($route['remaining'])->toBeTrue()
        ->and($route['duration_s'])->toBe(800.0)
        ->and($route['leg_geometry'])->toBe('provider')
        ->and($route['warnings'])->toBe(['stale_driver_location', 'missing_stop_location'])
        ->and(array_column($route['legs'], 'from_stop'))->toBe([null, 'stop_a', 'stop_b'])
        ->and(array_column($route['legs'], 'to_stop'))->toBe(['stop_a', 'stop_b', 'stop_c'])
        ->and(array_column($route['legs'], 'polyline'))->toBe(array_map(fn ($shape) => Polyline::encode($shape), $shapes));
    $context = $manager->contexts[0];
    expect($context->driverLocation)->not->toBeNull()
        ->and($context->driverLocation->getLng())->toBe(-0.12)
        ->and($context->driver->uuid)->toBe('driver-1');

    // The driver moved a few metres: the answer is reused.
    covManifests_Db::$connection->table('drivers')->update(['location' => covManifests_Db::wkb(51.50004, -0.12004)]);
    expect($service->route(Manifest::where('uuid', 'manifest-1')->first(), true))->toBe($route)
        ->and($manager->contexts)->toHaveCount(1);
});

test('without a driver position the route starts at the first stop; without road geometry it is asked again within the minute', function () {
    $manifest = covManifests_rtRoute();
    covManifests_Db::$connection->table('drivers')->update(['location' => null]);
    $manager            = new covManifests_RouteManager();
    $manager->results[] = new TrackingProviderResult('calculated', 5000.0, 600.0, null, null, [], [['distance_m' => 2500.0, 'duration_s' => 300.0]], ['straight_line']);
    $service            = new ManifestRouteService($manager);

    $route = $service->route($manifest, true);

    expect($route['polyline'])->toBeNull()
        ->and($route['leg_geometry'])->toBeNull()
        ->and($route['warnings'])->toBe(['missing_driver_location', 'missing_stop_location', 'straight_line', 'no_route_geometry'])
        ->and($route['legs'])->toBe([
            ['from_stop' => 'stop_a', 'to_stop' => 'stop_b', 'distance_m' => 2500.0, 'duration_s' => 300.0, 'polyline' => null],
            ['from_stop' => 'stop_b', 'to_stop' => 'stop_c', 'distance_m' => null, 'duration_s' => null, 'polyline' => null],
        ])
        ->and($manager->contexts[0]->driverLocation)->toBeNull();

    Carbon::setTestNow('2026-08-05 09:00:30');
    $service->route(Manifest::where('uuid', 'manifest-1')->first(), true);
    expect($manager->contexts)->toHaveCount(1);
    Carbon::setTestNow('2026-08-05 09:01:01');
    $service->route(Manifest::where('uuid', 'manifest-1')->first(), true);
    expect($manager->contexts)->toHaveCount(2);

    // With one stop left there is nothing to route.
    ManifestStop::whereIn('uuid', ['a', 'b'])->update(['status' => 'completed']);
    $one = $service->route(Manifest::where('uuid', 'manifest-1')->first(), true);
    expect($one)->toBe(ManifestRouteService::unavailable(['missing_driver_location', 'missing_stop_location', 'not_enough_points'], true))
        ->and($one['provider'])->toBe('none')
        ->and($manager->contexts)->toHaveCount(2);
});

test('a proposed order is routed from a given point, through the stops in the order given', function () {
    $manifest           = covManifests_rtRoute();
    $manager            = new covManifests_RouteManager();
    $manager->results[] = new TrackingProviderResult('osrm', 3000.0, 300.0, null, Polyline::encode([[51.6, -0.2], [51.58, -0.1]]), [], [['distance_m' => 3000.0, 'duration_s' => 300.0]]);
    $service            = new ManifestRouteService($manager);
    $stops              = ManifestStop::whereIn('uuid', ['c', 'lost'])->orderByDesc('sequence')->get()->all();

    $through = $service->routeThrough($manifest, $stops, new Point(51.6, -0.2));

    expect($through['remaining'])->toBeTrue()
        ->and($through['leg_geometry'])->toBe('provider')
        ->and($through['legs'])->toBe([['from_stop' => null, 'to_stop' => 'stop_c', 'distance_m' => 3000.0, 'duration_s' => 300.0, 'polyline' => Polyline::encode([[51.6, -0.2], [51.58, -0.1]])]])
        ->and($through['warnings'])->toBe(['missing_stop_location'])
        ->and($manager->contexts[0]->driverLocation->getLat())->toBe(51.6);

    expect($service->routeThrough($manifest, $stops, new Point(51.6, -0.2)))->toBe($through)
        ->and($manager->contexts)->toHaveCount(1);

    // A starting point at 0,0 is no position: the stops alone, and one of them is not a route.
    $alone = $service->routeThrough($manifest, $stops, new Point(0.0, 0.0));
    expect($alone['warnings'])->toBe(['missing_stop_location', 'not_enough_points'])
        ->and($manager->contexts)->toHaveCount(1);

    $two = $service->routeThrough($manifest, ManifestStop::whereIn('uuid', ['a', 'c'])->orderBy('sequence')->get()->all());
    expect(array_column($two['legs'], 'to_stop'))->toBe(['stop_c'])
        ->and($two['polyline'])->toBeNull()
        ->and($manager->contexts)->toHaveCount(2)
        ->and($manager->contexts[1]->origin->getLat())->toEqualWithDelta(51.52, 0.000001);
});

test('cutting one line at the stops keeps to where the engine says each leg ends', function () {
    $probe = new covManifests_RouteProbe(new covManifests_RouteManager());
    $line  = covManifests_rtLine(5);
    $nodes = [covManifests_rtNode(51.50, -0.10), covManifests_rtNode(51.52, -0.10), covManifests_rtNode(51.54, -0.10)];

    // Without the engine's leg distances the nearest vertex anywhere is taken.
    expect($probe->cut($line, $nodes, []))->toBe([Polyline::encode(array_slice($line, 0, 3)), Polyline::encode(array_slice($line, 2, 3))])
        ->and($probe->cut([[51.5, -0.1]], $nodes, []))->toBeNull();

    // A route that passes the middle stop early and comes back to it: the pass near the
    // engine's leg end is the one cut at.
    $outAndBack = [[51.50, -0.10], [51.52, -0.10], [51.56, -0.10], [51.60, -0.10], [51.56, -0.10], [51.52, -0.101], [51.50, -0.10]];
    $cut        = $probe->cut($outAndBack, [covManifests_rtNode(51.50, -0.10), covManifests_rtNode(51.52, -0.10), covManifests_rtNode(51.50, -0.10)], [['distance_m' => 12000.0], ['distance_m' => 2400.0]]);
    expect($cut)->toBe([Polyline::encode(array_slice($outAndBack, 0, 6)), Polyline::encode(array_slice($outAndBack, 5, 2))]);

    // A sparse line with no vertex near where a leg should end: the vertex before that
    // distance; two stops at one vertex still get a line each.
    $sparse = [[51.50, -0.10], [51.60, -0.10], [51.70, -0.10]];
    $nodes4 = [covManifests_rtNode(51.50, -0.10), covManifests_rtNode(51.56, -0.10), covManifests_rtNode(51.57, -0.10), covManifests_rtNode(51.70, -0.10)];
    $lines  = $probe->cut($sparse, $nodes4, [['distance_m' => 30.0], ['distance_m' => 1.0], ['distance_m' => 69.0]]);
    expect($lines)->toBe([
        Polyline::encode([$sparse[0], $sparse[0]]),
        Polyline::encode([$sparse[0], $sparse[0]]),
        Polyline::encode($sparse),
    ]);
});

test('per-leg lines are a nicety: none without a line, and none when they cannot be made', function () {
    $probe  = new covManifests_RouteProbe(new covManifests_RouteManager());
    $nodes  = [covManifests_rtNode(51.50, -0.10), covManifests_rtNode(51.52, -0.10), covManifests_rtNode(51.54, -0.10)];
    $line   = Polyline::encode(covManifests_rtLine(5));
    $result = new TrackingProviderResult('osrm', polyline: $line);

    expect($probe->legs($result, $nodes, null))->toBe([[], null])
        ->and($probe->legs($result, [$nodes[0]], $line))->toBe([[], null])
        ->and($probe->legs($result, [$nodes[0], $nodes[1]], $line))->toBe([[$line], 'provider'])
        // A line of one vertex cannot be cut.
        ->and($probe->legs($result, $nodes, Polyline::encode([[51.5, -0.1]])))->toBe([[], null]);

    $probe->failEncode = true;
    expect($probe->legs($result, $nodes, $line))->toBe([[], null])
        ->and(covManifests_Db::$log->messages('warning'))->toBe(['Manifest route legs could not be derived.'])
        ->and(covManifests_Db::$log->records[0]['context'])->toBe(['error' => 'encode failed']);
});

test('a position is a real one or none', function () {
    $probe = new covManifests_RouteProbe(new covManifests_RouteManager());

    expect($probe->point(null))->toBeNull()
        ->and($probe->point(new Point(0.0, 0.0)))->toBeNull()
        ->and($probe->point(new Point(95.0, 10.0)))->toBeNull()
        ->and($probe->point(new Point(10.0, 190.0)))->toBeNull()
        ->and($probe->point('not a place'))->toBeNull()
        ->and($probe->point(new covManifests_RouteBrokenPlace()))->toBeNull()
        ->and($probe->point(new Point(51.5, -0.1))->getLat())->toBe(51.5);
});
