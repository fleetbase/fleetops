<?php

namespace Fleetbase\FleetOps\Support;

use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\Support\NotificationPreferences;

/**
 * A driver's own choice of what the Navigator app rings them about.
 *
 * The same notifications also go to customers and to people in the console;
 * only a driver's copy is governed by the driver's switches.
 */
class DriverAlerts
{
    public static function channels($notifiable, string $category, array $channels): array
    {
        if (!$notifiable instanceof Driver || !class_exists(NotificationPreferences::class)) {
            return static::withInbox($notifiable, $channels);
        }

        // Kept in the driver's Navigator list whatever the switches say: they stop the ring, not the record.
        return static::withInbox($notifiable, NotificationPreferences::channels($notifiable, $category, $channels));
    }

    /** The channels, plus the driver's Navigator list when the notifiable is a driver. */
    public static function withInbox($notifiable, array $channels): array
    {
        if (!$notifiable instanceof Driver || in_array(\Fleetbase\FleetOps\Notifications\Channels\DriverInboxChannel::class, $channels, true)) {
            return $channels;
        }

        $channels[] = \Fleetbase\FleetOps\Notifications\Channels\DriverInboxChannel::class;

        return $channels;
    }
}
