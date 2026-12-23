<?php

namespace Fleetbase\FleetOps\Orchestration\Support;

use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\Vehicle;
use Illuminate\Support\Collection;

/**
 * OrchestrationPayloadBuilder.
 *
 * Transforms FleetOps Order and Vehicle/Driver records into a normalized
 * intermediate representation that engine adapters can consume. This class
 * is engine-agnostic — it does not produce VROOM JSON directly. Each engine
 * adapter (e.g. VroomOrchestrationEngine) calls the builder and then maps the
 * normalized output to its own wire format.
 *
 * Vehicle capacity is read from the existing first-class columns on the
 * vehicles table (payload_capacity, payload_capacity_volume, etc.).
 *
 * Order/payload capacity demand is computed dynamically by aggregating the
 * weight and dimensions of the payload's entities — no denormalised cache
 * columns are needed or used on the payloads table.
 */
class OrchestrationPayloadBuilder
{
    /**
     * Safely read a meta key from a model, returning $default on any error.
     *
     * Vehicle::getAllMeta() has a strict array return type but some rows store
     * the meta column as a raw JSON string rather than a decoded array, causing
     * a TypeError at runtime. This wrapper catches that and any other meta
     * read failure so a single bad vehicle row does not abort the whole run.
     *
     * @param \Illuminate\Database\Eloquent\Model $model
     */
    protected static function safeMeta($model, string $key, $default = null)
    {
        try {
            return $model->getMeta($key) ?? $default;
        } catch (\Throwable $e) {
            return $default;
        }
    }

    /**
     * One entity's weight in kg, from its weight and weight_unit (kg assumed).
     */
    protected static function entityWeightKg($entity): float
    {
        $rawWeight = (float) (data_get($entity, 'weight') ?? 0);

        return match (strtolower(data_get($entity, 'weight_unit') ?? 'kg')) {
            'g', 'gram', 'grams'               => $rawWeight / 1000,
            'lb', 'lbs', 'pound', 'pounds'     => $rawWeight * 0.453592,
            'oz', 'ounce', 'ounces'            => $rawWeight * 0.0283495,
            't', 'ton', 'tonne', 'tonnes'      => $rawWeight * 1000,
            default                            => $rawWeight, // kg assumed
        };
    }

    /**
     * The order's weight as the capacity engines read it (computePayloadDemand): the
     * payload entities' weights summed in kg, else the order's `weight_kg` meta for an
     * order whose payload has no entities. Unrounded (to the gram), unlike the demand
     * vector. `source` is entities, meta or null (no weight known: value 0).
     *
     * Read through the order's payload and meta only, so any Order-shaped model works.
     *
     * @param Order|object $order
     *
     * @return array{value: float, unit: string, source: ?string}
     */
    public static function orderWeight(object $order): array
    {
        $payload = $order->payload;
        if ($payload && $payload->entities && $payload->entities->isNotEmpty()) {
            $total = 0.0;
            foreach ($payload->entities as $entity) {
                $total += static::entityWeightKg($entity);
            }

            return ['value' => round($total, 3), 'unit' => 'kg', 'source' => 'entities'];
        }

        $meta = static::safeMeta($order, 'weight_kg');

        return is_numeric($meta)
            ? ['value' => round((float) $meta, 3), 'unit' => 'kg', 'source' => 'meta']
            : ['value' => 0.0, 'unit' => 'kg', 'source' => null];
    }

    /**
     * The vehicle's capacity as the engines read it (buildVehicleCapacity), by name:
     * weight in kg, volume in m³, pallets and parcels.
     *
     * @return array{weight_kg: int, volume_m3: float, pallets: int, parcels: int}
     */
    public static function vehicleCapacity(Vehicle $vehicle): array
    {
        [$weight, $litres, $pallets, $parcels] = static::buildVehicleCapacity($vehicle);

        return ['weight_kg' => $weight, 'volume_m3' => round($litres / 1000, 3), 'pallets' => $pallets, 'parcels' => $parcels];
    }

    /**
     * Compute the multi-dimensional capacity demand for a payload by aggregating
     * its entities' weight and volume values.
     *
     * Returns a 4-element integer array matching the vehicle capacity array:
     *   [weight_kg, volume_litres, pallets, parcels]
     *
     * Weight is normalised to kg from entity.weight_unit.
     * Volume is derived from entity length × width × height (dimensions_unit normalised to metres)
     * and expressed in litres (×1000) so it can be stored as an integer for VROOM.
     *
     * Falls back to order meta keys (weight_kg, volume_m3, pallets, parcels) for
     * backwards compatibility with orders that were created before entity-level
     * dimension data was captured.
     */
    protected static function computePayloadDemand(Order $order): array
    {
        return static::demand($order);
    }

    /**
     * computePayloadDemand() for any order-shaped object (a model or a plain
     * object, as the greedy engine and the unplaced diagnosis receive).
     *
     * @param Order|object $order
     *
     * @return array{0: int, 1: int, 2: int, 3: int} [weight_kg, volume_litres, pallets, parcels]
     */
    public static function demand($order): array
    {
        $payload  = data_get($order, 'payload');
        try {
            $entities = $payload ? data_get($payload, 'entities') : null;
        } catch (\Throwable) {
            // An entities relation that cannot load counts as none: the meta fallback applies.
            $entities = null;
        }
        $entities = $entities instanceof Collection ? $entities : collect(is_iterable($entities) ? $entities : []);

        if ($entities->isNotEmpty()) {
            $totalWeightKg  = 0.0;
            $totalVolumeLit = 0.0;
            $totalParcels   = 0;

            foreach ($entities as $entity) {
                // --- Weight ---
                $totalWeightKg += static::entityWeightKg($entity);

                // --- Volume (L × W × H → m³ → litres) ---
                $l    = (float) (data_get($entity, 'length') ?? 0);
                $w    = (float) (data_get($entity, 'width') ?? 0);
                $h    = (float) (data_get($entity, 'height') ?? 0);
                $unit = strtolower(data_get($entity, 'dimensions_unit') ?? 'm');

                if ($l > 0 && $w > 0 && $h > 0) {
                    // Normalise to metres
                    $factor = match ($unit) {
                        'cm', 'centimeter', 'centimetre'   => 0.01,
                        'mm', 'millimeter', 'millimetre'   => 0.001,
                        'in', 'inch', 'inches'             => 0.0254,
                        'ft', 'foot', 'feet'               => 0.3048,
                        default                            => 1.0, // metres assumed
                    };
                    $volumeM3    = ($l * $factor) * ($w * $factor) * ($h * $factor);
                    $totalVolumeLit += $volumeM3 * 1000; // m³ → litres
                }

                $totalParcels++;
            }

            return [
                (int) round($totalWeightKg),
                (int) round($totalVolumeLit),
                0, // pallet count not tracked at entity level
                $totalParcels,
            ];
        }

        // Fallback: order meta keys for backwards compatibility
        return [
            (int) round((float) (static::safeMeta($order, 'weight_kg') ?? 0)),
            (int) round((float) (static::safeMeta($order, 'volume_m3') ?? 0) * 1000),
            (int) (static::safeMeta($order, 'pallets') ?? 0),
            (int) (static::safeMeta($order, 'parcels') ?? 1),
        ];
    }

    /**
     * Build the vehicle capacity array from the vehicle's first-class columns.
     *
     * Returns a 4-element integer array:
     *   [weight_kg, volume_litres, pallets, parcels]
     *
     * payload_capacity        — existing column, weight in kg
     * payload_capacity_volume — new column, volume in m³ (stored as litres for VROOM)
     * payload_capacity_pallets / payload_capacity_parcels — new columns
     */
    protected static function buildVehicleCapacity(Vehicle $vehicle): array
    {
        return static::capacityVector($vehicle);
    }

    /**
     * buildVehicleCapacity() for any vehicle-shaped object (a model or a plain object).
     *
     * @param Vehicle|object $vehicle
     *
     * @return array{0: int, 1: int, 2: int, 3: int} [weight_kg, volume_litres, pallets, parcels]
     */
    public static function capacityVector($vehicle): array
    {
        return [
            (int) round((float) (data_get($vehicle, 'payload_capacity') ?? static::safeMeta($vehicle, 'max_weight_kg', 0))),
            (int) round((float) (data_get($vehicle, 'payload_capacity_volume') ?? static::safeMeta($vehicle, 'max_volume_m3', 0)) * 1000),
            (int) (data_get($vehicle, 'payload_capacity_pallets') ?? static::safeMeta($vehicle, 'max_pallets', 0)),
            (int) (data_get($vehicle, 'payload_capacity_parcels') ?? static::safeMeta($vehicle, 'max_parcels', 100)),
        ];
    }

    /**
     * Whether a run asked to leave vehicle capacity and vehicle skills out
     * (`ignore_vehicle_constraints`); the driver's skills still apply.
     */
    public static function ignoresVehicleConstraints(array $options): bool
    {
        return (bool) ($options['ignore_vehicle_constraints'] ?? false);
    }

    /**
     * Build normalized route tasks from Fleetbase orders.
     *
     * Fleetbase orders must remain atomic during allocation. A task contains
     * the full ordered stop list for the order, but engine adapters decide how
     * much of that route shape their solver can safely model.
     */
    public static function buildRouteTasks(Collection $orders): array
    {
        return $orders->map(function (Order $order) {
            $candidates  = static::buildRouteStopCandidates($order);
            $invalidStop = collect($candidates)->first(fn (array $stop) => !static::coordinatesFromPlace($stop['place'] ?? null));
            $stops       = static::normalizeRouteStops($candidates);

            if ($invalidStop) {
                return [
                    'id'          => $order->public_id,
                    'description' => $order->public_id,
                    'invalid'     => true,
                    'reason'      => sprintf('Order %s stop is missing valid coordinates.', $invalidStop['role'] ?? 'route'),
                    'stops'       => [],
                ];
            }

            if (empty($stops)) {
                return [
                    'id'          => $order->public_id,
                    'description' => $order->public_id,
                    'invalid'     => true,
                    'reason'      => 'Order has no routable pickup, dropoff, or waypoint coordinates.',
                    'stops'       => [],
                ];
            }

            $task = [
                'id'          => $order->public_id,
                'description' => $order->public_id,
                'stops'       => $stops,
                'amount'      => static::computePayloadDemand($order),
                'service'     => static::resolveServiceTime($order),
            ];

            if ($order->time_window_start && $order->time_window_end) {
                $task['time_windows'] = [[
                    $order->time_window_start->timestamp,
                    $order->time_window_end->timestamp,
                ]];
            } elseif ($order->scheduled_at) {
                $start                = $order->scheduled_at->timestamp;
                $end                  = $order->scheduled_at->copy()->addHours(4)->timestamp;
                $task['time_windows'] = [[$start, $end]];
            }

            $skills = static::resolveSkills(
                $order->required_skills ?? [],
                $order->custom_fields ?? []
            );
            if (!empty($skills)) {
                $task['skills'] = $skills;
            }

            if ($order->orchestrator_priority !== null && $order->orchestrator_priority > 0) {
                $task['priority'] = (int) $order->orchestrator_priority;
            }

            return $task;
        })->values()->toArray();
    }

    /**
     * @deprecated Use buildRouteTasks(). Kept for older engine adapters.
     */
    public static function buildJobs(Collection $orders): array
    {
        return array_values(array_filter(
            static::buildRouteTasks($orders),
            fn (array $task) => empty($task['invalid'])
        ));
    }

    /**
     * Build normalized capacity-only tasks from Fleetbase orders.
     *
     * Capacity allocation does not require route stops. It only needs an order
     * demand vector plus optional skills, priority, and task limits.
     */
    public static function buildCapacityTasks(Collection $orders): array
    {
        return $orders->map(function (Order $order) {
            if (!$order->payload) {
                return [
                    'id'          => $order->public_id,
                    'description' => $order->public_id,
                    'invalid'     => true,
                    'reason'      => 'Order has no payload to compute capacity demand.',
                    'amount'      => [0, 0, 0, 0],
                ];
            }

            $task = [
                'id'          => $order->public_id,
                'description' => $order->public_id,
                'amount'      => static::computePayloadDemand($order),
                'service'     => static::resolveServiceTime($order),
            ];

            $skills = static::resolveSkills(
                $order->required_skills ?? [],
                $order->custom_fields ?? []
            );
            if (!empty($skills)) {
                $task['skills'] = $skills;
            }

            if ($order->orchestrator_priority !== null && $order->orchestrator_priority > 0) {
                $task['priority'] = (int) $order->orchestrator_priority;
            }

            return $task;
        })->values()->toArray();
    }

    /**
     * Return Fleetbase's canonical ordered stops for an order:
     * pickup, then waypoints by marker order, then dropoff.
     */
    public static function buildRouteStops(Order $order): array
    {
        return static::normalizeRouteStops(static::buildRouteStopCandidates($order));
    }

    protected static function buildRouteStopCandidates(Order $order): array
    {
        $payload = $order->payload;
        if (!$payload) {
            return [];
        }

        $stops = [];

        if ($payload->pickup) {
            $stops[] = ['role' => 'pickup', 'place' => $payload->pickup];
        }

        $waypointMarkers = method_exists($payload, 'relationLoaded') && $payload->relationLoaded('waypointMarkers')
            ? $payload->waypointMarkers
            : collect();
        if ($waypointMarkers->isNotEmpty()) {
            foreach ($waypointMarkers->sortBy('order')->values() as $index => $waypoint) {
                $stops[] = [
                    'role'          => 'waypoint',
                    'place'         => $waypoint->place,
                    'waypoint_id'   => $waypoint->public_id,
                    'waypoint_uuid' => $waypoint->uuid,
                    'order'         => $waypoint->order ?? $index,
                ];
            }
        } elseif (isset($payload->waypoints) && $payload->waypoints) {
            foreach ($payload->waypoints->values() as $index => $waypoint) {
                $stops[] = [
                    'role'  => 'waypoint',
                    'place' => $waypoint,
                    'order' => $index,
                ];
            }
        }

        if ($payload->dropoff) {
            $stops[] = ['role' => 'dropoff', 'place' => $payload->dropoff];
        }

        return $stops;
    }

    protected static function normalizeRouteStops(array $stops): array
    {
        return collect($stops)
            ->map(function (array $stop) {
                $coordinates = static::coordinatesFromPlace($stop['place'] ?? null);
                if (!$coordinates) {
                    return null;
                }

                $placeId   = data_get($stop['place'] ?? null, 'public_id');
                $placeUuid = data_get($stop['place'] ?? null, 'uuid');
                unset($stop['place'], $stop['waypoint_uuid']);

                $stop['location'] = $coordinates;
                // The place behind the stop, so stops at one place (a hub) can be grouped.
                if ($placeId !== null || $placeUuid !== null) {
                    $stop['place_id']   = $placeId;
                    $stop['place_uuid'] = $placeUuid;
                }

                return $stop;
            })
            ->filter()
            ->values()
            ->toArray();
    }

    protected static function resolveServiceTime(Order $order): int
    {
        $payload        = $order->payload;
        $waypointMarker = method_exists($payload, 'relationLoaded') && $payload->relationLoaded('waypointMarkers')
            ? $payload->waypointMarkers?->last()
            : null;

        return (int) (
            $waypointMarker?->service_time
            ?? $order->getMeta('service_time_seconds')
            ?? 300
        );
    }

    protected static function coordinatesFromPlace($place): ?array
    {
        $location = $place?->location;
        if (!$location) {
            return null;
        }

        $lng = $location->getLng();
        $lat = $location->getLat();

        if (!static::isValidCoordinate($lng, $lat)) {
            return null;
        }

        return [(float) $lng, (float) $lat];
    }

    protected static function isValidCoordinate($lng, $lat): bool
    {
        if (!is_numeric($lng) || !is_numeric($lat)) {
            return false;
        }

        $lng = (float) $lng;
        $lat = (float) $lat;

        return is_finite($lng)
            && is_finite($lat)
            && $lng >= -180
            && $lng <= 180
            && $lat >= -90
            && $lat <= 90;
    }

    /**
     * Build vehicles for vehicle-only allocation mode — no driver required.
     *
     * Uses vehicle.location as the start position (or its home hub with
     * `start_at = home_hub`). Skills and capacity are read from the vehicle
     * only. Used by the 'assign_vehicles' mode.
     */
    public static function buildVehiclesOnly(Collection $vehicles, array $options = []): array
    {
        return $vehicles->map(function (Vehicle $vehicle) use ($options) {
            $start    = ConsolidatedPickup::resolveStart($vehicle, $options, 'never');
            $location = $start['location'];
            if (!$location) {
                return null;
            }
            $entry = [
                'id'        => $vehicle->public_id,
                'driver_id' => null,
                'start'     => [$location->getLng(), $location->getLat()],
            ];
            static::addStartSource($entry, $start, $options);
            if ($vehicle->return_to_depot) {
                $entry['end'] = [$location->getLng(), $location->getLat()];
            }
            $entry['capacity'] = static::buildVehicleCapacity($vehicle);
            if ($vehicle->max_tasks !== null && $vehicle->max_tasks > 0) {
                $entry['max_tasks'] = (int) $vehicle->max_tasks;
            }
            if ($vehicle->time_window_start && $vehicle->time_window_end) {
                $entry['time_window'] = [
                    $vehicle->time_window_start->timestamp,
                    $vehicle->time_window_end->timestamp,
                ];
            }
            // ignore_vehicle_constraints: no vehicle skills (this mode has no driver).
            $skills = static::ignoresVehicleConstraints($options) ? [] : static::resolveSkills($vehicle->skills ?? [], $vehicle->custom_fields ?? []);
            if (!empty($skills)) {
                $entry['skills'] = $skills;
            }

            return $entry;
        })->filter()->values()->toArray();
    }

    /**
     * Build vehicles for driver+vehicle allocation mode.
     *
     * Uses driver.location as the start position, falling back to vehicle.location;
     * with `start_at = home_hub` the vehicle's home place comes first.
     * Capacity is read from the vehicle. Time windows prefer the driver's explicit
     * window, then the driver's active shift, then the vehicle's window.
     */
    public static function buildVehicles(Collection $vehicles, array $options = []): array
    {
        return $vehicles->map(function (Vehicle $vehicle) use ($options) {
            $driver = $vehicle->driver;
            // The driver's location, else the vehicle's; the home hub first with start_at = home_hub.
            $start         = ConsolidatedPickup::resolveStart($vehicle, $options);
            $startLocation = $start['location'];
            if (!$startLocation) {
                return null;
            }
            // --- Start position ---
            $entry = [
                'id'        => $vehicle->public_id,
                'driver_id' => $driver?->public_id,
                'start'     => [$startLocation->getLng(), $startLocation->getLat()],
            ];
            static::addStartSource($entry, $start, $options);
            // --- Return to depot (where the route started) ---
            if ($vehicle->return_to_depot) {
                $entry['end'] = [$startLocation->getLng(), $startLocation->getLat()];
            }

            // --- Multi-dimensional capacity ---
            $entry['capacity'] = static::buildVehicleCapacity($vehicle);

            // --- Max tasks ---
            if ($vehicle->max_tasks !== null && $vehicle->max_tasks > 0) {
                $entry['max_tasks'] = (int) $vehicle->max_tasks;
            }

            // --- Max travel time (seconds) ---
            $maxTravel = $driver?->max_travel_time ?? static::safeMeta($vehicle, 'max_travel_time_seconds');
            if ($maxTravel) {
                $entry['max_travel_time'] = (int) $maxTravel;
            }

            // --- Time window ---
            // Priority: driver.time_window_start/end columns → active shift → vehicle.time_window columns
            if ($driver?->time_window_start && $driver?->time_window_end) {
                $entry['time_window'] = [
                    $driver->time_window_start->timestamp,
                    $driver->time_window_end->timestamp,
                ];
            } else {
                $activeShift = $driver?->activeShiftFor(now());
                if ($activeShift) {
                    $entry['time_window'] = [
                        $activeShift->start_at->timestamp,
                        $activeShift->end_at->timestamp,
                    ];
                } elseif ($vehicle->time_window_start && $vehicle->time_window_end) {
                    $entry['time_window'] = [
                        $vehicle->time_window_start->timestamp,
                        $vehicle->time_window_end->timestamp,
                    ];
                }
            }

            // --- Skills (the driver's only with ignore_vehicle_constraints) ---
            $skills = array_values(array_unique(array_merge(
                static::ignoresVehicleConstraints($options) ? [] : static::resolveSkills($vehicle->skills ?? [], $vehicle->custom_fields ?? []),
                static::resolveSkills($driver?->skills ?? [], $driver?->custom_fields ?? [])
            )));
            if (!empty($skills)) {
                $entry['skills'] = $skills;
            }

            return $entry;
        })->filter()->values()->toArray();
    }

    /**
     * With `start_at = home_hub`, say where the entry starts: `start_source`
     * (home_hub or current_location) and `home_place_id` when it is the hub.
     * Without the option the entry keeps its old shape.
     */
    protected static function addStartSource(array &$entry, array $start, array $options): void
    {
        if (ConsolidatedPickup::startAt($options) !== ConsolidatedPickup::START_HOME_HUB) {
            return;
        }

        $entry['start_source']  = $start['source'];
        $entry['home_place_id'] = $start['place_id'];
    }

    /**
     * Build vehicles for non-geospatial capacity allocation.
     *
     * Unlike buildVehicles(), this intentionally does not require a vehicle or
     * driver location because no routing engine will be asked to calculate
     * travel distance or duration.
     */
    public static function buildCapacityVehicles(Collection $vehicles, array $options = []): array
    {
        $ignoreVehicle = static::ignoresVehicleConstraints($options);

        return $vehicles->map(function (Vehicle $vehicle) use ($ignoreVehicle) {
            $driver = $vehicle->driver;
            $entry  = [
                'id'        => $vehicle->public_id,
                'driver_id' => $driver?->public_id,
                'capacity'  => static::buildVehicleCapacity($vehicle),
            ];

            if ($vehicle->max_tasks !== null && $vehicle->max_tasks > 0) {
                $entry['max_tasks'] = (int) $vehicle->max_tasks;
            }

            $maxTravel = $driver?->max_travel_time ?? static::safeMeta($vehicle, 'max_travel_time_seconds');
            if ($maxTravel) {
                $entry['max_travel_time'] = (int) $maxTravel;
            }

            if ($driver?->time_window_start && $driver?->time_window_end) {
                $entry['time_window'] = [
                    $driver->time_window_start->timestamp,
                    $driver->time_window_end->timestamp,
                ];
            } elseif ($vehicle->time_window_start && $vehicle->time_window_end) {
                $entry['time_window'] = [
                    $vehicle->time_window_start->timestamp,
                    $vehicle->time_window_end->timestamp,
                ];
            }

            $skills = array_values(array_unique(array_merge(
                $ignoreVehicle ? [] : static::resolveSkills($vehicle->skills ?? [], $vehicle->custom_fields ?? []),
                static::resolveSkills($driver?->skills ?? [], $driver?->custom_fields ?? [])
            )));
            if (!empty($skills)) {
                $entry['skills'] = $skills;
            }

            return $entry;
        })->values()->toArray();
    }

    /**
     * The form two skills are compared in: case, spaces, hyphens and underscores
     * do not matter, so "Cold-chain", "cold chain" and "cold_chain" are one skill.
     */
    public static function skillKey(string $skill): string
    {
        return trim((string) preg_replace('/[\s\-_]+/', '_', strtolower(trim($skill))), '_');
    }

    /**
     * Resolve integer skill codes from a first-class skills array and/or custom fields.
     *
     * The skills array (from the new JSON column) contains string identifiers like
     * "cold_chain", "hazmat", "fragile". These are hashed to stable positive integers.
     * Custom fields that are boolean-true are also included for backwards compatibility.
     *
     * @param array $skills       String skill identifiers from the skills JSON column
     * @param array $customFields Custom fields array from HasCustomFields trait
     *
     * @return array<int>
     */
    public static function resolveSkills(array $skills, array $customFields = []): array
    {
        $codes = [];

        // First-class skills column: hash each string identifier to a stable integer
        foreach ($skills as $skill) {
            if (is_string($skill) && !empty($skill)) {
                $codes[] = abs(crc32(static::skillKey($skill))) % 2147483647 + 1;
            }
        }

        // Backwards-compatible custom fields: boolean-true fields treated as skills
        foreach ($customFields as $key => $value) {
            if ($value === true || $value === 'true' || $value === '1' || $value === 1) {
                $codes[] = abs(crc32(static::skillKey((string) $key))) % 2147483647 + 1;
            }
        }

        return array_values(array_unique($codes));
    }

    /**
     * @deprecated use resolveSkills() instead
     */
    protected static function extractSkillsFromCustomFields(array $customFields): array
    {
        return static::resolveSkills([], $customFields);
    }
}
