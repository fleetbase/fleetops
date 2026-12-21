<?php

namespace Fleetbase\FleetOps\Console\Commands;

use Fleetbase\FleetOps\Models\CarrierBooking;
use Fleetbase\FleetOps\Support\CarrierDispatch;
use Illuminate\Console\Command;

/**
 * Asks the carriers about the bookings that are still open and were not
 * heard of lately: a booking nobody answered, a carrier that sends no
 * updates, or one whose updates do not reach this server.
 */
class FollowCarrierBookings extends Command
{
    protected $signature = 'fleetops:follow-carrier-bookings {--stale=2 : Minutes since a booking was last asked about} {--limit=200}';

    protected $description = 'Asks carriers where their open bookings stand.';

    public function handle(): int
    {
        if (!CarrierDispatch::ready()) {
            return Command::SUCCESS;
        }
        $asked = 0;
        $stale = now()->subMinutes(max(1, (int) $this->option('stale')));
        $open  = CarrierBooking::with('account')->whereNull('closed_at')->where('status', '!=', CarrierBooking::PROPOSED)->where(fn ($where) => $where->whereNull('checked_at')->orWhere('checked_at', '<', $stale))->oldest('checked_at')->limit(max(1, (int) $this->option('limit')))->get();
        foreach ($open as $booking) {
            // one carrier failing must not keep the others from being asked
            try {
                CarrierDispatch::refresh($booking);
            } catch (\Throwable $failed) {
                report($failed);
            }
            $asked++;
        }
        $this->info("Asked about {$asked} carrier bookings.");

        return Command::SUCCESS;
    }
}
