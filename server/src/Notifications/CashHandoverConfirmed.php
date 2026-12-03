<?php

namespace Fleetbase\FleetOps\Notifications;

use Fleetbase\FleetOps\Models\CashHandover;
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
 * Tells a driver the depot confirmed (or questioned) cash they handed over and
 * left for the console: "Wei Ling confirmed $212.50".
 */
class CashHandoverConfirmed extends Notification implements ShouldQueue, SendsToPushApps
{
    use Queueable;
    use PushesToApps;

    public static string $name        = 'Cash Hand-over Confirmed';
    public static string $description = 'Notify a driver when the depot confirms cash they handed over.';
    public static string $package     = 'fleet-ops';

    public string $driverUuid;
    public string $driverPublicId;
    public string $title;
    public string $message;
    public array $data = [];

    public function __construct(CashHandover $handover, string $amountText)
    {
        $driver               = $handover->driver;
        $this->driverUuid     = $driver->uuid;
        $this->driverPublicId = $driver->public_id;
        $who                  = $handover->received_by_name ?: 'The depot';

        if ($handover->status === 'disputed') {
            $this->title   = 'Cash hand-over questioned';
            $this->message = $who . ' has a question about the ' . $amountText . ' you handed over.';
        } elseif (in_array($handover->status, ['short', 'over'], true)) {
            $this->title   = $who . ' counted a different amount';
            $this->message = 'You handed over ' . $amountText . '. The difference is on the record.';
        } else {
            $this->title   = $who . ' confirmed ' . $amountText;
            $this->message = 'Your cash hand-over is confirmed. The receipt is under Me.';
        }

        $this->data = ['id' => $handover->public_id, 'type' => 'cash_handover_confirmed', 'status' => $handover->status];
    }

    public function via($notifiable)
    {
        $channels = ['broadcast', FcmChannel::class, ApnChannel::class, PushAppChannel::class];

        return method_exists(\Fleetbase\FleetOps\Support\DriverAlerts::class, 'withInbox') ? \Fleetbase\FleetOps\Support\DriverAlerts::withInbox($notifiable, $channels) : $channels;
    }

    public function broadcastType()
    {
        return 'driver.cash_handover_confirmed';
    }

    public function broadcastOn()
    {
        return [
            new Channel('driver.' . $this->driverUuid),
            new Channel('driver.' . $this->driverPublicId),
        ];
    }

    public function toArray()
    {
        return [
            'event' => 'driver.cash_handover_confirmed',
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
            'event'       => 'driver.cash_handover_confirmed',
            'created_at'  => now()->toDateTimeString(),
            'data'        => $this->data,
        ]);
    }

    public function toFcm($notifiable)
    {
        return PushNotification::createFcmMessage($this->title, $this->message, $this->data);
    }

    public function toApn($notifiable)
    {
        return PushNotification::createApnMessage($this->title, $this->message, $this->data, 'cash_handover_confirmed');
    }
}
