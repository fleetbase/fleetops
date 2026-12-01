<?php

namespace Fleetbase\FleetOps\Events;

use Fleetbase\FleetOps\Models\DeliveryAttempt;

/**
 * A driver could not deliver an order: `order.delivery_attempt_failed`, for webhooks and the
 * organisation's "order failed" notification (it is an OrderFailed, with the attempt as its
 * reason). The order goes on: the attempt's outcome says what happens to the parcel.
 */
class OrderDeliveryAttemptFailed extends OrderFailed
{
    /**
     * The event name.
     *
     * @var string
     */
    public $eventName = 'delivery_attempt_failed';

    /**
     * The attempt, when the event is raised for one.
     */
    public ?DeliveryAttempt $attempt = null;
}
