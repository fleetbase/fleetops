<?php

require_once __DIR__ . '/covManifestsHarness.php';

use Fleetbase\FleetOps\Support\Routing\MatrixProvider;
use Fleetbase\LaravelMysqlSpatial\Types\Point;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    covManifests_Db::boot();
    Carbon::setTestNow('2026-08-05 09:00:00');
    config()->set('fleetops.valhalla.host', null);
    config()->set('fleetops.valhalla.api_key', null);
    config()->set('fleetops.osrm.host', null);
    config()->set('services.google_maps.api_key', null);
    config()->set('fleetops.routing.google_enabled', false);
});

afterEach(function () {
    Http::clearResolvedInstance(HttpFactory::class);
    covManifests_Db::reset();
});

if (!class_exists('covManifests_MatrixProbe')) {
    class covManifests_MatrixProbe extends MatrixProvider
    {
        public static function callValhalla(array $points): array
        {
            return static::valhalla($points, null);
        }

        public static function callGoogle(array $points): array
        {
            return static::google($points);
        }
    }
}

if (!function_exists('covManifests_mxPoints')) {
    /** Points a little apart along a line. */
    function covManifests_mxPoints(int $n): array
    {
        return array_map(fn ($i) => new Point(51.5 + $i * 0.01, -0.1 - $i * 0.01), range(0, $n - 1));
    }

    /** Fake the HTTP client; every request is recorded in $sent. */
    function covManifests_mxHttp(array $routes, ?array &$sent = null): HttpFactory
    {
        $sent  = [];
        $http  = new HttpFactory();
        $fakes = [];
        foreach ($routes as $pattern => $answer) {
            $fakes[$pattern] = function (HttpRequest $request) use ($answer, &$sent) {
                $sent[] = $request;

                return is_callable($answer) ? $answer($request) : $answer;
            };
        }
        $http->fake($fakes);
        app()->instance(HttpFactory::class, $http);
        Http::clearResolvedInstance(HttpFactory::class);

        return $http;
    }

    /** Valhalla's answer to a request: every source to every target, a minute and a kilometre per index apart. */
    function covManifests_mxValhalla(HttpRequest $request)
    {
        $sources = count($request->data()['sources']);
        $targets = count($request->data()['targets']);
        $rows    = [];
        for ($s = 0; $s < $sources; $s++) {
            $row = [];
            for ($t = 0; $t < $targets; $t++) {
                $row[] = ['to_index' => $t, 'time' => 60.0 * abs($s - $t) + 1, 'distance' => 1.0];
            }
            $rows[] = $row;
        }

        return HttpFactory::response(['sources_to_targets' => $rows]);
    }
}

test('one point, or none, is a straight line; straight line is kept a minute, a road answer ten', function () {
    expect(MatrixProvider::matrix([]))->toBe(['engine' => 'haversine', 'durations' => [], 'distances' => [], 'fallback_reason' => null]);

    $one = MatrixProvider::matrix([new Point(51.5, -0.1)], 'company-1', 'm:1');
    expect($one['durations'])->toBe([[0.0]])
        ->and($one['fallback_reason'])->toBeNull();

    // No engine at all: straight line, and it says why.
    $points = covManifests_mxPoints(2);
    $line   = MatrixProvider::matrix($points, 'company-1', 'm:2');
    $metres = MatrixProvider::metres($points[0], $points[1]) * MatrixProvider::DETOUR_FACTOR;
    expect($line['engine'])->toBe('haversine')
        ->and($line['fallback_reason'])->toBe('no_road_engine')
        ->and($line['distances'][0][1])->toEqualWithDelta($metres, 0.001)
        ->and($line['durations'][1][0])->toEqualWithDelta($metres / MatrixProvider::STRAIGHT_LINE_SPEED, 0.001);

    // Asked again within the minute: the same answer, no engine asked even once one is configured.
    config()->set('fleetops.osrm.host', 'https://osrm.example.test');
    covManifests_mxHttp(['osrm.example.test/*' => HttpFactory::response(['code' => 'Ok', 'durations' => [[0, 5], [6, 0]], 'distances' => [[0, 50], [60, 0]]])], $sent);
    expect(MatrixProvider::matrix($points, 'company-1', 'm:2'))->toBe($line)
        ->and($sent)->toBe([]);

    Carbon::setTestNow('2026-08-05 09:01:01');
    $road = MatrixProvider::matrix($points, 'company-1', 'm:2');
    expect($road)->toBe(['engine' => 'osrm', 'durations' => [[0.0, 5.0], [6.0, 0.0]], 'distances' => [[0.0, 50.0], [60.0, 0.0]], 'fallback_reason' => 'engine_failed:calculate'])
        ->and($sent)->toHaveCount(1)
        ->and((string) $sent[0]->url())->toStartWith('https://osrm.example.test/table/v1/driving/-0.1,51.5;-0.11,51.51')
        ->and((string) $sent[0]->url())->toContain('annotations=duration%2Cdistance');

    Carbon::setTestNow('2026-08-05 09:05:00');
    expect(MatrixProvider::matrix($points, 'company-1', 'm:2'))->toBe($road)
        ->and($sent)->toHaveCount(1);
});

test('with server routing switched off nothing is asked, whatever is configured', function () {
    covManifests_Db::setting('fleet-ops.routing-providers', ['server_routing' => 'straight_line']);
    config()->set('fleetops.osrm.host', 'https://osrm.example.test');
    covManifests_mxHttp(['*' => HttpFactory::response([], 500)], $sent);

    $result = MatrixProvider::matrix(covManifests_mxPoints(3), 'company-1');

    expect($result['engine'])->toBe('haversine')
        ->and($result['fallback_reason'])->toBe('server_routing_off')
        ->and($sent)->toBe([]);
});

test('Valhalla is asked in slices of its pair limit, with its key, and pairs it cannot route get a straight-line guess', function () {
    config()->set('fleetops.valhalla.host', 'https://valhalla.example.test/');
    config()->set('fleetops.valhalla.api_key', 'vk-1');
    covManifests_mxHttp(['valhalla.example.test/*' => fn ($request) => covManifests_mxValhalla($request)], $sent);
    $points = covManifests_mxPoints(51);

    $result = MatrixProvider::matrix($points, 'company-1');

    expect($result['engine'])->toBe('valhalla')
        ->and($result['fallback_reason'])->toBeNull()
        ->and($sent)->toHaveCount(2)
        ->and(count($sent[0]->data()['sources']))->toBe(49)
        ->and(count($sent[1]->data()['sources']))->toBe(2)
        ->and($sent[0]->data()['costing'])->toBe('auto')
        ->and($sent[0]->data()['targets'][1])->toBe(['lat' => 51.51, 'lon' => -0.11])
        ->and($sent[0]->header('X-Api-Key'))->toBe(['vk-1'])
        ->and((string) $sent[0]->url())->toBe('https://valhalla.example.test/sources_to_targets')
        ->and($result['durations'][3][1])->toBe(121.0)
        ->and($result['distances'][3][1])->toBe(1000.0)
        // The second slice starts at source 49: the fake numbers its rows 0 and 1, the matrix from 49.
        ->and($result['durations'][49][0])->toBe(1.0)
        ->and($result['durations'][50][0])->toBe(61.0)
        ->and($result['durations'][50][50])->toBe(0.0);

    // Nulls and a missing to_index; rows without from_index count from the slice start.
    config()->set('fleetops.valhalla.api_key', null);
    Cache::flush();
    covManifests_mxHttp(['valhalla.example.test/*' => HttpFactory::response(['sources_to_targets' => [
        [['to_index' => 1, 'time' => null, 'distance' => 2.0], ['to_index' => 2, 'time' => 30, 'distance' => 0.5]],
        [['from_index' => 1, 'time' => 40, 'distance' => 0.4], ['from_index' => 1, 'to_index' => 2, 'time' => 50]],
        [],
    ]])], $sent);
    $three  = covManifests_mxPoints(3);
    $result = MatrixProvider::matrix($three);
    $guess  = MatrixProvider::metres($three[0], $three[1]) * MatrixProvider::DETOUR_FACTOR;
    expect($sent[0]->hasHeader('X-Api-Key'))->toBeFalse()
        ->and($result['distances'][0][1])->toBe(2000.0)
        ->and($result['durations'][0][1])->toEqualWithDelta($guess / MatrixProvider::STRAIGHT_LINE_SPEED, 0.001)
        ->and($result['durations'][0][2])->toBe(30.0)
        ->and($result['durations'][1][0])->toBe(40.0)
        ->and($result['distances'][1][2])->toEqualWithDelta(MatrixProvider::metres($three[1], $three[2]) * MatrixProvider::DETOUR_FACTOR, 0.001)
        ->and($result['durations'][1][2])->toBe(50.0)
        ->and($result['distances'][2][0])->toEqualWithDelta(MatrixProvider::metres($three[2], $three[0]) * MatrixProvider::DETOUR_FACTOR, 0.001);

    // No server, asked directly.
    config()->set('fleetops.valhalla.host', null);
    Cache::flush();
    expect(fn () => covManifests_MatrixProbe::callValhalla($three))->toThrow(RuntimeException::class, 'No Valhalla server is configured.');
});

test('an engine that fails, or routes nothing, hands over to the next, and the answer says which failed', function () {
    config()->set('fleetops.valhalla.host', 'https://valhalla.example.test');
    config()->set('fleetops.osrm.host', 'https://osrm.example.test');
    config()->set('fleetops.routing.google_enabled', true);
    config()->set('services.google_maps.api_key', 'gk-1');
    covManifests_mxHttp([
        'valhalla.example.test/*' => HttpFactory::response('down', 503),
        'osrm.example.test/*'     => HttpFactory::response(['code' => 'NoTable']),
        'routes.googleapis.com/*' => HttpFactory::response([
            ['originIndex' => 0, 'destinationIndex' => 1, 'duration' => '120s', 'distanceMeters' => 900, 'condition' => 'ROUTE_EXISTS'],
            ['originIndex' => 1, 'destinationIndex' => 0, 'duration' => '90s', 'distanceMeters' => 800, 'condition' => 'ROUTE_NOT_FOUND'],
            ['originIndex' => 1],
            'noise',
        ]),
    ], $sent);
    $points = covManifests_mxPoints(2);

    $result = MatrixProvider::matrix($points, 'company-1');

    expect($result['engine'])->toBe('google')
        ->and($result['fallback_reason'])->toBe('engine_failed:valhalla')
        ->and($result['durations'][0][1])->toBe(120.0)
        ->and($result['distances'][0][1])->toBe(900.0)
        ->and($result['distances'][1][0])->toEqualWithDelta(MatrixProvider::metres($points[1], $points[0]) * MatrixProvider::DETOUR_FACTOR, 0.001)
        ->and(covManifests_Db::$log->messages('warning'))->toBe(['Routing matrix failed.', 'Routing matrix failed.']);
    $errors = array_column(array_column(covManifests_Db::$log->records, 'context'), 'error');
    expect($errors)->toBe(['Valhalla matrix failed with status 503', 'OSRM table failed with status 200']);
    $google = end($sent);
    expect($google->header('X-Goog-Api-Key'))->toBe(['gk-1'])
        ->and($google->data()['origins'][1])->toBe(['waypoint' => ['location' => ['latLng' => ['latitude' => 51.51, 'longitude' => -0.11]]]])
        ->and($google->data()['travelMode'])->toBe('DRIVE');

    // Every engine fails: straight line, because the matrix failed.
    Cache::flush();
    covManifests_mxHttp([
        'valhalla.example.test/*' => HttpFactory::response(['sources_to_targets' => [[['to_index' => 1, 'time' => null]], [['to_index' => 0]]]]),
        'osrm.example.test/*'     => HttpFactory::response('', 500),
        'routes.googleapis.com/*' => HttpFactory::response('', 403),
    ]);
    $result = MatrixProvider::matrix($points, 'company-1');
    expect($result['engine'])->toBe('haversine')
        ->and($result['fallback_reason'])->toBe('matrix_failed');
    $errors = array_column(array_column(covManifests_Db::$log->records, 'context'), 'error');
    expect(array_slice($errors, -3))->toBe(['The engine routed none of the pairs.', 'OSRM table failed with status 500', 'Google route matrix failed with status 403']);
});

test('Google is asked in slices of its element limit, and without a key not at all', function () {
    config()->set('fleetops.routing.google_enabled', true);
    config()->set('services.google_maps.api_key', 'gk-1');
    covManifests_mxHttp(['routes.googleapis.com/*' => function (HttpRequest $request) {
        $cells = [];
        foreach (array_keys($request->data()['origins']) as $o) {
            foreach (array_keys($request->data()['destinations']) as $d) {
                $cells[] = ['originIndex' => $o, 'destinationIndex' => $d, 'duration' => (10 * $o + $d) . 's', 'distanceMeters' => 100];
            }
        }

        return HttpFactory::response($cells);
    }], $sent);
    $points = covManifests_mxPoints(26);

    $result = MatrixProvider::matrix($points, 'company-1');

    // Google is never the organisation's engine unless it chose it: it is tried after the rest.
    expect($result['engine'])->toBe('google')
        ->and($result['fallback_reason'])->toBe('engine_failed:calculate')
        ->and($sent)->toHaveCount(2)
        ->and(count($sent[0]->data()['origins']))->toBe(24)
        ->and(count($sent[1]->data()['origins']))->toBe(2)
        ->and($result['durations'][2][5])->toBe(25.0)
        // Origin 25 is the second slice's second origin.
        ->and($result['durations'][25][3])->toBe(13.0);

    config()->set('services.google_maps.api_key', null);
    expect(fn () => covManifests_MatrixProbe::callGoogle($points))->toThrow(RuntimeException::class, 'No Google Maps key.');
});
