<?php

namespace Fleetbase\FleetOps\Support\Manifests;

use Fleetbase\FleetOps\Events\WaypointCompleted;
use Fleetbase\FleetOps\Models\DriverBreak;
use Fleetbase\FleetOps\Models\FuelReport;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Observers\ManifestOrderObserver;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;

/**
 * Wires the manifest upkeep into the order lifecycle, from one line in the service
 * provider: the order observer, and a listener for a waypoint finished in the order flow.
 * Also the driver's own fuel and break stops: a fill-up logged finishes the fuel stop it
 * was made at, a break ended finishes the break stop (ManifestStops).
 */
class ManifestHooks
{
    public static function register(): void
    {
        Order::observe(ManifestOrderObserver::class);

        FuelReport::created(function (FuelReport $report) {
            ManifestStops::make()->afterFillUp($report);
        });
        DriverBreak::saved(function (DriverBreak $break) {
            if ($break->ended_at && ($break->wasChanged('ended_at') || $break->wasRecentlyCreated)) {
                ManifestStops::make()->afterBreak($break);
            }
        });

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
