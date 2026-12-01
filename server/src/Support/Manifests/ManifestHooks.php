<?php

namespace Fleetbase\FleetOps\Support\Manifests;

use Fleetbase\FleetOps\Events\WaypointCompleted;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Observers\ManifestOrderObserver;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;

/**
 * Wires the manifest upkeep into the order lifecycle, from one line in the service
 * provider: the order observer, and a listener for a waypoint finished in the order flow.
 */
class ManifestHooks
{
    public static function register(): void
    {
        Order::observe(ManifestOrderObserver::class);

        Event::listen(WaypointCompleted::class, function (WaypointCompleted $event) {
            $payloadUuid = $event->waypoint?->payload_uuid;
            if (!$payloadUuid) {
                return;
            }
            try {
                foreach (Order::where('payload_uuid', $payloadUuid)->get() as $order) {
                    ManifestStopSync::make()->syncOrder($order, ManifestEvents::SOURCE_ORDER_FLOW);
                }
            } catch (\Throwable $e) {
                Log::warning('Manifest sync after a waypoint completed failed', ['payload' => $payloadUuid, 'error' => $e->getMessage()]);
            }
        });
    }
}
