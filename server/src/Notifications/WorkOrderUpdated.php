<?php

namespace Fleetbase\FleetOps\Notifications;

use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\WorkOrder;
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
use Illuminate\Support\Str;
use NotificationChannels\Apn\ApnChannel;
use NotificationChannels\Fcm\FcmChannel;

/**
 * Tells the driver of an order that a work order raised at one of its steps moved: assigned,
 * started, fixed or canceled. The app follows the work order's track with it, and a step that
 * waits for the fix can go on once it is fixed.
 *
 * Title: "Work order · Fixed" (where it now stands, in the driver's words).
 * Body: the work order's code and subject.
 * Governed by the driver's "order changes" switch.
 */
class WorkOrderUpdated extends Notification implements ShouldQueue, SendsToPushApps
{
    use Queueable;
    use PushesToApps;

    public static string $name        = 'Work Order Updated';
    public static string $description = 'Notify the driver of an order when a work order raised at one of its steps is assigned, started, fixed or canceled.';
    public static string $package     = 'fleet-ops';

    public string $driverUuid;
    public string $driverPublicId;
    public string $title;
    public string $message;
    public array $data = [];

    public function __construct(Driver $driver, WorkOrder $workOrder, ?Order $order = null, ?string $from = null)
    {
        $this->driverUuid     = (string) $driver->uuid;
        $this->driverPublicId = (string) $driver->public_id;

        $this->title   = 'Work order · ' . static::stage((string) $workOrder->status, (bool) $workOrder->assignee_uuid);
        $this->message = $workOrder->code . ': ' . Str::limit((string) $workOrder->subject, 140);

        $this->data = array_filter([
            'id'         => $workOrder->public_id,
            'type'       => 'work_order_updated',
            'work_order' => $workOrder->public_id,
            'code'       => $workOrder->code,
            'status'     => $workOrder->status,
            'from'       => $from,
            'order'      => $order?->public_id,
            'activity'   => data_get($workOrder->meta, 'activity'),
        ], fn ($value) => $value !== null && $value !== '');
    }

    /** The track's word for a status: Raised, Assigned, In progress, Fixed, or Canceled. */
    public static function stage(string $status, bool $assigned): string
    {
        return match (true) {
            $status === 'closed'                                                                                      => 'Fixed',
            $status === 'canceled'                                                                                    => 'Canceled',
            in_array($status, ['in_progress', 'awaiting_parts', 'awaiting_vendor', 'on_hold', 'quality_check'], true) => 'In progress',
            $assigned || in_array($status, ['scheduled', 'assigned'], true)                                           => 'Assigned',
            default                                                                                                   => 'Raised',
        };
    }

    public function via($notifiable)
    {
        return DriverAlerts::channels($notifiable, 'order_changes', ['broadcast', FcmChannel::class, ApnChannel::class, PushAppChannel::class]);
    }

    public function broadcastType()
    {
        return 'work_order.updated';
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
            'event' => 'work_order.updated',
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
            'event'       => 'work_order.updated',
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
        return PushNotification::createApnMessage($this->title, $this->message, $this->data, 'work_order_updated');
    }
}
