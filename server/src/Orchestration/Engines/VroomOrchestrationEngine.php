<?php

namespace Fleetbase\FleetOps\Orchestration\Engines;

use Fleetbase\FleetOps\Orchestration\Contracts\OrchestrationEngineInterface;
use Fleetbase\FleetOps\Orchestration\Support\ConsolidatedPickup;
use Fleetbase\FleetOps\Orchestration\Support\OrchestrationPayloadBuilder;
use Fleetbase\FleetOps\Orchestration\Support\RouteMetrics;
use Fleetbase\FleetOps\Support\Routing\HostPolicy;
use Fleetbase\Models\Setting;
use Fleetbase\Support\HostedRouting;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * VroomOrchestrationEngine.
 *
 * Self-contained VROOM integration for the FleetOps Orchestrator Workbench.
 * This engine does NOT depend on the optional `fleetbase/vroom` extension —
 * it communicates directly with the VROOM HTTP API using the same base URI
 * and API-key convention that the extension uses, so the two are compatible
 * when both are installed.
 *
 * Resolution order for configuration:
 *
 *   1. Company-level setting  — organization override
 *   2. System-level setting   — admin default
 *   3. Environment/config fallback
 *   4. Fleetbase Hosted Routing — when the host is the hosted service, the
 *      install's hosted routing key (system `valhalla` setting, stored by
 *      `php artisan routing:register`)
 *   5. No key                 — requests are sent without an api_key parameter
 *      (works for self-hosted VROOM instances that do not require auth)
 *
 *   Base URI (default: Fleetbase Hosted Routing, vroom.routing.fleetbase.io)
 *   and endpoint mode follow the same precedence, with endpoint mode
 *   controlling whether requests are posted to `/solve` or directly to the
 *   configured binary host. With no mode set it is `binary` for the hosted
 *   service and `saas` for any other host.
 *
 *   Timeout:  `VROOM_TIMEOUT` env (default 30 s)
 *
 * In `saas` mode the endpoint is `POST {base_uri}/solve` (e.g. verso-optim.com);
 * in `binary` mode it is `POST {base_uri}`, as in the fleetbase/vroom extension.
 */
class VroomOrchestrationEngine implements OrchestrationEngineInterface
{
    /**
     * Arrivals below this (2001-09-09) are offsets from the route start, not unix timestamps.
     */
    protected const ABSOLUTE_TIMESTAMP_THRESHOLD = 1000000000;

    /**
     * Fleetbase Hosted Routing's VROOM service, the default host (as in the fleetbase/vroom extension).
     */
    public const HOSTED_VROOM_HOST = 'https://vroom.routing.fleetbase.io';

    /**
     * The company whose VROOM settings apply to the current allocation run.
     * Resolved from the orders so queued runs work without a company session.
     */
    protected ?string $companyUuid = null;

    public function getName(): string
    {
        return 'VROOM';
    }

    public function getIdentifier(): string
    {
        return 'vroom';
    }

    /**
     * Run the VROOM VRP solver.
     *
     * Constructs a VROOM-format payload from the normalized route tasks/vehicles
     * produced by OrchestrationPayloadBuilder, calls the VROOM HTTP API, and
     * maps the response back to the standard OrchestrationEngineInterface result
     * shape.
     *
     * @throws \RuntimeException if the VROOM API is unreachable or returns an error
     */
    public function allocate(Collection $orders, Collection $vehicles, array $options = []): array
    {
        $this->companyUuid = data_get($orders->first(), 'company_uuid');

        if (($options['allocation_strategy'] ?? null) === 'capacity_only') {
            return $this->allocateCapacityOnly($orders, $vehicles, $options);
        }

        $tasks         = OrchestrationPayloadBuilder::buildRouteTasks($orders);
        $vroomVehicles = OrchestrationPayloadBuilder::buildVehicles($vehicles, $options);
        $pickupsFirst  = ConsolidatedPickup::enabled($options);

        [$routeTasks, $invalidTasks] = $this->partitionRouteTasks($tasks);

        if (empty($routeTasks)) {
            return $this->mergeInvalidTasks([
                'assignments' => [],
                'unassigned'  => [],
                'summary'     => [],
            ], $invalidTasks);
        }

        // ignore_vehicle_constraints: no capacity on the vehicles and no amounts on
        // the jobs (buildVehicles() already left the vehicles' own skills out).
        $ignoreVehicle = OrchestrationPayloadBuilder::ignoresVehicleConstraints($options);
        if ($ignoreVehicle) {
            $routeTasks = array_map(function (array $task) {
                unset($task['amount']);

                return $task;
            }, $routeTasks);
        }

        $jobIdReverse = [];
        $profile      = $options['profile'] ?? env('VROOM_PROFILE', 'driving');

        // Pickups first: every order with a pickup is loaded before the route's first
        // drop-off. When all of them load at one hub, every vehicle drives there first
        // and VROOM plans the deliveries from the hub (see loadAtHub()).
        $hub      = $pickupsFirst ? $this->sharedPickupLocation($routeTasks) : null;
        $approach = [];
        if ($hub) {
            $vroomVehicles = $this->loadAtHub($vroomVehicles, $hub, $approach);
        }

        // Map normalized vehicle entries to VROOM vehicle objects.
        // The 'driver_id' key is not part of the VROOM spec — we carry it in
        // a description field and use it when mapping results back.
        $vroomPayload = [
            'jobs'      => [],
            'shipments' => [],
            'vehicles'  => array_map(function (array $v) use ($profile, $ignoreVehicle) {
                $vehicle = [
                    'id'          => crc32($v['id']), // VROOM requires integer IDs
                    'description' => json_encode(['vehicle_id' => $v['id'], 'driver_id' => $v['driver_id']]),
                    'start'       => $v['solver_start'] ?? $v['start'],
                ];
                if (!$ignoreVehicle) {
                    $vehicle['capacity'] = $v['capacity'];
                }
                if ($profile) {
                    $vehicle['profile'] = $profile;
                }
                if (isset($v['end'])) {
                    $vehicle['end'] = $v['end'];
                }
                if (isset($v['time_window'])) {
                    $vehicle['time_window'] = $v['time_window'];
                }
                if (isset($v['skills'])) {
                    $vehicle['skills'] = $v['skills'];
                }
                if (isset($v['max_tasks'])) {
                    $vehicle['max_tasks'] = $v['max_tasks'];
                }
                if (isset($v['max_travel_time'])) {
                    $vehicle['max_travel_time'] = $v['max_travel_time'];
                }

                return $vehicle;
            }, $vroomVehicles),
            'options' => [
                'g' => $options['geometry'] ?? false,
            ],
        ];

        $loaded = [];
        foreach ($routeTasks as $task) {
            if ($pickupsFirst && $this->loadsFirst($task)) {
                $job = $this->mapTaskToLoadedJob($task, $jobIdReverse);
                if ($job) {
                    $vroomPayload['jobs'][]  = $job;
                    $loaded[$task['id']]     = true;
                }

                continue;
            }

            if (count($task['stops']) > 1) {
                $shipment = $this->mapTaskToShipment($task, $jobIdReverse);
                if ($shipment) {
                    $vroomPayload['shipments'][] = $shipment;
                }

                continue;
            }

            $job = $this->mapTaskToVroomJob($task, $jobIdReverse);
            if ($job) {
                $vroomPayload['jobs'][] = $job;
            }
        }

        if (empty($vroomPayload['jobs'])) {
            unset($vroomPayload['jobs']);
        }
        if (empty($vroomPayload['shipments'])) {
            unset($vroomPayload['shipments']);
        }

        $result = $this->callVroom($vroomPayload);
        $mapped = $this->mapVroomResponse($result, $jobIdReverse);
        if ($pickupsFirst) {
            $mapped = $this->placePickupsFirst($mapped, $result, $orders, $vroomVehicles, $loaded, $hub, $approach);
        }

        return $this->mergeInvalidTasks($mapped, $invalidTasks);
    }

    /**
     * Whether a task is loaded before the route's deliveries under pickups_first:
     * it has a pickup and at least one other stop.
     */
    protected function loadsFirst(array $task): bool
    {
        return count($task['stops'] ?? []) > 1 && ($task['stops'][0]['role'] ?? null) === 'pickup';
    }

    /**
     * The one pickup location every loaded task shares, as [lng, lat], or null
     * when they load at several places (or none load at all).
     */
    protected function sharedPickupLocation(array $routeTasks): ?array
    {
        $locations = [];
        foreach ($routeTasks as $task) {
            if ($this->loadsFirst($task)) {
                $location                                                        = $task['stops'][0]['location'];
                $locations[sprintf('%.5f,%.5f', $location[0], $location[1])]     = $location;
            }
        }

        return count($locations) === 1 ? reset($locations) : null;
    }

    /**
     * Start every vehicle at the hub. The drive there from where the vehicle
     * really starts (its approach) is measured, kept in $approach by vehicle id,
     * and taken off the start of its time window, so VROOM checks the
     * deliveries' time windows from the moment the vehicle can be at the hub.
     * `start` keeps the real start; VROOM gets the hub.
     */
    protected function loadAtHub(array $vroomVehicles, array $hub, array &$approach): array
    {
        foreach ($vroomVehicles as &$vehicle) {
            $leg = RouteMetrics::measure(
                [$vehicle['start'][1], $vehicle['start'][0]],
                [['order_id' => '_hub', 'lat' => $hub[1], 'lng' => $hub[0]]],
                0
            );
            $approach[$vehicle['id']] = ['distance' => $leg['distance'], 'duration' => $leg['duration'], 'timed' => isset($vehicle['time_window'])];

            $vehicle['solver_start'] = $hub;
            if (isset($vehicle['time_window'])) {
                $vehicle['time_window'][0] = min($vehicle['time_window'][0] + $leg['duration'], $vehicle['time_window'][1]);
            }
        }

        return $vroomVehicles;
    }

    /**
     * A task loaded before the route starts delivering becomes a VROOM job at its
     * drop-off whose amount is a `delivery`: VROOM counts it on board from the
     * start, so the vehicle's capacity is checked against everything it loads,
     * which is what a pickups-first route carries after its last pickup.
     */
    protected function mapTaskToLoadedJob(array $task, array &$jobIdReverse): ?array
    {
        $stops = $task['stops'] ?? [];
        $last  = $stops[count($stops) - 1] ?? null;
        if (!$last || empty($last['location'])) {
            return null;
        }

        $orderId              = $task['id'];
        $intId                = crc32($orderId);
        $jobIdReverse[$intId] = $orderId;

        $job = [
            'id'          => $intId,
            'location'    => $last['location'],
            'description' => ($task['description'] ?? $orderId) . ' delivery',
        ];
        if (array_key_exists('amount', $task)) {
            $job['delivery'] = $task['amount'];
        }

        $this->copyTaskFields($task, $job, ['service', 'time_windows', 'skills', 'priority']);

        return $job;
    }

    /**
     * Put each route's pickups ahead of its deliveries (VROOM planned the deliveries).
     *
     * With one hub the timings are VROOM's from the hub plus the drive there.
     * With several hubs VROOM planned the deliveries from the vehicle's start; a
     * route whose pickups are all at its start keeps VROOM's timings, any other
     * gets the loading tour in front and its timings cleared, so RouteMetrics
     * estimates the whole route, and the summary warns that its time windows were
     * checked without the loading tour.
     */
    protected function placePickupsFirst(array $result, array $vroomResult, Collection $orders, array $vroomVehicles, array $loaded, ?array $hub, array $approach): array
    {
        $assignments  = $result['assignments'];
        $ordersById   = $orders->keyBy('public_id');
        $vehiclesById = collect($vroomVehicles)->keyBy('id');
        $startTime    = now()->timestamp;
        $routeStarts  = [];
        foreach ($vroomResult['routes'] ?? [] as $route) {
            $vehicleId = json_decode($route['description'] ?? '{}', true)['vehicle_id'] ?? null;
            $startStep = collect($route['steps'] ?? [])->firstWhere('type', 'start');
            if ($vehicleId) {
                $routeStarts[$vehicleId] = $this->absoluteArrival($startStep['arrival'] ?? null, $startTime);
            }
        }

        $estimated = [];
        foreach (ConsolidatedPickup::routes($assignments) as $vehicleId => $indexes) {
            $pickups = [];
            foreach ($indexes as $i) {
                $orderId = $assignments[$i]['order_id'];
                $pickup  = isset($loaded[$orderId]) ? ConsolidatedPickup::pickupOf($ordersById->get($orderId)) : null;
                if ($pickup) {
                    $pickups[] = $pickup;
                }
            }
            if (!$pickups) {
                continue;
            }

            $vehicle = $vehiclesById->get($vehicleId);
            $start   = $vehicle ? [$vehicle['start'][1], $vehicle['start'][0]] : null;
            ConsolidatedPickup::stampRoute($assignments, $indexes, ConsolidatedPickup::orderPickups($start, $pickups));

            if ($hub) {
                $leg   = $approach[$vehicleId] ?? ['distance' => 0, 'duration' => 0, 'timed' => true];
                // Without a time window VROOM's timeline starts at the hub, so the drive there comes first.
                $shift = $leg['timed'] ? 0 : $leg['duration'];
                foreach ($indexes as $i) {
                    foreach (['distance' => 'distance', 'route_distance' => 'distance', 'duration' => 'duration', 'route_duration' => 'duration'] as $key => $part) {
                        if (isset($assignments[$i][$key])) {
                            $assignments[$i][$key] += $leg[$part];
                        }
                    }
                    if (isset($assignments[$i]['arrival'])) {
                        $assignments[$i]['arrival'] += $shift;
                    }
                    if (isset($assignments[$i]['pickup_position']) && isset($routeStarts[$vehicleId])) {
                        $assignments[$i]['pickup_arrival'] = $routeStarts[$vehicleId] + $shift;
                    }
                }
                continue;
            }

            if (ConsolidatedPickup::allAtStart($start, $pickups)) {
                foreach ($indexes as $i) {
                    if (isset($assignments[$i]['pickup_position'])) {
                        $assignments[$i]['pickup_arrival'] = $routeStarts[$vehicleId] ?? null;
                    }
                }
                continue;
            }

            $estimated[] = $vehicleId;
            foreach ($indexes as $i) {
                foreach (['arrival', 'duration', 'distance', 'route_distance', 'route_duration', 'pickup_arrival'] as $key) {
                    $assignments[$i][$key] = null;
                }
            }
        }

        $summary = $result['summary'] ?? [];
        if ($hub || $estimated) {
            // Route totals changed: RouteMetrics adds them up again.
            unset($summary['distance'], $summary['duration']);
        }
        $summary['pickups_first'] = [
            'enabled'           => true,
            'honoured'          => true,
            'loading'           => $hub ? 'single_hub' : 'per_route',
            'estimated_routes'  => $estimated,
        ];
        if ($estimated) {
            $summary['warnings']   = $summary['warnings'] ?? [];
            $summary['warnings'][] = [
                'code'        => 'pickups_first_loading_estimated',
                'vehicle_ids' => $estimated,
                'message'     => sprintf(
                    'VROOM planned the deliveries from each vehicle\'s start; on %d route(s) the drive to several pickup places was added before them, so their times are estimates and their time windows were not re-checked with it.',
                    count($estimated)
                ),
            ];
        }

        $result['assignments'] = $assignments;
        $result['summary']     = $summary;

        return $result;
    }

    protected function allocateCapacityOnly(Collection $orders, Collection $vehicles, array $options = []): array
    {
        $tasks         = OrchestrationPayloadBuilder::buildCapacityTasks($orders);
        $vroomVehicles = OrchestrationPayloadBuilder::buildCapacityVehicles($vehicles, $options);

        [$capacityTasks, $invalidTasks] = $this->partitionRouteTasks($tasks);

        if (empty($capacityTasks)) {
            return $this->mergeInvalidTasks([
                'assignments' => [],
                'unassigned'  => [],
                'summary'     => [
                    'engine'              => 'vroom',
                    'allocation_strategy' => 'capacity_only',
                ],
            ], $invalidTasks);
        }

        $jobIdReverse = [];
        $vroomPayload = $this->buildCapacityOnlyPayload($capacityTasks, $vroomVehicles, $options, $jobIdReverse);

        if (empty($vroomPayload['vehicles'])) {
            $vehiclePacking   = $this->resolveVehiclePacking($options);
            $vehicleFixedCost = $this->resolveVehicleFixedCost($options);

            return $this->mergeInvalidTasks([
                'assignments' => [],
                'unassigned'  => array_column($capacityTasks, 'id'),
                'summary'     => [
                    'engine'              => 'vroom',
                    'allocation_strategy' => 'capacity_only',
                    'vehicle_packing'     => $vehiclePacking,
                    'vehicle_fixed_cost'  => $vehiclePacking === 'minimize_vehicles' ? $vehicleFixedCost : null,
                    'assigned'            => 0,
                    'unassigned'          => count($capacityTasks),
                    'unassigned_reasons'  => array_map(fn (array $task) => [
                        'order_id' => $task['id'],
                        'reason'   => 'no_available_vehicle',
                    ], $capacityTasks),
                ],
            ], $invalidTasks);
        }

        $result = $this->mapVroomResponse($this->callVroom($vroomPayload), $jobIdReverse);

        // Capacity-only solves run on a uniform placeholder matrix, so VROOM's
        // timings are meaningless here; clear them so real estimates replace them.
        $result['assignments'] = array_map(
            fn (array $assignment) => array_merge($assignment, array_fill_keys(['arrival', 'duration', 'distance', 'route_distance', 'route_duration'], null)),
            $result['assignments']
        );
        unset($result['summary']['distance'], $result['summary']['duration']);

        $result['summary'] = array_merge($result['summary'] ?? [], [
            'engine'              => 'vroom',
            'allocation_strategy' => 'capacity_only',
            'vehicle_packing'     => $this->resolveVehiclePacking($options),
            'vehicle_fixed_cost'  => $this->resolveVehiclePacking($options) === 'minimize_vehicles' ? $this->resolveVehicleFixedCost($options) : null,
        ]);

        return $this->mergeInvalidTasks($result, $invalidTasks);
    }

    protected function buildCapacityOnlyPayload(array $capacityTasks, array $vroomVehicles, array $options, array &$jobIdReverse): array
    {
        $matrixSize      = count($capacityTasks) + 1;
        $profile         = $options['profile'] ?? 'capacity_only';
        $respectCapacity = !OrchestrationPayloadBuilder::ignoresVehicleConstraints($options) && (bool) ($options['respect_capacity'] ?? true);
        $respectSkills   = (bool) ($options['respect_skills'] ?? true);
        $vehiclePacking  = $this->resolveVehiclePacking($options);
        $fixedCost       = $this->resolveVehicleFixedCost($options);

        $vroomPayload = [
            'jobs'     => [],
            'vehicles' => array_map(function (array $v) use ($profile, $respectCapacity, $respectSkills, $vehiclePacking, $fixedCost) {
                $vehicle = [
                    'id'          => crc32($v['id']),
                    'description' => json_encode(['vehicle_id' => $v['id'], 'driver_id' => $v['driver_id'] ?? null]),
                    'profile'     => $profile,
                    'start_index' => 0,
                ];

                if ($vehiclePacking === 'minimize_vehicles') {
                    $vehicle['costs'] = ['fixed' => $fixedCost];
                }

                if ($respectCapacity) {
                    $vehicle['capacity'] = $v['capacity'];
                }
                if ($respectSkills && isset($v['skills'])) {
                    $vehicle['skills'] = $v['skills'];
                }

                foreach (['time_window', 'max_tasks', 'max_travel_time'] as $key) {
                    if (isset($v[$key])) {
                        $vehicle[$key] = $v[$key];
                    }
                }

                return $vehicle;
            }, $vroomVehicles),
            'matrices' => [
                $profile => [
                    'durations' => $this->buildUniformMatrix($matrixSize),
                    'distances' => $this->buildUniformMatrix($matrixSize),
                ],
            ],
            'options' => [
                'g' => false,
            ],
        ];

        foreach ($capacityTasks as $index => $task) {
            $orderId              = $task['id'];
            $intId                = crc32($orderId);
            $jobIdReverse[$intId] = $orderId;

            $job = [
                'id'             => $intId,
                'location_index' => $index + 1,
                'description'    => $task['description'] ?? $orderId,
            ];

            if ($respectCapacity) {
                $job['delivery'] = $task['amount'] ?? [0, 0, 0, 0];
            }
            if ($respectSkills && isset($task['skills'])) {
                $job['skills'] = $task['skills'];
            }

            $this->copyTaskFields($task, $job, ['priority']);
            $vroomPayload['jobs'][] = $job;
        }

        return $vroomPayload;
    }

    protected function resolveVehiclePacking(array $options): string
    {
        $packing = strtolower((string) ($options['vehicle_packing'] ?? 'minimize_vehicles'));

        return in_array($packing, ['minimize_vehicles', 'balanced', 'none'], true)
            ? $packing
            : 'minimize_vehicles';
    }

    protected function resolveVehicleFixedCost(array $options): int
    {
        return max(0, (int) ($options['vehicle_fixed_cost'] ?? 100000));
    }

    protected function buildUniformMatrix(int $size): array
    {
        $matrix = [];

        for ($row = 0; $row < $size; $row++) {
            $matrix[$row] = [];
            for ($column = 0; $column < $size; $column++) {
                $matrix[$row][$column] = $row === $column ? 0 : 1;
            }
        }

        return $matrix;
    }

    protected function partitionRouteTasks(array $tasks): array
    {
        $routeTasks   = [];
        $invalidTasks = [];

        foreach ($tasks as $task) {
            if (!empty($task['invalid'])) {
                $invalidTasks[] = $task;
                continue;
            }

            $routeTasks[] = $task;
        }

        return [$routeTasks, $invalidTasks];
    }

    /**
     * Map a VROOM API response to the standard OrchestrationEngineInterface shape.
     *
     * @param array $jobIdReverse Map of VROOM integer job ID → order public_id
     */
    protected function mapVroomResponse(array $vroomResult, array $jobIdReverse): array
    {
        $assignments = [];
        $startTime   = now()->timestamp;

        foreach ($vroomResult['routes'] ?? [] as $route) {
            $vehicleDesc = json_decode($route['description'] ?? '{}', true);
            $vehicleId   = $vehicleDesc['vehicle_id'] ?? null;
            $driverId    = $vehicleDesc['driver_id'] ?? null;
            $sequence    = 0;
            // Pickups seen on this route and not yet placed: order id => arrival.
            $openPickups = [];
            // Order id => [the delivery sequence its pickup comes just before, pickup arrival].
            $pickups     = [];

            foreach ($route['steps'] ?? [] as $step) {
                // A shipment's pickup is kept too: the manifest gets a stop for it, placed where
                // the solver put it among the other orders' deliveries, so its interleaving survives.
                if ($step['type'] === 'pickup') {
                    $orderId = $jobIdReverse[$step['id']] ?? null;
                    if ($orderId) {
                        $openPickups[$orderId] = $this->absoluteArrival($step['arrival'] ?? null, $startTime);
                    }
                    continue;
                }
                if (!in_array($step['type'], ['job', 'delivery'], true)) {
                    continue;
                }
                $orderId = $jobIdReverse[$step['id']] ?? null;
                if (!$orderId) {
                    continue;
                }
                $sequence++;
                foreach ($openPickups as $pickupOrderId => $pickupArrival) {
                    $pickups[$pickupOrderId] = [$sequence, $pickupArrival];
                }
                $openPickups = [];

                $assignments[] = [
                    'order_id'        => $orderId,
                    'vehicle_id'      => $vehicleId,
                    'driver_id'       => $driverId,
                    'sequence'        => $sequence,
                    // The pickup comes just before the delivery with this sequence (the
                    // order's own, or an earlier one when the solver interleaved).
                    'pickup_sequence' => $pickups[$orderId][0] ?? null,
                    'pickup_arrival'  => $pickups[$orderId][1] ?? null,
                    'arrival'         => $this->absoluteArrival($step['arrival'] ?? null, $startTime),
                    'duration'        => $step['duration'] ?? null,
                    'distance'        => $step['distance'] ?? null,
                    'route_distance'  => $route['distance'] ?? null,
                    'route_duration'  => $route['duration'] ?? null,
                ];
            }
        }

        $unassigned = array_map(
            fn ($u) => $jobIdReverse[$u['id']] ?? $u['id'],
            $vroomResult['unassigned'] ?? []
        );

        return [
            'assignments' => $assignments,
            'unassigned'  => array_values(array_unique($unassigned)),
            'summary'     => array_merge(['engine' => 'vroom'], $vroomResult['summary'] ?? []),
        ];
    }

    /**
     * VROOM reports arrivals on the timeline of the time windows it was given.
     * Without absolute windows that timeline starts at 0, so small values are
     * offsets from the start of the run rather than unix timestamps.
     */
    protected function absoluteArrival($arrival, int $startTime): ?int
    {
        if ($arrival === null) {
            return null;
        }

        return $arrival < self::ABSOLUTE_TIMESTAMP_THRESHOLD ? $startTime + (int) $arrival : (int) $arrival;
    }

    protected function mapTaskToVroomJob(array $task, array &$jobIdReverse): ?array
    {
        $stop = $task['stops'][0] ?? null;
        if (!$stop || empty($stop['location'])) {
            return null;
        }

        $orderId              = $task['id'];
        $intId                = crc32($orderId);
        $jobIdReverse[$intId] = $orderId;

        $vroomJob = [
            'id'          => $intId,
            'location'    => $stop['location'],
            'description' => $task['description'] ?? $orderId,
        ];

        $this->copyTaskFields($task, $vroomJob, ['service', 'amount', 'time_windows', 'skills', 'priority']);

        return $vroomJob;
    }

    protected function mapTaskToShipment(array $task, array &$jobIdReverse): ?array
    {
        $stops = $task['stops'] ?? [];
        $first = $stops[0] ?? null;
        $last  = $stops[count($stops) - 1] ?? null;

        if (!$first || !$last || empty($first['location']) || empty($last['location'])) {
            return null;
        }

        $orderId    = $task['id'];
        $pickupId   = crc32($orderId . ':pickup');
        $deliveryId = crc32($orderId . ':delivery');

        // One FleetOps assignment per order: the delivery step makes it, and the
        // pickup step's place in the route rides along on it (pickup_sequence).
        // Both ids, and unassigned entries, map back to the order public_id.
        $jobIdReverse[$pickupId]   = $orderId;
        $jobIdReverse[$deliveryId] = $orderId;

        $shipment = [
            'pickup' => [
                'id'          => $pickupId,
                'location'    => $first['location'],
                'description' => ($task['description'] ?? $orderId) . ' pickup',
            ],
            'delivery' => [
                'id'          => $deliveryId,
                'location'    => $last['location'],
                'description' => ($task['description'] ?? $orderId) . ' delivery',
            ],
        ];

        if (array_key_exists('service', $task)) {
            $shipment['delivery']['service'] = $task['service'];
        }
        if (array_key_exists('time_windows', $task)) {
            $shipment['delivery']['time_windows'] = $task['time_windows'];
        }

        $this->copyTaskFields($task, $shipment, ['amount', 'skills', 'priority']);

        return $shipment;
    }

    protected function copyTaskFields(array $task, array &$target, array $keys): void
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $task)) {
                $target[$key] = $task[$key];
            }
        }
    }

    protected function mergeInvalidTasks(array $result, array $invalidTasks): array
    {
        if (empty($invalidTasks)) {
            return $result;
        }

        $invalid = array_map(fn (array $task) => [
            'order_id' => $task['id'],
            'reason'   => $task['reason'] ?? 'Order has invalid route coordinates.',
        ], $invalidTasks);

        $result['unassigned'] = array_values(array_unique(array_merge(
            $result['unassigned'] ?? [],
            array_column($invalid, 'order_id')
        )));

        $summary             = $result['summary'] ?? [];
        $summary['invalid']  = array_values(array_merge($summary['invalid'] ?? [], $invalid));
        $result['summary']   = $summary;

        return $result;
    }

    protected function callVroom(array $vroomPayload): array
    {
        // ── Resolve connection config ─────────────────────────────────────────
        $baseUri      = $this->resolveVroomBaseUri();
        $endpointMode = $this->resolveVroomEndpointMode();
        $timeout      = (int) env('VROOM_TIMEOUT', 30);

        $apiKey = $this->resolveVroomApiKey();

        // Build the solve URL — append api_key as query param when present.
        $solveUrl = rtrim($baseUri, '/');
        if ($endpointMode !== 'binary') {
            $solveUrl .= '/solve';
        }
        if ($apiKey) {
            $solveUrl .= '?api_key=' . urlencode($apiKey);
        }

        // ── Call VROOM ────────────────────────────────────────────────────────
        try {
            $response = Http::timeout($timeout)->post($solveUrl, $vroomPayload);
        } catch (\Exception $e) {
            Log::error('[VroomOrchestrationEngine] HTTP request failed: ' . $e->getMessage());
            throw new \RuntimeException('VROOM allocation engine is unavailable: ' . $e->getMessage() . ' — ensure VROOM_HOST is reachable or switch to the built-in greedy engine.', 0, $e);
        }

        if (!$response->successful()) {
            throw new \RuntimeException('VROOM returned an error: HTTP ' . $response->status() . ' — ' . $response->body());
        }

        return $response->json();
    }

    protected function resolveVroomBaseUri(): string
    {
        $default = config('vroom.base_uri', env('VROOM_HOST', static::HOSTED_VROOM_HOST));

        return (string) $this->resolveVroomSetting('api_host', $this->hasConfiguredValue($default) ? $default : static::HOSTED_VROOM_HOST);
    }

    /**
     * The VROOM key, or for Fleetbase Hosted Routing with no VROOM key, the
     * install's hosted routing key.
     */
    protected function resolveVroomApiKey(): ?string
    {
        $apiKey = $this->resolveVroomSetting('api_key', config('vroom.api_key', env('VROOM_API_KEY')));
        if ($this->hasConfiguredValue($apiKey)) {
            return (string) $apiKey;
        }

        return HostedRouting::isHostedHost($this->resolveVroomBaseUri()) ? $this->resolveHostedRoutingKey() : null;
    }

    /**
     * The configured endpoint mode, or when none is set: `binary` for Fleetbase
     * Hosted Routing (one endpoint at the host itself), `saas` for any other host.
     */
    protected function resolveVroomEndpointMode(): string
    {
        $mode = $this->resolveVroomSetting('endpoint_mode', config('vroom.endpoint_mode', env('VROOM_ENDPOINT_MODE')));
        if (in_array($mode, ['saas', 'binary'], true)) {
            return $mode;
        }

        return HostedRouting::isHostedHost($this->resolveVroomBaseUri()) ? 'binary' : 'saas';
    }

    /**
     * The key core-api's `routing:register` stored in the system `valhalla`
     * setting (its registration is in `system.hosted-routing`). Used only when
     * that key belongs to Fleetbase Hosted Routing, so a key for the admin's own
     * Valhalla server is never sent to the hosted service.
     */
    protected function resolveHostedRoutingKey(): ?string
    {
        try {
            $valhalla = Setting::lookup(HostedRouting::VALHALLA_KEY, []);
            $valhalla = is_array($valhalla) ? $valhalla : [];
            $key      = data_get($valhalla, 'api_key');
            $host     = data_get($valhalla, 'api_host');
            $isHosted = $this->hasConfiguredValue($host) ? HostedRouting::isHostedHost((string) $host) : HostedRouting::registration() !== null;

            if ($isHosted && $this->hasConfiguredValue($key)) {
                return trim((string) $key);
            }
        } catch (\Throwable) {
            // Setting table may not exist in minimal installs — ignore
        }

        return null;
    }

    protected function resolveVroomSetting(string $key, $default = null)
    {
        try {
            $organizationSettings = Setting::lookupForCompany($this->companyUuid ?? session('company'), 'vroom', []);
            $organizationValue    = data_get($organizationSettings, $key);
            if ($this->hasConfiguredValue($organizationValue) && $this->organizationHostAllowed($organizationSettings)) {
                return $organizationValue;
            }

            $systemValue = data_get(Setting::lookup('vroom', []), $key);
            if ($this->hasConfiguredValue($systemValue)) {
                return $systemValue;
            }
        } catch (\Throwable) {
            // Setting table may not exist in minimal installs — ignore
        }

        return $default;
    }

    /**
     * An organization override whose host the server must not call (a private,
     * loopback or metadata address) is ignored as a whole (host, key and endpoint
     * mode), so the system server is used instead.
     */
    protected function organizationHostAllowed($organizationSettings): bool
    {
        $host = data_get($organizationSettings, 'api_host');
        if (!$this->hasConfiguredValue($host)) {
            return true;
        }

        $allowPrivateHosts = filter_var(config('vroom.allow_private_hosts', env('VROOM_ALLOW_PRIVATE_HOSTS', false)), FILTER_VALIDATE_BOOLEAN);

        return HostPolicy::allows((string) $host, $allowPrivateHosts);
    }

    protected function hasConfiguredValue($value): bool
    {
        if (is_string($value)) {
            return trim($value) !== '';
        }

        return $value !== null;
    }
}
