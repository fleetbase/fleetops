<?php

namespace Fleetbase\FleetOps\Orchestration\Engines;

use Fleetbase\FleetOps\Orchestration\Contracts\OrchestrationEngineInterface;
use Fleetbase\FleetOps\Orchestration\Support\UnplacedDiagnosis;
use Illuminate\Support\Collection;

/**
 * GreedyOrchestrationEngine.
 *
 * A simple, dependency-free allocation engine that assigns orders to vehicles
 * without requiring an external routing service such as VROOM.
 *
 * Algorithm:
 *   1. Sort orders by priority (descending) then scheduled_at (ascending).
 *   2. For each order, skip the vehicles that cannot take it (see
 *      UnplacedDiagnosis::blocker()): not enough capacity left
 *      (`respect_capacity`, default on), missing required skills
 *      (`respect_skills`, default on), the driver's shift not overlapping the
 *      order's window, the vehicle's stop limit, and, with
 *      `allow_multi_order = false`, a vehicle that already has an order.
 *   3. Of the rest, take the nearest (Haversine distance from where the vehicle
 *      is now to the order pickup), then move the vehicle to the order's drop-off
 *      so its next order is measured from there.
 *
 * Options:
 *   allow_multi_order          bool, default true: a vehicle takes several orders; false means one each
 *   respect_capacity           bool, default true: weight (kg), volume (m³), pallets and parcels;
 *                              a dimension the vehicle has no capacity set for (0) is not checked
 *   respect_skills             bool, default true
 *   ignore_vehicle_constraints bool, default false: vehicle capacity and vehicle skills are not
 *                              applied (the driver's skills still are)
 *
 * An order no vehicle could take is listed in `summary.unassigned_reasons` with
 * one detail per vehicle saying why that vehicle could not take it.
 *
 * This engine is registered as 'greedy' in the OrchestrationEngineRegistry and is
 * used automatically when VROOM is unavailable or when the user explicitly
 * selects it in the orchestrator settings.
 */
class GreedyOrchestrationEngine implements OrchestrationEngineInterface
{
    public function getName(): string
    {
        return 'Greedy (built-in)';
    }

    public function getIdentifier(): string
    {
        return 'greedy';
    }

    /**
     * Run the greedy nearest-vehicle assignment.
     */
    public function allocate(Collection $orders, Collection $vehicles, array $options = []): array
    {
        $allowMulti = (bool) ($options['allow_multi_order'] ?? true);
        // Balance workload: the vehicle with the fewest orders so far takes the next, the nearest of those.
        $balance    = (bool) ($options['balance_workload'] ?? false);
        $diagnosis  = UnplacedDiagnosis::forEngine('greedy', [], array_merge($options, ['allow_multi_order' => $allowMulti]));

        // Sort orders: highest priority first, then earliest scheduled_at
        $sorted = $orders->sortBy([
            fn ($a, $b) => ($b->orchestrator_priority ?? 0) <=> ($a->orchestrator_priority ?? 0),
            fn ($a, $b) => ($a->scheduled_at ?? now()) <=> ($b->scheduled_at ?? now()),
        ])->values();

        // Build a mutable list of available vehicles with their current location
        // A vehicle is measured from where its route starts: the driver's or the
        // vehicle's location, or its home hub with start_at = home_hub.
        $vehiclePool = $vehicles->map(function ($vehicle) use ($diagnosis) {
            $profile = $diagnosis->vehicle($vehicle);

            return array_merge($profile, [
                'lat' => $profile['location'][0] ?? null,
                'lng' => $profile['location'][1] ?? null,
            ]);
        })->values()->toArray();

        $assignments = [];
        $unassigned  = [];
        $reasons     = [];

        foreach ($sorted as $order) {
            $profile   = $diagnosis->order($order);
            $pickupLat = data_get($order, 'payload.pickup.lat');
            $pickupLng = data_get($order, 'payload.pickup.lng');

            // Find the best vehicle: nearest of those the order fits
            $bestIdx  = null;
            $bestDist = PHP_INT_MAX;
            $details  = [];

            foreach ($vehiclePool as $idx => $v) {
                $blocker = $diagnosis->blocker($v, $profile);
                if ($blocker) {
                    $details[] = $diagnosis->detail($v, $blocker);
                    continue;
                }

                if ($v['lat'] === null || $v['lng'] === null) {
                    // Vehicle has no known location — eligible but deprioritised
                    if ($bestIdx === null) {
                        $bestIdx = $idx;
                    }
                    continue;
                }

                if ($pickupLat !== null && $pickupLng !== null) {
                    $dist = $this->haversineDistance($v['lat'], $v['lng'], (float) $pickupLat, (float) $pickupLng);
                } else {
                    $dist = 0; // No pickup location — treat as zero distance
                }

                $fewer = $balance && $bestIdx !== null && $v['assigned'] < $vehiclePool[$bestIdx]['assigned'];
                $same  = !$balance || $bestIdx === null || $v['assigned'] === $vehiclePool[$bestIdx]['assigned'];
                if ($fewer || ($same && $dist < $bestDist)) {
                    $bestDist = $dist;
                    $bestIdx  = $idx;
                }
            }

            if ($bestIdx === null) {
                $unassigned[] = $order->public_id;
                $reasons[]    = [
                    'order_id' => $order->public_id,
                    'reason'   => empty($details) ? 'no_available_vehicle' : UnplacedDiagnosis::overallReason($details, 'no_available_vehicle'),
                    'details'  => $details,
                ];
                continue;
            }

            $diagnosis->consume($vehiclePool[$bestIdx], $profile);
            $v = $vehiclePool[$bestIdx];

            $assignments[] = [
                'order_id'   => $order->public_id,
                'vehicle_id' => $v['id'],
                'driver_id'  => $v['driver_id'],
                'sequence'   => $v['assigned'],
                'arrival'    => null,
                'duration'   => null,
                'distance'   => $bestDist < PHP_INT_MAX ? (int) round($bestDist) : null,
            ];

            // Update vehicle's "current position" to the order dropoff so the
            // next order assigned to this vehicle is measured from the dropoff.
            if ($allowMulti) {
                $dropoffLat = data_get($order, 'payload.dropoff.lat');
                $dropoffLng = data_get($order, 'payload.dropoff.lng');
                if ($dropoffLat !== null && $dropoffLng !== null) {
                    $vehiclePool[$bestIdx]['lat'] = (float) $dropoffLat;
                    $vehiclePool[$bestIdx]['lng'] = (float) $dropoffLng;
                }
            }
        }

        $summary = [
            'engine'     => 'greedy',
            'assigned'   => count($assignments),
            'unassigned' => count($unassigned),
        ];
        if (!empty($reasons)) {
            $summary['unassigned_reasons'] = $reasons;
        }

        return [
            'assignments' => $assignments,
            'unassigned'  => $unassigned,
            'summary'     => $summary,
        ];
    }

    /**
     * Haversine distance in metres between two lat/lng points.
     */
    protected function haversineDistance(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $R    = 6371000;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a    = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return $R * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }
}
