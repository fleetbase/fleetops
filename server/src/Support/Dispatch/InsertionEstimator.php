<?php

namespace Fleetbase\FleetOps\Support\Dispatch;

use Fleetbase\FleetOps\Models\Manifest;
use Fleetbase\FleetOps\Models\ManifestStop;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Support\Manifests\ManifestSequencer;
use Fleetbase\FleetOps\Support\Manifests\ManifestStops;
use Fleetbase\FleetOps\Support\Routing\MatrixProvider;
use Fleetbase\LaravelMysqlSpatial\Types\Point;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Where a late order fits best on routes that are already planned, one answer per driver.
 *
 * Each route is priced by ManifestStops::fit, the same pricing a driver's own added stop
 * gets: every gap after the stop the driver is at and after the stops locked at the head
 * of the route, costed as drive time added on the organisation's road matrix (straight
 * line when it has none, and the answer says so), plus a heavy charge for making a later
 * stop late for its window. An order is priced with all its stops, together and in their
 * own order (ManifestStops::fitOrder); a single point with `fit`.
 */
class InsertionEstimator
{
    /**
     * The cheapest insertion on each route, cheapest first, one entry per driver.
     *
     * @param Collection<int, Manifest> $manifests open routes, with `driver` and `vehicle` loaded
     *
     * @return array<int, array{manifest_id: string, driver_id: ?string, driver_name: ?string, vehicle_id: ?string, status: string, position: int, after_stop_id: ?string, added_duration_s: int, added_distance_m: int, added_late_s: int, extra_km: float, extra_minutes: float, measured: string, stop_count: int}>
     */
    public function bestFit(Order $order, Collection $manifests): array
    {
        $point = $this->orderPoint($order);
        if (!$point) {
            return [];
        }

        $candidates = [];
        foreach ($manifests as $manifest) {
            $fit = $this->fitOrder($manifest, $order);
            if (!$fit) {
                continue;
            }

            $candidates[] = [
                'manifest_id'      => $manifest->public_id,
                'number'           => $manifest->internal_id ?? $manifest->public_id,
                'driver_id'        => $manifest->driver?->public_id,
                'driver_name'      => $manifest->driver?->name,
                'vehicle_id'       => $manifest->vehicle?->public_id,
                'vehicle_name'     => $manifest->vehicle?->display_name,
                'status'           => $manifest->status,
                'position'         => (int) $fit['position'],
                'after_stop_id'    => $fit['after']?->public_id,
                'added_duration_s' => (int) $fit['added_duration_s'],
                'added_distance_m' => (int) $fit['added_distance_m'],
                'added_late_s'     => (int) $fit['added_late_s'],
                'extra_km'         => round($fit['added_distance_m'] / 1000, 2),
                'extra_minutes'    => round($fit['added_duration_s'] / 60, 1),
                'measured'         => $fit['measured'],
                'stop_count'       => (int) $manifest->stop_count,
            ];
        }

        usort($candidates, fn (array $a, array $b) => [$a['added_late_s'] > 0, $a['added_duration_s'], $a['added_distance_m']] <=> [$b['added_late_s'] > 0, $b['added_duration_s'], $b['added_distance_m']]);

        // A driver with two open routes that day is offered once, on the cheaper.
        $seen = [];

        return array_values(array_filter($candidates, function (array $candidate) use (&$seen) {
            $key = $candidate['driver_id'] ?? $candidate['manifest_id'];
            if (isset($seen[$key])) {
                return false;
            }

            return $seen[$key] = true;
        }));
    }

    /**
     * The best gap on one route (ManifestStops::fit), or null when it cannot be priced.
     */
    public function fit(Manifest $manifest, Point $point): ?array
    {
        try {
            return ManifestStops::make()->fit($manifest, $point);
        } catch (\Throwable $e) {
            Log::warning('A route could not be priced for an insertion', ['manifest' => $manifest->public_id, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * The best place for all the order's stops on one route, or null when it cannot be priced.
     */
    public function fitOrder(Manifest $manifest, Order $order): ?array
    {
        try {
            $fit = ManifestStops::make()->fitOrder($manifest, $order);
        } catch (\Throwable $e) {
            Log::warning('A route could not be priced for an insertion', ['manifest' => $manifest->public_id, 'error' => $e->getMessage()]);

            return null;
        }
        $run = $fit['runs'][$fit['position']];

        return [
            ...$run,
            'after'    => $fit['stops'][$fit['position'] - 1] ?? null,
            'measured' => $fit['measured'],
        ];
    }

    /**
     * Of many routes, the few that pass closest to the order's drop-off, in a straight line:
     * worth pricing by road when only the best is asked for.
     *
     * @param Collection<int, Manifest> $manifests with `stops.place` loaded
     *
     * @return Collection<int, Manifest>
     */
    public function closest(Order $order, Collection $manifests, int $most = 3): Collection
    {
        $point = $this->orderPoint($order);
        if (!$point) {
            return collect();
        }

        return $manifests
            ->map(fn (Manifest $manifest) => [$manifest, $manifest->stops
                ->reject(fn (ManifestStop $stop) => in_array($stop->status, ManifestStop::DONE_STATUSES, true))
                ->map(fn (ManifestStop $stop) => ManifestSequencer::pointOf($stop->place))
                ->filter()
                ->map(fn (Point $at) => MatrixProvider::metres($at, $point))
                ->min()])
            ->filter(fn (array $row) => $row[1] !== null)
            ->sortBy(fn (array $row) => $row[1])
            ->take($most)
            ->map(fn (array $row) => $row[0])
            ->values();
    }

    /**
     * What taking the order off the route it is on now saves (ManifestStops::saving, the
     * same pricing as fit), so a move can be weighed: what it adds there against what it
     * saves here. Null when it is on no route, or the route cannot be priced.
     *
     * @return array{manifest_id: string, driver_id: ?string, minutes_saved: float, km_saved: float, saved_duration_s: int, saved_distance_m: int, saved_late_s: int, measured: ?string}|null
     */
    public function source(Order $order, ?Manifest $manifest): ?array
    {
        if (!$manifest) {
            return null;
        }

        try {
            $saving = ManifestStops::make()->saving($manifest, $order->uuid);
        } catch (\Throwable $e) {
            Log::warning('A route could not be priced for a removal', ['manifest' => $manifest->public_id, 'error' => $e->getMessage()]);

            return null;
        }
        if (!$saving) {
            return null;
        }

        return [
            'manifest_id'      => $manifest->public_id,
            'driver_id'        => $manifest->driver?->public_id,
            'minutes_saved'    => round($saving['saved_duration_s'] / 60, 1),
            'km_saved'         => round($saving['saved_distance_m'] / 1000, 2),
            'saved_duration_s' => $saving['saved_duration_s'],
            'saved_distance_m' => $saving['saved_distance_m'],
            'saved_late_s'     => $saving['saved_late_s'],
            'measured'         => $saving['measured'],
        ];
    }

    /**
     * Where the order would be visited: its drop-off, or its last waypoint.
     */
    public function orderPoint(Order $order): ?Point
    {
        $order->loadMissing(['payload.dropoff', 'payload.waypoints']);
        $place = $order->payload?->dropoff ?? $order->payload?->waypoints?->last();

        return $place ? ManifestSequencer::pointOf($place) : null;
    }
}
