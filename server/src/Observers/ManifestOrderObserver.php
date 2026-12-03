<?php

namespace Fleetbase\FleetOps\Observers;

use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Support\Manifests\ManifestBuilder;
use Fleetbase\FleetOps\Support\Manifests\ManifestEvents;
use Fleetbase\FleetOps\Support\Manifests\ManifestStopSync;
use Illuminate\Support\Facades\Log;

/**
 * Keeps drivers' manifests following their orders.
 *
 * An order given to a driver (on create or later), dispatched, rescheduled, taken off a
 * driver, canceled or deleted has its stops added to or taken off the driver's manifest
 * for the day (ManifestBuilder::placeOrder). Any other status change lets the stops follow
 * the order flow (ManifestStopSync::syncOrder).
 *
 * Registered beside OrderObserver by ManifestHooks. Nothing here may fail an order save.
 */
class ManifestOrderObserver
{
    public function created(Order $order): void
    {
        if ($order->driver_assigned_uuid) {
            $this->place($order);
        }
    }

    public function updated(Order $order): void
    {
        if ($order->wasChanged('driver_assigned_uuid') || $order->wasChanged('scheduled_at') || ($order->wasChanged('status') && $this->placesOnChange($order))) {
            $this->place($order);

            return;
        }

        if ($order->wasChanged('status')) {
            try {
                ManifestStopSync::make()->syncOrder($order, ManifestEvents::SOURCE_ORDER_FLOW);
            } catch (\Throwable $e) {
                Log::warning('Manifest sync after an order status change failed', ['order' => $order->public_id, 'error' => $e->getMessage()]);
            }
        }
    }

    public function deleted(Order $order): void
    {
        $this->place($order);
    }

    public function restored(Order $order): void
    {
        if ($order->driver_assigned_uuid) {
            $this->place($order);
        }
    }

    /** Dispatched (stops are made sure of), or finished (stops come off or complete). */
    protected function placesOnChange(Order $order): bool
    {
        return $order->status === 'dispatched' || ManifestStopSync::make()->finishedState($order) !== null;
    }

    protected function place(Order $order): void
    {
        try {
            ManifestBuilder::make()->placeOrder($order, ManifestEvents::requestSource());
        } catch (\Throwable $e) {
            Log::warning('Manifest stops did not follow an order change', ['order' => $order->public_id, 'error' => $e->getMessage()]);
        }
    }
}
