<?php

namespace Fleetbase\FleetOps\Support;

use Fleetbase\FleetOps\Events\OrderDispatchFailed as OrderDispatchFailedEvent;
use Fleetbase\FleetOps\Flow\Activity;
use Fleetbase\FleetOps\Mail\CustomerCredentialsMail;
use Fleetbase\FleetOps\Mail\DriverCredentialsMail;
use Fleetbase\FleetOps\Mail\InspectionLinkPinMail;
use Fleetbase\FleetOps\Mail\MaintenanceScheduleReminder;
use Fleetbase\FleetOps\Mail\NavigatorAppLinkMail;
use Fleetbase\FleetOps\Mail\WorkOrderDispatched;
use Fleetbase\FleetOps\Models\Contact;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\InspectionForm;
use Fleetbase\FleetOps\Models\InspectionLink;
use Fleetbase\FleetOps\Models\MaintenanceSchedule;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\TrackingNumber;
use Fleetbase\FleetOps\Models\Vehicle;
use Fleetbase\FleetOps\Models\Waypoint;
use Fleetbase\FleetOps\Models\WorkOrder;
use Fleetbase\FleetOps\Notifications\DriverAccountDeleted;
use Fleetbase\FleetOps\Notifications\DriverArrivedAtGeofence;
use Fleetbase\FleetOps\Notifications\DriverHoursLimitReached;
use Fleetbase\FleetOps\Notifications\DriverShiftChanged;
use Fleetbase\FleetOps\Notifications\DriverWaypointRequested;
use Fleetbase\FleetOps\Notifications\LateDeparture;
use Fleetbase\FleetOps\Notifications\OrderAssigned;
use Fleetbase\FleetOps\Notifications\OrderCanceled;
use Fleetbase\FleetOps\Notifications\OrderCompleted;
use Fleetbase\FleetOps\Notifications\OrderDispatchFailed;
use Fleetbase\FleetOps\Notifications\OrderDispatched;
use Fleetbase\FleetOps\Notifications\OrderFailed;
use Fleetbase\FleetOps\Notifications\ProlongedStoppage;
use Fleetbase\FleetOps\Notifications\RouteDeviation;
use Fleetbase\FleetOps\Notifications\UnsafeInspection;
use Fleetbase\FleetOps\Notifications\VehiclePaperAlert;
use Fleetbase\FleetOps\Notifications\VehiclePapersSummary;
use Fleetbase\FleetOps\Notifications\WaypointCompleted;
use Fleetbase\Models\ScheduleItem;
use Fleetbase\Support\MailPreviews;
use Fleetbase\Support\MailSamples;
use Fleetbase\Support\Utils;

/**
 * Fleet-Ops's emails, for core's MailPreviews (System admin › Messaging › Previews).
 */
class FleetOpsMailPreviews
{
    public static function register(): void
    {
        // Core releases before the previews do not have the registry
        class_exists(MailPreviews::class) && static::registerSamples();
    }

    protected static function registerSamples(): void
    {
        MailPreviews::register('Fleet-Ops', [
            [
                'class'  => OrderAssigned::class,
                'name'   => 'Order assigned',
                'group'  => 'Orders',
                'sent'   => 'When an order is assigned to a driver',
                'to'     => 'The driver',
                'sample' => fn () => new OrderAssigned(static::order()),
            ],
            [
                'class'  => OrderDispatched::class,
                'name'   => 'Order dispatched',
                'group'  => 'Orders',
                'sent'   => 'When an order is dispatched',
                'to'     => 'Recipients chosen in notification settings',
                'sample' => fn () => new OrderDispatched(static::order()),
            ],
            [
                'class'  => OrderDispatchFailed::class,
                'name'   => 'Dispatch failed',
                'group'  => 'Orders',
                'sent'   => 'When an order cannot be dispatched',
                'to'     => 'Recipients chosen in notification settings',
                'sample' => fn () => new OrderDispatchFailed(static::order(), new OrderDispatchFailedEvent(static::order(), 'No driver is assigned to this order.')),
            ],
            [
                'class'  => WaypointCompleted::class,
                'name'   => 'Stop completed',
                'group'  => 'Orders',
                'sent'   => 'When a stop of an order is completed',
                'to'     => 'Recipients chosen in notification settings',
                'sample' => fn () => new WaypointCompleted(static::waypoint(), new Activity(['code' => 'completed', 'status' => 'Completed', 'details' => 'Stop completed'])),
            ],
            [
                'class'  => OrderCompleted::class,
                'name'   => 'Order completed',
                'group'  => 'Orders',
                'sent'   => 'When an order is completed',
                'to'     => 'Recipients chosen in notification settings',
                'sample' => fn () => new OrderCompleted(static::order()),
            ],
            [
                'class'  => OrderFailed::class,
                'name'   => 'Order failed',
                'group'  => 'Orders',
                'sent'   => 'When a delivery fails',
                'to'     => 'Recipients chosen in notification settings',
                'sample' => fn () => new OrderFailed(static::order(), 'Nobody was there to receive it.'),
            ],
            [
                'class'  => OrderCanceled::class,
                'name'   => 'Order canceled',
                'group'  => 'Orders',
                'sent'   => 'When an order is canceled',
                'to'     => 'Recipients chosen in notification settings',
                'sample' => fn () => new OrderCanceled(static::order(), 'Customer request'),
            ],
            [
                'class'  => DriverArrivedAtGeofence::class,
                'name'   => 'Driver arrived at a zone',
                'group'  => 'Alerts',
                'sent'   => 'When a driver enters a zone on an order',
                'to'     => 'Recipients chosen in notification settings',
                'sample' => fn () => new DriverArrivedAtGeofence(static::order(), (object) ['name' => 'Tuas port', 'public_id' => 'zone_sample', 'uuid' => null]),
            ],
            [
                'class'  => LateDeparture::class,
                'name'   => 'Late departure',
                'group'  => 'Alerts',
                'sent'   => 'When an order has not left in time',
                'to'     => 'Recipients chosen in notification settings',
                'sample' => fn () => new LateDeparture(static::order()),
            ],
            [
                'class'  => RouteDeviation::class,
                'name'   => 'Off route',
                'group'  => 'Alerts',
                'sent'   => 'When a vehicle leaves its planned route',
                'to'     => 'Recipients chosen in notification settings',
                'sample' => fn () => new RouteDeviation(static::order()),
            ],
            [
                'class'  => ProlongedStoppage::class,
                'name'   => 'Stopped too long',
                'group'  => 'Alerts',
                'sent'   => 'When a vehicle on an order stays stopped',
                'to'     => 'Recipients chosen in notification settings',
                'sample' => fn () => new ProlongedStoppage(static::order()),
            ],
            [
                'class'  => UnsafeInspection::class,
                'name'   => 'Unsafe inspection',
                'group'  => 'Alerts',
                'sent'   => 'When an inspection finds an order\'s vehicle unsafe',
                'to'     => 'Recipients chosen in notification settings',
                'sample' => fn () => new UnsafeInspection(static::order(), ['vehicle_name' => 'Truck 12']),
            ],
            [
                'class'  => DriverWaypointRequested::class,
                'name'   => 'Driver asked for a stop',
                'group'  => 'Alerts',
                'sent'   => 'When a driver adds, or asks to add, a stop',
                'to'     => 'Recipients chosen in notification settings',
                'sample' => fn () => new DriverWaypointRequested(static::order(), ['driver' => 'Jordan Reyes']),
            ],
            [
                'class'  => DriverHoursLimitReached::class,
                'name'   => 'Driver hours limit',
                'group'  => 'Drivers',
                'sent'   => 'When a driver reaches a drivers\' hours limit',
                'to'     => 'Recipients chosen in notification settings',
                'sample' => fn () => new DriverHoursLimitReached(static::driver(), ['limit' => 'break']),
            ],
            [
                'class'  => DriverCredentialsMail::class,
                'name'   => 'Driver sign-in details',
                'group'  => 'Drivers',
                'sent'   => 'When a driver account is given a password',
                'to'     => 'The driver',
                'sample' => fn () => new DriverCredentialsMail('sample-password', static::driver(), static::driver()->user),
            ],
            [
                'class'  => NavigatorAppLinkMail::class,
                'name'   => 'Connect the driver app',
                'group'  => 'Drivers',
                'sent'   => 'When a driver is sent the link to connect their app',
                'to'     => 'The driver',
                'sample' => fn () => new NavigatorAppLinkMail(static::driver(), Utils::consoleUrl('sample'), 'Northline Freight'),
            ],
            [
                'class'  => DriverShiftChanged::class,
                'name'   => 'New shift',
                'group'  => 'Drivers',
                'sent'   => 'When a driver is given a shift',
                'to'     => 'The driver',
                'sample' => fn () => new DriverShiftChanged(static::shift(), true, null, true),
            ],
            [
                'class'  => DriverShiftChanged::class,
                'name'   => 'Shift canceled',
                'group'  => 'Drivers',
                'sent'   => 'When a driver\'s shift is canceled',
                'to'     => 'The driver',
                'sample' => fn () => new DriverShiftChanged(static::shift('cancelled'), false, null, true),
            ],
            [
                'class'  => DriverAccountDeleted::class,
                'name'   => 'Driver deleted their account',
                'group'  => 'Drivers',
                'sent'   => 'When a driver deletes their account from the app',
                'to'     => 'The organization\'s administrators',
                'sample' => fn () => new DriverAccountDeleted('driver_sample', 'Jordan Reyes', 'jordan@northlinefreight.example', null, 'Northline Freight', true),
            ],
            [
                'class'  => CustomerCredentialsMail::class,
                'name'   => 'Customer portal access',
                'group'  => 'Customers',
                'sent'   => 'When a customer is given portal access',
                'to'     => 'The customer',
                'sample' => fn () => new CustomerCredentialsMail('sample-password', static::customer()),
            ],
            [
                'class'  => WorkOrderDispatched::class,
                'name'   => 'Work order',
                'group'  => 'Maintenance',
                'sent'   => 'When a work order is sent out',
                'to'     => 'The person or vendor it is assigned to',
                'sample' => fn () => new WorkOrderDispatched(static::workOrder()),
            ],
            [
                'class'  => MaintenanceScheduleReminder::class,
                'name'   => 'Maintenance due',
                'group'  => 'Maintenance',
                'sent'   => 'Before scheduled maintenance is due',
                'to'     => 'The schedule\'s default assignee',
                'sample' => fn () => new MaintenanceScheduleReminder(static::maintenance(), 7),
            ],
            [
                'class'  => InspectionLinkPinMail::class,
                'name'   => 'Inspection link and PIN',
                'group'  => 'Maintenance',
                'sent'   => 'When someone is asked to complete an inspection by link',
                'to'     => 'The person asked',
                'sample' => fn () => new InspectionLinkPinMail(static::inspectionLink(), '482913', MailSamples::user(['name' => 'Sam Okafor']), Utils::consoleUrl('sample')),
            ],
            [
                'class'  => VehiclePaperAlert::class,
                'name'   => 'Vehicle paper ends soon',
                'group'  => 'Maintenance',
                'sent'   => 'Before a vehicle\'s paper ends',
                'to'     => 'People chosen in Settings › Vehicle papers',
                'sample' => fn () => new VehiclePaperAlert('expiring', static::paper()),
            ],
            [
                'class'  => VehiclePaperAlert::class,
                'name'   => 'Vehicle paper ended',
                'group'  => 'Maintenance',
                'sent'   => 'When a vehicle\'s paper has ended',
                'to'     => 'People chosen in Settings › Vehicle papers',
                'sample' => fn () => new VehiclePaperAlert('expired', static::paper(-2)),
            ],
            [
                'class'  => VehiclePapersSummary::class,
                'name'   => 'Weekly vehicle papers',
                'group'  => 'Maintenance',
                'sent'   => 'On Mondays, when papers need attention',
                'to'     => 'People chosen in Settings › Vehicle papers',
                'sample' => fn () => new VehiclePapersSummary(['ended' => 1, 'missing' => 0, 'ending' => 1, 'attention' => 2, 'total_vehicles' => 14], [static::paper(-2) + ['status' => 'expired'], static::paper() + ['status' => 'expiring']]),
            ],
        ]);
    }

    protected static function order(): Order
    {
        return MailSamples::model(Order::class, [
            'uuid'         => MailSamples::COMPANY_UUID,
            'public_id'    => 'order_sample',
            'company_uuid' => MailSamples::COMPANY_UUID,
        ], ['trackingNumber' => static::trackingNumber()]);
    }

    protected static function waypoint(): Waypoint
    {
        return MailSamples::model(Waypoint::class, ['public_id' => 'waypoint_sample', 'company_uuid' => MailSamples::COMPANY_UUID, 'payload_uuid' => MailSamples::COMPANY_UUID], ['trackingNumber' => static::trackingNumber()]);
    }

    protected static function trackingNumber(): TrackingNumber
    {
        return MailSamples::model(TrackingNumber::class, ['tracking_number' => 'NF1042SG']);
    }

    protected static function driver(): Driver
    {
        return MailSamples::model(Driver::class, ['public_id' => 'driver_sample', 'company_uuid' => MailSamples::COMPANY_UUID], [
            'user'    => MailSamples::user(['name' => 'Jordan Reyes', 'email' => 'jordan@northlinefreight.example']),
            'company' => MailSamples::company(),
        ]);
    }

    protected static function customer(): Contact
    {
        return MailSamples::model(Contact::class, ['name' => 'Harbour Foods', 'company_uuid' => MailSamples::COMPANY_UUID], [
            'user'    => MailSamples::user(['name' => 'Harbour Foods', 'email' => 'accounts@harbourfoods.example']),
            'company' => MailSamples::company(),
        ]);
    }

    protected static function vehicle(): Vehicle
    {
        return MailSamples::model(Vehicle::class, ['public_id' => 'vehicle_sample', 'name' => 'Truck 12', 'plate_number' => 'SGX 4821 K']);
    }

    protected static function shift(string $status = 'scheduled'): ScheduleItem
    {
        return MailSamples::model(ScheduleItem::class, [
            'public_id' => 'schedule_item_sample',
            'status'    => $status,
            'start_at'  => now()->addDay()->setTime(8, 0),
            'end_at'    => now()->addDay()->setTime(17, 0),
        ]);
    }

    protected static function workOrder(): WorkOrder
    {
        return MailSamples::model(WorkOrder::class, [
            'public_id'    => 'work_order_sample',
            'subject'      => 'Replace front brake pads',
            'status'       => 'open',
            'priority'     => 'high',
            'due_at'       => now()->addDays(3),
            'instructions' => 'Check the discs as well and note the mileage.',
        ], ['assignee' => MailSamples::user(['name' => 'Harbour Garage']), 'target' => static::vehicle()]);
    }

    protected static function maintenance(): MaintenanceSchedule
    {
        return MailSamples::model(MaintenanceSchedule::class, [
            'name'             => 'Six-month service',
            'type'             => 'preventive',
            'interval_method'  => 'time',
            'interval_value'   => 6,
            'interval_unit'    => 'months',
            'next_due_date'    => now()->addDays(7),
            'default_priority' => 'normal',
        ], ['defaultAssignee' => MailSamples::user(['name' => 'Harbour Garage']), 'subject' => static::vehicle()]);
    }

    protected static function inspectionLink(): InspectionLink
    {
        return MailSamples::model(InspectionLink::class, ['expires_at' => now()->addDays(2)], [
            'form'      => MailSamples::model(InspectionForm::class, ['name' => 'Pre-trip']),
            'vehicle'   => static::vehicle(),
            'createdBy' => MailSamples::user(),
        ]);
    }

    protected static function paper(int $daysLeft = 14): array
    {
        return [
            'kind_name'    => 'Road tax',
            'vehicle'      => 'Truck 12',
            'plate_number' => 'SGX 4821 K',
            'days_left'    => $daysLeft,
            'expires_at'   => now()->addDays($daysLeft)->toDateString(),
        ];
    }
}
