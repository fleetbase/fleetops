<?php

namespace Fleetbase\FleetOps\Events;

use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Order;
use Illuminate\Foundation\Bus\Dispatchable;

/**
 * A driver said they took (or, with `collected` null, did not take after all) the cash an
 * order asks for (`POST /v1/orders/{id}/cash-collected`).
 *
 * Fleet-Ops itself does nothing with it. It is for extensions that keep the books on
 * cash on delivery: Ledger, when installed, posts the cash to the driver's float. Nothing
 * listens when no such extension is installed.
 *
 *   order      the order
 *   collected  what the order's meta now says (`amount`, `due`, `currency`, `at`, ...), or null
 *   driver     the driver who said so, when a driver did
 */
class CashCollected
{
    use Dispatchable;

    public function __construct(public Order $order, public ?array $collected = null, public ?Driver $driver = null)
    {
    }
}
