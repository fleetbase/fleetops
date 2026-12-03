<?php

namespace Fleetbase\FleetOps\Http\Middleware;

use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Entity;
use Fleetbase\FleetOps\Models\FuelReport;
use Fleetbase\FleetOps\Models\InspectionSubmission;
use Fleetbase\FleetOps\Models\Issue;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\PurchaseRate;
use Fleetbase\FleetOps\Models\ServiceQuote;
use Fleetbase\FleetOps\Models\TrackingNumber;
use Fleetbase\FleetOps\Models\Vehicle;
use Fleetbase\FleetOps\Models\WorkOrder;
use Fleetbase\FleetOps\Support\DriverIssues;
use Fleetbase\FleetOps\Support\DriverSessions;
use Fleetbase\FleetOps\Support\DriverToken;
use Fleetbase\Models\ChatChannel;
use Fleetbase\Models\ChatParticipant;
use Fleetbase\Models\Comment;
use Fleetbase\Models\Setting;
use Fleetbase\Models\User;
use Fleetbase\Support\Utils;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * What a driver's own token may do on the public API: act as that driver, on their
 * own orders, their own vehicle, their own reports and their own chats, and nothing
 * that is dispatch's to do.
 *
 * Every FleetOps v1 action is listed in RULES with what a driver's token must meet
 * to call it. An action that is not listed is refused, so a new route is closed to
 * drivers until someone decides what a driver may do with it: add it to RULES.
 *
 * Core's comment and file uploads are checked here too, because only FleetOps knows
 * whether the order, issue or report they are about is the driver's.
 *
 * Requests signed with an organization's API key, and people who are not drivers,
 * are not touched. Core's GatePersonalAccessToken calls {@see gate()} for every public
 * API request signed with a person's own token; {@see handle()} lets it be used as a
 * route middleware as well.
 */
class RestrictDriverToken
{
    protected const NAMESPACE      = 'Fleetbase\\FleetOps\\Http\\Controllers\\Api\\v1\\';
    protected const CORE_NAMESPACE = 'Fleetbase\\Http\\Controllers\\Api\\v1\\';

    /**
     * `Controller@method` => the checks a driver's token must pass, in order.
     *
     *   allow             nothing more to check here (sign-in routes, reference data, or the controller scopes it)
     *   deny              dispatch's to do; refused
     *   self              the `{id}` driver is the caller
     *   self:driverId     the `{driverId}` driver is the caller
     *   order             the `{id}` order is assigned to the caller
     *   order-or-offer    as `order`, or an adhoc order nobody holds yet (to look at, accept or decline)
     *   entity            the `{id}` item is on one of the caller's orders
     *   entity-fields     only the fields the order's type lets a driver edit, and `damaged`
     *   vehicle           the `{id}` vehicle is the caller's
     *   issue             the `{id}` issue is one the caller reported or is filed against them
     *   fuel-report       the `{id}` fuel report is the caller's
     *   inspection        the `{id}` inspection is the caller's, or of the caller's vehicle
     *   work-order        the `{id}` work order is on the caller's vehicle, or was raised at a step of one of the caller's orders
     *   service-quote     the `{id}` quote is behind one of the caller's orders
     *   cash-handover     the `{id}` cash hand-over is the caller's
     *   delivery-attempt  the `{id}` failed delivery attempt is the caller's
     *   manifest-today    the `{id}` manifest is the caller's, and is today's (or an earlier day's still open), not a later day's
     *   manifest-stop     the `{id}` stop is on the caller's manifest; pinning or unpinning it (`locked`) only on today's
     *   manifest-stop-today  as `manifest-stop`, and the manifest is today's (or an earlier day's still open)
     *   driver-fields     a driver changes only their own profile fields
     *   driver-creates-orders  the organisation lets drivers create orders (allowDriverCreateOrders)
     *   driver-order      as `driver-creates-orders`, and the new order meets DriverOrders::refusal()
     *   body-driver       a `driver` sent is the caller
     *   body-vehicle      a `vehicle` sent is the caller's vehicle
     *   body-order        an `order` sent is the caller's
     *   scope-driver      a listing is narrowed to the caller (`driver=`)
     *   scope-orders      a listing is narrowed to the caller's orders, or to the offers near them
     *   scope-inspections a listing is narrowed to the caller, or to the caller's vehicle
     *   scope-vehicle     a listing is narrowed to the caller's vehicle (`vehicle=`)
     *   scope-work-orders as `scope-vehicle`, or a listing of the work orders raised on one of the caller's orders (`order=`)
     *   scope-tracking    a listing names a tracking number of one of the caller's orders or items
     */
    public const RULES = [
        // Signing in, resetting a password, joining: the routes allow these to anyone.
        'DriverController@loginWithPhone'              => 'allow',
        'DriverController@verifyCode'                  => 'allow',
        'DriverController@login'                       => 'allow',
        'DriverController@forgotPassword'              => 'allow',
        'DriverController@resetPassword'               => 'allow',
        'NavigatorController@getDriverOnboardSettings' => 'allow',
        'DriverOnboardController@join'                 => 'allow',
        'DriverOnboardController@requestCode'          => 'allow',
        'DriverOnboardController@create'               => 'allow',
        'NavigatorController@getSettings'              => 'allow',

        // The driver themselves.
        'DriverController@registerDevice'                => 'self-if-named',
        'DriverController@changePassword'                => 'self',
        'DriverController@track'                         => 'self',
        'DriverController@unregisterDevice'              => 'self',
        'DriverController@switchOrganization'            => 'self',
        'DriverController@toggleOnline'                  => 'self',
        'DriverController@find'                          => 'self',
        'DriverController@listOrganizations'             => 'self',
        'DriverController@daySummary'                    => 'self',
        'DriverController@currentOrganization'           => 'self',
        'DriverController@update'                        => ['self', 'driver-fields'],
        'ManifestController@forDriver'                   => 'self',
        'DriverDocumentController@index'                 => 'self',
        'DriverDocumentController@store'                 => 'self',
        'DriverNotificationPreferenceController@show'    => 'self',
        'DriverNotificationPreferenceController@update'  => 'self',
        // Their own shifts, availability requests, breaks and hours; each looks up only the driver's own records.
        'DriverShiftController@shifts'                   => 'self',
        'DriverShiftController@seen'                     => 'self',
        'DriverShiftController@availability'             => 'self',
        'DriverShiftController@requestAvailability'      => 'self',
        'DriverShiftController@withdrawAvailability'     => 'self',
        'DriverShiftController@requestTimeAway'          => 'self',
        'DriverShiftController@withdrawTimeAway'         => 'self',
        'DriverShiftController@hours'                    => 'self',
        'DriverShiftController@startBreak'               => 'self',
        'DriverShiftController@endBreak'                 => 'self',
        // Cash on delivery the driver holds, hand-overs at the depot, and their pay: their own only.
        'CashHandoverController@cash'                    => 'self',
        'CashHandoverController@receivers'               => 'self',
        'CashHandoverController@earnings'                => 'self',
        'CashHandoverController@payouts'                 => 'self',
        'CashHandoverController@query'                   => 'scope-driver',
        'CashHandoverController@find'                    => 'cash-handover',
        'CashHandoverController@create'                  => 'body-driver',
        'CashHandoverController@confirm'                 => 'cash-handover',
        'DriverNotificationController@index'             => 'self',
        'DriverNotificationController@read'              => 'self',
        'DriverNotificationController@unread'            => 'self',
        'DriverNotificationController@clear'             => 'self',
        'DriverNotificationController@destroy'           => 'self',
        'DriverAccountController@destroy'                => 'allow',
        'GeofenceController@driverHistory'               => 'self:driverId',
        'DriverController@create'                        => 'deny',
        'DriverController@query'                         => 'deny',
        'DriverController@delete'                        => 'deny',
        'DriverController@simulate'                      => 'deny',

        // Orders: the driver's own, and the offers they may take.
        'OrderController@query'                   => 'scope-orders',
        'OrderController@find'                    => 'order-or-offer',
        'OrderController@getDistanceMatrix'       => 'order-or-offer',
        'OrderController@trackerData'             => 'order-or-offer',
        'OrderController@etaData'                 => 'order-or-offer',
        'OrderController@startOrder'              => 'order-or-offer',
        'OrderController@declineOrder'            => 'order-or-offer',
        'OrderController@dispatchOrder'           => 'order',
        'OrderController@updateActivity'          => 'order',
        'OrderController@completeOrder'           => 'order',
        'OrderController@cashCollected'           => 'order',
        // A failed delivery on the driver's own order, and handing its parcel in at the depot.
        'DeliveryAttemptController@fail'          => 'order',
        'DeliveryAttemptController@returned'      => 'order',
        // The driver's own failed attempts, listed or one by one.
        'DeliveryAttemptController@query'         => 'scope-driver',
        'DeliveryAttemptController@find'          => 'delivery-attempt',
        'OrderController@chatChannel'             => 'order',
        'OrderController@getNextActivity'         => 'order',
        'OrderController@orderComments'           => 'order',
        'OrderController@setDestination'          => 'order',
        'OrderController@captureSignature'        => 'order',
        'OrderController@captureQrScan'           => 'order',
        'OrderController@capturePhoto'            => 'order',
        'OrderController@proofs'                  => 'order',
        'OrderController@getEditableEntityFields' => 'order',
        'OrderTrackingLinkController@show'        => 'order',
        'OrderTrackingLinkController@send'        => 'order',
        // A new order of the driver's own (allowDriverCreateOrders): assigned to them, of a type
        // drivers may use, with its required fields and cash within the limit (DriverOrders).
        'OrderController@create'                  => 'driver-order',
        // The Waypoints step of a new order: road distance and time, and the best order of its waypoints.
        'DriverOrderController@preview'           => 'driver-creates-orders',
        // Customers to name on that new order, or on one of its waypoints: the organisation's
        // customers, id, name, phone and email only (the controller scopes it).
        'NavigatorCustomerController@search'      => 'driver-creates-orders',
        'OrderController@update'                  => 'deny',
        'OrderController@delete'                  => 'deny',
        'OrderController@scheduleOrder'           => 'deny',
        'OrderController@cancelOrder'             => 'deny',
        'OrderConfigController@query'             => 'allow',
        'OrderConfigController@find'              => 'allow',
        'EntityController@find'                   => 'entity',
        'EntityController@update'                 => ['entity', 'entity-fields'],
        'ServiceQuoteController@find'             => 'service-quote',
        'TrackingStatusController@query'          => 'scope-tracking',

        // Routes: ManifestController holds a driver's token to the driver's own manifests.
        'ManifestController@show'       => 'allow',
        'ManifestController@route'      => 'allow',
        // Re-sequencing (optimise, its preview, applying a sequence): the driver's own route, today's only.
        'ManifestController@optimize'   => 'manifest-today',
        // How far the driver's own optimise run has got (the key is scoped to the manifest).
        'ManifestController@optimizeProgress' => 'manifest-today',
        'ManifestController@sequence'         => 'manifest-today',
        'ManifestController@updateStop'       => 'manifest-stop',
        // Stops of the driver's own (fuel, break, depot, other): added to today's route only, and
        // taken off only from it; ManifestController lets a driver remove only a stop they added.
        'ManifestController@addStop'    => 'manifest-today',
        'ManifestController@removeStop' => 'manifest-stop-today',
        // Withdrawing a route change of their own still waiting for dispatch: their own route
        // (ManifestController lets a driver withdraw only a proposal they made).
        'ManifestController@withdrawProposal' => 'manifest-today',
        // Places to add as such a stop: the organisation's own (no customer's) and the geocoder's,
        // name, address and point only (the controller scopes it).
        'NavigatorPlaceController@search'  => 'allow',
        'NavigatorPlaceController@reverse' => 'allow',

        // Reports the driver files.
        'IssueController@create'          => ['body-driver', 'body-order'],
        'IssueController@query'           => 'scope-driver',
        'IssueController@find'            => 'issue',
        'IssueController@timeline'        => 'issue',
        'IssueController@update'          => 'issue',
        'IssueController@delete'          => 'deny',
        'FuelReportController@create'     => ['body-driver', 'body-vehicle'],
        'FuelReportController@query'      => 'scope-driver',
        'FuelReportController@find'       => 'fuel-report',
        'FuelReportController@update'     => 'fuel-report',
        'FuelReportController@delete'     => 'fuel-report',
        'InspectionController@queryForms' => 'allow',
        'InspectionController@findForm'   => 'allow',
        'InspectionController@submit'     => ['body-driver', 'body-vehicle', 'body-order'],
        'InspectionController@query'      => 'scope-inspections',
        'InspectionController@find'       => 'inspection',
        'InspectionController@forVehicle' => 'vehicle',

        // The driver's vehicle. The list of the organization's vehicles and trailers is
        // what a driver picks from; VehicleController and TrailerController hold a
        // driver to their own vehicle for every change.
        'VehicleController@query'           => 'allow',
        'VehicleController@find'            => 'allow',
        'VehicleController@update'          => ['vehicle'],
        'VehicleController@track'           => 'vehicle',
        'VehicleDocumentController@index'   => 'vehicle',
        'VehicleServiceController@index'    => 'vehicle',
        'VehicleActivityController@index'   => 'vehicle',
        'TrailerController@vehicleTrailers' => 'vehicle',
        'TrailerController@query'           => 'allow',
        'TrailerController@find'            => 'allow',
        'TrailerController@connections'     => 'allow',
        'TrailerController@attach'          => 'allow',
        'TrailerController@detach'          => 'allow',
        'WorkOrderController@query'         => 'scope-work-orders',
        'WorkOrderController@find'          => 'work-order',

        // Work orders raised at a step of the driver's own order: answered, and read with their track.
        'OrderWorkOrderController@create' => 'order',
        'OrderWorkOrderController@index'  => 'order',
        // Asking dispatch to add a waypoint to the driver's own order (allowDriverAddOrderWaypoints).
        'OrderWaypointRequestController@create' => 'order',
    ];

    /** The model classes a comment or a file may be about, and how a driver's token reaches each. */
    protected const SUBJECTS = [
        Order::class                => 'order',
        Issue::class                => 'issue',
        FuelReport::class           => 'fuel-report',
        Driver::class               => 'self',
        Vehicle::class              => 'vehicle',
        Entity::class               => 'entity',
        InspectionSubmission::class => 'inspection',
        ChatChannel::class          => 'chat-channel',
        User::class                 => 'user',
    ];

    /** The fields of their own profile a driver may change; the rest are the organization's. */
    public const DRIVER_WRITABLE = [
        'name', 'email', 'phone', 'timezone', 'city', 'country', 'photo', 'vehicle',
        'latitude', 'longitude', 'location', 'heading', 'bearing', 'altitude', 'speed',
    ];

    public function handle(Request $request, \Closure $next)
    {
        return static::gate($request) ?? $next($request);
    }

    /** A refusal for a driver's token, or null to let the request through. */
    public static function gate(Request $request): ?Response
    {
        $driver = DriverToken::driver($request);
        if (!$driver) {
            return static::removedDriverRefusal($request);
        }

        $route  = $request->route();
        $action = $route ? ltrim((string) $route->getActionName(), '\\') : '';

        if (str_starts_with($action, static::CORE_NAMESPACE)) {
            return (new static())->coreRefusal($request, $driver, class_basename($action));
        }

        if (!str_starts_with($action, static::NAMESPACE)) {
            return null;
        }

        $short = substr($action, strlen(static::NAMESPACE));
        $rules = static::RULES[$short] ?? null;
        if ($rules === null) {
            return static::refuse('This endpoint is not open to a driver\'s own sign-in. It is for the organization\'s API key.');
        }

        $gate = new static();
        foreach ((array) $rules as $rule) {
            $refusal = $gate->check($rule, $request, $driver);
            if ($refusal) {
                return $refusal;
            }
        }

        return null;
    }

    /**
     * A person whose driver profile in this organization was deleted while their app was
     * signed in: their token still opens the account, but they are no longer this
     * organization's driver. Refused, with `code: removed_from_organization` so the app can
     * say why. Anyone else (an API key, a person who never drove here) is not touched.
     */
    protected static function removedDriverRefusal(Request $request): ?Response
    {
        if (!DriverToken::isPersonToken($request) || !session('user') || !session('company')) {
            return null;
        }

        try {
            $removed = Driver::onlyTrashed()->where('user_uuid', session('user'))->where('company_uuid', session('company'))->exists()
                && !Driver::where('user_uuid', session('user'))->where('company_uuid', session('company'))->exists();
        } catch (\Throwable $e) {
            return null;
        }

        return $removed ? response()->apiError('You are no longer a driver for this organization.', 403, ['code' => DriverSessions::REMOVED_FROM_ORGANIZATION]) : null;
    }

    public static function refuse(string $message): Response
    {
        return response()->apiError($message, 403);
    }

    protected static function notFound(string $what): Response
    {
        return response()->apiError($what . ' resource not found.', 404);
    }

    protected function check(string $rule, Request $request, Driver $driver): ?Response
    {
        $id = (string) $request->route('id');

        switch ($rule) {
            case 'allow':
                return null;

            case 'deny':
                return static::refuse('A driver\'s own sign-in cannot do this. It is for dispatch or the organization\'s API key.');

            case 'driver-creates-orders':
                return \Fleetbase\FleetOps\Support\DriverOrders::notAllowed($driver);

            case 'driver-order':
                return \Fleetbase\FleetOps\Support\DriverOrders::refusal($request, $driver);

            case 'self':
            case 'self:driverId':
                $named = $rule === 'self' ? $id : (string) $request->route('driverId');

                return $this->isSelf($driver, $named) ? null : static::refuse('A driver can only reach their own account.');

            case 'self-if-named':
                return $id === '' || $this->isSelf($driver, $id) ? null : static::refuse('A driver can only reach their own account.');

            case 'order':
            case 'order-or-offer':
                $order = $this->find(Order::class, $id);
                if (!$order) {
                    return static::notFound('Order');
                }
                if (DriverToken::ownsOrder($driver, $order) || ($rule === 'order-or-offer' && DriverToken::isOpenOffer($order))) {
                    return null;
                }

                return static::refuse('This order is not assigned to you.');

            case 'entity':
                $entity = $this->find(Entity::class, $id);
                if (!$entity) {
                    return static::notFound('Entity');
                }

                return DriverToken::ownsEntity($driver, $entity) ? null : static::refuse('This item is not on an order assigned to you.');

            case 'entity-fields':
                return $this->entityFieldsRefusal($request, $driver, $this->find(Entity::class, $id));

            case 'vehicle':
                $vehicle = $this->find(Vehicle::class, $id);
                if (!$vehicle) {
                    return static::notFound('Vehicle');
                }

                return DriverToken::ownsVehicle($driver, $vehicle) ? null : static::refuse('This is not the vehicle you are assigned to.');

            case 'issue':
                $issue = $this->find(Issue::class, $id);
                if (!$issue) {
                    return static::notFound('Issue');
                }

                return DriverIssues::isTheDriversIssue($issue, $driver->user_uuid) ? null : static::refuse('This issue is not one you reported.');

            case 'fuel-report':
                $report = $this->find(FuelReport::class, $id);
                if (!$report) {
                    return static::notFound('FuelReport');
                }

                return $report->driver_uuid === $driver->uuid ? null : static::refuse('This fuel report is not yours.');

            case 'inspection':
                $submission = $this->find(InspectionSubmission::class, $id);
                if (!$submission) {
                    return static::notFound('Inspection');
                }

                return $this->ownsInspection($driver, $submission) ? null : static::refuse('This inspection is not yours or of your vehicle.');

            case 'work-order':
                $workOrder = $this->find(WorkOrder::class, $id);
                if (!$workOrder) {
                    return static::notFound('WorkOrder');
                }

                if ($driver->vehicle_uuid && $workOrder->target_uuid === $driver->vehicle_uuid) {
                    return null;
                }

                return \Fleetbase\FleetOps\Support\WorkOrderSteps::isOnDriversOrder($workOrder, $driver) ? null : static::refuse('This work order is not on your vehicle or one of your orders.');

            case 'service-quote':
                $quote = $this->find(ServiceQuote::class, $id);
                if (!$quote) {
                    return static::notFound('ServiceQuote');
                }

                return $this->ownsServiceQuote($driver, $quote) ? null : static::refuse('This quote is not for an order assigned to you.');

            case 'driver-fields':
                $beyond = array_values(array_diff(array_keys($request->except(['with', 'expand'])), static::DRIVER_WRITABLE));

                return $beyond ? static::refuse('A driver can change their name, contact details, photo and vehicle; ' . implode(', ', $beyond) . ' is for the organization to change.') : null;

            case 'body-driver':
                $named = $request->input('driver');

                return $named === null || $named === '' || (is_string($named) && $this->isSelf($driver, $named)) ? null : static::refuse('A driver can only file as themselves.');

            case 'body-vehicle':
                $named = $request->input('vehicle');
                if ($named === null || $named === '') {
                    return null;
                }
                $vehicle = is_string($named) ? $this->find(Vehicle::class, $named) : null;

                return $vehicle && DriverToken::ownsVehicle($driver, $vehicle) ? null : static::refuse('A driver can only file for the vehicle they are assigned to.');

            case 'body-order':
                $named = $request->input('order');
                if ($named === null || $named === '') {
                    return null;
                }
                $order = is_string($named) ? $this->find(Order::class, $named) : null;

                return $order && DriverToken::ownsOrder($driver, $order) ? null : static::refuse('A driver can only file about an order assigned to them.');

            case 'cash-handover':
                $handover = $this->find(\Fleetbase\FleetOps\Models\CashHandover::class, $id);
                if (!$handover) {
                    return static::notFound('Cash hand-over');
                }

                return $handover->driver_uuid === $driver->uuid ? null : static::refuse('A driver can only reach their own cash hand-overs.');

            case 'delivery-attempt':
                $attempt = $this->find(\Fleetbase\FleetOps\Models\DeliveryAttempt::class, $id);
                if (!$attempt) {
                    return static::notFound('Delivery attempt');
                }

                return $attempt->driver_uuid === $driver->uuid ? null : static::refuse('A driver can only reach their own delivery attempts.');

            case 'manifest-today':
                $manifest = $this->find(\Fleetbase\FleetOps\Models\Manifest::class, $id);
                if (!$manifest) {
                    return static::notFound('Manifest');
                }
                if ($manifest->driver_uuid !== $driver->uuid) {
                    return static::refuse('This route is not yours.');
                }
                $day = $manifest->scheduled_date?->toDateString();
                if ($day && $day > \Fleetbase\FleetOps\Support\Manifests\ManifestBuilder::today($driver)) {
                    return response()->apiError('A driver can change the order of today\'s route only. Dispatch plans later days.', 403, ['code' => 'manifest_not_today']);
                }

                return null;

            case 'manifest-stop':
            case 'manifest-stop-today':
                $stop         = $this->find(\Fleetbase\FleetOps\Models\ManifestStop::class, $id);
                $stopManifest = $stop ? \Fleetbase\FleetOps\Models\Manifest::where('uuid', $stop->manifest_uuid)->first() : null;
                if (!$stop || !$stopManifest) {
                    return static::notFound('Manifest stop');
                }
                if ($stopManifest->driver_uuid !== $driver->uuid) {
                    return static::refuse('This waypoint is not on your route.');
                }
                if ($request->has('locked') || $rule === 'manifest-stop-today') {
                    $day = $stopManifest->scheduled_date?->toDateString();
                    if ($day && $day > \Fleetbase\FleetOps\Support\Manifests\ManifestBuilder::today($driver)) {
                        return response()->apiError($rule === 'manifest-stop-today' ? 'A driver can change today\'s route only. Dispatch plans later days.' : 'A driver can pin waypoints on today\'s route only. Dispatch plans later days.', 403, ['code' => 'manifest_not_today']);
                    }
                }

                return null;

            case 'scope-driver':
                $this->narrow($request, 'driver', $driver->public_id);

                return null;

            case 'scope-orders':
                $nearby = $request->input('nearby');
                if ($nearby !== null && $nearby !== '') {
                    // The offers near the driver: OrderController lists only what they may take.
                    // Only the public id: that is what OrderController reads as "the offers for this driver".
                    return $nearby === $driver->public_id ? null : static::refuse('A driver can only look for the orders offered near themselves.');
                }
                $this->narrow($request, 'driver', $driver->uuid);

                return null;

            case 'scope-inspections':
                $named = $request->input('driver');
                if ($named !== null && $named !== '' && !(is_string($named) && $this->isSelf($driver, $named))) {
                    return static::refuse('A driver can only list their own inspections.');
                }
                $vehicleId = $request->input('vehicle');
                if ($vehicleId !== null && $vehicleId !== '') {
                    $vehicle = is_string($vehicleId) ? $this->find(Vehicle::class, $vehicleId) : null;
                    if (!$vehicle || !DriverToken::ownsVehicle($driver, $vehicle)) {
                        return static::refuse('A driver can only list the inspections of the vehicle they are assigned to.');
                    }

                    return null;
                }
                $this->narrow($request, 'driver', $driver->public_id);

                return null;

            case 'scope-work-orders':
                $orderId = $request->input('order');
                if ($orderId !== null && $orderId !== '') {
                    $order = is_string($orderId) ? $this->find(Order::class, $orderId) : null;

                    return $order && DriverToken::ownsOrder($driver, $order) ? null : static::refuse('A driver can only list the work orders of an order assigned to them.');
                }

                return $this->check('scope-vehicle', $request, $driver);

            case 'scope-vehicle':
                $vehicleId = $request->input('vehicle');
                $vehicle   = is_string($vehicleId) && $vehicleId !== '' ? $this->find(Vehicle::class, $vehicleId) : null;
                if (($vehicleId !== null && $vehicleId !== '') && (!$vehicle || !DriverToken::ownsVehicle($driver, $vehicle))) {
                    return static::refuse('A driver can only list what is on the vehicle they are assigned to.');
                }
                $own = $driver->vehicle_uuid ? Vehicle::where('uuid', $driver->vehicle_uuid)->value('public_id') : null;
                if (!$own) {
                    return static::refuse('You have no vehicle assigned.');
                }
                $this->narrow($request, 'vehicle', $own);

                return null;

            case 'scope-tracking':
                $number = $request->input('tracking_number', $request->input('tracking_number_uuid'));
                if (!is_string($number) || $number === '') {
                    return static::refuse('A driver lists the statuses of one tracking number of their own orders (`tracking_number`).');
                }
                $trackingNumber = $this->find(TrackingNumber::class, $number);
                if (!$trackingNumber || !$this->ownsTrackingNumber($driver, $trackingNumber)) {
                    return static::refuse('This tracking number is not on an order assigned to you.');
                }

                return null;
        }

        // A rule nobody wrote a check for is a mistake; refuse rather than let it through.
        return static::refuse('This endpoint is not open to a driver\'s own sign-in.');
    }

    /** Core's routes, as they concern a driver: comments and files about records that must be the driver's. */
    protected function coreRefusal(Request $request, Driver $driver, string $action): ?Response
    {
        switch ($action) {
            case 'CommentController@create':
                $parent = $request->input('parent') ?: $request->input('parent_comment_uuid');
                if ($parent) {
                    $comment = Comment::where('company_uuid', session('company'))
                        ->where(fn ($query) => $query->where('uuid', $parent)->orWhere('public_id', $parent))
                        ->first();
                    if (!$comment) {
                        return null; // Core answers that the subject is invalid.
                    }

                    return $this->subjectRefusal($driver, $comment->subject_type, $comment->subject_uuid);
                }

                $subject = $request->input('subject');
                $type    = is_array($subject) ? data_get($subject, 'type') : $request->input('subject_type');
                $id      = is_array($subject) ? data_get($subject, 'id') : ($request->input('subject_id') ?: $request->input('subject_uuid'));

                return $type && $id ? $this->subjectRefusal($driver, $type, $id) : null;

            case 'FileController@create':
            case 'FileController@createFromBase64':
            case 'FileController@update':
                $type = $request->input('subject_type');
                $id   = $request->input('subject_uuid') ?: $request->input('subject_id');

                return $type && $id ? $this->subjectRefusal($driver, $type, $id) : null;
        }

        return null;
    }

    /** Whether a driver may attach a comment or a file to this record. */
    protected function subjectRefusal(Driver $driver, $type, $id): ?Response
    {
        $refusal = static::refuse('A driver can only comment on or attach files to their own orders, reports, vehicle and chats.');
        if (!is_string($type) || !is_string($id)) {
            return $refusal;
        }

        try {
            $class = Utils::getMutationType($type);
            // getMutationType does not throw for a string, so the catch is a guard only.
            // @codeCoverageIgnoreStart
        } catch (\Throwable $e) {
            return $refusal;
        }
        // @codeCoverageIgnoreEnd

        $kind = static::SUBJECTS[ltrim((string) $class, '\\')] ?? null;
        if ($kind === null) {
            return $refusal;
        }

        if ($kind === 'user') {
            return $id === $driver->user_uuid || $id === User::where('uuid', $driver->user_uuid)->value('public_id') ? null : $refusal;
        }

        if ($kind === 'self') {
            return $this->isSelf($driver, $id) ? null : $refusal;
        }

        $record = $this->find($class, $id);
        if (!$record) {
            return null; // Core answers that the subject is invalid.
        }

        $owns = match ($kind) {
            'order'        => DriverToken::ownsOrder($driver, $record),
            'issue'        => DriverIssues::isTheDriversIssue($record, $driver->user_uuid),
            'fuel-report'  => $record->driver_uuid === $driver->uuid,
            'vehicle'      => DriverToken::ownsVehicle($driver, $record),
            'entity'       => DriverToken::ownsEntity($driver, $record),
            'inspection'   => $this->ownsInspection($driver, $record),
            'chat-channel' => ChatParticipant::where(['chat_channel_uuid' => $record->uuid, 'user_uuid' => $driver->user_uuid])->exists(),
            // Every kind in SUBJECTS is matched above; 'user' and 'self' return earlier.
            default        => false, // @codeCoverageIgnore
        };

        return $owns ? null : $refusal;
    }

    /** Only the fields the order's type lets a driver edit, and whether the item is damaged. */
    protected function entityFieldsRefusal(Request $request, Driver $driver, ?Entity $entity): ?Response
    {
        if (!$entity) {
            return static::notFound('Entity');
        }

        $order    = Order::where('payload_uuid', $entity->payload_uuid)->where('driver_assigned_uuid', $driver->uuid)->first();
        $editable = array_merge(['damaged'], $order ? static::editableEntityFields($order) : []);
        $beyond   = array_values(array_diff(array_keys($request->except(['with', 'expand'])), $editable));

        return $beyond ? static::refuse('A driver can change only the fields this order type lets drivers edit; ' . implode(', ', $beyond) . ' is for dispatch to change.') : null;
    }

    /**
     * The item fields drivers may edit on orders of this order's type (FleetOps → Settings → Entity editing).
     * `$settings` is the saved setting when the caller has already read it; left out, it is read here.
     */
    public static function editableEntityFields(Order $order, ?array $settings = null): array
    {
        $settings ??= Setting::where('key', 'fleet-ops.entity-editing-settings')->value('value');
        if (!$order->order_config_uuid || !is_array($settings)) {
            return [];
        }

        $config = $settings[$order->order_config_uuid] ?? null;
        if ($config === null) {
            $publicId = \Fleetbase\FleetOps\Models\OrderConfig::where('uuid', $order->order_config_uuid)->value('public_id');
            $config   = $publicId ? ($settings[$publicId] ?? null) : null;
        }

        if (!is_array($config)) {
            return [];
        }
        if (array_is_list($config)) {
            return array_values(array_filter($config, 'is_string'));
        }
        if (array_key_exists('is_editable', $config) && !$config['is_editable']) {
            return [];
        }

        $fields = $config['editable_entity_fields'] ?? $config['fields'] ?? $config['editable'] ?? [];

        return is_array($fields) ? array_values(array_filter($fields, 'is_string')) : [];
    }

    protected function isSelf(Driver $driver, ?string $id): bool
    {
        return DriverToken::names($driver, $id);
    }

    protected function ownsInspection(Driver $driver, InspectionSubmission $submission): bool
    {
        return $submission->driver_uuid === $driver->uuid || ($driver->vehicle_uuid && $submission->vehicle_uuid === $driver->vehicle_uuid);
    }

    protected function ownsServiceQuote(Driver $driver, ServiceQuote $quote): bool
    {
        $rates = PurchaseRate::where('service_quote_uuid', $quote->uuid)->pluck('uuid')->all();

        return Order::where('driver_assigned_uuid', $driver->uuid)
            ->where(function ($query) use ($quote, $rates) {
                if ($quote->payload_uuid) {
                    $query->where('payload_uuid', $quote->payload_uuid);
                }
                if ($rates) {
                    $query->orWhereIn('purchase_rate_uuid', $rates);
                }
                if (!$quote->payload_uuid && !$rates) {
                    $query->whereRaw('1 = 0');
                }
            })
            ->exists();
    }

    protected function ownsTrackingNumber(Driver $driver, TrackingNumber $trackingNumber): bool
    {
        if (Order::where('tracking_number_uuid', $trackingNumber->uuid)->where('driver_assigned_uuid', $driver->uuid)->exists()) {
            return true;
        }

        $entity = Entity::where('tracking_number_uuid', $trackingNumber->uuid)->first();

        return $entity !== null && DriverToken::ownsEntity($driver, $entity);
    }

    /**
     * Narrow a listing by setting its filter to the driver, whatever was asked. The
     * listing's own filters still apply on top, so asking for anyone else finds nothing.
     * Set on the query string, which the response cache keys on, so a narrowed listing
     * is never answered from (or kept as) the organization's.
     */
    protected function narrow(Request $request, string $param, string $value): void
    {
        $request->query->set($param, $value);
        $request->merge([$param => $value]);
    }

    /** A record of the session's company by public id, internal id or uuid, the way its controller finds it. */
    protected function find(string $class, string $id): ?Model
    {
        if ($id === '') {
            return null;
        }

        try {
            return $class::findRecordOrFail($id);
        } catch (\Throwable $e) {
            // Not by public or internal id; by uuid below.
        }

        try {
            $model = new $class();
            $query = $class::where($model->qualifyColumn('uuid'), $id);
            if (session('company') && \Illuminate\Support\Facades\Schema::hasColumn($model->getTable(), 'company_uuid')) {
                $query->where($model->qualifyColumn('company_uuid'), session('company'));
            }

            return $query->first();
        } catch (\Throwable $e) {
            return null;
        }
    }
}
