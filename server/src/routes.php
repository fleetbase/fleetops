<?php

use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| is assigned the "api" middleware group. Enjoy building your API!
|
*/
Route::prefix(config('fleetops.api.routing.prefix'))->namespace('Fleetbase\FleetOps\Http\Controllers')->group(
    function ($router) {
        // Tokenised inspection links, for people with no console login. The
        // link itself is the credential, so what guards it lives here: a rate
        // limit per address on every call, and a tighter one on uploads. Each
        // limiter has its own prefix so the two do not share one counter.
        // Every answer is JSON, so a refused submission reaches the page with
        // its reasons instead of as a redirect back to it.
        // The public customer tracking page. A tracking number alone gives a coarse status;
        // a one-time code to the customer's own contact details unlocks their stops. Lookups
        // are rate limited inside the controller, so a throttled lookup answers exactly like
        // an unknown number; code sends and checks have limits of their own there too.
        $router->prefix('public/track')->namespace('Public')->middleware([Fleetbase\FleetOps\Http\Middleware\ForceJsonResponse::class])->group(function ($router) {
            $router->get('config', 'TrackingController@config');
            $router->get('account/orders', 'TrackingController@accountOrders');
            $router->delete('session', 'TrackingController@signOut');
            $router->get('{number}', 'TrackingController@show');
            $router->post('{number}/codes', 'TrackingController@sendCode');
            $router->post('{number}/codes/verify', 'TrackingController@verifyCode');
            $router->put('{number}/instructions', 'TrackingController@updateInstructions');
            $router->get('{number}/proofs/{id}', 'TrackingController@proof');
            $router->post('{number}/report', 'TrackingController@report');
            $router->get('{number}/socket-token', 'TrackingController@socketToken');
            $router->post('{number}/share', 'TrackingController@redeemShare');
        });

        // Which Navigator app versions this instance (and an organization) still accepts, read
        // by the app before and after sign-in: no credential, its own rate limit.
        $router->prefix('public/navigator')->namespace('Public')->middleware([Fleetbase\FleetOps\Http\Middleware\ForceJsonResponse::class, 'throttle:60,1,navigator-app-version'])->group(function ($router) {
            $router->get('app-version', 'NavigatorAppVersionController@show');
        });

        $router->prefix('public')->namespace('Public')->middleware([Fleetbase\FleetOps\Http\Middleware\ForceJsonResponse::class, 'throttle:60,1,inspection-public'])->group(function ($router) {
            $router->get('inspections/forms/{id}', 'PublicInspectionController@show');
            $router->post('inspections/forms/{id}/submit', 'PublicInspectionController@submit');
            $router->post('inspections/forms/{id}/files', 'PublicInspectionController@upload')->middleware('throttle:20,1,inspection-upload');
        });

        /*
        |--------------------------------------------------------------------------
        | Consumable FleetOps API Routes
        |--------------------------------------------------------------------------
        |
        | End-user API routes, these are routes that the SDK and applications will interface with, and require API credentials.
        */
        /*
        |--------------------------------------------------------------------------
        | Driver sign-in routes
        |--------------------------------------------------------------------------
        |
        | What a driver app calls before its driver has signed in. Besides an API
        | credential these accept the instance's platform token, so an app built for
        | the whole instance (Navigator) needs no organization's key: the driver's
        | organization comes from their account. The platform token ships inside
        | apps, so nothing may be added here that isn't safe for anyone to call.
        */
        $router->group(['prefix' => 'v1', 'middleware' => ['fleetbase.api-or-platform', Fleetbase\FleetOps\Http\Middleware\TransformLocationMiddleware::class], 'namespace' => 'Api\v1'], function ($router) {
            $router->group(['prefix' => 'drivers'], function () use ($router) {
                // Routes that send a text message carry a small per-address bucket on top
                // of the credential throttle; the SMS guard in core bounds the spend.
                $router->post('login-with-sms', 'DriverController@loginWithPhone')->middleware('throttle:5,1,fleetops-sms');
                $router->post('verify-code', 'DriverController@verifyCode');
                $router->post('login', 'DriverController@login');
                // Resetting a password requires a code, which a general PUT can't express.
                $router->post('forgot-password', 'DriverController@forgotPassword')->middleware('throttle:5,1,fleetops-sms');
                $router->post('reset-password', 'DriverController@resetPassword');
            });

            // What an organization lets a new driver do from the app. Read before
            // sign-in, so it accepts the platform token; it reveals only the
            // organization's name and its onboarding choices.
            $router->group(['prefix' => 'onboard'], function () use ($router) {
                $router->get('driver-onboard-settings/{companyId}', 'NavigatorController@getDriverOnboardSettings');

                // A new driver signing themselves up with the organization's join code.
                // Each call checks that the organization still allows it.
                $router->get('join/{code}', 'DriverOnboardController@join')->middleware('throttle:20,1,fleetops-join');
                $router->post('request-code', 'DriverOnboardController@requestCode')->middleware('throttle:5,1,fleetops-sms');
                $router->post('driver', 'DriverOnboardController@create')->middleware('throttle:10,1,fleetops-join');
            });
        });

        // A driver's own token (the Navigator app) reaches only the actions listed in
        // Http/Middleware/RestrictDriverToken::RULES, each with what it must meet (the
        // driver's own order, vehicle, report…). A route added here is closed to drivers
        // until it is listed there. API keys are not affected.
        $router->group(['prefix' => 'v1', 'middleware' => ['fleetbase.api', Fleetbase\FleetOps\Http\Middleware\TransformLocationMiddleware::class], 'namespace' => 'Api\v1'], function ($router) {
            // What the organization shows its drivers in the Navigator app.
            $router->get('navigator/settings', 'NavigatorController@getSettings');
            // Places a driver may add to their route as a stop of their own: name, address and point only.
            $router->get('navigator/places/search', 'NavigatorPlaceController@search');
            // What is at a point on the map (a driver dropping a pin): the geocoder's addresses there.
            $router->get('navigator/places/reverse', 'NavigatorPlaceController@reverse');
            // Customers a driver may name on a new order of their own (allowDriverCreateOrders): id, name, phone and email only.
            $router->get('navigator/customers/search', 'NavigatorCustomerController@search');
            // A driver's new order (allowDriverCreateOrders): road distance, time and best order of its waypoints.
            $router->post('navigator/order-preview', 'DriverOrderController@preview');

            // drivers routes
            $router->group(['prefix' => 'drivers', 'middleware' => []], function () use ($router) {
                $router->post('register-device', 'DriverController@registerDevice');
                // A driver deleting their own account (App Store 5.1.1(v)). Their own
                // token only; registered before `{id}` so `me` is not taken for an id.
                $router->delete('me', 'DriverAccountController@destroy');
                // Changing a password requires proving the old one, which a general
                // PUT can't express. Signing in and resetting one are above.
                $router->post('{id}/change-password', 'DriverController@changePassword');
                $router->post('{id}/simulate', 'DriverController@simulate');
                $router->match(['put', 'patch', 'post'], '{id}/track', 'DriverController@track');
                $router->post('{id}/register-device', 'DriverController@registerDevice');
                $router->post('{id}/unregister-device', 'DriverController@unregisterDevice');
                $router->post('{id}/switch-organization', 'DriverController@switchOrganization');
                $router->post('{id}/toggle-online', 'DriverController@toggleOnline');
                $router->post('/', 'DriverController@create');
                $router->get('/', 'DriverController@query');
                $router->get('{id}', 'DriverController@find');
                $router->get('{id}/organizations', 'DriverController@listOrganizations');
                // A driver's own routes for the day.
                $router->get('{id}/manifests', 'ManifestController@forDriver');
                // What a driver did on one day: waypoints, orders, distance, time on duty.
                $router->get('{id}/day-summary', 'DriverController@daySummary');
                // Cash on delivery the driver holds, who at the depot may take it, and their pay.
                $router->get('{id}/cash', 'CashHandoverController@cash');
                $router->get('{id}/cash-receivers', 'CashHandoverController@receivers');
                $router->get('{id}/earnings', 'CashHandoverController@earnings');
                $router->get('{id}/payouts', 'CashHandoverController@payouts');
                // The documents the organization asks of a driver, and the driver's own copies.
                $router->get('{id}/documents', 'DriverDocumentController@index');
                $router->post('{id}/documents', 'DriverDocumentController@store')->middleware('throttle:20,1,fleetops-driver-documents');
                // What the driver wants to be rung about.
                $router->get('{id}/notification-preferences', 'DriverNotificationPreferenceController@show');
                $router->match(['put', 'patch', 'post'], '{id}/notification-preferences', 'DriverNotificationPreferenceController@update');
                // Shifts, availability, breaks and hours: the driver's own (Navigator Home, My shifts, My hours, On break).
                $router->get('{id}/shifts', 'DriverShiftController@shifts');
                $router->post('{id}/shifts/{shift}/seen', 'DriverShiftController@seen');
                $router->get('{id}/availability', 'DriverShiftController@availability');
                $router->post('{id}/availability', 'DriverShiftController@requestAvailability');
                $router->delete('{id}/availability/request', 'DriverShiftController@withdrawAvailability');
                $router->post('{id}/time-away', 'DriverShiftController@requestTimeAway');
                $router->delete('{id}/time-away/{timeAway}', 'DriverShiftController@withdrawTimeAway');
                $router->get('{id}/hours', 'DriverShiftController@hours');
                $router->post('{id}/break/start', 'DriverShiftController@startBreak');
                $router->post('{id}/break/end', 'DriverShiftController@endBreak');
                // The driver's own notifications: the bell on Home and Me › Activity.
                $router->get('{id}/notifications', 'DriverNotificationController@index');
                $router->post('{id}/notifications/read', 'DriverNotificationController@read');
                $router->post('{id}/notifications/unread', 'DriverNotificationController@unread');
                $router->post('{id}/notifications/clear', 'DriverNotificationController@clear');
                $router->delete('{id}/notifications/{notification}', 'DriverNotificationController@destroy');
                $router->get('{id}/current-organization', 'DriverController@currentOrganization');
                $router->put('{id}', 'DriverController@update');
                $router->delete('{id}', 'DriverController@delete');
            });
            // contacts routes
            $router->group(['prefix' => 'contacts'], function () use ($router) {
                $router->post('/', 'ContactController@create');
                $router->get('/', 'ContactController@query');
                $router->get('{id}', 'ContactController@find');
                $router->put('{id}', 'ContactController@update');
                $router->delete('{id}', 'ContactController@delete');
            });
            // order-configs — read-only public projection of the OrderConfig flow.
            $router->group(['prefix' => 'order-configs'], function () use ($router) {
                $router->get('/', 'OrderConfigController@query');
                $router->get('{id}', 'OrderConfigController@find');
            });
            // customers routes — public B2C customer auth + customer-scoped orders.
            //  - Public endpoints: API key only (resolves company from credential)
            //  - Authenticated endpoints: API key + `Customer-Token` header (Sanctum)
            $router->group(['prefix' => 'customers', 'middleware' => []], function () use ($router) {
                // Public auth flows
                $router->post('request-creation-code', 'CustomerController@requestCreationCode')->middleware('throttle:5,1,fleetops-sms');
                $router->post('/', 'CustomerController@create');
                $router->post('login', 'CustomerController@login');
                $router->post('login-with-sms', 'CustomerController@loginWithPhone')->middleware('throttle:5,1,fleetops-sms');
                $router->post('request-code', 'CustomerController@requestCode')->middleware('throttle:5,1,fleetops-sms');
                $router->post('verify-code', 'CustomerController@verifyCode');
                $router->post('forgot-password', 'CustomerController@forgotPassword')->middleware('throttle:5,1,fleetops-sms');
                $router->post('reset-password', 'CustomerController@resetPassword');

                // Authenticated (require Customer-Token)
                $router->group(['middleware' => [Fleetbase\FleetOps\Http\Middleware\AuthenticateCustomerToken::class]], function () use ($router) {
                    $router->get('me', 'CustomerController@me');
                    $router->put('me', 'CustomerController@updateMe');
                    $router->match(['post', 'patch'], 'me', 'CustomerController@updateMe');
                    $router->post('logout', 'CustomerController@logout');
                    $router->post('logout-all', 'CustomerController@logoutAll');
                    $router->post('register-device', 'CustomerController@registerDevice');
                    $router->post('me/phone-code', 'CustomerController@requestPhoneChangeCode')->middleware('throttle:5,1,fleetops-sms');
                    $router->get('geocode', 'CustomerController@geocode');
                    $router->get('places', 'CustomerController@places');
                    $router->get('places/search', 'CustomerController@searchPlaces');
                    $router->post('places', 'CustomerController@savePlace');
                    $router->put('places/{id}', 'CustomerController@updatePlace');
                    $router->delete('places/{id}', 'CustomerController@deletePlace');
                    $router->get('orders', 'CustomerController@orders');
                    $router->post('orders', 'CustomerController@createOrder');
                    $router->get('orders/{id}', 'CustomerController@findOrder');
                    $router->post('orders/{id}/dispatch', 'CustomerController@dispatchOrder');
                    $router->post('orders/{id}/cancel', 'CustomerController@cancelOrder');
                    $router->get('orders/{id}/driver', 'CustomerController@orderDriver');
                    $router->get('orders/{id}/tracker', 'CustomerController@orderTracker');
                    $router->get('orders/{id}/eta', 'CustomerController@orderEta');
                    $router->get('orders/{id}/messages', 'CustomerController@orderMessages');
                    $router->post('orders/{id}/messages', 'CustomerController@sendOrderMessage')->middleware('throttle:30,1');
                    $router->post('orders/{id}/rating', 'CustomerController@rateOrder');
                    $router->post('orders/{id}/share', 'CustomerController@shareOrder');
                    $router->delete('me', 'CustomerController@deleteMe');
                });
            });
            // vendors routes
            $router->group(['prefix' => 'vendors'], function () use ($router) {
                $router->post('/', 'VendorController@create');
                $router->get('/', 'VendorController@query');
                $router->get('{id}', 'VendorController@find');
                $router->put('{id}', 'VendorController@update');
                $router->delete('{id}', 'VendorController@delete');
            });
            // issue routes
            $router->group(['prefix' => 'issues'], function () use ($router) {
                $router->post('/', 'IssueController@create');
                $router->get('/', 'IssueController@query');
                $router->get('{id}', 'IssueController@find');
                // What has happened to an issue since it was filed.
                $router->get('{id}/timeline', 'IssueController@timeline');
                $router->put('{id}', 'IssueController@update');
                $router->delete('{id}', 'IssueController@delete');
            });
            // Cash handed in at the depot.
            $router->group(['prefix' => 'cash-handovers'], function () use ($router) {
                $router->get('/', 'CashHandoverController@query');
                $router->post('/', 'CashHandoverController@create');
                $router->get('{id}', 'CashHandoverController@find');
                $router->post('{id}/confirm', 'CashHandoverController@confirm');
            });
            // Failed delivery attempts across orders (a driver's token sees only their own).
            $router->group(['prefix' => 'delivery-attempts'], function () use ($router) {
                $router->get('/', 'DeliveryAttemptController@query');
                $router->get('{id}', 'DeliveryAttemptController@find');
            });
            // fuel-reports routes
            $router->group(['prefix' => 'fuel-reports'], function () use ($router) {
                $router->post('/', 'FuelReportController@create');
                $router->get('/', 'FuelReportController@query');
                $router->get('{id}', 'FuelReportController@find');
                $router->put('{id}', 'FuelReportController@update');
                $router->delete('{id}', 'FuelReportController@delete');
            });
            // fuel-transactions routes
            $router->group(['prefix' => 'fuel-transactions'], function () use ($router) {
                $router->post('/', 'FuelTransactionController@create');
                $router->get('/', 'FuelTransactionController@query');
                $router->get('{id}', 'FuelTransactionController@find');
                $router->put('{id}', 'FuelTransactionController@update');
                $router->delete('{id}', 'FuelTransactionController@delete');
                $router->post('{id}/match-vehicle', 'FuelTransactionController@matchVehicle');
                $router->post('{id}/match-order', 'FuelTransactionController@matchOrder');
                $router->post('{id}/reprocess', 'FuelTransactionController@reprocess');
                $router->post('{id}/review', 'FuelTransactionController@review');
            });
            // equipment routes
            $router->group(['prefix' => 'equipment'], function () use ($router) {
                $router->post('/', 'EquipmentController@create');
                $router->get('/', 'EquipmentController@query');
                $router->get('{id}', 'EquipmentController@find');
                $router->put('{id}', 'EquipmentController@update');
                $router->delete('{id}', 'EquipmentController@delete');
                $router->post('{id}/attach', 'EquipmentController@attach');
                $router->post('{id}/detach', 'EquipmentController@detach');
            });
            // parts routes
            $router->group(['prefix' => 'parts'], function () use ($router) {
                $router->post('/', 'PartController@create');
                $router->get('/', 'PartController@query');
                $router->get('{id}', 'PartController@find');
                $router->put('{id}', 'PartController@update');
                $router->delete('{id}', 'PartController@delete');
            });
            // work-orders routes
            $router->group(['prefix' => 'work-orders'], function () use ($router) {
                $router->post('/', 'WorkOrderController@create');
                $router->get('/', 'WorkOrderController@query');
                $router->get('{id}', 'WorkOrderController@find');
                $router->put('{id}', 'WorkOrderController@update');
                $router->delete('{id}', 'WorkOrderController@delete');
                $router->post('{id}/send', 'WorkOrderController@send');
            });
            // devices routes
            $router->group(['prefix' => 'devices'], function () use ($router) {
                $router->post('/', 'DeviceController@create');
                $router->get('/', 'DeviceController@query');
                $router->get('{id}', 'DeviceController@find');
                $router->put('{id}', 'DeviceController@update');
                $router->delete('{id}', 'DeviceController@delete');
                $router->post('{id}/attach', 'DeviceController@attach');
                $router->post('{id}/detach', 'DeviceController@detach');
            });
            // sensors routes
            $router->group(['prefix' => 'sensors'], function () use ($router) {
                $router->post('/', 'SensorController@create');
                $router->get('/', 'SensorController@query');
                $router->get('{id}', 'SensorController@find');
                $router->put('{id}', 'SensorController@update');
                $router->delete('{id}', 'SensorController@delete');
            });
            // orders routes
            $router->group(['prefix' => 'orders', 'middleware' => []], function () use ($router) {
                $router->post('/', 'OrderController@create');
                $router->get('/', 'OrderController@query');
                $router->get('{id}', 'OrderController@find');
                $router->get('{id}/distance-and-time', 'OrderController@getDistanceMatrix');
                $router->match(['post', 'patch'], '{id}/schedule', 'OrderController@scheduleOrder');
                $router->match(['post', 'patch'], '{id}/dispatch', 'OrderController@dispatchOrder');
                $router->post('{id}/start', 'OrderController@startOrder');
                $router->post('{id}/decline', 'OrderController@declineOrder');
                $router->delete('{id}/cancel', 'OrderController@cancelOrder');
                $router->match(['post', 'patch'], '{id}/update-activity', 'OrderController@updateActivity');
                $router->post('{id}/complete', 'OrderController@completeOrder');
                // The driver says they took the cash an order asks for.
                $router->post('{id}/cash-collected', 'OrderController@cashCollected');
                // A failed delivery: why, what the driver did, and what happens to the parcel.
                $router->post('{id}/fail', 'DeliveryAttemptController@fail');
                $router->post('{id}/returned', 'DeliveryAttemptController@returned');
                // The order's chat between its driver and dispatch: returned, and started when there is none yet.
                $router->post('{id}/chat-channel', 'OrderController@chatChannel');
                $router->get('{id}/next-activity', 'OrderController@getNextActivity');
                $router->get('{id}/tracker', 'OrderController@trackerData');
                $router->get('{id}/eta', 'OrderController@etaData');
                $router->get('{id}/comments', 'OrderController@orderComments');
                $router->match(['post', 'patch'], '{id}/set-destination/{placeId}', 'OrderController@setDestination');
                $router->post('{id}/capture-signature/{subjectId?}', 'OrderController@captureSignature');
                $router->post('{id}/capture-qr/{subjectId?}', 'OrderController@captureQrScan');
                $router->post('{id}/capture-photo/{subjectId?}', 'OrderController@capturePhoto');
                $router->get('{id}/proofs/{subjectId?}', 'OrderController@proofs');
                $router->put('{id}', 'OrderController@update');
                $router->delete('{id}', 'OrderController@delete');
                $router->get('{id}/editable-entity-fields', 'OrderController@getEditableEntityFields');
                // The customer's live tracking link (Navigator "Share live tracking"): read it, or send or record a share.
                $router->get('{id}/tracking-link', 'OrderTrackingLinkController@show');
                $router->post('{id}/tracking-link', 'OrderTrackingLinkController@send');
                // Work orders raised at the order's steps (Navigator): answer a step, and read them with their track.
                $router->post('{id}/work-orders', 'OrderWorkOrderController@create');
                // A driver asks dispatch to add a waypoint to the order (allowDriverAddOrderWaypoints); the order is not changed.
                $router->post('{id}/waypoint-requests', 'OrderWaypointRequestController@create');
                $router->get('{id}/work-orders', 'OrderWorkOrderController@index');
            });
            // manifests — a driver's route. Read and run only: creating,
            // cancelling and deleting a manifest is dispatch work and stays on
            // the internal namespace.
            $router->group(['prefix' => 'manifests'], function () use ($router) {
                $router->get('{id}', 'ManifestController@show');
                $router->get('{id}/route', 'ManifestController@route');
                $router->post('{id}/optimize', 'ManifestController@optimize');
                // Where a run started with a progress_key has got to, read while the app waits.
                $router->get('{id}/optimize/progress/{key}', 'ManifestController@optimizeProgress');
                $router->post('{id}/sequence', 'ManifestController@sequence');
                // A stop of no order: fuel, a break, the depot, another place.
                $router->post('{id}/stops', 'ManifestController@addStop');
                // The driver takes back a route change still waiting for dispatch.
                $router->delete('{id}/proposals/{proposal}', 'ManifestController@withdrawProposal');
            });
            $router->group(['prefix' => 'manifest-stops'], function () use ($router) {
                $router->patch('{id}', 'ManifestController@updateStop');
                $router->post('{id}', 'ManifestController@updateStop');
                // Taking a stop of no order off the route (a driver: only one they added).
                $router->delete('{id}', 'ManifestController@removeStop');
            });
            // inspections — a driver's DVIR. Read the published forms and file
            // against them; authoring forms and reviewing submissions is fleet
            // management and stays on the internal namespace. A refused submit
            // answers 422 in JSON: without ForceJsonResponse, a client that did
            // not ask for JSON was redirected instead.
            $router->group(['prefix' => 'inspection-forms', 'middleware' => [Fleetbase\FleetOps\Http\Middleware\ForceJsonResponse::class]], function () use ($router) {
                $router->get('/', 'InspectionController@queryForms');
                $router->get('{id}', 'InspectionController@findForm');
            });
            $router->group(['prefix' => 'inspections', 'middleware' => [Fleetbase\FleetOps\Http\Middleware\ForceJsonResponse::class]], function () use ($router) {
                $router->post('/', 'InspectionController@submit');
                $router->get('/', 'InspectionController@query');
                $router->get('{id}', 'InspectionController@find');
            });

            // entities routes
            $router->group(['prefix' => 'entities'], function () use ($router) {
                $router->post('/', 'EntityController@create');
                $router->get('/', 'EntityController@query');
                $router->get('{id}', 'EntityController@find');
                $router->put('{id}', 'EntityController@update');
                $router->delete('{id}', 'EntityController@delete');
            });
            // payloads routes
            $router->group(['prefix' => 'payloads'], function () use ($router) {
                $router->post('/', 'PayloadController@create');
                $router->get('/', 'PayloadController@query');
                $router->get('{id}', 'PayloadController@find');
                $router->put('{id}', 'PayloadController@update');
                $router->delete('{id}', 'PayloadController@delete');
            });
            // purchase-rates routes
            $router->group(['prefix' => 'purchase-rates'], function () use ($router) {
                $router->post('/', 'PurchaseRateController@create');
                $router->get('/', 'PurchaseRateController@query');
                $router->get('{id}', 'PurchaseRateController@find');
            });
            // places routes
            $router->group(['prefix' => 'places'], function () use ($router) {
                $router->post('/', 'PlaceController@create');
                $router->get('/', 'PlaceController@query');
                $router->get('search', 'PlaceController@search');
                $router->get('{id}', 'PlaceController@find');
                $router->put('{id}', 'PlaceController@update');
                $router->delete('{id}', 'PlaceController@delete');
            });
            // zones routes
            $router->group(['prefix' => 'zones'], function () use ($router) {
                $router->post('/', 'ZoneController@create');
                $router->get('/', 'ZoneController@query');
                $router->get('{id}', 'ZoneController@find');
                $router->put('{id}', 'ZoneController@update');
                $router->delete('{id}', 'ZoneController@delete');
            });
            // service-areas routes
            $router->group(['prefix' => 'service-areas'], function () use ($router) {
                $router->post('/', 'ServiceAreaController@create');
                $router->get('/', 'ServiceAreaController@query');
                $router->get('{id}', 'ServiceAreaController@find');
                $router->put('{id}', 'ServiceAreaController@update');
                $router->delete('{id}', 'ServiceAreaController@delete');
            });
            // geofences routes
            $router->group(['prefix' => 'geofences'], function () use ($router) {
                $router->get('events', 'GeofenceController@events');
                $router->get('inventory', 'GeofenceController@inventory');
                $router->get('dwell-report', 'GeofenceController@dwellReport');
                $router->get('driver/{driverId}/history', 'GeofenceController@driverHistory');
            });
            // service-rates routes
            $router->group(['prefix' => 'service-rates'], function () use ($router) {
                $router->post('/', 'ServiceRateController@create');
                $router->get('/', 'ServiceRateController@query');
                $router->get('{id}', 'ServiceRateController@find');
                $router->put('{id}', 'ServiceRateController@update');
                $router->delete('{id}', 'ServiceRateController@delete');
            });
            // service-quotes routes
            $router->group(['prefix' => 'service-quotes'], function () use ($router) {
                $router->get('/', 'ServiceQuoteController@query');
                $router->get('{id}', 'ServiceQuoteController@find');
            });
            // tracking-numbers routes
            $router->group(['prefix' => 'tracking-numbers'], function () use ($router) {
                $router->post('/', 'TrackingNumberController@create');
                $router->post('from-qr', 'TrackingNumberController@fromQR');
                $router->get('/', 'TrackingNumberController@query');
                $router->get('{id}', 'TrackingNumberController@find');
                $router->delete('{id}', 'TrackingNumberController@delete');
            });
            // tracking-statuses routes
            $router->group(['prefix' => 'tracking-statuses'], function () use ($router) {
                $router->post('/', 'TrackingStatusController@create');
                $router->get('/', 'TrackingStatusController@query');
                $router->get('{id}', 'TrackingStatusController@find');
                $router->put('{id}', 'TrackingStatusController@update');
                $router->delete('{id}', 'TrackingStatusController@delete');
            });
            // vehicle routes
            $router->group(['prefix' => 'vehicles'], function () use ($router) {
                $router->post('/', 'VehicleController@create');
                $router->get('/', 'VehicleController@query');
                $router->get('{id}', 'VehicleController@find');
                $router->put('{id}', 'VehicleController@update');
                $router->delete('{id}', 'VehicleController@delete');
                $router->match(['put', 'patch', 'post'], '{id}/track', 'VehicleController@track');
                $router->get('{id}/trailers', 'TrailerController@vehicleTrailers');
                // A vehicle's inspection history, for the driver app's vehicle screen.
                $router->get('{id}/inspections', 'InspectionController@forVehicle')->middleware(Fleetbase\FleetOps\Http\Middleware\ForceJsonResponse::class);
                // The vehicle's papers, when it is next due for service, and its logbook — for the driver app's vehicle screens.
                $router->get('{id}/documents', 'VehicleDocumentController@index');
                $router->get('{id}/maintenance-schedules', 'VehicleServiceController@index');
                $router->get('{id}/activity', 'VehicleActivityController@index');
            });
            // trailer routes
            $router->group(['prefix' => 'trailers'], function () use ($router) {
                $router->post('/', 'TrailerController@create');
                $router->get('/', 'TrailerController@query');
                $router->get('{id}', 'TrailerController@find');
                $router->put('{id}', 'TrailerController@update');
                $router->delete('{id}', 'TrailerController@delete');
                $router->match(['put', 'patch', 'post'], '{id}/track', 'TrailerController@track');
                $router->post('{id}/attach', 'TrailerController@attach');
                $router->post('{id}/detach', 'TrailerController@detach');
                $router->get('{id}/connections', 'TrailerController@connections');
            });
            // fleets routes
            $router->group(['prefix' => 'fleets'], function () use ($router) {
                $router->post('/', 'FleetController@create');
                $router->get('/', 'FleetController@query');
                // Membership routes are declared ahead of the `{id}` routes so a
                // literal `vehicles`/`drivers` segment can never be swallowed by
                // the single-parameter patterns below. Both parameters are public
                // ids; no internal uuid is ever accepted or returned here.
                $router->post('{id}/vehicles/{vehicle}', 'FleetController@assignVehicle');
                $router->delete('{id}/vehicles/{vehicle}', 'FleetController@removeVehicle');
                $router->post('{id}/drivers/{driver}', 'FleetController@assignDriver');
                $router->delete('{id}/drivers/{driver}', 'FleetController@removeDriver');
                $router->get('{id}', 'FleetController@find');
                $router->put('{id}', 'FleetController@update');
                $router->delete('{id}', 'FleetController@delete');
            });
            // labels routes
            $router->group(['prefix' => 'labels'], function () use ($router) {
                $router->get('{id}', 'LabelController@getLabel');
            });

            // orchestrator routes
            $router->group(['prefix' => 'orchestrator'], function () use ($router) {
                $router->post('run', 'OrchestrationController@run');
                $router->post('commit', 'OrchestrationController@commit');
            });
        });

        /*
         |--------------------------------------------------------------------------
         | Webhook Integration Routes
         |--------------------------------------------------------------------------
         |
         | End-user API routes, these are routes used for Webhook integrations.
         */
        $router->group(['prefix' => 'webhooks'], function () use ($router) {
            $router->any('telematics/{providerKey}', 'TelematicWebhookController@handle');
            $router->any('telematics/ingest/{id}', 'TelematicWebhookController@ingest');
        });

        /*
        |--------------------------------------------------------------------------
        | Internal FleetOps API Routes
        |--------------------------------------------------------------------------
        |
        | Primary internal routes for console.
        */
        $router->prefix(config('fleetops.api.routing.internal_prefix', 'int'))->namespace('Internal')->group(
            function ($router) {
                $router->group(
                    ['prefix' => 'v1/fleet-ops', 'namespace' => 'v1'],
                    function ($router) {
                        // The public Track Order page: no session, the tracking number is
                        // the credential. Rate limited per address so numbers cannot be
                        // enumerated, on a limiter of its own.
                        $router->get('lookup', 'OrderController@lookup')->middleware('throttle:30,1,tracking-lookup');
                    }
                );

                $router->group(
                    ['prefix' => 'v1/fleet-ops/navigator', 'namespace' => 'v1'],
                    function ($router) {
                        // Opened from the Navigator app's QR scan without a session;
                        // NavigatorController::linkApp() requires a valid signature.
                        $router->get('link-app', 'NavigatorController@linkApp');
                        $router->get('get-link-app', 'NavigatorController@getLinkAppUrl')->middleware(['fleetbase.protected']);
                        $router->post('share-link', 'NavigatorController@shareLink')->middleware(['fleetbase.protected', 'throttle:10,1']);
                    }
                );

                $router->group(
                    [
                        'prefix'     => 'v1',
                        'namespace'  => 'v1',
                        'middleware' => [
                            'fleetbase.protected',
                            Fleetbase\FleetOps\Http\Middleware\TransformLocationMiddleware::class,
                            Fleetbase\FleetOps\Http\Middleware\SetupDriverSession::class,
                        ],
                    ],
                    function ($router) {
                        $router->get('search', 'SearchController@search');

                        $router->fleetbaseRoutes(
                            'contacts',
                            function ($router, $controller) {
                                $router->match(['get', 'post'], 'export', $controller('export'));
                                $router->post('import', $controller('import'));
                                $router->get('facilitators/{id}', $controller('getAsFacilitator'));
                                $router->get('customers/{id}', $controller('getAsCustomer'));
                                $router->get('{id}/vendors', $controller('vendors'));
                                $router->post('{id}/convert-to-vendor', $controller('convertToVendor'));
                            }
                        );
                        $router->fleetbaseRoutes(
                            'drivers',
                            function ($router, $controller) {
                                $router->get('statuses', $controller('statuses'));
                                $router->get('avatars', $controller('avatars'));
                                $router->get('{id}/assigned-orders', $controller('assignedOrders'));
                                $router->post('{id}/assign-order', $controller('assignOrder'));
                                $router->post('{id}/unassign-orders', $controller('unassignOrders'));
                                $router->post('{id}/unassign-order', $controller('unassignOrder'));
                                $router->post('{id}/assign-vehicle', $controller('assignVehicle'));
                                $router->post('{id}/unassign-vehicle', $controller('unassignVehicle'));
                                $router->post('{id}/send-credentials', $controller('sendCredentials'));
                                $router->post('{id}/reset-credentials', $controller('resetCredentials'));
                                $router->post('{id}/deactivate-login', $controller('deactivateLogin'));
                                $router->post('{id}/reactivate-login', $controller('reactivateLogin'));
                                $router->get('{id}/documents', $controller('documents'));
                                $router->get('{id}/devices', $controller('devices'));
                                $router->post('{id}/send-notification', $controller('sendNotification'))->middleware('throttle:20,1,fleetops-driver-push');
                                $router->post('{id}/documents/review', $controller('reviewDocument'));
                                $router->match(['get', 'post'], 'export', $controller('export'));
                                $router->post('import', $controller('import'));
                                // Driver scheduling endpoints
                                $router->get('{id}/schedule-items', $controller('scheduleItems'));
                                $router->get('{id}/availabilities', $controller('availabilities'));
                                $router->get('{id}/hos-status', $controller('hosStatus'));
                                $router->get('{id}/active-shift', $controller('activeShift'));
                                // Weekly hours a driver asked for in the Navigator app, for dispatch to answer.
                                $router->get('{id}/availability-request', $controller('availabilityRequest'));
                                $router->post('{id}/availability-request/approve', $controller('approveAvailabilityRequest'));
                                $router->post('{id}/availability-request/decline', $controller('declineAvailabilityRequest'));
                            }
                        );
                        $router->fleetbaseRoutes('entities');
                        $router->fleetbaseRoutes(
                            'fleets',
                            function ($router, $controller) {
                                $router->post('assign-driver', $controller('assignDriver'));
                                $router->post('remove-driver', $controller('removeDriver'));
                                $router->post('assign-vehicle', $controller('assignVehicle'));
                                $router->post('remove-vehicle', $controller('removeVehicle'));
                                $router->match(['get', 'post'], 'export', $controller('export'));
                                $router->post('import', $controller('import'));
                            }
                        );
                        $router->fleetbaseRoutes(
                            'fuel-reports',
                            function ($router, $controller) {
                                $router->match(['get', 'post'], 'export', $controller('export'));
                                $router->post('import', $controller('import'));
                            }
                        );
                        $router->fleetbaseRoutes(
                            'fuel-provider-connections',
                            function ($router, $controller) {
                                $router->get('providers', $controller('providers'));
                                $router->post('providers/{provider}/test-credentials', $controller('testCredentials'));
                                $router->get('{id}/activity', $controller('activity'));
                                $router->post('{id}/test-connection', $controller('testConnection'));
                                $router->post('{id}/sync', $controller('sync'));
                            }
                        );
                        $router->fleetbaseRoutes('fuel-provider-sync-runs');
                        $router->fleetbaseRoutes(
                            'fuel-provider-transactions',
                            function ($router, $controller) {
                                $router->post('{id}/match-vehicle', $controller('matchVehicle'));
                                $router->post('{id}/match-order', $controller('matchOrder'));
                                $router->post('{id}/reprocess', $controller('reprocess'));
                                $router->post('{id}/review', $controller('review'));
                            }
                        );
                        $router->fleetbaseRoutes(
                            'fuel-provider-connections',
                            function ($router, $controller) {
                                $router->get('providers', $controller('providers'));
                                $router->post('{id}/test-connection', $controller('testConnection'));
                                $router->post('{id}/sync', $controller('sync'));
                            }
                        );
                        $router->fleetbaseRoutes('fuel-provider-transactions');
                        $router->get('issues/{id}/timeline', 'IssueController@timeline');
                        $router->fleetbaseRoutes(
                            'issues',
                            function ($router, $controller) {
                                $router->match(['get', 'post'], 'export', $controller('export'));
                                $router->post('import', $controller('import'));
                            }
                        );
                        $router->fleetbaseRoutes(
                            'orders',
                            function ($router, $controller) {
                                $router->get('default-config', $controller('getDefaultOrderConfig'));
                                $router->get('search', $controller('search'));
                                $router->get('statuses', $controller('statuses'));
                                $router->get('types', $controller('types'));
                                $router->get('label/{id}', $controller('label'));
                                // The same for an order still being written.
                                $router->get('draft-candidates', $controller('draftCandidates'));
                                $router->get('next-activity/{id}', $controller('nextActivity'));
                                $router->get('{id}/tracker', 'OrderController@trackerInfo');
                                $router->get('{id}/eta', 'OrderController@waypointEtas');
                                // Who could take the order, or with what (`for`: drivers, vehicles or offer).
                                $router->get('{id}/candidates', $controller('candidates'));
                                // What may be said to have happened to it, and putting a finished order back.
                                $router->get('{id}/activity-steps', $controller('activitySteps'));
                                $router->post('{id}/correct-activity', $controller('correctActivity'));
                                $router->post('{id}/ping-driver', $controller('pingDriver'));
                                $router->post('{id}/offer-again', $controller('offerAgain'));
                                // The order's chats with its customer, its driver and both (Storefront's orders answer the same).
                                $router->get('{id}/chat', 'OrderChatController@summary');
                                $router->get('{id}/chat/{kind}', 'OrderChatController@show');
                                $router->post('{id}/chat/{kind}/messages', 'OrderChatController@send');
                                $router->post('{id}/chat/{kind}/read', 'OrderChatController@read');
                                $router->post('{id}/capture-photo/{subjectId?}', $controller('capturePhoto'));
                                $router->post('process-imports', $controller('importFromFiles'));
                                $router->patch('route/{id}', $controller('editOrderRoute'));
                                $router->post('{id}/best-route', $controller('bestRoute'));
                                // Everything changed in the order's edit form, in one save.
                                $router->get('{id}/edit', 'OrderEditController@show');
                                $router->post('{id}/edit', 'OrderEditController@save');
                                // The driver's round the order is on, or could be on.
                                $router->get('{id}/manifest', 'OrderManifestController@show');
                                $router->post('{id}/manifest', 'OrderManifestController@add');
                                $router->post('{id}/manifest/undo', 'OrderManifestController@undo');
                                $router->get('{id}/manifest-fit/{manifest}', 'OrderManifestController@fit');
                                $router->patch('set-destination/{id}/{placeId}', $controller('setDestination'));
                                $router->patch('update-activity/{id}', $controller('updateActivity'));
                                $router->get('{id}/proofs/{subjectId?}', $controller('proofs'));
                                $router->patch('bulk-assign-driver', $controller('bulkAssignDriver'));
                                $router->patch('bulk-cancel', $controller('bulkCancel'));
                                $router->post('bulk-dispatch', $controller('bulkDispatch'));
                                $router->patch('cancel', $controller('cancel'));
                                $router->patch('dispatch', $controller('dispatchOrder'));
                                $router->patch('start', $controller('start'));
                                // Scheduler: set scheduled_at + driver without triggering dispatch
                                $router->patch('schedule', $controller('scheduleOrder'));
                                $router->match(['get', 'post'], 'export', $controller('export'));
                            }
                        );
                        $router->fleetbaseRoutes(
                            'order-configs',
                            function ($router, $controller) {
                                $router->get('capabilities', $controller('capabilities'));
                                $router->post('from-template', $controller('createFromTemplate'));
                            }
                        );
                        $router->fleetbaseRoutes('payloads');
                        $router->fleetbaseRoutes(
                            'places',
                            function ($router, $controller) {
                                $router->get('search', $controller('search'))->middleware(['cache.headers:private;max_age=3600']);
                                $router->get('lookup', $controller('geocode'))->middleware(['cache.headers:private;max_age=3600']);
                                $router->get('avatars', $controller('avatars'));
                                $router->match(['get', 'post'], 'export', $controller('export'));
                                $router->post('import', $controller('import'));
                            }
                        );
                        $router->fleetbaseRoutes(
                            'proofs',
                            function ($router, $controller) {
                                $router->get('recent', $controller('recent'));
                            }
                        );
                        $router->fleetbaseRoutes('purchase-rates');
                        $router->fleetbaseRoutes('routes');
                        $router->fleetbaseRoutes('positions', function ($router, $controller) {
                            $router->post('replay', $controller('replay'));
                            $router->post('metrics', $controller('metrics'));
                        });
                        $router->fleetbaseRoutes(
                            'service-areas',
                            function ($router, $controller) {
                                $router->match(['get', 'post'], 'export', $controller('export'));
                            }
                        );
                        $router->group(
                            ['prefix' => 'geofences'],
                            function () use ($router) {
                                $router->get('events', 'GeofenceController@events');
                                $router->get('inventory', 'GeofenceController@inventory');
                                $router->get('dwell-report', 'GeofenceController@dwellReport');
                                $router->get('driver/{driverUuid}/history', 'GeofenceController@driverHistory');
                            }
                        );
                        $router->fleetbaseRoutes('zones');
                        $router->fleetbaseRoutes(
                            'service-quotes',
                            function ($router, $controller) {
                                $router->post('preliminary', $controller('preliminaryQuery'));
                                $router->post('stripe-checkout-session', $controller('createStripeCheckoutSession'));
                                $router->get('stripe-checkout-session', $controller('getStripeCheckoutSessionStatus'));
                            }
                        );
                        $router->fleetbaseRoutes(
                            'service-rates',
                            function ($router, $controller) {
                                $router->get('for-route', $controller('getServicesForRoute'));
                                $router->match(['get', 'post'], 'export', $controller('export'));
                            }
                        );
                        $router->fleetbaseRoutes('tracking-numbers');
                        $router->fleetbaseRoutes('tracking-statuses');
                        $router->fleetbaseRoutes(
                            'vehicles',
                            function ($router, $controller) {
                                $router->get('statuses', $controller('statuses'));
                                $router->get('avatars', $controller('avatars'));
                                $router->post('{id}/assign-driver', $controller('assignDriver'));
                                $router->post('{id}/unassign-driver', $controller('unassignDriver'));
                                $router->get('{id}/assigned-orders', $controller('assignedOrders'));
                                $router->post('{id}/unassign-orders', $controller('unassignOrders'));
                                $router->post('{id}/attach-device', $controller('attachDevice'));
                                $router->post('{id}/detach-device', $controller('detachDevice'));
                                $router->post('{id}/attach-equipment', $controller('attachEquipment'));
                                $router->post('{id}/detach-equipment', $controller('detachEquipment'));
                                // The vehicle's papers: what the driver shows at the roadside.
                                $router->get('{id}/documents', $controller('documents'));
                                $router->post('{id}/documents', $controller('storeDocument'));
                                $router->put('{id}/documents/{document}', $controller('updateDocument'));
                                $router->delete('{id}/documents/{document}', $controller('deleteDocument'));
                                $router->match(['get', 'post'], 'export', $controller('export'));
                                $router->post('import', $controller('import'));
                            }
                        );
                        // Vehicle papers across the organisation: the fleet page, the sidebar count,
                        // and the kinds of paper (also under fleet-ops/ below, beside the other settings).
                        $router->group(
                            ['prefix' => 'vehicle-documents'],
                            function ($router) {
                                $router->get('overview', 'VehiclePaperController@overview');
                                $router->get('count', 'VehiclePaperController@count');
                            }
                        );
                        $router->get('settings/vehicle-papers-settings', 'VehiclePaperController@getSettings');
                        $router->post('settings/vehicle-papers-settings', 'VehiclePaperController@saveSettings');
                        $router->fleetbaseRoutes('trailers', function ($router, $controller) {
                            $router->get('statuses', $controller('statuses'));
                            $router->get('types', $controller('types'));
                            $router->post('{id}/attach', $controller('attach'));
                            $router->post('{id}/detach', $controller('detach'));
                            $router->post('{id}/attach-device', $controller('attachDevice'));
                            $router->post('{id}/detach-device', $controller('detachDevice'));
                            $router->post('{id}/attach-equipment', $controller('attachEquipment'));
                            $router->post('{id}/detach-equipment', $controller('detachEquipment'));
                            $router->match(['get', 'post'], 'export', $controller('export'));
                            $router->post('import', $controller('import'));
                        });
                        $router->fleetbaseRoutes('vehicle-devices');
                        $router->fleetbaseRoutes(
                            'vendors',
                            function ($router, $controller) {
                                $router->get('statuses', $controller('statuses'));
                                $router->match(['get', 'post'], 'export', $controller('export'));
                                $router->get('facilitators/{id}', $controller('getAsFacilitator'));
                                $router->get('customers/{id}', $controller('getAsCustomer'));
                                $router->get('{id}/personnels', $controller('vendorPersonnels'));
                                $router->post('{id}/personnels', $controller('addVendorPersonnel'));
                                $router->delete('{id}/personnels/{contact}', $controller('removeVendorPersonnel'));
                                $router->post('{id}/assign-driver', $controller('assignDriver'));
                                $router->post('{id}/remove-driver', $controller('removeDriver'));
                                $router->post('import', $controller('import'));
                            }
                        );
                        $router->fleetbaseRoutes('devices', function ($router, $controller) {
                            $router->match(['get', 'post'], 'export', $controller('export'));
                        });
                        $router->post('devices/{id}/attach', 'DeviceController@attach');
                        $router->post('devices/{id}/detach', 'DeviceController@detach');
                        $router->fleetbaseRoutes('device-events', function ($router, $controller) {
                            $router->post('{id}/mark-processed', $controller('markProcessed'));
                        });
                        $router->fleetbaseRoutes('sensors', function ($router, $controller) {
                            $router->match(['get', 'post'], 'export', $controller('export'));
                        });
                        $router->fleetbaseRoutes('telematics', function ($router, $controller) {
                            $router->match(['get', 'post'], 'export', $controller('export'));
                            $router->get('providers', $controller('providers'));
                            $router->get('{id}/logs', $controller('logs'));
                            $router->get('{id}/devices', $controller('devices'));
                            $router->post('{id}/link-device', $controller('linkDevice'));
                            $router->post('{id}/discover', $controller('discover'));
                            $router->get('{id}/telemetry-diagnostics', $controller('telemetryDiagnostics'));
                            $router->post('{id}/telemetry-webhook', $controller('telemetryWebhook'));
                            $router->post('{id}/telemetry-deliveries/{delivery}/replay', $controller('replayTelemetryDelivery'));
                            $router->post('{id}/test-connection', $controller('testConnection'));
                            $router->post('{key}/test-credentials', $controller('testCredentials'));
                        });
                        $router->fleetbaseRoutes('maintenance-schedules', function ($router, $controller) {
                            $router->match(['get', 'post'], 'export', $controller('export'));
                            $router->post('import', $controller('import'));
                            $router->post('{id}/pause', $controller('pause'));
                            $router->post('{id}/resume', $controller('resume'));
                            $router->post('{id}/trigger', $controller('trigger'));
                            $router->get('calendar-feed', $controller('calendarFeed'));
                            $router->get('{id}/ical', $controller('ical'));
                        });
                        // The console validates these with $request->validate(), which
                        // redirects a request that did not ask for JSON; they answer
                        // in JSON so a refusal reaches the console as a 422.
                        $router->group(['middleware' => [Fleetbase\FleetOps\Http\Middleware\ForceJsonResponse::class]], function ($router) {
                            $router->fleetbaseRoutes('inspection-forms', function ($router, $controller) {
                                $router->post('{id}/publish', $controller('publish'));
                                $router->post('{id}/archive', $controller('archive'));
                                $router->post('{id}/generate-link', $controller('generateLink'));
                                $router->get('{id}/links', $controller('links'));
                                $router->delete('{id}/links/{linkId}', $controller('revokeLink'));
                                $router->post('{id}/links/{linkId}/send-pin', $controller('sendPin'));
                            });
                            $router->fleetbaseRoutes('inspection-submissions', function ($router, $controller) {
                                $router->match(['get', 'post'], 'export', $controller('export'));
                                $router->post('{id}/submit', $controller('submit'));
                                $router->post('{id}/create-issue', $controller('createIssue'));
                                $router->post('{id}/create-work-order', $controller('createWorkOrder'));
                                $router->post('{id}/resolve', $controller('resolve'));
                            });
                        });
                        $router->fleetbaseRoutes('work-orders', function ($router, $controller) {
                            $router->match(['get', 'post'], 'export', $controller('export'));
                            $router->post('import', $controller('import'));
                            $router->post('{id}/send', $controller('sendEmail'));
                        });
                        $router->fleetbaseRoutes('maintenances', function ($router, $controller) {
                            $router->match(['get', 'post'], 'export', $controller('export'));
                            $router->post('import', $controller('import'));
                            $router->post('{id}/line-items', $controller('addLineItem'));
                            $router->put('{id}/line-items/{index}', $controller('updateLineItem'));
                            $router->delete('{id}/line-items/{index}', $controller('removeLineItem'));
                        });
                        $router->fleetbaseRoutes('equipment', function ($router, $controller) {
                            $router->match(['get', 'post'], 'export', $controller('export'));
                            $router->post('import', $controller('import'));
                        });
                        $router->fleetbaseRoutes('parts', function ($router, $controller) {
                            $router->match(['get', 'post'], 'export', $controller('export'));
                            $router->post('import', $controller('import'));
                        });
                        $router->fleetbaseRoutes('warranties');
                        $router->group(
                            ['prefix' => 'query'],
                            function () use ($router) {
                                $router->get('customers', 'MorphController@queryCustomersOrFacilitators');
                                $router->get('facilitators', 'MorphController@queryCustomersOrFacilitators');
                            }
                        );
                        $router->group(
                            ['prefix' => 'customers'],
                            function () use ($router) {
                                $router->get('/', 'MorphController@queryCustomers');
                                $router->post('create-portal-login', 'CustomerController@createPortalLogin');
                                $router->post('reset-credentials', 'CustomerController@resetCredentials');
                                $router->post('send-credentials', 'CustomerController@sendCredentials');
                                $router->post('deactivate-portal-login', 'CustomerController@deactivatePortalLogin');
                                $router->post('reactivate-portal-login', 'CustomerController@reactivatePortalLogin');
                            }
                        );
                        $router->group(
                            ['prefix' => 'facilitators'],
                            function () use ($router) {
                                $router->get('/', 'MorphController@queryFacilitators');
                            }
                        );
                        $router->group(
                            ['prefix' => 'geocoder', ['middleware' => []]],
                            function ($router) {
                                $router->get('reverse', 'GeocoderController@reverse');
                                $router->get('query', 'GeocoderController@geocode');
                            }
                        );
                        $router->group(
                            ['prefix' => 'fleet-ops'],
                            function ($router) {
                                $router->group(
                                    ['prefix' => 'payments', ['middleware' => []]],
                                    function () use ($router) {
                                        $router->post('stripe-account', 'PaymentController@getStripeAccount');
                                        $router->post('stripe-account-session', 'PaymentController@getStripeAccountSession');
                                        $router->get('has-stripe-connect-account', 'PaymentController@hasStripeConnectAccount');
                                        $router->get('payments-received', 'PaymentController@getCompanyReceivedPayments');
                                    }
                                );

                                $router->group(
                                    ['prefix' => 'lookup'],
                                    function ($router) {
                                        $router->get('customers', 'FleetOpsLookupController@polymorphs');
                                        $router->get('facilitators', 'FleetOpsLookupController@polymorphs');
                                        $router->get('profile-identity', 'FleetOpsLookupController@profileIdentity');
                                    }
                                );
                                $router->group(
                                    ['prefix' => 'vehicle-documents'],
                                    function ($router) {
                                        $router->get('overview', 'VehiclePaperController@overview');
                                        $router->get('count', 'VehiclePaperController@count');
                                    }
                                );
                                // The depot's cash desk; the console page lives in Ledger (Payments › Cash desk).
                                $router->group(
                                    ['prefix' => 'cash-handovers'],
                                    function ($router) {
                                        $router->get('desk', 'CashHandoverController@desk');
                                        $router->post('desk/code', 'CashHandoverController@rotateCode');
                                        $router->post('desk/count', 'CashHandoverController@count');
                                        $router->post('{id}/confirm', 'CashHandoverController@confirm');
                                        $router->post('{id}/dispute', 'CashHandoverController@dispute');
                                    }
                                );
                                // Driver pay plans (Settings › Driver pay) and each driver's pay.
                                $router->group(
                                    ['prefix' => 'driver-pay'],
                                    function ($router) {
                                        $router->get('plans', 'DriverPayPlanController@index');
                                        $router->post('plans', 'DriverPayPlanController@create');
                                        $router->put('plans/{id}', 'DriverPayPlanController@update');
                                        $router->delete('plans/{id}', 'DriverPayPlanController@delete');
                                        $router->post('plans/{id}/default', 'DriverPayPlanController@setDefault');
                                        $router->get('plans/{id}/drivers', 'DriverPayPlanController@drivers');
                                        $router->post('plans/{id}/drivers', 'DriverPayPlanController@assignDrivers');
                                        $router->post('preview', 'DriverPayPlanController@preview');
                                        $router->get('drivers/{driverId}', 'DriverPayPlanController@driver');
                                        $router->put('drivers/{driverId}', 'DriverPayPlanController@updateDriver');
                                        $router->post('drivers/{driverId}/jobs/{orderId}/adjust', 'DriverPayPlanController@adjust');
                                    }
                                );
                                $router->group(
                                    ['prefix' => 'carriers'],
                                    function ($router) {
                                        $router->get('/', 'CarrierController@index');
                                        $router->post('accounts', 'CarrierController@saveAccount');
                                        $router->put('accounts/{id}', 'CarrierController@saveAccount');
                                        $router->post('accounts/{id}/test', 'CarrierController@testAccount');
                                        $router->delete('accounts/{id}', 'CarrierController@removeAccount');
                                        $router->get('rules', 'CarrierController@rules');
                                        $router->post('rules', 'CarrierController@saveRule');
                                        $router->put('rules/{id}', 'CarrierController@saveRule');
                                        $router->delete('rules/{id}', 'CarrierController@removeRule');
                                        $router->get('approvals', 'CarrierController@approvals');
                                        $router->post('bookings/{id}/approve', 'CarrierController@approve');
                                        $router->post('bookings/{id}/skip', 'CarrierController@skip');
                                        $router->get('bookings', 'CarrierController@bookings');
                                        $router->get('positions', 'CarrierController@positions');
                                        $router->post('bookings/{id}/cancel', 'CarrierController@cancel');
                                        $router->post('bookings/{id}/refresh', 'CarrierController@refresh');
                                        $router->post('quotes', 'CarrierController@draftQuotes');
                                        $router->get('orders/{order}/quotes', 'CarrierController@quotes');
                                        $router->get('orders/{order}/bookings', 'CarrierController@forOrder');
                                        $router->post('orders/{order}/book', 'CarrierController@book');
                                    }
                                );
                                $router->group(
                                    ['prefix' => 'live'],
                                    function ($router) {
                                        $router->get('coordinates', 'LiveController@coordinates');
                                        $router->get('routes', 'LiveController@routes');
                                        $router->get('orders', 'LiveController@orders');
                                        $router->get('operations-monitor', 'LiveController@operationsMonitor');
                                        $router->get('drivers', 'LiveController@drivers');
                                        $router->get('vehicles', 'LiveController@vehicles');
                                        $router->get('places', 'LiveController@places');
                                    }
                                );
                                $router->group(
                                    ['prefix' => 'settings', 'middleware' => []],
                                    function ($router) {
                                        $router->get('customer-payments-config', 'SettingController@getCustomerPortalPaymentConfig');
                                        $router->post('customer-payments-config', 'SettingController@saveCustomerPortalPaymentConfig');
                                        $router->get('customer-enabled-order-configs', 'SettingController@getCustomerEnabledOrderConfigs');
                                        $router->post('customer-enabled-order-configs', 'SettingController@saveCustomerEnabledOrderConfigs');
                                        $router->get('entity-editing-settings', 'SettingController@getEntityEditingSettings');
                                        $router->post('entity-editing-settings', 'SettingController@saveEntityEditingSettings');
                                        $router->post('driver-onboard-settings', 'SettingController@savedDriverOnboardSettings');
                                        $router->get('driver-onboard-settings/{companyId}', 'SettingController@getDriverOnboardSettings');
                                        $router->get('navigator-app-settings', 'SettingController@getNavigatorAppSettings');
                                        $router->post('navigator-app-settings', 'SettingController@saveNavigatorAppSettings');
                                        $router->get('driver-pay-settings', 'CashHandoverController@getPaySettings');
                                        $router->post('driver-pay-settings', 'CashHandoverController@savePaySettings');
                                        $router->get('vehicle-papers-settings', 'VehiclePaperController@getSettings');
                                        $router->post('vehicle-papers-settings', 'VehiclePaperController@saveSettings');
                                        $router->get('driver-join-code', 'SettingController@getDriverJoinCode');
                                        $router->post('driver-join-code', 'SettingController@rotateDriverJoinCode');
                                        $router->get('notification-notifiables', 'SettingController@getNotifiables');
                                        $router->get('notification-registry', 'SettingController@getNotificationRegistry');
                                        $router->get('notification-settings', 'SettingController@getNotificationSettings');
                                        $router->post('notification-settings', 'SettingController@saveNotificationSettings');
                                        $router->get('push-apps', 'PushAppController@index');
                                        $router->post('push-apps', 'PushAppController@store');
                                        $router->put('push-apps/{id}', 'PushAppController@update');
                                        $router->delete('push-apps/{id}', 'PushAppController@destroy');
                                        $router->post('push-apps/{id}/test', 'PushAppController@sendTest');
                                        $router->get('adhoc-dispatch-settings', 'SettingController@getAdhocDispatchSettings');
                                        $router->post('adhoc-dispatch-settings', 'SettingController@saveAdhocDispatchSettings');
                                        $router->get('adhoc-dispatch-strategies', 'SettingController@getAdhocDispatchStrategies');
                                        $router->get('routing-settings', 'SettingController@getRoutingSettings');
                                        $router->post('routing-settings', 'SettingController@saveRoutingSettings');
                                        $router->get('tracking-settings', 'SettingController@getTrackingSettings');
                                        $router->post('tracking-settings', 'SettingController@saveTrackingSettings');
                                        $router->get('admin-tracking-settings', 'SettingController@getAdminTrackingSettings');
                                        $router->post('admin-tracking-settings', 'SettingController@saveAdminTrackingSettings');
                                        $router->get('admin-routing-providers', 'SettingController@getAdminRoutingProviders');
                                        $router->get('admin-osrm-settings', 'SettingController@getAdminOsrmSettings');
                                        $router->post('admin-osrm-settings', 'SettingController@saveAdminOsrmSettings');
                                        $router->get('osrm-settings', 'SettingController@getOsrmSettings');
                                        $router->post('osrm-settings', 'SettingController@saveOsrmSettings');
                                        $router->post('admin-routing-providers', 'SettingController@saveAdminRoutingProviders');
                                        $router->get('admin-geocoder-settings', 'SettingController@getAdminGeocoderSettings');
                                        $router->post('admin-geocoder-settings', 'SettingController@saveAdminGeocoderSettings');
                                        $router->post('admin-geocoder-test', 'SettingController@testAdminGeocoder');
                                        $router->get('geocoder-settings', 'SettingController@getGeocoderSettings');
                                        $router->post('geocoder-settings', 'SettingController@saveGeocoderSettings');
                                        $router->delete('geocoder-settings', 'SettingController@clearGeocoderSettings');
                                        $router->post('geocoder-test', 'SettingController@testGeocoder');
                                        $router->get('tracking-page-settings', 'SettingController@getTrackingPageSettings');
                                        $router->post('tracking-page-settings', 'SettingController@saveTrackingPageSettings');
                                        $router->post('tracking-page-settings/validate-slug', 'SettingController@validateTrackingPageSlug');
                                        $router->get('admin-tracking-page-settings', 'SettingController@getAdminTrackingPageSettings');
                                        $router->get('admin-navigator-app-version', 'SettingController@getAdminNavigatorAppVersion');
                                        $router->post('admin-navigator-app-version', 'SettingController@saveAdminNavigatorAppVersion');
                                        $router->get('navigator-app-version', 'SettingController@getNavigatorAppVersion');
                                        $router->post('navigator-app-version', 'SettingController@saveNavigatorAppVersion');
                                        $router->post('admin-tracking-page-settings', 'SettingController@saveAdminTrackingPageSettings');
                                        $router->get('map', 'SettingController@getMapSettings');
                                        $router->post('map', 'SettingController@saveMapSettings');
                                        $router->get('admin-map', 'SettingController@getAdminMapSettings');
                                        $router->post('admin-map', 'SettingController@saveAdminMapSettings');
                                        $router->get('scheduling-settings', 'SettingController@getSchedulingSettings');
                                        $router->post('scheduling-settings', 'SettingController@saveSchedulingSettings');
                                        $router->get('orchestrator-settings', 'SettingController@getOrchestratorSettings');
                                        $router->post('orchestrator-settings', 'SettingController@saveOrchestratorSettings');
                                        $router->get('orchestrator-card-fields', 'SettingController@getOrchestratorCardFields');
                                        $router->post('orchestrator-card-fields', 'SettingController@saveOrchestratorCardFields');
                                        $router->get('telematics-settings', 'SettingController@getTelematicsSettings');
                                        $router->post('telematics-settings', 'SettingController@saveTelematicsSettings');
                                        $router->get('admin-telematics-settings', 'SettingController@getAdminTelematicsSettings');
                                        $router->post('admin-telematics-settings', 'SettingController@saveAdminTelematicsSettings');
                                        $router->get('telematics-storage-usage', 'SettingController@getTelematicsStorageUsage');
                                        $router->post('telematics-retention/run', 'SettingController@runTelematicsRetention');
                                    }
                                );
                                $router->get('page-counts', 'PageCountController@index');
                                $router->group(
                                    ['prefix' => 'metrics'],
                                    function ($router) {
                                        $router->get('/', 'MetricsController@all');
                                        $router->get('batch', 'MetricsController@batch');
                                        $router->get('{slug}', 'MetricsController@show');
                                    }
                                );
                                $router->group(
                                    ['prefix' => 'analytics'],
                                    function ($router) {
                                        $router->get('operations-pulse', 'AnalyticsController@operationsPulse');
                                        $router->get('revenue-trend', 'AnalyticsController@revenueTrend');
                                        $router->get('orders-by-status', 'AnalyticsController@ordersByStatus');
                                        $router->get('on-time-delivery', 'AnalyticsController@onTimeDelivery');
                                        $router->get('top-drivers', 'AnalyticsController@topDrivers');
                                        $router->get('fuel-efficiency', 'AnalyticsController@fuelEfficiency');
                                        $router->get('fuel-providers', 'AnalyticsController@fuelProviders');
                                        $router->get('issues-insights', 'AnalyticsController@issuesInsights');
                                        $router->get('maintenance-overview', 'AnalyticsController@maintenanceOverview');
                                        $router->get('geofence-violations', 'AnalyticsController@geofenceViolations');
                                        $router->get('live-fleet', 'AnalyticsController@liveFleet');
                                        $router->get('dashboard-status', 'AnalyticsController@dashboardStatus');
                                        $router->get('dashboard-attention', 'AnalyticsController@dashboardAttention');
                                        $router->get('dashboard-schedule', 'AnalyticsController@dashboardSchedule');
                                        $router->get('dashboard-activity', 'AnalyticsController@dashboardActivity');
                                    }
                                );
                                $router->group(
                                    ['prefix' => 'getting-started'],
                                    function ($router) {
                                        $router->get('status', 'GettingStartedController@status');
                                    }
                                );
                                $router->group(
                                    ['prefix' => 'sample-data'],
                                    function ($router) {
                                        $router->get('/', 'SampleDataController@status');
                                        $router->post('/', 'SampleDataController@add');
                                        $router->delete('/', 'SampleDataController@remove');
                                    }
                                );
                                $router->group(
                                    ['prefix' => 'orchestrator'],
                                    function ($router) {
                                        $router->get('orders', 'OrchestrationController@orders');
                                        $router->post('run', 'OrchestrationController@run');
                                        $router->post('commit', 'OrchestrationController@commit');
                                        $router->get('preview', 'OrchestrationController@preview');
                                        $router->get('runs', 'OrchestrationController@runs');
                                        $router->get('runs/{id}', 'OrchestrationController@showRun');
                                        $router->get('resources', 'OrchestrationController@resources');
                                        $router->get('engines', 'OrchestrationController@engines');
                                        $router->post('import-orders', 'OrchestrationController@importOrders');
                                        $router->get('order-config-fields', 'OrchestrationController@orderConfigFields');
                                    }
                                );
                                $router->group(
                                    ['prefix' => 'manifests'],
                                    function ($router) {
                                        // Route optimisation phase 4: dispatch sees, approves and overrides (ManifestDispatchController).
                                        $router->get('day', 'ManifestDispatchController@day');
                                        $router->get('{id}/plan', 'ManifestDispatchController@plan');
                                        $router->get('{id}/events', 'ManifestDispatchController@events');
                                        $router->get('{id}/proposals', 'ManifestDispatchController@manifestProposals');
                                        $router->post('{id}/sequence', 'ManifestDispatchController@sequence');
                                        $router->post('{id}/optimize', 'ManifestDispatchController@optimize');
                                        $router->post('{id}/stops', 'ManifestDispatchController@addStop');
                                        $router->delete('{id}/stops/{stop}', 'ManifestDispatchController@removeStop');
                                        $router->post('{id}/stops/{stop}/lock', 'ManifestDispatchController@lockStop');
                                        $router->get('/', 'ManifestController@index');
                                        $router->post('publish', 'ManifestController@publishMany');
                                        $router->get('best-fit', 'ManifestController@bestFit');
                                        $router->get('{id}', 'ManifestController@show');
                                        $router->post('{id}/publish', 'ManifestController@publish');
                                        $router->post('{id}/orders', 'ManifestController@insertOrder');
                                        $router->post('{id}/cancel', 'ManifestController@cancel');
                                        $router->delete('{id}', 'ManifestController@destroy');
                                    }
                                );
                                $router->group(
                                    ['prefix' => 'manifest-stops'],
                                    function ($router) {
                                        $router->get('{id}', 'ManifestController@showStop');
                                        $router->patch('{id}', 'ManifestController@updateStop');
                                    }
                                );
                                $router->group(
                                    ['prefix' => 'manifest-proposals'],
                                    function ($router) {
                                        $router->get('/', 'ManifestDispatchController@proposals');
                                        $router->post('{id}/approve', 'ManifestDispatchController@approve');
                                        $router->post('{id}/decline', 'ManifestDispatchController@decline');
                                    }
                                );
                                $router->group(
                                    ['prefix' => 'manifest-events'],
                                    function ($router) {
                                        $router->post('{id}/revert', 'ManifestDispatchController@revert');
                                    }
                                );
                            }
                        );
                    }
                );
            }
        );
    }
);

Route::prefix(config('fleetops.api.routing.internal_prefix', 'int') . '/v1')
    ->namespace('Fleetbase\FleetOps\Http\Controllers\Internal\v1')
    ->middleware([
        'fleetbase.protected',
        Fleetbase\FleetOps\Http\Middleware\TransformLocationMiddleware::class,
        Fleetbase\FleetOps\Http\Middleware\SetupDriverSession::class,
    ])
    ->group(function ($router) {
        $router->get('issues/{id}/timeline', 'IssueController@timeline');
        $router->get('delivery-attempts', 'DeliveryAttemptController@query');
        $router->get('delivery-attempts/summary', 'DeliveryAttemptController@summary');
        $router->get('delivery-attempts/export', 'DeliveryAttemptController@export');
        $router->get('orders/{id}/delivery-attempts', 'DeliveryAttemptController@index');
        $router->post('orders/{id}/delivery-attempts', 'DeliveryAttemptController@record');
        $router->post('orders/{id}/delivery-attempts/instruct', 'DeliveryAttemptController@instruct');
        $router->get('vendors/{id}/personnels', 'VendorController@vendorPersonnels');
        $router->post('vendors/{id}/personnels', 'VendorController@addVendorPersonnel');
        $router->delete('vendors/{id}/personnels/{contact}', 'VendorController@removeVendorPersonnel');
        $router->post('contacts/{id}/convert-to-vendor', 'ContactController@convertToVendor');
    });
