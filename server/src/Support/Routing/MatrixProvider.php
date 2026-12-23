<?php

namespace Fleetbase\FleetOps\Support\Routing;

use Fleetbase\LaravelMysqlSpatial\Types\Point;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * How long, and how far, by road between every pair of a list of points: the matrix a
 * route optimiser works on.
 *
 * The engine is the organisation's routing engine as RoutingEngineResolver picks it
 * (Valhalla `/sources_to_targets`, an OSRM `table`, Google's Routes matrix), then any
 * other road engine the install can call. Straight line at an assumed speed is the last
 * resort, and the answer says so (`engine: haversine`, `fallback_reason`), so nobody
 * mistakes it for the road.
 *
 * Answers are cached under the caller's key (a manifest and its revision) plus the points,
 * so asking twice for the same route costs one set of calls.
 */
class MatrixProvider
{
    /** Assumed average speed for the straight-line estimate, metres per second (about 30 km/h in town). */
    public const STRAIGHT_LINE_SPEED = 8.3;

    /** Straight-line distance times this is a fair guess at the road distance. */
    public const DETOUR_FACTOR = 1.3;

    public const CACHE_TTL = 600;

    /** Matrix cells per Valhalla request: its default `max_matrix_location_pairs`. */
    public const VALHALLA_PAIRS = 2500;

    /** Elements per Google computeRouteMatrix request (the limit without traffic). */
    public const GOOGLE_ELEMENTS = 625;

    /** Engines that answer by road, in the order tried after the organisation's own. */
    public const ROAD_ENGINES = ['valhalla', 'osrm', 'google'];

    /**
     * @param Point[] $points
     *
     * @return array{engine: string, durations: array<int, array<int, float>>, distances: array<int, array<int, float>>, fallback_reason: ?string}
     */
    public static function matrix(array $points, ?string $companyUuid = null, ?string $cacheKey = null): array
    {
        $points = array_values($points);
        $key    = 'fleetops:matrix:' . md5(json_encode([
            $cacheKey,
            $companyUuid,
            array_map(fn (Point $point) => [round((float) $point->getLat(), 5), round((float) $point->getLng(), 5)], $points),
        ]));

        $cached = Cache::get($key);
        if (is_array($cached)) {
            return $cached;
        }

        $result = static::compute($points, $companyUuid);
        // A straight-line answer is kept briefly: a road engine back up should be asked again soon.
        Cache::put($key, $result, $result['engine'] === 'haversine' ? 60 : static::CACHE_TTL);

        return $result;
    }

    protected static function compute(array $points, ?string $companyUuid): array
    {
        if (count($points) < 2) {
            return static::straightLine($points, null);
        }

        $reason = null;
        $first  = RoutingEngineResolver::resolve($companyUuid);
        if ($first === 'calculate') {
            $reason = RoutingProviderPolicy::usesStraightLine() ? 'server_routing_off' : 'no_road_engine';
        }

        $engines = array_values(array_unique(array_filter([$first !== 'calculate' ? $first : null, ...static::ROAD_ENGINES])));
        foreach ($engines as $engine) {
            if ($reason === 'server_routing_off' || !RoutingEngineResolver::isAvailable($engine, $companyUuid)) {
                continue;
            }

            try {
                [$durations, $distances] = match ($engine) {
                    'valhalla' => static::valhalla($points, $companyUuid),
                    'osrm'     => static::osrm($points, $companyUuid),
                    'google'   => static::google($points),
                };

                return ['engine' => $engine, 'durations' => $durations, 'distances' => $distances, 'fallback_reason' => $engine === $first ? null : 'engine_failed:' . $first];
            } catch (\Throwable $e) {
                Log::warning('Routing matrix failed.', ['engine' => $engine, 'error' => $e->getMessage()]);
                $reason = 'matrix_failed';
            }
        }

        return static::straightLine($points, $reason ?? 'no_road_engine');
    }

    /** @return array{0: array, 1: array} durations (s) and distances (m) */
    protected static function valhalla(array $points, ?string $companyUuid): array
    {
        $connection = ValhallaClient::connection($companyUuid);
        if (!$connection) {
            throw new \RuntimeException('No Valhalla server is configured.');
        }

        $locations = array_map(fn (Point $point) => ['lat' => (float) $point->getLat(), 'lon' => (float) $point->getLng()], $points);
        $n         = count($locations);
        $rows      = max(1, intdiv(static::VALHALLA_PAIRS, $n));
        $durations = [];
        $distances = [];

        for ($start = 0; $start < $n; $start += $rows) {
            $request = Http::timeout((int) config('fleetops.valhalla.timeout', 5))->acceptJson();
            if ($connection['api_key']) {
                $request = $request->withHeaders(['X-Api-Key' => $connection['api_key']]);
            }
            $response = $request->post($connection['host'] . '/sources_to_targets', [
                'sources' => array_slice($locations, $start, $rows),
                'targets' => $locations,
                'costing' => config('fleetops.valhalla.costing', 'auto'),
                'units'   => 'kilometers',
            ]);
            if (!$response->successful()) {
                throw new \RuntimeException('Valhalla matrix failed with status ' . $response->status());
            }

            foreach ((array) data_get($response->json(), 'sources_to_targets', []) as $offset => $row) {
                foreach ((array) $row as $cell) {
                    $from = $start + (int) ($cell['from_index'] ?? $offset);
                    $to   = (int) ($cell['to_index'] ?? 0);
                    // Valhalla answers null for a pair it cannot route; that pair gets a straight-line guess.
                    $durations[$from][$to] = isset($cell['time']) ? (float) $cell['time'] : null;
                    $distances[$from][$to] = isset($cell['distance']) ? (float) $cell['distance'] * 1000 : null;
                }
            }
        }

        return static::filled($points, $durations, $distances);
    }

    protected static function osrm(array $points, ?string $companyUuid): array
    {
        $host        = OsrmConnection::host($companyUuid);
        $coordinates = implode(';', array_map(fn (Point $point) => $point->getLng() . ',' . $point->getLat(), $points));
        $response    = Http::timeout(5)->acceptJson()->get(rtrim($host, '/') . '/table/v1/driving/' . $coordinates, ['annotations' => 'duration,distance']);
        if (!$response->successful() || data_get($response->json(), 'code') !== 'Ok') {
            throw new \RuntimeException('OSRM table failed with status ' . $response->status());
        }

        return static::filled($points, (array) data_get($response->json(), 'durations', []), (array) data_get($response->json(), 'distances', []));
    }

    protected static function google(array $points): array
    {
        $key = RoutingEngineResolver::googleMapsApiKey();
        if (!$key) {
            throw new \RuntimeException('No Google Maps key.');
        }

        $waypoints = array_map(fn (Point $point) => ['waypoint' => ['location' => ['latLng' => ['latitude' => (float) $point->getLat(), 'longitude' => (float) $point->getLng()]]]], $points);
        $n         = count($waypoints);
        $rows      = max(1, intdiv(static::GOOGLE_ELEMENTS, $n));
        $durations = [];
        $distances = [];

        for ($start = 0; $start < $n; $start += $rows) {
            $response = Http::timeout(8)
                ->withHeaders([
                    'X-Goog-Api-Key'   => $key,
                    'X-Goog-FieldMask' => 'originIndex,destinationIndex,distanceMeters,duration,condition',
                ])
                ->post('https://routes.googleapis.com/distanceMatrix/v2:computeRouteMatrix', [
                    'origins'           => array_slice($waypoints, $start, $rows),
                    'destinations'      => $waypoints,
                    'travelMode'        => 'DRIVE',
                    'routingPreference' => 'TRAFFIC_UNAWARE',
                ]);
            if (!$response->successful()) {
                throw new \RuntimeException('Google route matrix failed with status ' . $response->status());
            }

            foreach ((array) $response->json() as $cell) {
                if (!is_array($cell) || !isset($cell['originIndex'], $cell['destinationIndex'])) {
                    continue;
                }
                $from                  = $start + (int) $cell['originIndex'];
                $to                    = (int) $cell['destinationIndex'];
                $ok                    = ($cell['condition'] ?? 'ROUTE_EXISTS') === 'ROUTE_EXISTS';
                $durations[$from][$to] = $ok && isset($cell['duration']) ? (float) rtrim((string) $cell['duration'], 's') : null;
                $distances[$from][$to] = $ok && isset($cell['distanceMeters']) ? (float) $cell['distanceMeters'] : null;
            }
        }

        return static::filled($points, $durations, $distances);
    }

    /**
     * Every cell present: the diagonal is zero, and a pair the engine could not route gets
     * a straight-line guess rather than sinking the whole matrix. A matrix with nothing
     * routed at all is a failure.
     */
    protected static function filled(array $points, array $durations, array $distances): array
    {
        $n      = count($points);
        $routed = 0;
        $outD   = [];
        $outM   = [];
        for ($i = 0; $i < $n; $i++) {
            for ($j = 0; $j < $n; $j++) {
                if ($i === $j) {
                    $outD[$i][$j] = 0.0;
                    $outM[$i][$j] = 0.0;
                    continue;
                }
                $d = $durations[$i][$j] ?? null;
                $m = $distances[$i][$j] ?? null;
                if ($d === null || $m === null) {
                    $metres       = static::metres($points[$i], $points[$j]) * static::DETOUR_FACTOR;
                    $outM[$i][$j] = $m ?? $metres;
                    $outD[$i][$j] = $d ?? $metres / static::STRAIGHT_LINE_SPEED;
                    continue;
                }
                $routed++;
                $outD[$i][$j] = (float) $d;
                $outM[$i][$j] = (float) $m;
            }
        }

        if ($n > 1 && $routed === 0) {
            throw new \RuntimeException('The engine routed none of the pairs.');
        }

        return [$outD, $outM];
    }

    /** The last resort: straight line, lengthened a little for roads, at a town speed. */
    public static function straightLine(array $points, ?string $reason): array
    {
        $n         = count($points);
        $durations = [];
        $distances = [];
        for ($i = 0; $i < $n; $i++) {
            for ($j = 0; $j < $n; $j++) {
                $metres            = $i === $j ? 0.0 : static::metres($points[$i], $points[$j]) * static::DETOUR_FACTOR;
                $distances[$i][$j] = $metres;
                $durations[$i][$j] = $metres / static::STRAIGHT_LINE_SPEED;
            }
        }

        return ['engine' => 'haversine', 'durations' => $durations, 'distances' => $distances, 'fallback_reason' => $reason];
    }

    public static function metres(Point $from, Point $to): float
    {
        $lat1 = deg2rad((float) $from->getLat());
        $lat2 = deg2rad((float) $to->getLat());
        $a    = sin(($lat2 - $lat1) / 2) ** 2 + cos($lat1) * cos($lat2) * sin(deg2rad((float) $to->getLng() - (float) $from->getLng()) / 2) ** 2;

        return 6371000.0 * 2 * atan2(sqrt($a), sqrt(max(0.0, 1 - $a)));
    }
}
