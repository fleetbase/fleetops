<?php

namespace Fleetbase\FleetOps\Http\Resources\Internal\v1;

use Fleetbase\FleetOps\Http\Resources\v1\DeliveryAttempt as DeliveryAttemptResource;
use Fleetbase\FleetOps\Support\DeliveryAttempts;

/**
 * A failed delivery attempt for the console: the public shape, with the ids the console links
 * by, the order's tracking number, who decided it, and what dispatch may still answer.
 */
class DeliveryAttempt extends DeliveryAttemptResource
{
    public function toArray($request)
    {
        $attempt = $this->resource;
        $order   = $attempt->relationLoaded('order') ? $attempt->order : $attempt->order()->with('trackingNumber')->first();

        return array_merge(parent::toArray($request), [
            'uuid'             => $attempt->uuid,
            'public_id'        => $attempt->public_id,
            'order_uuid'       => $attempt->order_uuid,
            'order_public_id'  => $order?->public_id,
            'order_tracking'   => $order?->trackingNumber?->tracking_number,
            'order_status'     => $order?->status,
            'waypoint_uuid'    => $attempt->waypoint_uuid,
            'place_uuid'       => $attempt->place_uuid,
            'driver_uuid'      => $attempt->driver_uuid,
            'vehicle_uuid'     => $attempt->vehicle_uuid,
            'decided_by_name'  => $attempt->decided_by === 'dispatch' ? ($attempt->relationLoaded('decidedBy') ? $attempt->decidedBy?->name : $attempt->decidedBy()->value('name')) : null,
            'allowed'          => $order ? DeliveryAttempts::answerable($order, $attempt) : [],
        ]);
    }
}
