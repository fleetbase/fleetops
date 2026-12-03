<?php

namespace Fleetbase\FleetOps\Notifications;

use Fleetbase\FleetOps\Models\Manifest;
use Fleetbase\FleetOps\Support\DriverAlerts;
use Fleetbase\Push\Concerns\PushesToApps;
use Fleetbase\Push\Contracts\SendsToPushApps;
use Fleetbase\Push\PushAppChannel;
use Fleetbase\Support\PushNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;
use NotificationChannels\Apn\ApnChannel;
use NotificationChannels\Fcm\FcmChannel;

/**
 * Tells a driver dispatch changed their route: "Dispatch reordered your route · 3 waypoints
 * moved", "Dispatch locked Riverside Depot in place". Pushed (under the driver's "order
 * changes" switch) and kept in their notifications list; opening it opens Jobs › Route.
 *
 * The app on screen hears the same from `manifest.changed` on the driver's channel, so this
 * does not broadcast itself.
 */
class DriverRouteChanged extends Notification implements ShouldQueue, SendsToPushApps
{
    use Queueable;
    use PushesToApps;

    public static string $name        = 'Driver Route Changed';
    public static string $description = 'Notify a driver when dispatch reorders their route, locks a waypoint, or adds or removes a waypoint on it.';
    public static string $package     = 'fleet-ops';

    public string $title   = 'Your route changed';
    public string $message = '';
    public array $data     = [];

    public function __construct(Manifest $manifest, array $change = [])
    {
        $this->message = (string) ($change['summary'] ?? 'Dispatch changed your route.');
        $this->data    = [
            'id'          => $manifest->public_id,
            'type'        => 'route_changed',
            'manifest'    => $manifest->public_id,
            'revision'    => (int) ($change['revision'] ?? $manifest->revision),
            'reason'      => $change['reason'] ?? null,
            'moved_count' => (int) ($change['moved_count'] ?? 0),
            'by'          => $change['by'] ?? 'dispatch',
        ];
    }

    public function via($notifiable)
    {
        return DriverAlerts::channels($notifiable, 'order_changes', [FcmChannel::class, ApnChannel::class, PushAppChannel::class]);
    }

    public function toArray($notifiable = null)
    {
        return [
            'event' => 'driver.route_changed',
            'title' => $this->title,
            'body'  => $this->message,
            'data'  => $this->data,
        ];
    }

    public function toFcm($notifiable)
    {
        return PushNotification::createFcmMessage($this->title, $this->message, $this->data);
    }

    public function toApn($notifiable)
    {
        return PushNotification::createApnMessage($this->title, $this->message, $this->data, 'route_changed');
    }
}
