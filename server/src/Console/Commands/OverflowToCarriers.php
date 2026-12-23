<?php

namespace Fleetbase\FleetOps\Console\Commands;

use Fleetbase\FleetOps\Support\CarrierOverflow;
use Illuminate\Console\Command;

/**
 * Runs the overflow rules once: orders nobody of one's own took go to a
 * carrier, or wait for a dispatcher's yes when they cost more than the
 * rule may spend.
 */
class OverflowToCarriers extends Command
{
    protected $signature = 'fleetops:overflow-to-carriers';

    protected $description = 'Sends orders nobody took to carriers, by the overflow rules.';

    public function handle(): int
    {
        $done = CarrierOverflow::run();
        $this->info("Booked {$done['booked']}, proposed {$done['proposed']}, could not place {$done['unplaced']}.");

        return Command::SUCCESS;
    }
}
