<?php

namespace Fleetbase\FleetOps\Jobs;

use Fleetbase\FleetOps\Events\OrderCanceled;
use Fleetbase\FleetOps\Flow\Activity;
use Fleetbase\FleetOps\Models\Order;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Fires OrderCanceled for an order from the queue, once the cancellation has committed.
 *
 * Replaces a queued closure (audit Q-3, see FireOrderDispatched). The activity
 * carrying the reason, when one was given, rides on the event as before, so the
 * canceled notifications read it.
 */
class FireOrderCanceled implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public function __construct(public string $orderUuid, public ?string $database = null, public ?Activity $activity = null)
    {
    }

    public function handle(): void
    {
        $order = Order::on($this->database)->withoutGlobalScopes()->where('uuid', $this->orderUuid)->first();
        if ($order) {
            $event           = new OrderCanceled($order);
            $event->activity = $this->activity;
            event($event);
        }
    }
}
