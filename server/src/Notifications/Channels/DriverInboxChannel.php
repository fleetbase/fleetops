<?php

namespace Fleetbase\FleetOps\Notifications\Channels;

use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Support\DriverInbox;
use Illuminate\Notifications\Notification;

/**
 * Keeps a driver's notification in their Navigator list (the bell on Home, Me › Activity).
 *
 * Listed in a notification's `via()` beside its push channels — {@see \Fleetbase\FleetOps\Support\DriverAlerts::channels()}
 * adds it for every driver notification that goes through it — and kept whatever the
 * driver's push switches say: switching a push off stops the ring, not the record.
 * Anyone who is not a driver is skipped, so customers and console users are untouched.
 */
class DriverInboxChannel
{
    public function send($notifiable, Notification $notification): void
    {
        if (!$notifiable instanceof Driver) {
            return;
        }

        DriverInbox::store($notifiable, $notification);
    }
}
