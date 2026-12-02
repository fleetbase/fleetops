<?php

namespace Fleetbase\FleetOps\Support\Manifests;

use Fleetbase\FleetOps\Flow\Activity;
use Fleetbase\FleetOps\Models\Manifest;
use Fleetbase\FleetOps\Models\ManifestStop;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Support\ManifestStopRole;
use Fleetbase\FleetOps\Support\ResolvesOrderServiceStops;
use Fleetbase\FleetOps\Support\Utils;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * One rule for the two lifecycles of a place on a route.
 *
 * A manifest stop and the order point it stands for are two records. They are kept in
 * step here, and only here, in both directions:
 *
 *   order → stop  (`syncOrder`, from the observers and on every read of a manifest)
 *     A point is done when the order flow says so: the order is completed; a waypoint's
 *     own tracking status is complete; on an order with several stops, the pickup's or
 *     drop-off's status is complete; on a plain pickup → drop-off order, the pickup is
 *     behind the driver once the order has moved past `started`. A point is also done once
 *     a later point of the same order is (a drop-off is never made before its pickup).
 *     Its stop is then completed.
 *
 *   stop → order  (`applyStopStatus`, from `PATCH v1/manifest-stops/{id}`)
 *     Nothing is applied while the order still waits for dispatch (409
 *     `order_not_dispatched`). Arriving and skipping change only the stop. Completing a stop whose point the order
 *     flow has not finished runs the order's own completing step at that point when the
 *     flow allows it with nothing more to capture. When it needs more — proof, an
 *     inspection, a step before it, the order not started — the completion is refused
 *     (409) with the reason, and the driver finishes the point in the order.
 *
 * Stops with no order (fuel, break, depot, custom) have no order flow; they are simply
 * marked.
 */
class ManifestStopSync
{
    use ResolvesOrderServiceStops;

    /** Order statuses at which a plain order's pickup is not yet behind the driver. */
    public const BEFORE_PICKUP_STATUSES = ['created', 'pending', 'assigned', 'dispatched', 'started', 'ready', 'pickup_ready', 'ready_for_pickup'];

    /** Orders being synced in this request, so completing an order from a stop does not loop. */
    protected static array $syncing = [];

    public static function make(): static
    {
        return app(static::class);
    }

    /**
     * 'completed', 'canceled' or null (still open), read through the order's config so a
     * flow with its own codes is understood.
     */
    public function finishedState(Order $order): ?string
    {
        $status = (string) $order->status;
        if (in_array($status, ['canceled', 'cancelled'], true)) {
            return 'canceled';
        }
        if ($status === 'completed') {
            return 'completed';
        }

        try {
            $config = $order->config();
            if ($config && $config->isTerminalActivityCode($status)) {
                return $config->getCanceledActivity()?->code === $status ? 'canceled' : 'completed';
            }
        } catch (\Throwable) {
        }

        return in_array($status, ManifestBuilder::TERMINAL_STATUSES, true) ? 'canceled' : null;
    }

    /* -- Order → stop ----------------------------------------------------------------- */

    /**
     * Complete the stops of an order whose points the order flow has finished. Returns the
     * number of stops completed.
     */
    public function syncOrder(Order $order, string $source = ManifestEvents::SOURCE_ORDER_FLOW): int
    {
        if (!$order->uuid || isset(static::$syncing[$order->uuid])) {
            return 0;
        }
        static::$syncing[$order->uuid] = true;

        try {
            $stops = ManifestStop::where('order_uuid', $order->uuid)
                ->whereIn('status', ['pending', 'arrived'])
                ->whereHas('manifest', fn ($query) => static::notHistory($query))
                ->get();
            if ($stops->isEmpty()) {
                return 0;
            }

            $fresh = Order::withTrashed()->where('uuid', $order->uuid)->first() ?? $order;
            $done  = $this->doneKeys($fresh, app(ManifestBuilder::class)->pointsFor($fresh, true));

            $count = 0;
            foreach ($stops as $stop) {
                if (!empty($done[ManifestBuilder::stopKey($stop)])) {
                    $this->mark($stop, 'completed', $source);
                    $count++;
                }
            }

            return $count;
        } catch (\Throwable $e) {
            Log::warning('Manifest stops could not follow their order', ['order' => $order->public_id, 'error' => $e->getMessage()]);

            return 0;
        } finally {
            unset(static::$syncing[$order->uuid]);
        }
    }

    /**
     * Manifests the order flow may still change: not cancelled, and not a past day's
     * (history stays as it was) unless that route is still being driven. A day of slack
     * covers timezones ahead of the server's.
     */
    public static function notHistory($query)
    {
        return $query->where('status', '!=', 'cancelled')
            ->where(fn ($q) => $q->whereNull('scheduled_date')
                ->orWhereDate('scheduled_date', '>=', now()->subDay()->toDateString())
                ->orWhere('status', 'in_progress'));
    }

    public static function isHistory(Manifest $manifest): bool
    {
        return $manifest->status === 'cancelled'
            || ($manifest->status !== 'in_progress' && $manifest->scheduled_date && $manifest->scheduled_date->toDateString() < now()->subDay()->toDateString());
    }

    /** Sync every order on a manifest (on read: catches what no event reported). */
    public function syncManifest(Manifest $manifest, string $source = ManifestEvents::SOURCE_ORDER_FLOW): void
    {
        if (static::isHistory($manifest)) {
            return;
        }

        $orderUuids = ManifestStop::where('manifest_uuid', $manifest->uuid)
            ->whereIn('status', ['pending', 'arrived'])
            ->whereNotNull('order_uuid')
            ->distinct()
            ->pluck('order_uuid');

        foreach ($orderUuids as $orderUuid) {
            $order = Order::withTrashed()->where('uuid', $orderUuid)->first();
            if ($order) {
                $this->syncOrder($order, $source);
            }
        }

        $manifest->refresh()->checkAndAutoComplete();
    }

    /**
     * Which of an order's points the order flow has finished, keyed as pointsFor() keys
     * them.
     *
     * @return array<string, bool>
     */
    public function doneKeys(Order $order, array $points): array
    {
        $state = $this->finishedState($order);
        $done  = [];
        foreach ($points as $point) {
            $done[$point['key']] = $state === 'completed';
        }
        if ($state !== null) {
            return $done;
        }

        $payload = $order->payload_uuid ? $order->payload()->first() : null;
        if (!$payload) {
            return $done;
        }

        $several = $this->payloadUsesServiceStopActivity($payload);
        foreach ($points as $point) {
            $role = $point['role'];
            if ($role === ManifestStopRole::RETURN) {
                $done[$point['key']] = in_array((string) $order->status, ['returned', 'returned_to_sender'], true);
                continue;
            }

            if ($several) {
                $serviceStop         = $this->serviceStopFor($payload, $point);
                $done[$point['key']] = $serviceStop ? $this->serviceStopIsComplete($order, $payload, $serviceStop) : false;
                continue;
            }

            $done[$point['key']] = $role === ManifestStopRole::PICKUP
                && ($order->started || $order->started_at)
                && !in_array((string) $order->status, static::BEFORE_PICKUP_STATUSES, true);
        }

        // A point is behind the driver once a later point of the same order is.
        $later = false;
        foreach (array_reverse($points) as $point) {
            if ($point['role'] === ManifestStopRole::RETURN) {
                continue;
            }
            if ($later) {
                $done[$point['key']] = true;
            } elseif ($done[$point['key']]) {
                $later = true;
            }
        }

        return $done;
    }

    /** The order flow's own stop (ResolvesOrderServiceStops) for one of our points. */
    protected function serviceStopFor($payload, array $point): ?array
    {
        return $this->payloadServiceStops($payload)->first(function (array $stop) use ($point) {
            if ($point['waypoint_uuid']) {
                return ($stop['waypoint'] ?? null)?->uuid === $point['waypoint_uuid'];
            }

            return ($stop['type'] ?? null) === $point['role'] && data_get($stop, 'place.uuid') === $point['place_uuid'];
        });
    }

    /* -- Stop → order ----------------------------------------------------------------- */

    /**
     * Arrive, complete or skip a stop.
     *
     * @return array{0: ManifestStop, 1: array|null} the stop, and the refusal when the
     *                                               order flow will not let it complete
     */
    public function applyStopStatus(ManifestStop $stop, string $status, ?string $source = null): array
    {
        $source ??= ManifestEvents::requestSource();

        // Nothing happens at an order's waypoint before the order is dispatched: no arrival,
        // no completion, no skip (409 `order_not_dispatched`). The order screen says the same.
        if ($stop->status !== $status && $stop->isOrderPoint()) {
            $refusal = $this->notDispatchedRefusal($stop, $status);
            if ($refusal) {
                return [$stop, $refusal];
            }
        }

        if ($status === 'completed' && $stop->status !== 'completed' && $stop->isOrderPoint()) {
            $refusal = $this->completeOrderPoint($stop);
            if ($refusal) {
                return [$stop, $refusal];
            }
            $stop->refresh();
        }

        if ($stop->status !== $status || $status === 'arrived') {
            $this->mark($stop, $status, $source);
        }

        return [$stop, null];
    }

    /**
     * The refusal for a stop whose order still waits for dispatch (Order::isAwaitingDispatch,
     * the rule the order activity endpoints use), or null. An order type that is never
     * dispatched is not held, and a canceled order's waypoint may still be skipped.
     */
    public function notDispatchedRefusal(ManifestStop $stop, string $status): ?array
    {
        $order = Order::withTrashed()->where('uuid', $stop->order_uuid)->first();
        if (!$order || !$order->isAwaitingDispatch()) {
            return null;
        }
        if ($status === 'skipped' && ($order->trashed() || $this->finishedState($order) === 'canceled')) {
            return null;
        }
        if ($order->config()?->allowsDispatch() === false) {
            return null;
        }

        return $this->refusal('order_not_dispatched', 'Order ' . $order->public_id . ' has not been dispatched yet. Its waypoints can be worked once dispatch sends it.', $order);
    }

    /** Change a stop's status through its model transition, with an event. */
    public function mark(ManifestStop $stop, string $status, string $source): void
    {
        $before = $stop->status;
        if ($before === $status && $status !== 'arrived') {
            return;
        }
        $manifestBefore = $stop->manifest?->status;

        match ($status) {
            'arrived'   => $stop->markArrived(),
            'completed' => $stop->markCompleted(),
            'skipped'   => $stop->markSkipped(),
            default     => $stop->update(['status' => $status]),
        };

        if ($before !== $status && $stop->manifest) {
            ManifestEvents::record($stop->manifest, ManifestEvents::TYPE_STOP_STATUS, $source, $stop, ['status' => $before], ['status' => $status]);
        }
        // The manifest started (first arrival) or finished (last stop) with it.
        if ($stop->manifest && $manifestBefore && $stop->manifest->status !== $manifestBefore) {
            ManifestEvents::record($stop->manifest, ManifestEvents::TYPE_STATUS, $source, null, ['status' => $manifestBefore], ['status' => $stop->manifest->status]);
        }
    }

    /**
     * Finish the order point behind a stop through the order's flow, or say why not.
     * Null when the point is (now) done.
     */
    protected function completeOrderPoint(ManifestStop $stop): ?array
    {
        $order = Order::withTrashed()->where('uuid', $stop->order_uuid)->first();
        if (!$order) {
            return null;
        }

        $state = $this->finishedState($order);
        if ($state === 'completed') {
            return null;
        }
        if ($state === 'canceled' || $order->trashed()) {
            return $this->refusal('order_canceled', 'Order ' . $order->public_id . ' was canceled; this waypoint can only be skipped.', $order);
        }

        $points = app(ManifestBuilder::class)->pointsFor($order, true);
        $key    = ManifestBuilder::stopKey($stop);
        $point  = collect($points)->firstWhere('key', $key);
        $done   = $this->doneKeys($order, $points);
        if (!$point || !empty($done[$key])) {
            // Done in the order flow, or a point the order no longer has: nothing to run.
            return null;
        }

        if (!$order->started && in_array((string) $order->status, ['created', 'dispatched'], true)) {
            return $this->refusal('order_not_started', 'Start order ' . $order->public_id . ' before completing its waypoints.', $order);
        }

        $payload = $order->payload()->first();
        $order->setRelation('payload', $payload);

        if ($point['role'] !== ManifestStopRole::PICKUP) {
            $pickup = collect($points)->firstWhere('role', ManifestStopRole::PICKUP);
            if ($pickup && empty($done[$pickup['key']]) && $payload && $this->payloadUsesServiceStopActivity($payload)) {
                return $this->refusal('pickup_first', 'Finish the pickup of order ' . $order->public_id . ' first.', $order);
            }
        }

        if ($payload && $this->payloadUsesServiceStopActivity($payload)) {
            $serviceStop = $this->serviceStopFor($payload, $point);
            if (!$serviceStop) {
                return null;
            }
            $waypoint = $serviceStop['waypoint'] ?? null;

            return $this->runCompletingStep($order, $this->nextActivitiesForServiceStop($order, $payload, $serviceStop), (bool) ($waypoint?->pod_required), function (Activity $activity) use ($order, $payload, $serviceStop) {
                $this->setPayloadCurrentServiceStop($payload, $serviceStop);
                $this->updateCurrentServiceStopActivity($order, $activity, $order->getLastLocation());
                $next = $this->advanceCurrentServiceStopDestination($order, $payload);
                if (!$next) {
                    $order->driverAssigned?->unassignCurrentJob();
                    $order->complete();
                }
            });
        }

        // A plain pickup → drop-off order: the pickup carries no step of its own.
        if ($point['role'] !== ManifestStopRole::DROPOFF) {
            return null;
        }

        $config = $order->config();
        if (!$config) {
            return null;
        }

        return $this->runCompletingStep($order, $config->nextActivity($order), false, function (Activity $activity) use ($order) {
            $location = $order->getLastLocation();
            $order->updateActivity($activity);
            foreach ($order->payload?->entities ?? [] as $entity) {
                $entity->insertActivity($activity, $location);
            }
            $order->driverAssigned?->unassignCurrentJob();
            $order->complete();
        });
    }

    /**
     * Run the order's next step at a point when it is the completing one and needs
     * nothing captured; otherwise the refusal that says what the order needs.
     */
    protected function runCompletingStep(Order $order, Collection $activities, bool $pointNeedsProof, callable $run): ?array
    {
        $completing = $activities->filter(fn ($activity) => Utils::isActivity($activity) && $activity->complete())->values();
        if ($completing->isEmpty()) {
            $next = $activities->first();

            return $this->refusal(
                'order_flow_required',
                $next ? 'Order ' . $order->public_id . ' has a step to do first: ' . ($next->get('status') ?: $next->get('code')) . '.' : 'Order ' . $order->public_id . ' has no step that completes this waypoint.',
                $order,
                $next?->get('code')
            );
        }

        /** @var Activity $activity */
        $activity = $completing->first();
        if ($pointNeedsProof || $order->pod_required || Utils::isTrue($activity->get('require_pod')) || Utils::isTrue($activity->get('pod_required'))) {
            return $this->refusal('proof_required', 'Order ' . $order->public_id . ' needs proof of delivery here. Complete it from the order.', $order, $activity->get('code'));
        }

        $config = $order->config();
        if ($config) {
            [$activity, $refusal] = $config->authorizeTransition($order, $activity, null);
            if ($refusal) {
                return $this->refusal('order_flow_refused', $refusal, $order, $activity->get('code'));
            }
        }

        try {
            static::$syncing[$order->uuid] = true;
            $run($activity);
        } catch (\Throwable $e) {
            Log::warning('Completing an order point from its manifest stop failed', ['order' => $order->public_id, 'error' => $e->getMessage()]);

            return $this->refusal('order_flow_failed', 'Order ' . $order->public_id . ' could not be updated: ' . $e->getMessage(), $order);
        } finally {
            unset(static::$syncing[$order->uuid]);
        }

        // The rest of the order's stops follow what just happened.
        $this->syncOrder($order->fresh() ?? $order);

        return null;
    }

    protected function refusal(string $code, string $message, Order $order, ?string $nextActivity = null): array
    {
        return array_filter([
            'code'          => $code,
            'error'         => $message,
            'order_id'      => $order->public_id,
            'next_activity' => $nextActivity,
        ], fn ($value) => $value !== null);
    }
}
