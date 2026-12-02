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
use Fleetbase\FleetOps\Support\Manifests\ManifestPins;
use Fleetbase\FleetOps\Support\Manifests\ManifestStops;
use Fleetbase\FleetOps\Support\Manifests\OrderWaypoints;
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
 * an optional `name` and `address` — `role` (pickup | dropoff, default dropoff), `items`
 * (ids of the order's items left or collected there), `new_items` (`[{name?, code?, photo?}]`,
 * photographed or scanned there; `photo` an uploaded file's id), `customer` (the order's
 * customer or one of its waypoints' customers), `after_stop_id` (the route stop it goes right
 * after; else where it fits best), `after_waypoint` (the id of the order's place or waypoint it
 * should come after; optional) and `note` (why, up to 1000 characters). A gap that would put a
 * drop-off before the order's pickup, or anything after its drop-off, is refused (422
 * `precedence`, with `stop_id`).
 *
 * When the organisation lets it apply at once (`driverOrderWaypointsNeedApproval` off) and the
 * place is inside its service areas (when it drew any) and dispatch has not locked the order's
 * waypoints: added to the order and the route at once, 201 with the manifest (as GET
 * manifests/{id}) and `added: {stop_id, waypoint_id, sequence, after_stop_id, added_duration_s,
 * added_distance_m, finish_at, was_finish_at}`; DELETE manifest-stops/{stop_id} undoes it until
 * the driver arrives. Otherwise 202 `{pending: true, request_id, manifest_id, order, status:
 * pending, why?}` (`why`: outside_service_area | order_locked); the driver withdraws it with
 * DELETE manifests/{manifest_id}/proposals/{request_id}.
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
        // resolveModel(Order::class) returns an Order or throws, so this only guards a change to it.
        // @codeCoverageIgnoreStart
        if (!$order instanceof Order) {
            return response()->apiError('Order resource not found.', 404);
        }
        // @codeCoverageIgnoreEnd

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

        $role = $request->input('role', 'dropoff');
        if (!in_array($role, OrderWaypoints::ROLES, true)) {
            return response()->apiError('role must be pickup or dropoff.', 422, ['code' => 'invalid_role']);
        }

        $waypoints = OrderWaypoints::make();
        $itemIds   = array_values(array_filter((array) $request->input('items', []), 'is_string'));
        $items     = $waypoints->itemsOf($order, $itemIds);
        if (count($items) !== count(array_unique($itemIds))) {
            return response()->apiError('items must be items of this order.', 422, ['code' => 'unknown_item']);
        }
        $newItems = [];
        foreach (array_slice((array) $request->input('new_items', []), 0, 20) as $item) {
            if (!is_array($item)) {
                continue;
            }
            $photo = is_string($item['photo'] ?? null) && $item['photo'] !== ''
                ? \Fleetbase\Models\File::where('company_uuid', $order->company_uuid)->where(fn ($q) => $q->where('public_id', $item['photo'])->orWhere('uuid', $item['photo']))->value('uuid')
                : null;
            $newItems[] = array_filter(['name' => $item['name'] ?? null, 'code' => is_string($item['code'] ?? null) ? $item['code'] : null, 'photo_uuid' => $photo], fn ($v) => $v !== null);
        }
        $customer = $waypoints->customerOf($order, $request->input('customer'));
        if ($request->filled('customer') && !$customer) {
            return response()->apiError('customer must be the order\'s customer or one of its waypoints\'.', 422, ['code' => 'unknown_customer']);
        }

        // Where on the order it should go: after one of the order's own points (asking only).
        $afterWaypoint = $request->input('after_waypoint');
        $after         = null;
        if (is_string($afterWaypoint) && $afterWaypoint !== '') {
            $after = $this->orderPoint($order, $afterWaypoint);
            if (!$after) {
                return response()->apiError('after_waypoint is not one of this order\'s waypoints.', 422, ['code' => 'unknown_waypoint']);
            }
        }

        $driver = DriverToken::isPersonToken() ? DriverToken::driver() : null;
        $manifest = $this->manifestOf($order, $driver);
        if (!$manifest) {
            return response()->apiError('This order is not on a route, so there is nowhere to keep the request.', 409, ['code' => 'no_route']);
        }

        // Where on the route: right after a stop (`after_stop_id`), else where it fits best.
        $stops    = ManifestStops::make();
        $bounds   = $waypoints->bounds($manifest, $order, $role);
        $minimum  = $stops->firstAllowedPosition($manifest);
        $afterId  = $request->input('after_stop_id');
        $position = null;
        $fit      = null;
        if (is_string($afterId) && $afterId !== '') {
            $position = $stops->positionAfter($manifest, $afterId);
            if ($position === null) {
                return response()->apiError('after_stop_id is not a waypoint on this route.', 422, ['code' => 'unknown_stop']);
            }
            if ($position < $minimum) {
                return response()->apiError('A new waypoint cannot go ahead of the waypoint locked next on your route.', 422, ['code' => 'locked_ahead']);
            }
            // The order's precedence: never before its pickup, never after its drop-off.
            if ($position < $bounds['min'] || $position > $bounds['max']) {
                $early = $position < $bounds['min'];
                $stop  = $early ? $bounds['min_stop'] : $bounds['max_stop'];

                return response()->apiError(
                    $early ? 'Pickup must come before drop-off: put this after ' . ($stop ? ManifestPins::nameOf($stop) : 'the pickup') . '.' : 'This order ends at ' . ($stop ? ManifestPins::nameOf($stop) : 'its drop-off') . ': put this before it.',
                    422,
                    ['code' => 'precedence', 'reason' => $early ? $bounds['min_reason'] : $bounds['max_reason'], 'stop_id' => $stop?->public_id, 'position' => $early ? $bounds['min'] : $bounds['max']]
                );
            }
        }
        // The place is made only once the request is known to be good.
        [$place, $refusal] = ManifestStops::make()->placeFrom($request->only(['place', 'latitude', 'longitude', 'name', 'address']), $order->company_uuid, $driver);
        if ($refusal) {
            return response()->apiError($refusal[1], $refusal[2], ['code' => $refusal[0]]);
        }

        $point = \Fleetbase\FleetOps\Support\Manifests\ManifestSequencer::pointOf($place);
        if ($point) {
            try {
                $fit = $stops->fit($manifest, $point, 0, null, $bounds);
            } catch (\Throwable $e) {
                Log::info('Where an order waypoint fits could not be worked out.', ['order' => $order->public_id, 'error' => $e->getMessage()]);
            }
        }
        $position ??= $fit['position'] ?? null;
        $gap        = $position !== null ? ($fit['gaps'][$position] ?? null) : null;

        // Dispatch decides when the organisation says so, the place is outside its service areas,
        // or dispatch locked the order's waypoints.
        $outside  = $point ? $waypoints->outsideServiceArea($point, $order->company_uuid) : null;
        $locked   = $waypoints->lockedByDispatch($manifest, $order);
        $by       = ManifestEvents::requestSource();
        $isDriver = $by === ManifestEvents::SOURCE_DRIVER;
        $ask      = !$isDriver ? false : (NavigatorSettings::driverOrderWaypointsNeedApproval($order->company_uuid) || $outside || $locked);
        $why      = $outside ? 'outside_service_area' : ($locked ? 'order_locked' : null);
        $afterStop = $position !== null && $position > 0 ? \Fleetbase\FleetOps\Models\ManifestStop::where('manifest_uuid', $manifest->uuid)->whereNotIn('status', [...\Fleetbase\FleetOps\Models\ManifestStop::DONE_STATUSES, 'arrived'])->orderBy('sequence')->orderBy('created_at')->skip($position - 1)->first() : null;

        if ($ask) {
            $event = ManifestEvents::record($manifest, 'proposed', $by, null, null, array_filter([
                'change'         => 'order_waypoint',
                'order'          => $order->uuid,
                'order_id'       => $order->public_id,
                'place'          => $place->uuid,
                'place_id'       => $place->public_id,
                'after_waypoint' => $after,
                'after_stop_id'  => is_string($afterId) && $afterId !== '' ? $afterId : $afterStop?->public_id,
                'position'       => $position,
                'role'           => $role,
                'items'          => array_map(fn ($e) => $e->public_id, $items) ?: null,
                'new_items'      => $newItems ?: null,
                'customer'       => $customer[0] ?? null,
                'customer_type'  => $customer[1] ?? null,
                'note'           => $note,
            ], fn ($v) => $v !== null), [
                'meta' => array_filter(['status' => 'pending', 'change' => 'order_waypoint', 'order_id' => $order->public_id, 'why' => $why, 'added_duration_s' => $gap['added_duration_s'] ?? null, 'added_distance_m' => $gap['added_distance_m'] ?? null], fn ($v) => $v !== null),
            ]);
            if (!$event) {
                return response()->apiError('The request could not be saved. Try again.', 500, ['code' => 'request_failed']);
            }
            $this->tellDispatch($order, $manifest, $driver, $place, $note, ['request_id' => $event->uuid]);

            return response()->json(array_filter([
                'pending'          => true,
                'status'           => 'pending',
                'request_id'       => $event->uuid,
                'manifest_id'      => $manifest->public_id,
                'order'            => $order->public_id,
                'why'              => $why,
                'service_area'     => $outside ? ['inside' => false, 'name' => $outside['name']] : null,
                'after_stop_id'    => $afterStop?->public_id,
                'added_duration_s' => $gap['added_duration_s'] ?? null,
                'added_distance_m' => $gap['added_distance_m'] ?? null,
                'place'            => ['id' => $place->public_id, 'name' => $place->name, 'address' => $place->address],
            ], fn ($v) => $v !== null), 202);
        }

        // Added at once: on the order and on the route, dispatch told.
        try {
            $stop = $waypoints->apply($manifest, $order, $place, ['role' => $role, 'items' => array_map(fn ($e) => $e->uuid, $items), 'new_items' => $newItems, 'customer' => $customer, 'note' => $note], $position, $by, array_filter([
                'added_duration_s' => $gap['added_duration_s'] ?? null,
                'added_distance_m' => $gap['added_distance_m'] ?? null,
            ], fn ($v) => $v !== null));
        } catch (\Throwable $e) {
            Log::warning('A waypoint could not be added to an order.', ['order' => $order->public_id, 'error' => $e->getMessage()]);
            $stop = null;
        }
        if (!$stop) {
            return response()->apiError('The waypoint could not be added. The order is unchanged.', 500, ['code' => 'add_waypoint_failed']);
        }
        $this->tellDispatch($order, $manifest, $driver, $place, $note, ['applied' => true]);

        $manifest = Manifest::where('uuid', $stop->manifest_uuid)->first() ?? $manifest;
        $previous = \Fleetbase\FleetOps\Models\ManifestStop::where('manifest_uuid', $manifest->uuid)->where('sequence', (int) $stop->sequence - 1)->first();

        return app(ManifestController::class)->show($manifest->public_id)->additional(['added' => array_filter([
            'stop_id'          => $stop->public_id,
            'waypoint_id'      => \Fleetbase\FleetOps\Models\Waypoint::where('uuid', $stop->waypoint_uuid)->value('public_id'),
            'sequence'         => (int) $stop->sequence,
            'after_stop_id'    => $previous?->public_id,
            'added_duration_s' => $gap['added_duration_s'] ?? null,
            'added_distance_m' => $gap['added_distance_m'] ?? null,
            'finish_at'        => $gap['finish_at'] ?? null,
            'was_finish_at'    => $fit['finish_at'] ?? null,
        ], fn ($v) => $v !== null)])->response()->setStatusCode(201);
    }

    /** Dispatch hears of it: asked for, or added at once. */
    protected function tellDispatch(Order $order, Manifest $manifest, ?Driver $driver, Place $place, ?string $note, array $extra): void
    {
        try {
            NotificationRegistry::notify(DriverWaypointRequested::class, $order, array_merge([
                'manifest_id' => $manifest->public_id,
                'driver'      => $driver?->name ?? $driver?->public_id,
                'address'     => $place->address ?: $place->name,
                'note'        => $note,
            ], $extra));
        } catch (\Throwable $e) {
            Log::warning('Dispatch could not be told about a waypoint added to an order.', ['order' => $order->public_id, 'error' => $e->getMessage()]);
        }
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
