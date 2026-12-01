<?php

namespace Fleetbase\FleetOps\Http\Controllers\Api\v1;

use Fleetbase\FleetOps\Http\Controllers\Api\v1\Concerns\ResolvesFleetOpsApiResources;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Manifest;
use Fleetbase\FleetOps\Models\ManifestStop;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\Place;
use Fleetbase\FleetOps\Models\Waypoint;
use Fleetbase\FleetOps\Notifications\DriverWaypointRequested;
use Fleetbase\FleetOps\Support\DriverToken;
use Fleetbase\FleetOps\Support\Manifests\ManifestBuilder;
use Fleetbase\FleetOps\Support\Manifests\ManifestEvents;
use Fleetbase\FleetOps\Support\Manifests\ManifestStops;
use Fleetbase\FleetOps\Support\NavigatorSettings;
use Fleetbase\Http\Controllers\Controller;
use Fleetbase\Support\NotificationRegistry;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * POST /v1/orders/{id}/waypoint-requests — a driver asks dispatch to add a waypoint to a
 * customer's order (route optimisation phase 3).
 *
 * Off unless the organisation turned on `allowDriverAddOrderWaypoints` (403
 * `waypoint_requests_off`). It never changes the order: the request is stored for dispatch
 * to approve or turn down, and dispatch is told (DriverWaypointRequested, to whoever the
 * console's notification settings name).
 *
 * Stored as a `proposed` event in the history of the driver's manifest that holds the order
 * (`manifest_events`, `meta.change: order_waypoint`, `meta.status: pending`), beside the
 * route changes the driver proposes when the organisation holds them for approval, so
 * dispatch approves every driver proposal from one list.
 *
 * Body: where — `place` (a place id of the organisation's) or `latitude` + `longitude` with
 * an optional `name` and `address` — `after_waypoint` (the id of the order's place or
 * waypoint it should come after; optional) and `note` (why, up to 1000 characters).
 * Answers 202 `{pending: true, request_id, order, status: pending}`.
 */
class OrderWaypointRequestController extends Controller
{
    use ResolvesFleetOpsApiResources;

    public function create(string $id, Request $request)
    {
        try {
            $order = $this->resolveModel(Order::class, $id);
        } catch (ModelNotFoundException) {
            return response()->apiError('Order resource not found.', 404);
        }
        if (!$order instanceof Order) {
            return response()->apiError('Order resource not found.', 404);
        }

        if (!NavigatorSettings::allowsDriverAddOrderWaypoints($order->company_uuid)) {
            return response()->apiError('Your organisation does not take requests to add waypoints to orders from the app.', 403, ['code' => 'waypoint_requests_off']);
        }
        if (in_array($order->status, ManifestBuilder::TERMINAL_STATUSES, true)) {
            return response()->apiError('This order is finished.', 422, ['code' => 'order_finished']);
        }

        $note = $request->input('note');
        if ($note !== null && (!is_string($note) || mb_strlen($note) > 1000)) {
            return response()->apiError('note must be text, up to 1000 characters.', 422, ['code' => 'invalid_note']);
        }
        $note = is_string($note) && trim($note) !== '' ? trim($note) : null;

        // Where on the order it should go: after one of the order's own points.
        $afterWaypoint = $request->input('after_waypoint');
        $after         = null;
        if (is_string($afterWaypoint) && $afterWaypoint !== '') {
            $after = $this->orderPoint($order, $afterWaypoint);
            if (!$after) {
                return response()->apiError('after_waypoint is not one of this order\'s waypoints.', 422, ['code' => 'unknown_waypoint']);
            }
        }

        $driver = DriverToken::isPersonToken() ? DriverToken::driver() : null;
        [$place, $refusal] = ManifestStops::make()->placeFrom($request->only(['place', 'latitude', 'longitude', 'name', 'address']), $order->company_uuid, $driver);
        if ($refusal) {
            return response()->apiError($refusal[1], $refusal[2], ['code' => $refusal[0]]);
        }

        $manifest = $this->manifestOf($order, $driver);
        if (!$manifest) {
            return response()->apiError('This order is not on a route, so there is nowhere to keep the request.', 409, ['code' => 'no_route']);
        }

        $by    = ManifestEvents::requestSource();
        $event = ManifestEvents::record($manifest, 'proposed', $by, null, null, [
            'change'         => 'order_waypoint',
            'order'          => $order->uuid,
            'order_id'       => $order->public_id,
            'place'          => $place->uuid,
            'place_id'       => $place->public_id,
            'after_waypoint' => $after,
            'note'           => $note,
        ], [
            'meta' => ['status' => 'pending', 'change' => 'order_waypoint', 'order_id' => $order->public_id],
        ]);
        if (!$event) {
            return response()->apiError('The request could not be saved. Try again.', 500, ['code' => 'request_failed']);
        }

        try {
            NotificationRegistry::notify(DriverWaypointRequested::class, $order, [
                'request_id' => $event->uuid,
                'manifest_id' => $manifest->public_id,
                'driver'     => $driver?->name ?? $driver?->public_id,
                'address'    => $place->address ?: $place->name,
                'note'       => $note,
            ]);
        } catch (\Throwable $e) {
            Log::warning('Dispatch could not be told about a waypoint request.', ['order' => $order->public_id, 'error' => $e->getMessage()]);
        }

        return response()->json([
            'pending'    => true,
            'status'     => 'pending',
            'request_id' => $event->uuid,
            'order'      => $order->public_id,
            'place'      => ['id' => $place->public_id, 'name' => $place->name, 'address' => $place->address],
        ], 202);
    }

    /** The order's point named by a place or waypoint id, as `{role, place, waypoint}`. */
    protected function orderPoint(Order $order, string $id): ?array
    {
        $placeUuid = Place::where('company_uuid', $order->company_uuid)->where(fn ($q) => $q->where('public_id', $id)->orWhere('uuid', $id))->value('uuid');
        $waypoint  = Waypoint::where('payload_uuid', $order->payload_uuid)->where(fn ($q) => $q->where('public_id', $id)->orWhere('uuid', $id))->first();
        foreach (ManifestBuilder::make()->pointsFor($order, true) as $point) {
            if (($waypoint && $point['waypoint_uuid'] === $waypoint->uuid) || ($placeUuid && $point['place_uuid'] === $placeUuid)) {
                return ['role' => $point['role'], 'place' => $point['place_uuid'], 'waypoint' => $point['waypoint_uuid']];
            }
        }

        return null;
    }

    /** The open manifest holding the order's stops, else the driver's (or the order's driver's) for today. */
    protected function manifestOf(Order $order, ?Driver $driver): ?Manifest
    {
        $stop = ManifestStop::where('order_uuid', $order->uuid)
            ->whereHas('manifest', fn ($q) => $q->whereIn('status', Manifest::OPEN_STATUSES))
            ->orderByDesc('created_at')
            ->first();
        if ($stop) {
            return Manifest::where('uuid', $stop->manifest_uuid)->first();
        }

        $driver ??= $order->driver_assigned_uuid ? Driver::where('uuid', $order->driver_assigned_uuid)->first() : null;
        if (!$driver) {
            return null;
        }
        try {
            return ManifestBuilder::make()->ensureDay($driver, null, ManifestEvents::requestSource());
        } catch (\Throwable) {
            return null;
        }
    }
}
