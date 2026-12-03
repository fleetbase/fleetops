<?php

namespace Fleetbase\FleetOps\Providers;

use Illuminate\Foundation\Support\Providers\EventServiceProvider as ServiceProvider;

class EventServiceProvider extends ServiceProvider
{
    /**
     * The event listener mappings for the application.
     *
     * @var array
     */
    protected $listen = [
        /*
         * Order Events
         */
        \Fleetbase\FleetOps\Events\OrderCanceled::class       => [\Fleetbase\FleetOps\Listeners\HandleOrderCanceled::class, \Fleetbase\Listeners\SendResourceLifecycleWebhook::class, \Fleetbase\FleetOps\Listeners\NotifyOrderEvent::class],
        \Fleetbase\FleetOps\Events\OrderDispatched::class     => [\Fleetbase\FleetOps\Listeners\HandleOrderDispatched::class, \Fleetbase\Listeners\SendResourceLifecycleWebhook::class, \Fleetbase\FleetOps\Listeners\NotifyOrderEvent::class],
        \Fleetbase\FleetOps\Events\OrderDispatchFailed::class => [\Fleetbase\FleetOps\Listeners\HandleOrderDispatchFailed::class, \Fleetbase\Listeners\SendResourceLifecycleWebhook::class, \Fleetbase\FleetOps\Listeners\NotifyOrderEvent::class],
        \Fleetbase\FleetOps\Events\OrderDriverAssigned::class => [\Fleetbase\FleetOps\Listeners\HandleOrderDriverAssigned::class, \Fleetbase\Listeners\SendResourceLifecycleWebhook::class, \Fleetbase\FleetOps\Listeners\NotifyOrderEvent::class],
        \Fleetbase\FleetOps\Events\OrderCompleted::class      => [\Fleetbase\Listeners\SendResourceLifecycleWebhook::class, \Fleetbase\FleetOps\Listeners\NotifyOrderEvent::class, \Fleetbase\FleetOps\Listeners\HandleDeliveryCompletion::class],
        \Fleetbase\FleetOps\Events\OrderFailed::class         => [\Fleetbase\Listeners\SendResourceLifecycleWebhook::class, \Fleetbase\FleetOps\Listeners\NotifyOrderEvent::class],
        \Fleetbase\FleetOps\Events\OrderReady::class          => [\Fleetbase\FleetOps\Listeners\HandleOrderReady::class],
        // Failed deliveries: the attempt (and dispatch's "order failed" notification), and the parcel going back.
        \Fleetbase\FleetOps\Events\OrderDeliveryAttemptFailed::class => [\Fleetbase\Listeners\SendResourceLifecycleWebhook::class, \Fleetbase\FleetOps\Listeners\NotifyOrderEvent::class],
        \Fleetbase\FleetOps\Events\OrderReturning::class             => [\Fleetbase\Listeners\SendResourceLifecycleWebhook::class],
        \Fleetbase\FleetOps\Events\OrderReturned::class              => [\Fleetbase\Listeners\SendResourceLifecycleWebhook::class],

        /*
         * Stop Events
         *
         * Public tracking channels follow waypoint and entity activity. Order status, assignment
         * and ETA changes are published from the order observer; positions from the tracking endpoints.
         */
        \Fleetbase\FleetOps\Events\WaypointActivityChanged::class => [\Fleetbase\FleetOps\Listeners\PublishTrackingUpdates::class],
        \Fleetbase\FleetOps\Events\WaypointCompleted::class       => [\Fleetbase\FleetOps\Listeners\PublishTrackingUpdates::class],
        \Fleetbase\FleetOps\Events\EntityActivityChanged::class   => [\Fleetbase\FleetOps\Listeners\PublishTrackingUpdates::class],
        \Fleetbase\FleetOps\Events\EntityCompleted::class         => [\Fleetbase\FleetOps\Listeners\PublishTrackingUpdates::class],

        /*
         * Geofence Events
         *
         * Each event is handled by a domain listener (business logic, event log)
         * and the generic SendResourceLifecycleWebhook listener (webhook delivery).
         */
        \Fleetbase\FleetOps\Events\GeofenceEntered::class => [
            \Fleetbase\FleetOps\Listeners\HandleGeofenceEntered::class,
            \Fleetbase\Listeners\SendResourceLifecycleWebhook::class,
        ],
        \Fleetbase\FleetOps\Events\GeofenceExited::class  => [
            \Fleetbase\FleetOps\Listeners\HandleGeofenceExited::class,
            \Fleetbase\Listeners\SendResourceLifecycleWebhook::class,
        ],
        \Fleetbase\FleetOps\Events\GeofenceDwelled::class => [
            \Fleetbase\FleetOps\Listeners\HandleGeofenceDwelled::class,
            \Fleetbase\Listeners\SendResourceLifecycleWebhook::class,
        ],

        /*
         * Core Events
         */
        \Fleetbase\Events\UserRemovedFromCompany::class => [\Fleetbase\FleetOps\Listeners\HandleUserRemovedFromCompany::class],

        /*
         * Scheduling Events
         */
        \Fleetbase\Events\ScheduleItemCreated::class => [\Fleetbase\FleetOps\Listeners\NotifyDriverOnShiftChange::class],
        \Fleetbase\Events\ScheduleItemUpdated::class => [\Fleetbase\FleetOps\Listeners\NotifyDriverOnShiftChange::class],

        /*
         * Issues: a note on an issue reaches the driver who reported it.
         */
        \Fleetbase\Events\CommentCreated::class => [\Fleetbase\FleetOps\Listeners\NotifyDriverOfIssueComment::class],
    ];
}
