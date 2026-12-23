<?php

namespace Fleetbase\FleetOps\Console\Commands;

use Fleetbase\FleetOps\Support\SampleFleetMovement;
use Illuminate\Console\Command;

/**
 * Moves the sample drivers (see Support/SampleData) for the organizations using
 * the console now: a step every 10 seconds for a minute, then the scheduler runs
 * it again. Orders and positions are left as they are.
 */
class MoveSampleFleet extends Command
{
    protected $signature = 'fleetops:move-sample-fleet {--once : Move one step and stop}';

    protected $description = 'Move the sample drivers of organizations that are using the console';

    public function handle(): int
    {
        $ticks = $this->option('once') ? 1 : SampleFleetMovement::TICKS;

        for ($tick = 0; $tick < $ticks; $tick++) {
            if ($tick > 0) {
                sleep(SampleFleetMovement::TICK_SECONDS);
            }

            // Asked again each tick: someone may have removed the sample meanwhile.
            $moved = SampleFleetMovement::tick(SampleFleetMovement::activeCompanies());
            if ($moved === 0) {
                break;
            }
        }

        return self::SUCCESS;
    }
}
