<?php

namespace Fleetbase\FleetOps\Orchestration\Support;

use Illuminate\Support\Collection;

/**
 * ConsolidatedPickup.
 *
 * The two run options behind a "consolidated pickup" plan, where a driver
 * loads everything first (at one or several hubs) and then delivers:
 *
 *   options.pickups_first  bool    every pickup on a route comes before the
 *                                  route's first drop-off; pickups at the same
 *                                  place are consecutive (one "Load")
 *   options.start_at       string  `current_location` (default, as before) or
 *                                  `home_hub`: routes start at the vehicle's
 *                                  home place, falling back to its current
 *                                  location when it has none
 *
 * Engines that sequence stops honour `pickups_first` themselves and say so
 * with `summary.pickups_first.honoured = true`. finalize() puts pickups first
 * on any route an engine left alone (with a warning), describes each route's
 * loads, and reports where every route starts.
 *
 * Assignment fields a pickups-first route carries, per order:
 *   pickup_sequence    the delivery sequence the pickup comes before (the route's first)
 *   pickup_position    1-based place of the pickup among the route's pickups
 *   pickup_place_id    the pickup place's public id: consecutive pickups with the
 *                      same id form one Load
 *   pickup_place_uuid  the same place's uuid (manifest stops carry place_uuid)
 */
class ConsolidatedPickup
{
    public const START_CURRENT_LOCATION = 'current_location';
    public const START_HOME_HUB         = 'home_hub';

    /**
     * Pickups closer than this (metres) to the route start are loaded "at the start":
     * the engine's timings then already hold the whole route.
     */
    public const SAME_PLACE_METRES = 50;

    public static function enabled(array $options): bool
    {
        return filter_var($options['pickups_first'] ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    public static function startAt(array $options): string
    {
        return ($options['start_at'] ?? null) === self::START_HOME_HUB ? self::START_HOME_HUB : self::START_CURRENT_LOCATION;
    }

    /**
     * Where a vehicle's route starts.
     *
     * @param string $driver whether the driver's location comes before the vehicle's:
     *                       `always`, `loaded` (only when the relation is loaded, no query) or `never`
     *
     * @return array{location: object|null, source: string, place_id: string|null, place_uuid: string|null, fallback: bool}
     *                                                                                                                      `location` is a point (getLat/getLng); `source` is home_hub,
     *                                                                                                                      current_location or none; `fallback` is true when a home hub
     *                                                                                                                      was asked for and the vehicle has none
     */
    public static function resolveStart($vehicle, array $options = [], string $driver = 'always'): array
    {
        $wantsHome = static::startAt($options) === self::START_HOME_HUB;

        if ($wantsHome) {
            $home     = static::homePlace($vehicle);
            $location = static::pointOf($home);
            if ($location) {
                return [
                    'location'   => $location,
                    'source'     => self::START_HOME_HUB,
                    'place_id'   => data_get($home, 'public_id'),
                    'place_uuid' => data_get($home, 'uuid'),
                    'fallback'   => false,
                ];
            }
        }

        $readDriver = $vehicle && ($driver === 'always' || ($driver === 'loaded' && (!method_exists($vehicle, 'relationLoaded') || $vehicle->relationLoaded('driver'))));
        $location   = ($readDriver ? data_get($vehicle, 'driver.location') : null) ?? data_get($vehicle, 'location');

        return [
            'location'   => $location ?: null,
            'source'     => $location ? self::START_CURRENT_LOCATION : 'none',
            'place_id'   => null,
            'place_uuid' => null,
            'fallback'   => $wantsHome,
        ];
    }

    /**
     * The start as [lat, lng], or null.
     */
    public static function startLatLng($vehicle, array $options = [], string $driver = 'always'): ?array
    {
        $location = static::resolveStart($vehicle, $options, $driver)['location'];

        return $location ? [(float) $location->getLat(), (float) $location->getLng()] : null;
    }

    protected static function homePlace($vehicle)
    {
        if (!$vehicle || empty(data_get($vehicle, 'home_place_uuid'))) {
            return null;
        }

        try {
            return $vehicle->homePlace;
        } catch (\Throwable) {
            return null;
        }
    }

    protected static function pointOf($place): ?object
    {
        $location = data_get($place, 'location');
        if (!is_object($location) || !method_exists($location, 'getLat')) {
            return null;
        }

        $lat = $location->getLat();
        $lng = $location->getLng();
        if (!is_numeric($lat) || !is_numeric($lng) || ((float) $lat === 0.0 && (float) $lng === 0.0)) {
            return null;
        }

        return $location;
    }

    /**
     * [lat, lng] of a place: its location point, else its lat/lng attributes.
     */
    public static function coordinates($place): ?array
    {
        $point = static::pointOf($place);
        if ($point) {
            return [(float) $point->getLat(), (float) $point->getLng()];
        }

        $lat = data_get($place, 'lat');
        $lng = data_get($place, 'lng');

        return is_numeric($lat) && is_numeric($lng) ? [(float) $lat, (float) $lng] : null;
    }

    /**
     * The pickup of an order, or null when it has none with coordinates.
     *
     * @return array{order_id: string, place_id: string|null, place_uuid: string|null, lat: float, lng: float}|null
     */
    public static function pickupOf($order): ?array
    {
        $place  = data_get($order, 'payload.pickup');
        $coords = $place ? static::coordinates($place) : null;
        if (!$coords) {
            return null;
        }

        return [
            'order_id'   => (string) data_get($order, 'public_id'),
            'place_id'   => data_get($place, 'public_id'),
            'place_uuid' => data_get($place, 'uuid'),
            'lat'        => $coords[0],
            'lng'        => $coords[1],
        ];
    }

    /**
     * Order a route's pickups: places by nearest neighbour from the start, and
     * every pickup at a place together, so each place is one Load.
     *
     * @param array|null $start   [lat, lng] the route starts from
     * @param array      $pickups list of pickupOf() entries
     *
     * @return array the same entries in visiting order, each with a 1-based `position`
     */
    public static function orderPickups(?array $start, array $pickups): array
    {
        // Group by location (≈1 m), then by place id inside a location, so the
        // same place's pickups sit together even when two place records share a spot.
        $groups = [];
        foreach ($pickups as $pickup) {
            $key            = sprintf('%.5f,%.5f', $pickup['lat'], $pickup['lng']);
            $groups[$key][] = $pickup;
        }

        $ordered = [];
        $current = $start;
        while ($groups) {
            $bestKey  = null;
            $bestDist = INF;
            foreach ($groups as $key => $members) {
                $dist = $current ? static::haversine($current[0], $current[1], $members[0]['lat'], $members[0]['lng']) : 0;
                if ($dist < $bestDist) {
                    $bestDist = $dist;
                    $bestKey  = $key;
                }
            }

            $members = $groups[$bestKey];
            unset($groups[$bestKey]);
            usort($members, fn ($a, $b) => [(string) $a['place_id'], $a['order_id']] <=> [(string) $b['place_id'], $b['order_id']]);
            array_push($ordered, ...$members);
            $current = [$members[0]['lat'], $members[0]['lng']];
        }

        foreach ($ordered as $index => &$pickup) {
            $pickup['position'] = $index + 1;
        }

        return $ordered;
    }

    /**
     * Whether every pickup is at the start (so the route's loading needs no travel).
     */
    public static function allAtStart(?array $start, array $pickups): bool
    {
        if (!$start) {
            return empty($pickups);
        }

        foreach ($pickups as $pickup) {
            if (static::haversine($start[0], $start[1], $pickup['lat'], $pickup['lng']) > self::SAME_PLACE_METRES) {
                return false;
            }
        }

        return true;
    }

    /**
     * Write the pickups-first fields onto a route's assignments.
     *
     * @param array $assignments the whole result's assignments, by reference
     * @param array $indexes     indexes of this route's assignments
     * @param array $ordered     orderPickups() output
     */
    public static function stampRoute(array &$assignments, array $indexes, array $ordered): void
    {
        $firstSequence = null;
        foreach ($indexes as $i) {
            $sequence = $assignments[$i]['sequence'] ?? null;
            if (is_numeric($sequence)) {
                $firstSequence = $firstSequence === null ? (int) $sequence : min($firstSequence, (int) $sequence);
            }
        }

        $byOrder = collect($ordered)->keyBy('order_id');
        foreach ($indexes as $i) {
            $pickup = $byOrder->get($assignments[$i]['order_id'] ?? '');
            if (!$pickup) {
                continue;
            }

            $assignments[$i]['pickup_sequence']   = $firstSequence ?? 1;
            $assignments[$i]['pickup_position']   = $pickup['position'];
            $assignments[$i]['pickup_place_id']   = $pickup['place_id'];
            $assignments[$i]['pickup_place_uuid'] = $pickup['place_uuid'];
        }
    }

    /**
     * Apply the options to an engine's result after it ran.
     *
     *  - pickups_first on a result whose engine did not honour it: each route's
     *    pickups are moved ahead of its deliveries (the deliveries keep the
     *    engine's order) and its timings are cleared so RouteMetrics estimates
     *    the new route; `summary.warnings` says so.
     *  - pickups_first: `summary.pickups_first.routes` lists each route's loads.
     *  - start_at = home_hub: `summary.start_at` lists where each route starts,
     *    with a warning per vehicle that had no home hub.
     *
     * @param Collection $orders   the orders that were planned
     * @param Collection $vehicles the vehicles that were available to the run
     */
    public static function finalize(array $result, Collection $orders, Collection $vehicles, array $options): array
    {
        $pickupsFirst = static::enabled($options);
        $homeHub      = static::startAt($options) === self::START_HOME_HUB;
        if (!$pickupsFirst && !$homeHub) {
            return $result;
        }

        $summary     = is_array($result['summary'] ?? null) ? $result['summary'] : [];
        $warnings    = $summary['warnings'] ?? [];
        $assignments = $result['assignments'] ?? [];
        $ordersById  = $orders->keyBy('public_id');
        $routes      = static::routes($assignments);

        if ($pickupsFirst) {
            $state    = is_array($summary['pickups_first'] ?? null) ? $summary['pickups_first'] : [];
            $honoured = ($state['honoured'] ?? false) === true;

            if (!$honoured && $routes) {
                foreach ($routes as $vehicleId => $indexes) {
                    $pickups = static::routePickups($assignments, $indexes, $ordersById);
                    if (!$pickups) {
                        continue;
                    }

                    $vehicle = static::vehicleFor($vehicleId, $vehicles, $ordersById, $assignments[$indexes[0]]['order_id'] ?? null);
                    static::stampRoute($assignments, $indexes, static::orderPickups(static::startLatLng($vehicle, $options, 'loaded'), $pickups));
                    foreach ($indexes as $i) {
                        foreach (['arrival', 'duration', 'distance', 'route_distance', 'route_duration', 'pickup_arrival'] as $key) {
                            $assignments[$i][$key] = null;
                        }
                    }
                }

                $engine     = $summary['engine'] ?? 'the selected engine';
                $warnings[] = [
                    'code'    => 'pickups_first_reordered',
                    'message' => sprintf('The "%s" engine does not plan pickups first: pickups were moved ahead of each route\'s deliveries, which keep the engine\'s order, and timings were estimated.', $engine),
                ];
                $summary['metrics'] = 'estimated';
                unset($summary['distance'], $summary['duration']);
            }

            $summary['pickups_first'] = array_merge($state, [
                'enabled'  => true,
                'honoured' => $honoured,
                'routes'   => static::describeLoads($assignments, static::routes($assignments)),
            ]);
        }

        if ($homeHub) {
            $starts = [];
            foreach ($routes as $vehicleId => $indexes) {
                $vehicle  = static::vehicleFor($vehicleId, $vehicles, $ordersById, $assignments[$indexes[0]]['order_id'] ?? null);
                $start    = static::resolveStart($vehicle, $options, 'loaded');
                $starts[] = [
                    'vehicle_id' => (string) $vehicleId,
                    'start'      => $start['source'],
                    'place_id'   => $start['place_id'],
                    'fallback'   => $start['fallback'],
                ];
                if ($start['fallback']) {
                    $warnings[] = [
                        'code'       => 'home_hub_missing',
                        'vehicle_id' => (string) $vehicleId,
                        'message'    => $start['location']
                            ? sprintf('Vehicle %s has no home hub; its route starts at its current location.', $vehicleId)
                            : sprintf('Vehicle %s has no home hub and no location; its route has no start.', $vehicleId),
                    ];
                }
            }

            $summary['start_at'] = [
                'mode'     => self::START_HOME_HUB,
                'vehicles' => $starts,
            ];
        }

        if ($warnings) {
            $summary['warnings'] = array_values($warnings);
        }

        $result['assignments'] = $assignments;
        $result['summary']     = $summary;

        return $result;
    }

    /**
     * Assignment indexes per vehicle, each sorted by sequence.
     *
     * @return array<string, array<int>>
     */
    public static function routes(array $assignments): array
    {
        $routes = [];
        foreach ($assignments as $index => $assignment) {
            if (empty($assignment['vehicle_id'])) {
                continue;
            }
            $routes[(string) $assignment['vehicle_id']][] = $index;
        }

        foreach ($routes as &$indexes) {
            usort($indexes, fn ($a, $b) => ($assignments[$a]['sequence'] ?? 0) <=> ($assignments[$b]['sequence'] ?? 0));
        }

        return $routes;
    }

    /**
     * Each route's loads in visiting order: one per run of consecutive pickups at the same place.
     *
     * @return array<string, array{loads: array<array{position: int, place_id: string|null, place_uuid: string|null, order_ids: array<string>}>}>
     */
    public static function describeLoads(array $assignments, array $routes): array
    {
        $described = [];
        foreach ($routes as $vehicleId => $indexes) {
            $pickups = array_values(array_filter(
                array_map(fn ($i) => $assignments[$i], $indexes),
                fn ($a) => isset($a['pickup_position'])
            ));
            usort($pickups, fn ($a, $b) => $a['pickup_position'] <=> $b['pickup_position']);

            $loads = [];
            foreach ($pickups as $pickup) {
                $last = count($loads) - 1;
                if ($last >= 0 && $loads[$last]['place_id'] === ($pickup['pickup_place_id'] ?? null) && $loads[$last]['place_uuid'] === ($pickup['pickup_place_uuid'] ?? null)) {
                    $loads[$last]['order_ids'][] = $pickup['order_id'];
                    continue;
                }
                $loads[] = [
                    'position'   => count($loads) + 1,
                    'place_id'   => $pickup['pickup_place_id'] ?? null,
                    'place_uuid' => $pickup['pickup_place_uuid'] ?? null,
                    'order_ids'  => [$pickup['order_id']],
                ];
            }

            if ($loads) {
                $described[(string) $vehicleId] = ['loads' => $loads];
            }
        }

        return $described;
    }

    protected static function routePickups(array $assignments, array $indexes, Collection $ordersById): array
    {
        $pickups = [];
        foreach ($indexes as $i) {
            $pickup = static::pickupOf($ordersById->get($assignments[$i]['order_id'] ?? null));
            if ($pickup) {
                $pickups[] = $pickup;
            }
        }

        return $pickups;
    }

    protected static function vehicleFor(string $vehicleId, Collection $vehicles, Collection $ordersById, ?string $orderId)
    {
        $vehicle = $vehicles->first(fn ($v) => data_get($v, 'public_id') === $vehicleId);
        if ($vehicle) {
            return $vehicle;
        }

        $order = $orderId ? $ordersById->get($orderId) : null;

        return $order && method_exists($order, 'relationLoaded') && $order->relationLoaded('vehicle') ? $order->vehicle : null;
    }

    public static function haversine(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $R    = 6371000;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a    = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return $R * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }
}
