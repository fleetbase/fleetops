<?php

namespace Fleetbase\FleetOps\Events;

use Fleetbase\FleetOps\Models\Order;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * The driver of an active order has come within reach of its next stop: within
 * 1,000 m, or about 10 minutes away at their current speed. Fired once per order and
 * stop from the driver's location updates (`Support\DriverApproachingStop`).
 *
 * `$place` is the stop being approached (a Place), `$distanceMeters` how far the
 * driver was from it, and `$etaSeconds` an estimate from the driver's speed, if known.
 */
class OrderDriverApproaching
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(public Order $order, public $place = null, public ?int $distanceMeters = null, public ?int $etaSeconds = null)
    {
    }
}
