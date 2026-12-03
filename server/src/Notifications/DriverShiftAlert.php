<?php

namespace Fleetbase\FleetOps\Notifications;

use Fleetbase\FleetOps\Models\Driver;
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
 * A warning about a driver's own hours, or a reminder their shift is starting
 * (Console\Commands\WatchDriverHours):
 *
 *   break_due      a break is due within `minutes` (sent at 30 and again at 15)
 *   limit_reached  a limit is reached: `limit` is break, day or duty
 *   shift_starting the driver's shift starts in `minutes` and they are offline
 *
 * Warnings about hours are about safety, so they are not silenced by the
 * driver's alert switches; a shift reminder follows the "new work" switch.
 */
class DriverShiftAlert extends Notification implements ShouldQueue, SendsToPushApps
{
    use Queueable;
    use PushesToApps;

    public static string $name        = 'Driver Hours Alert';
    public static string $description = 'Warn a driver that a break is due, a drivers\' hours limit is reached, or their shift is about to start.';
    public static string $package     = 'fleet-ops';

    public string $driverUuid;
    public string $driverPublicId;
    public string $title;
    public string $message;
    public array $data = [];

    public function __construct(Driver $driver, string $kind, string $title, string $message, array $extra = [])
    {
        $this->driverUuid     = $driver->uuid;
        $this->driverPublicId = $driver->public_id;
        $this->title          = $title;
        $this->message        = $message;
        $this->data           = ['id' => $driver->public_id, 'type' => 'driver_shift_alert', 'kind' => $kind] + $extra;
    }

    public function via($notifiable)
    {
        $channels = ['broadcast', FcmChannel::class, ApnChannel::class, PushAppChannel::class];

        // Kept in the driver's notification list either way (DriverAlerts::channels adds it too).
        return $this->data['kind'] === 'shift_starting' ? \Fleetbase\FleetOps\Support\DriverAlerts::channels($notifiable, 'new_work', $channels) : \Fleetbase\FleetOps\Support\DriverAlerts::withInbox($notifiable, $channels);
    }

    public function broadcastType()
    {
        return 'driver.shift_alert';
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
            'event' => 'driver.shift_alert',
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
            'event'       => 'driver.shift_alert',
            'created_at'  => now()->toDateTimeString(),
            'data'        => $this->data + ['title' => $this->title, 'body' => $this->message],
        ]);
    }

    public function toFcm($notifiable)
    {
        return PushNotification::createFcmMessage($this->title, $this->message, $this->data);
    }

    public function toApn($notifiable)
    {
        return PushNotification::createApnMessage($this->title, $this->message, $this->data, 'driver_shift_alert');
    }
}
