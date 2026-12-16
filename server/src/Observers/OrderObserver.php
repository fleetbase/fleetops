<?php

namespace Fleetbase\FleetOps\Observers;

use Fleetbase\FleetOps\Models\Entity;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\Payload;
use Fleetbase\FleetOps\Models\TrackingNumber;
use Fleetbase\FleetOps\Models\TrackingStatus;
use Fleetbase\FleetOps\Models\Waypoint;
use Fleetbase\FleetOps\Support\LiveCacheService;
use Fleetbase\FleetOps\Support\OrderConfig\OrderConfigTriggers;
use Fleetbase\FleetOps\Support\OrderRepricing;
use Fleetbase\FleetOps\Support\TrackingPublisher;
use Fleetbase\Support\ApiModelCache;
use Illuminate\Support\Facades\Cache;

class OrderObserver
{
    /**
     * Deletion timestamps captured while an order is being restored, keyed by order uuid.
     * Restoring clears the order's deleted_at before "restored" fires, so the timestamp the
     * children were deleted with is read in "restoring" and used once the restore succeeds.
     *
     * @var array<string, string>
     */
    protected static array $restoringFrom = [];

    /**
     * Handle the Order "created" event.
     *
     * @return void
     */
    public function created(Order $order)
    {
        $this->invalidateCache($order);

        OrderConfigTriggers::fire($order, OrderConfigTriggers::ORDER_CREATED);
    }

    /**
     * Handle the Order "saving" event.
     *
     * Records when the order was given to the driver it has: stamped whenever the
     * assigned driver changes, on create as on update, and cleared when it has none.
     */
    public function saving(Order $order): void
    {
        if ($order->isDirty('driver_assigned_uuid')) {
            $order->driver_assigned_at = $order->driver_assigned_uuid ? now() : null;
        }
    }

    /**
     * Handle the Order "updating" event.
     *
     * This event is fired before the order is persisted to the database.
     * It is used to mutate attributes as part of the same update operation
     * without triggering additional save cycles.
     *
     * @param Order $order The order being updated
     */
    public function updating(Order $order): void
    {
        $this->ensureOrderStarted($order);
    }

    /**
     * Handle the Order "updated" event.
     *
     * @return void
     */
    public function updated(Order $order)
    {
        $order->setDriverLocationAsPickup();

        if ($order->wasChanged('driver_assigned_uuid')) {
            // The driver taken off the order hears about it, whether it was unassigned or reassigned.
            $previousDriverUuid = $order->getOriginal('driver_assigned_uuid');
            if ($previousDriverUuid) {
                $order->notifyDriverUnassigned($previousDriverUuid);
            }

            if (!$order->silentDriverAssignment) {
                $order->notifyDriverAssigned();
            }
        }

        $this->invalidateCache($order);

        // Public tracking channels follow status, assignment and ETA changes.
        app(TrackingPublisher::class)->orderChanged($order);

        // The customer gets the live tracking link when the order starts, if the organization
        // asked for it. Queued and sent once per order; it never holds up or fails the start.
        if ($order->wasChanged('started') && $order->started) {
            try {
                if (\Fleetbase\FleetOps\Support\NavigatorSettings::autoSendsTrackingLink($order->company_uuid)) {
                    \Fleetbase\FleetOps\Jobs\SendTrackingLinkOnStart::dispatch((string) $order->uuid);
                }
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Could not queue the live tracking link', ['order' => $order->public_id, 'error' => $e->getMessage()]);
            }
        }

        if ($order->wasChanged('status')) {
            // A completed order is priced again from what actually happened, when its config's
            // pricing policy asks for it. This comes first, so triggers see the final price.
            OrderRepricing::settle($order);

            // A finished job keeps what it paid its driver, worked out now by their pay plan.
            if (in_array($order->status, \Fleetbase\FleetOps\Support\DriverPayCalculator::FINISHED, true)) {
                try {
                    \Fleetbase\FleetOps\Support\DriverPayCalculator::record($order);
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::warning('Could not record driver pay', ['order' => $order->public_id, 'error' => $e->getMessage()]);
                }
            }

            // A completed, failed or canceled order's chat moves under "Finished orders" in the driver app.
            if (in_array($order->status, ['completed', 'failed', 'canceled'], true)) {
                try {
                    \Fleetbase\FleetOps\Support\OrderChat::markFinished($order);
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::warning('Could not mark the order chat finished', ['order' => $order->public_id, 'error' => $e->getMessage()]);
                }
            }

            $this->runStatusTriggers($order);
        }
    }

    /**
     * Run the config's triggers for the order's new status: the actions of the activity it
     * reached, then `order.completed` or `order.canceled` when it reached one of those.
     */
    protected function runStatusTriggers(Order $order): void
    {
        $config = $order->currentConfig();
        if (!$config) {
            return;
        }

        $completed = $config->getCompletedActivity()?->code;
        $canceled  = $config->getCanceledActivity()?->code;
        $activity  = $config->getActivityByCode((string) $order->status);

        OrderConfigTriggers::activity($order, $activity);

        if ($order->status === $completed) {
            OrderConfigTriggers::fire($order, OrderConfigTriggers::ORDER_COMPLETED);
        } elseif ($order->status === $canceled) {
            OrderConfigTriggers::fire($order, OrderConfigTriggers::ORDER_CANCELED);
        }
    }

    /**
     * Handle the Order "deleted" event.
     *
     * @return void
     */
    public function deleted(Order $order)
    {
        if ($order->isIntegratedVendorOrder()) {
            $order->facilitator->provider()->callback('onOrderDeleted', $order);
        }

        $this->cascadeDelete($order);
        $this->invalidateCache($order);
    }

    /**
     * Handle the Order "restoring" event: remember when the order was deleted.
     */
    public function restoring(Order $order): void
    {
        if ($order->uuid && $order->deleted_at) {
            static::$restoringFrom[$order->uuid] = $order->fromDateTime($order->deleted_at);
        }
    }

    /**
     * Handle the Order "restored" event: bring back the children deleted with the order.
     */
    public function restored(Order $order): void
    {
        $deletedAt = static::$restoringFrom[$order->uuid] ?? null;
        unset(static::$restoringFrom[$order->uuid]);

        if ($deletedAt) {
            $this->cascadeRestore($order, $deletedAt);
        }

        $this->invalidateCache($order);
    }

    /**
     * Soft-deletes what belongs to the order: its tracking number and, unless another live
     * order shares it, its payload with the payload's entities and waypoints and their
     * tracking numbers, plus every one of those tracking numbers' statuses. Children are
     * stamped with the order's own deleted_at so a restore can find exactly those rows.
     */
    protected function cascadeDelete(Order $order): void
    {
        $deletedAt = $order->fromDateTime($order->deleted_at ?? $order->freshTimestamp());
        $tree      = $this->childTree($order, Payload::query(), Entity::query(), Waypoint::query());

        if ($tree['payload']) {
            Payload::where('uuid', $tree['payload'])->update(['deleted_at' => $deletedAt]);
            Entity::whereIn('uuid', $tree['entities'])->update(['deleted_at' => $deletedAt]);
            Waypoint::whereIn('uuid', $tree['waypoints'])->update(['deleted_at' => $deletedAt]);
        }

        $trackingNumbers = TrackingNumber::where(fn ($query) => $query->whereIn('uuid', $tree['tracking_numbers'])->orWhereIn('owner_uuid', $tree['owners']))->pluck('uuid')->all();
        TrackingStatus::whereIn('tracking_number_uuid', $trackingNumbers)->update(['deleted_at' => $deletedAt]);
        TrackingNumber::whereIn('uuid', $trackingNumbers)->update(['deleted_at' => $deletedAt]);

        $this->invalidateChildApiCaches($order);
    }

    /**
     * Restores the children cascadeDelete() removed: the rows of the same tree whose
     * deleted_at matches the order's. Children deleted on their own beforehand carry
     * a different timestamp and stay deleted.
     */
    protected function cascadeRestore(Order $order, string $deletedAt): void
    {
        $trashed = fn (string $model) => $model::onlyTrashed()->where('deleted_at', $deletedAt);
        $tree    = $this->childTree($order, $trashed(Payload::class), $trashed(Entity::class), $trashed(Waypoint::class));

        $trackingNumbers = $trashed(TrackingNumber::class)->where(fn ($query) => $query->whereIn('uuid', $tree['tracking_numbers'])->orWhereIn('owner_uuid', $tree['owners']))->pluck('uuid')->all();
        $trashed(TrackingNumber::class)->whereIn('uuid', $trackingNumbers)->update(['deleted_at' => null]);
        $trashed(TrackingStatus::class)->whereIn('tracking_number_uuid', $trackingNumbers)->update(['deleted_at' => null]);

        if ($tree['payload']) {
            $trashed(Payload::class)->where('uuid', $tree['payload'])->update(['deleted_at' => null]);
            $trashed(Entity::class)->whereIn('uuid', $tree['entities'])->update(['deleted_at' => null]);
            $trashed(Waypoint::class)->whereIn('uuid', $tree['waypoints'])->update(['deleted_at' => null]);
        }

        $this->invalidateChildApiCaches($order);
    }

    /**
     * The cascades write their tables without model events, so invalidate the API
     * caches of every table they touch.
     */
    protected function invalidateChildApiCaches(Order $order): void
    {
        foreach ([Payload::class, Entity::class, Waypoint::class, TrackingNumber::class, TrackingStatus::class] as $modelClass) {
            ApiModelCache::invalidateModelCache(new $modelClass(), $order->company_uuid);
        }
    }

    /**
     * Collects the uuids under an order from the given payload, entity and waypoint
     * queries. The payload is left out when another live order still references it.
     *
     * @return array{payload: ?string, entities: array, waypoints: array, tracking_numbers: array, owners: array}
     */
    protected function childTree(Order $order, $payloads, $entities, $waypoints): array
    {
        $tree = ['payload' => null, 'entities' => [], 'waypoints' => [], 'tracking_numbers' => [$order->tracking_number_uuid], 'owners' => [$order->uuid]];

        $shared  = $order->payload_uuid && Order::where('payload_uuid', $order->payload_uuid)->where('uuid', '!=', $order->uuid)->exists();
        $payload = $order->payload_uuid && !$shared ? $payloads->where('uuid', $order->payload_uuid)->first() : null;

        if ($payload) {
            $children = $entities->where('payload_uuid', $payload->uuid)->get(['uuid', 'tracking_number_uuid'])
                ->concat($waypoints->where('payload_uuid', $payload->uuid)->get(['uuid', 'tracking_number_uuid']));

            $tree['payload']          = $payload->uuid;
            $tree['entities']         = $children->whereInstanceOf(Entity::class)->pluck('uuid')->all();
            $tree['waypoints']        = $children->whereInstanceOf(Waypoint::class)->pluck('uuid')->all();
            $tree['tracking_numbers'] = array_merge($tree['tracking_numbers'], [$payload->pickup_tracking_number_uuid, $payload->dropoff_tracking_number_uuid, $payload->return_tracking_number_uuid], $children->pluck('tracking_number_uuid')->all());
            $tree['owners']           = array_merge($tree['owners'], $children->pluck('uuid')->all());
        }

        $tree['tracking_numbers'] = array_values(array_filter($tree['tracking_numbers']));

        return $tree;
    }

    /**
     * Invalidate relevant cache tags for live endpoints.
     *
     * @param Order|null $order Optional order to invalidate specific tracker cache
     */
    protected function invalidateCache(?Order $order = null): void
    {
        LiveCacheService::invalidateMultiple(['orders', 'routes', 'coordinates'], $order?->company_uuid);

        // Invalidate order-specific tracker cache if order is provided
        if ($order && $order->uuid) {
            Cache::forget("order:{$order->uuid}:tracker");
        }
    }

    /**
     * Detects when an order has just transitioned to the "started" status
     * and initializes start-related fields.
     *
     * This method should be called during the "updating" lifecycle event
     * to ensure that the changes are persisted as part of the same database
     * update and do not trigger additional observer events.
     *
     * An order is considered "started" when:
     * - The "status" attribute is being changed in the current update
     * - The previous status was not "started"
     * - The new status is "started"
     *
     * When these conditions are met, the order's start timestamp and
     * started flag are set if they have not already been initialized.
     *
     * @param Order $order The order being evaluated for a start transition
     */
    protected function ensureOrderStarted(Order $order): void
    {
        if (
            $order->isDirty('status')
            && $order->getOriginal('status') === 'dispatched'
            && $order->status === 'started'
        ) {
            // Only set defaults if not explicitly provided
            if (is_null($order->started_at)) {
                $order->started_at = now();
            }

            if (!$order->started) {
                $order->started = true;
            }
        }
    }
}
