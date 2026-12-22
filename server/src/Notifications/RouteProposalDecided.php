<?php

namespace Fleetbase\FleetOps\Notifications;

use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Manifest;
use Fleetbase\FleetOps\Support\DriverAlerts;
use Fleetbase\Push\Concerns\PushesToApps;
use Fleetbase\Push\Contracts\SendsToPushApps;
use Fleetbase\Push\PushAppChannel;
use Fleetbase\Support\PushNotification;
use Illuminate\Broadcasting\Channel;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\BroadcastMessage;
use Illuminate\Notifications\Notification;
use NotificationChannels\Apn\ApnChannel;
use NotificationChannels\Fcm\FcmChannel;

/**
 * Tells a driver dispatch approved or declined a change they proposed to their route (a new
 * order of waypoints, a "Do this one next", a stop of their own, a waypoint on an order),
 * with dispatch's reason when they gave one. Pushed, broadcast on the driver's channel
 * (`driver.route_proposal`) and kept in their notifications list; it opens Jobs › Route.
 */
class RouteProposalDecided extends Notification implements ShouldQueue, SendsToPushApps
{
    use Queueable;
    use PushesToApps;

    public static string $name        = 'Route Change Approved or Declined';
    public static string $description = 'Notify a driver when dispatch approves or declines a change they proposed to their route.';
    public static string $package     = 'fleet-ops';

    public string $driverUuid;
    public string $driverPublicId;
    public string $title;
    public string $message;
    public array $data = [];

    /**
     * @param string $decision approved | declined
     * @param string $what     what was proposed, in words ("your new order of waypoints")
     */
    public function __construct(Manifest $manifest, Driver $driver, string $decision, string $what, ?string $reason = null, array $extra = [])
    {
        $approved             = $decision === 'approved';
        $this->driverUuid     = $driver->uuid;
        $this->driverPublicId = $driver->public_id;
        $this->title          = $approved ? 'Dispatch approved your route change' : 'Dispatch declined your route change';
        $this->message        = ($approved ? 'Approved: ' : 'Declined: ') . $what . '.' . ($reason ? ' "' . $reason . '"' : '');
        $this->data           = array_filter([
            'id'       => $manifest->public_id,
            'type'     => $approved ? 'route_proposal_approved' : 'route_proposal_declined',
            'manifest' => $manifest->public_id,
            'decision' => $decision,
            'reason'   => $reason,
            'proposal' => $extra['proposal'] ?? null,
            'change'   => $extra['change'] ?? null,
            // Who decided and when, for "Sam Reyes, 14:11" beside dispatch's reason.
            'decided_by' => $extra['decided_by'] ?? null,
            'decided_at' => $extra['decided_at'] ?? null,
            'place'      => $extra['place'] ?? null,
            'revision'   => (int) $manifest->revision,
        ], fn ($value) => $value !== null);
    }

    public function via($notifiable)
    {
        return DriverAlerts::channels($notifiable, 'order_changes', ['broadcast', FcmChannel::class, ApnChannel::class, PushAppChannel::class]);
    }

    public function broadcastType()
    {
        return 'driver.route_proposal';
    }

    public function broadcastOn()
    {
        return [
            new Channel('driver.' . $this->driverUuid),
            new Channel('driver.' . $this->driverPublicId),
        ];
    }

    public function toArray($notifiable = null)
    {
        return [
            'event' => 'driver.route_proposal',
            'title' => $this->title,
            'body'  => $this->message,
            'data'  => $this->data,
        ];
    }

    public function toBroadcast($notifiable)
    {
        return new BroadcastMessage([
            'id'          => uniqid('event_'),
            'api_version' => config('api.version'),
            'event'       => 'driver.route_proposal',
            'created_at'  => now()->toDateTimeString(),
            'title'       => $this->title,
            'body'        => $this->message,
            'data'        => $this->data,
        ]);
    }

    public function toFcm($notifiable)
    {
        return PushNotification::createFcmMessage($this->title, $this->message, $this->data);
    }

    public function toApn($notifiable)
    {
        return PushNotification::createApnMessage($this->title, $this->message, $this->data, 'route_proposal');
    }
}
