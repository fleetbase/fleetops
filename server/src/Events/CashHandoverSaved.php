<?php

namespace Fleetbase\FleetOps\Events;

use Fleetbase\FleetOps\Models\CashHandover;
use Illuminate\Foundation\Bus\Dispatchable;

/**
 * A cash hand-over was written: a driver handed cash in, the depot confirmed or counted it,
 * or questioned it. Dispatched by the model on every save, so no path that changes a
 * hand-over is missed (`$handover->wasChanged('status')` says whether its status moved).
 *
 * Fleet-Ops itself does nothing with it. Ledger, when installed, posts each confirmed
 * hand-in as a journal entry (driver float to cash in transit, a difference to cash over
 * and short) and takes it back if the hand-in is questioned afterwards.
 */
class CashHandoverSaved
{
    use Dispatchable;

    public function __construct(public CashHandover $handover)
    {
    }
}
