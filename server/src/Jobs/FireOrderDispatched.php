<?php

namespace Fleetbase\FleetOps\Jobs;

use Fleetbase\FleetOps\Events\OrderDispatched;
use Fleetbase\FleetOps\Models\Order;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Fires OrderDispatched for an order from the queue, once the dispatch has committed.
 *
 * A named job holding the order's uuid and connection replaces a queued closure
 * (audit Q-3): a closure payload breaks when the code that defined it changes
 * between dispatch and run (a deploy), and the event is then lost without a
 * listener ever running. The order is read again here, on the connection it was
 * written on (live or sandbox).
 */
class FireOrderDispatched implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public function __construct(public string $orderUuid, public ?string $database = null)
    {
    }

    public function handle(): void
    {
        $order = Order::on($this->database)->withoutGlobalScopes()->where('uuid', $this->orderUuid)->first();
        if ($order) {
            event(new OrderDispatched($order));
        }
    }
}
