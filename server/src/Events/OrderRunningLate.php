<?php

namespace Fleetbase\FleetOps\Events;

use Fleetbase\FleetOps\Models\Order;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * An order is running late, told once per order: it has not set off within the grace
 * period after its scheduled time (`late_departure`), or its estimated arrival at the
 * last stop is past the end of its time window by more than the grace period
 * (`eta_past_window`). Fired by `fleetops:process-operational-alerts`, whether or not
 * the operator's own late-departure alert is on, so other parts (the customer portal)
 * can tell the customer.
 */
class OrderRunningLate
{
    use Dispatchable;
    use SerializesModels;

    public const LATE_DEPARTURE  = 'late_departure';
    public const ETA_PAST_WINDOW = 'eta_past_window';

    public function __construct(public Order $order, public ?int $minutesLate = null, public string $reason = self::LATE_DEPARTURE)
    {
    }
}
