<?php

namespace Fleetbase\FleetOps\Jobs;

use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Support\DeliveryAttempts;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Runs when the time an organisation gives dispatch to answer a failed delivery is up. An
 * attempt dispatch (or the driver) already settled is left alone; one still waiting falls back
 * to trying again later, and the driver is told.
 */
class ApplyDeliveryAttemptFallback implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public $tries = 1;

    public function __construct(public string $orderUuid, public string $attemptId)
    {
    }

    public function handle(): bool
    {
        $order = Order::withoutGlobalScopes()->where('uuid', $this->orderUuid)->with(['payload', 'driverAssigned'])->first();
        if (!$order) {
            return false;
        }

        // The order's organisation, as a request for it would have it.
        session(['company' => $order->company_uuid]);

        return (bool) DeliveryAttempts::make()->fallback($order, $this->attemptId);
    }
}
