<?php

namespace Fleetbase\FleetOps\Support;

use Fleetbase\FleetOps\Events\DriverLocationChanged;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Place;
use Fleetbase\FleetOps\Models\Vehicle;
use Fleetbase\LaravelMysqlSpatial\Types\Point;
use Illuminate\Support\Facades\DB;

/**
 * Drives the sample drivers (see SampleData) between the depot and their stop.
 *
 * Each route is planned once: from the road network when it answers, else a
 * straight line, then cut into even steps of STEP_METRES, out and back. Every
 * tick moves a driver one step and tells the console the way a driver's phone
 * does, with DriverLocationChanged. No positions are stored, so a sample that
 * stays for months adds nothing to the database.
 */
class SampleFleetMovement
{
    /** One tick's distance: about 30 km/h at a tick every 10 seconds. */
    public const STEP_METRES = 85;

    public const SPEED = 8.3;

    /** Ticks per run of fleetops:move-sample-fleet, which runs every minute. */
    public const TICKS = 6;

    public const TICK_SECONDS = 10;

    /** Most steps in one direction, so a far stop still fits in a driver's meta. */
    public const MAX_STEPS = 360;

    /** The sample only moves while someone in the organization used the console this recently. */
    public const ACTIVE_MINUTES = 30;

    /**
     * Plans a driver's route between the depot and their stop, and stores it on the driver.
     */
    public static function plan(Driver $driver): void
    {
        $stop  = Place::where('uuid', data_get($driver->meta, 'sample_stop'))->first();
        $depot = SampleData::scope(Place::where('company_uuid', $driver->company_uuid))->where('type', 'depot')->first();

        if (!$stop || !$depot || !$stop->location instanceof Point || !$depot->location instanceof Point) {
            return;
        }

        $path  = static::roadPath($depot->location, $stop->location) ?? [[$depot->location->getLat(), $depot->location->getLng()], [$stop->location->getLat(), $stop->location->getLng()]];
        $out   = static::resample($path, static::STEP_METRES, static::MAX_STEPS);
        $route = array_merge($out, array_slice(array_reverse($out), 1, -1));

        $meta                 = $driver->meta ?? [];
        $meta['sample_route'] = $route;
        // Each driver starts at a different place on its loop, so the three never move in step.
        $meta['sample_step']  = (int) floor(count($route) * ((crc32($driver->uuid) % 100) / 100));

        Driver::withoutEvents(fn () => $driver->forceFill(['meta' => $meta])->save());
    }

    /**
     * The road between two points as [lat, lng] pairs, or null when the road network does not answer.
     */
    public static function roadPath(Point $from, Point $to): ?array
    {
        try {
            $route = OSRM::getRoute($from, $to, ['overview' => 'full']);
        } catch (\Throwable $e) {
            SampleData::report($e, 'route lookup');

            return null;
        }

        $points = data_get($route, 'routes.0.waypoints');
        if (!is_array($points) || count($points) < 2) {
            return null;
        }

        return array_values(array_map(fn ($point) => [$point->getLat(), $point->getLng()], array_filter($points, fn ($point) => $point instanceof Point)));
    }

    /**
     * A path cut into points `$spacing` metres apart along it, keeping both ends.
     *
     * @param array<int, array{0: float, 1: float}> $path
     *
     * @return array<int, array{0: float, 1: float}>
     */
    public static function resample(array $path, float $spacing, int $maxSteps): array
    {
        $path = array_values($path);
        if (count($path) < 2) {
            return $path;
        }

        $length = 0;
        for ($i = 1; $i < count($path); $i++) {
            $length += static::distance($path[$i - 1], $path[$i]);
        }

        $spacing = max($spacing, $length / $maxSteps);
        $result  = [static::round($path[0])];
        $carried = 0;

        for ($i = 1; $i < count($path); $i++) {
            [$from, $to] = [$path[$i - 1], $path[$i]];
            $segment     = static::distance($from, $to);
            $at          = $spacing - $carried;

            while ($segment > 0 && $at <= $segment) {
                $fraction = $at / $segment;
                $result[] = static::round([$from[0] + ($to[0] - $from[0]) * $fraction, $from[1] + ($to[1] - $from[1]) * $fraction]);
                $at += $spacing;
            }

            $carried = $segment - ($at - $spacing);
        }

        $last = static::round(end($path));
        if (end($result) !== $last) {
            $result[] = $last;
        }

        return $result;
    }

    /**
     * Metres between two [lat, lng] points.
     */
    public static function distance(array $a, array $b): float
    {
        $radius = 6371000;
        $dLat   = deg2rad($b[0] - $a[0]);
        $dLng   = deg2rad($b[1] - $a[1]);
        $h      = sin($dLat / 2) ** 2 + cos(deg2rad($a[0])) * cos(deg2rad($b[0])) * sin($dLng / 2) ** 2;

        return 2 * $radius * asin(min(1, sqrt($h)));
    }

    /**
     * Compass heading in degrees from one [lat, lng] point to another.
     */
    public static function heading(array $a, array $b): float
    {
        $lat1 = deg2rad($a[0]);
        $lat2 = deg2rad($b[0]);
        $dLng = deg2rad($b[1] - $a[1]);
        $y    = sin($dLng) * cos($lat2);
        $x    = cos($lat1) * sin($lat2) - sin($lat1) * cos($lat2) * cos($dLng);

        return round(fmod(rad2deg(atan2($y, $x)) + 360, 360), 1);
    }

    /**
     * The organizations whose sample moves now: it has drivers with a route, and
     * someone in the organization used the console in the last ACTIVE_MINUTES.
     *
     * @return array<int, string> company uuids
     */
    public static function activeCompanies(): array
    {
        $companies = SampleData::scope(Driver::query())->whereNotNull('drivers.meta->sample_route')->distinct()->pluck('company_uuid')->all();
        if (!$companies) {
            return [];
        }

        try {
            return DB::table('personal_access_tokens')
                ->join('users', 'users.id', '=', 'personal_access_tokens.tokenable_id')
                ->where('personal_access_tokens.tokenable_type', 'like', '%User')
                ->where('personal_access_tokens.last_used_at', '>=', now()->subMinutes(static::ACTIVE_MINUTES))
                ->whereIn('users.company_uuid', $companies)
                ->distinct()
                ->pluck('users.company_uuid')
                ->all();
        } catch (\Throwable $e) {
            SampleData::report($e, 'activity check');

            return $companies;
        }
    }

    /**
     * Moves every sample driver of these organizations one step.
     *
     * @return int how many drivers moved
     */
    public static function tick(array $companies): int
    {
        if (!$companies) {
            return 0;
        }

        $moved           = 0;
        $previousCompany = session('company');

        $drivers = SampleData::scope(Driver::whereIn('company_uuid', $companies))->whereNotNull('drivers.meta->sample_route')->get();
        foreach ($drivers as $driver) {
            $meta  = $driver->meta ?? [];
            $route = $meta['sample_route'] ?? [];
            if (count($route) < 2) {
                continue;
            }

            $step                = ((int) ($meta['sample_step'] ?? 0) + 1) % count($route);
            $point               = $route[$step];
            $next                = $route[($step + 1) % count($route)];
            $meta['sample_step'] = $step;

            $driver->forceFill([
                'location' => new Point($point[0], $point[1]),
                'heading'  => static::heading($point, $next),
                'speed'    => static::SPEED,
                'online'   => true,
                'meta'     => $meta,
            ]);
            Driver::withoutEvents(fn () => $driver->save());

            $vehicle = $driver->vehicle_uuid ? Vehicle::where('uuid', $driver->vehicle_uuid)->first() : null;
            if ($vehicle) {
                $vehicle->forceFill(['location' => new Point($point[0], $point[1]), 'heading' => static::heading($point, $next), 'speed' => static::SPEED]);
                Vehicle::withoutEvents(fn () => $vehicle->save());
            }

            // DriverLocationChanged broadcasts on the company channel it finds in the session.
            session(['company' => $driver->company_uuid]);
            try {
                event(new DriverLocationChanged($driver));
            } catch (\Throwable $e) {
                SampleData::report($e, 'broadcast');
            }
            $moved++;
        }

        session(['company' => $previousCompany]);

        return $moved;
    }

    protected static function round(array $point): array
    {
        return [round((float) $point[0], 7), round((float) $point[1], 7)];
    }
}
