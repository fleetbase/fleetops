<?php

namespace Fleetbase\FleetOps\Jobs;

use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Support\TrackingLinks;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Sends the customer the live tracking link once an order has started, when the
 * organization asked for it (Navigator settings). Queued, so starting an order never waits
 * on a text message; TrackingLinks::autoSend() sends at most once per order.
 */
class SendTrackingLinkOnStart implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public $tries = 1;

    public function __construct(public string $orderUuid)
    {
    }

    public function handle(): void
    {
        $order = Order::withoutGlobalScopes()->where('uuid', $this->orderUuid)->first();
        if ($order) {
            TrackingLinks::autoSend($order);
        }
    }
}
