<?php

namespace Fleetbase\FleetOps\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Carbon;

/**
 * Broadcast as `order.tracking_opened` the first time the order's customer opens its live
 * tracking page, so the driver's app can show "Opened" on the Share live tracking sheet.
 *
 * Channels: driver.{public_id} and driver.{uuid}. Data: { id: order public id, opened_at: ISO 8601 }.
 */
class OrderTrackingOpened implements ShouldBroadcast
{
    use Dispatchable;
    use InteractsWithSockets;

    public string $eventId;

    public string $sentAt;

    public array $channelNames = [];

    public array $data = [];

    public function __construct(string $orderPublicId, string $openedAt, ?string $driverPublicId, string $driverUuid)
    {
        $this->eventId      = uniqid('event_');
        $this->sentAt       = Carbon::now()->toDateTimeString();
        $this->channelNames = array_values(array_filter([
            $driverPublicId ? 'driver.' . $driverPublicId : null,
            'driver.' . $driverUuid,
        ]));
        $this->data = ['id' => $orderPublicId, 'opened_at' => $openedAt];
    }

    public function broadcastOn(): array
    {
        return array_map(fn (string $name) => new Channel($name), $this->channelNames);
    }

    public function broadcastAs(): string
    {
        return 'order.tracking_opened';
    }

    public function broadcastWith(): array
    {
        return [
            'id'          => $this->eventId,
            'api_version' => config('api.version'),
            'event'       => $this->broadcastAs(),
            'created_at'  => $this->sentAt,
            'data'        => $this->data,
        ];
    }
}
