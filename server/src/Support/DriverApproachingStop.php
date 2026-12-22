<?php

namespace Fleetbase\FleetOps\Support;

use Fleetbase\FleetOps\Events\OrderDriverApproaching;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\Place;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Tells the rest of the system (`OrderDriverApproaching`) when a driver's location update puts
 * them close to the next stop of their current order: within 1,000 m, or about 10 minutes away
 * at their current speed while within 5 km. Once per order and stop.
 *
 * The next stop is the current waypoint of a multi-stop order, else the drop-off once the order
 * has started. It reads only the order's payload, which the location update has already loaded,
 * and keeps its once-only marker in the cache, so a location update writes nothing more.
 */
class DriverApproachingStop
{
    public const DISTANCE_METERS = 1000;
    public const ETA_SECONDS     = 600;
    public const ETA_MAX_METERS  = 5000;

    /**
     * @return bool whether the event fired
     */
    public static function check(Driver $driver, ?Order $order, $speed = null): bool
    {
        try {
            if (!$order || in_array($order->status, ['completed', 'canceled', 'created'], true) || !Utils::isPoint($driver->location)) {
                return false;
            }

            $stop = static::nextStop($order);
            if (!$stop || !Utils::isPoint($stop->location)) {
                return false;
            }

            $distance = (int) round(Utils::vincentyGreatCircleDistance($driver->location, $stop->location));
            $speed    = is_numeric($speed) ? (float) $speed : null;
            $eta      = $speed && $speed > 1 ? (int) round($distance / $speed) : null;

            $close = $distance <= self::DISTANCE_METERS || ($eta !== null && $eta <= self::ETA_SECONDS && $distance <= self::ETA_MAX_METERS);
            if (!$close) {
                return false;
            }

            if (!Cache::add('fleetops:driver-approaching:' . $order->uuid . ':' . $stop->uuid, 1, now()->addDays(2))) {
                return false;
            }

            event(new OrderDriverApproaching($order, $stop, $distance, $eta));

            return true;
        } catch (\Throwable $exception) {
            Log::warning('Could not check whether the driver is close to the next stop', ['order' => $order?->public_id, 'error' => $exception->getMessage()]);

            return false;
        }
    }

    /**
     * The stop the driver is heading to that the customer waits at: the current waypoint of a
     * multi-stop order, else the drop-off once the order has started.
     */
    public static function nextStop(Order $order): ?Place
    {
        $payload = $order->payload;
        if (!$payload) {
            return null;
        }

        if (Str::isUuid($payload->current_waypoint_uuid) && !($payload->pickup instanceof Place && $payload->pickup->uuid === $payload->current_waypoint_uuid)) {
            $payload->loadMissing('waypoints');
            $waypoint = $payload->waypoints->firstWhere('uuid', $payload->current_waypoint_uuid);
            if ($waypoint instanceof Place) {
                return $waypoint;
            }
        }

        if (!$order->started) {
            return null;
        }

        return $payload->dropoff instanceof Place ? $payload->dropoff : null;
    }
}
