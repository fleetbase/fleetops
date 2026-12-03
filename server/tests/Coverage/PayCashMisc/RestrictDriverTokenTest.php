<?php

require_once __DIR__ . '/CovPaySupport.php';

use Fleetbase\FleetOps\Http\Middleware\RestrictDriverToken;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Support\DriverSessions;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

afterEach(function () {
    covPay_events(false);
    Carbon::setTestNow();
});

if (!class_exists('covPay_RestrictProbe')) {
    class covPay_RestrictProbe extends RestrictDriverToken
    {
        public function callCheck(string $rule, Request $request, Driver $driver)
        {
            return $this->check($rule, $request, $driver);
        }

        public function callSubject(Driver $driver, $type, $id)
        {
            return $this->subjectRefusal($driver, $type, $id);
        }

        public function callEntityFields(Request $request, Driver $driver, $entity)
        {
            return $this->entityFieldsRefusal($request, $driver, $entity);
        }
    }
}

if (!function_exists('covPay_gateWorld')) {
    function covPay_gateWorld(): Illuminate\Database\SQLiteConnection
    {
        Carbon::setTestNow(Carbon::parse('2026-12-02 12:00:00', 'UTC'));
        $db = covPay_boot([
            'issues'                 => ['public_id', 'company_uuid', 'reported_by_uuid', 'driver_uuid', 'vehicle_uuid'],
            'fuel_reports'           => ['public_id', 'company_uuid', 'driver_uuid', 'vehicle_uuid', 'reported_by_uuid'],
            'inspection_submissions' => ['public_id', 'company_uuid', 'driver_uuid', 'vehicle_uuid'],
            'work_orders'            => ['public_id', 'company_uuid', 'target_uuid', 'meta'],
            'delivery_attempts'      => ['public_id', 'company_uuid', 'driver_uuid', 'order_uuid'],
            'manifests'              => ['public_id', 'company_uuid', 'driver_uuid', 'scheduled_date', 'status'],
            'manifest_stops'         => ['public_id', 'company_uuid', 'manifest_uuid'],
            'comments'               => ['public_id', 'company_uuid', 'subject_type', 'subject_uuid', 'parent_comment_uuid', 'content'],
            'chat_channels'          => ['public_id', 'company_uuid', 'name'],
            'chat_participants'      => ['public_id', 'company_uuid', 'chat_channel_uuid', 'user_uuid'],
            'order_configs'          => ['public_id', 'company_uuid', 'name', 'key'],
        ]);
        covPay_driver($db, 'ann', ['vehicle_uuid' => 'vehicle-1'], ['timezone' => 'UTC']);
        covPay_driver($db, 'bob');
        covPay_driver($db, 'nocar');
        $db->table('vehicles')->insert([
            ['uuid' => 'vehicle-1', 'public_id' => 'vehicle_one', 'company_uuid' => covPay_COMPANY],
            ['uuid' => 'vehicle-2', 'public_id' => 'vehicle_two', 'company_uuid' => covPay_COMPANY],
        ]);
        $db->table('tracking_numbers')->insert([
            ['uuid' => 'tn-mine', 'public_id' => 'tracking_mine', 'company_uuid' => covPay_COMPANY, 'tracking_number' => 'TRK-MINE'],
            ['uuid' => 'tn-entity', 'public_id' => 'tracking_entity', 'company_uuid' => covPay_COMPANY, 'tracking_number' => 'TRK-ENT'],
            ['uuid' => 'tn-other', 'public_id' => 'tracking_other', 'company_uuid' => covPay_COMPANY, 'tracking_number' => 'TRK-OTHER'],
        ]);
        $db->table('orders')->insert([
            ['uuid' => 'order-mine', 'public_id' => 'order_mine', 'company_uuid' => covPay_COMPANY, 'driver_assigned_uuid' => 'driver-ann', 'payload_uuid' => 'payload-mine', 'tracking_number_uuid' => 'tn-mine', 'purchase_rate_uuid' => 'rate-1', 'order_config_uuid' => 'cfg-1', 'status' => 'started', 'adhoc' => 0],
            ['uuid' => 'order-offer', 'public_id' => 'order_offer', 'company_uuid' => covPay_COMPANY, 'driver_assigned_uuid' => null, 'payload_uuid' => 'payload-offer', 'tracking_number_uuid' => null, 'purchase_rate_uuid' => null, 'order_config_uuid' => null, 'status' => 'created', 'adhoc' => 1],
            ['uuid' => 'order-other', 'public_id' => 'order_other', 'company_uuid' => covPay_COMPANY, 'driver_assigned_uuid' => 'driver-bob', 'payload_uuid' => 'payload-other', 'tracking_number_uuid' => 'tn-other', 'purchase_rate_uuid' => null, 'order_config_uuid' => 'cfg-2', 'status' => 'started', 'adhoc' => 0],
        ]);
        $db->table('entities')->insert([
            ['uuid' => 'entity-mine', 'public_id' => 'entity_mine', 'company_uuid' => covPay_COMPANY, 'payload_uuid' => 'payload-mine', 'tracking_number_uuid' => 'tn-entity'],
            ['uuid' => 'entity-other', 'public_id' => 'entity_other', 'company_uuid' => covPay_COMPANY, 'payload_uuid' => 'payload-other', 'tracking_number_uuid' => null],
            ['uuid' => 'entity-loose', 'public_id' => 'entity_loose', 'company_uuid' => covPay_COMPANY, 'payload_uuid' => null, 'tracking_number_uuid' => null],
        ]);
        $db->table('issues')->insert([
            ['uuid' => 'issue-reported', 'public_id' => 'issue_reported', 'company_uuid' => covPay_COMPANY, 'reported_by_uuid' => 'user-ann', 'driver_uuid' => null],
            ['uuid' => 'issue-other', 'public_id' => 'issue_other', 'company_uuid' => covPay_COMPANY, 'reported_by_uuid' => 'user-bob', 'driver_uuid' => null],
        ]);
        $db->table('fuel_reports')->insert([
            ['uuid' => 'fr-mine', 'public_id' => 'fuel_report_mine', 'company_uuid' => covPay_COMPANY, 'driver_uuid' => 'driver-ann'],
            ['uuid' => 'fr-other', 'public_id' => 'fuel_report_other', 'company_uuid' => covPay_COMPANY, 'driver_uuid' => 'driver-bob'],
        ]);
        $db->table('inspection_submissions')->insert([
            ['uuid' => 'insp-mine', 'public_id' => 'inspection_mine', 'company_uuid' => covPay_COMPANY, 'driver_uuid' => 'driver-ann', 'vehicle_uuid' => null],
            ['uuid' => 'insp-vehicle', 'public_id' => 'inspection_vehicle', 'company_uuid' => covPay_COMPANY, 'driver_uuid' => 'driver-bob', 'vehicle_uuid' => 'vehicle-1'],
            ['uuid' => 'insp-other', 'public_id' => 'inspection_other', 'company_uuid' => covPay_COMPANY, 'driver_uuid' => 'driver-bob', 'vehicle_uuid' => 'vehicle-2'],
        ]);
        $db->table('work_orders')->insert([
            ['uuid' => 'wo-vehicle', 'public_id' => 'work_order_vehicle', 'company_uuid' => covPay_COMPANY, 'target_uuid' => 'vehicle-1', 'meta' => '{}'],
            ['uuid' => 'wo-order', 'public_id' => 'work_order_order', 'company_uuid' => covPay_COMPANY, 'target_uuid' => 'vehicle-2', 'meta' => json_encode(['order_uuid' => 'order-mine'])],
            ['uuid' => 'wo-other', 'public_id' => 'work_order_other', 'company_uuid' => covPay_COMPANY, 'target_uuid' => 'vehicle-2', 'meta' => '{}'],
        ]);
        $db->table('purchase_rates')->insert(['uuid' => 'rate-1', 'public_id' => 'rate_one', 'company_uuid' => covPay_COMPANY, 'service_quote_uuid' => 'sq-rate']);
        $db->table('service_quotes')->insert([
            ['uuid' => 'sq-payload', 'public_id' => 'quote_payload', 'company_uuid' => covPay_COMPANY, 'payload_uuid' => 'payload-mine'],
            ['uuid' => 'sq-rate', 'public_id' => 'quote_rate', 'company_uuid' => covPay_COMPANY, 'payload_uuid' => null],
            ['uuid' => 'sq-none', 'public_id' => 'quote_none', 'company_uuid' => covPay_COMPANY, 'payload_uuid' => null],
        ]);
        $db->table('cash_handovers')->insert([
            ['uuid' => 'ho-mine', 'public_id' => 'cash_handover_mine', 'company_uuid' => covPay_COMPANY, 'driver_uuid' => 'driver-ann'],
            ['uuid' => 'ho-other', 'public_id' => 'cash_handover_other', 'company_uuid' => covPay_COMPANY, 'driver_uuid' => 'driver-bob'],
        ]);
        $db->table('delivery_attempts')->insert([
            ['uuid' => 'da-mine', 'public_id' => 'attempt_mine', 'company_uuid' => covPay_COMPANY, 'driver_uuid' => 'driver-ann'],
            ['uuid' => 'da-other', 'public_id' => 'attempt_other', 'company_uuid' => covPay_COMPANY, 'driver_uuid' => 'driver-bob'],
        ]);
        $db->table('manifests')->insert([
            ['uuid' => 'man-today', 'public_id' => 'manifest_today', 'company_uuid' => covPay_COMPANY, 'driver_uuid' => 'driver-ann', 'scheduled_date' => '2026-12-02'],
            ['uuid' => 'man-later', 'public_id' => 'manifest_later', 'company_uuid' => covPay_COMPANY, 'driver_uuid' => 'driver-ann', 'scheduled_date' => '2026-12-05'],
            ['uuid' => 'man-other', 'public_id' => 'manifest_other', 'company_uuid' => covPay_COMPANY, 'driver_uuid' => 'driver-bob', 'scheduled_date' => '2026-12-02'],
        ]);
        $db->table('manifest_stops')->insert([
            ['uuid' => 'stop-today', 'public_id' => 'stop_today', 'company_uuid' => covPay_COMPANY, 'manifest_uuid' => 'man-today'],
            ['uuid' => 'stop-later', 'public_id' => 'stop_later', 'company_uuid' => covPay_COMPANY, 'manifest_uuid' => 'man-later'],
            ['uuid' => 'stop-other', 'public_id' => 'stop_other', 'company_uuid' => covPay_COMPANY, 'manifest_uuid' => 'man-other'],
            ['uuid' => 'stop-orphan', 'public_id' => 'stop_orphan', 'company_uuid' => covPay_COMPANY, 'manifest_uuid' => 'man-gone'],
        ]);
        $db->table('comments')->insert(['uuid' => 'comment-1', 'public_id' => 'comment_one', 'company_uuid' => covPay_COMPANY, 'subject_type' => Order::class, 'subject_uuid' => 'order-other']);
        $db->table('chat_channels')->insert([
            ['uuid' => 'chat-mine', 'public_id' => 'chat_mine', 'company_uuid' => covPay_COMPANY],
            ['uuid' => 'chat-other', 'public_id' => 'chat_other', 'company_uuid' => covPay_COMPANY],
        ]);
        $db->table('chat_participants')->insert(['uuid' => 'cp-1', 'company_uuid' => covPay_COMPANY, 'chat_channel_uuid' => 'chat-mine', 'user_uuid' => 'user-ann']);
        $db->table('order_configs')->insert(['uuid' => 'cfg-2', 'public_id' => 'order_config_two', 'company_uuid' => covPay_COMPANY]);
        $db->table('settings')->insert(['key' => 'fleet-ops.entity-editing-settings', 'value' => json_encode(['cfg-1' => ['editable_entity_fields' => ['name', 5]]])]);

        session(['user' => 'user-ann']);

        return $db;
    }
}

if (!function_exists('covPay_gate')) {
    /** RestrictDriverToken::gate() for `Controller@method` (FleetOps' v1 namespace unless one is given). */
    function covPay_gate(string $action, array $params = [], array $input = [], string $method = 'GET', ?string $namespace = null, bool $person = true)
    {
        $request = covPay_personRequest('/v1/x', $method, $input, $person);
        $full    = $action === '' ? '' : ($namespace ?? 'Fleetbase\\FleetOps\\Http\\Controllers\\Api\\v1\\') . $action;
        $request->setRouteResolver(fn () => new class($full, $params) {
            public function __construct(public string $action, public array $params)
            {
            }

            public function getActionName()
            {
                return $this->action;
            }

            public function parameter($key, $default = null)
            {
                return $this->params[$key] ?? $default;
            }
        });

        return RestrictDriverToken::gate($request);
    }
}

if (!function_exists('covPay_refused')) {
    function covPay_refused($response): ?string
    {
        return $response ? (json_decode($response->getContent(), true)['error'] ?? null) : null;
    }
}

test('an organization key is let through, and an unlisted action is refused', function () {
    covPay_gateWorld();

    expect(covPay_gate('OrderController@find', ['id' => 'order_other'], [], 'GET', null, false))->toBeNull()
        ->and(covPay_gate('OrderController@nonsense')->getStatusCode())->toBe(403)
        ->and(covPay_refused(covPay_gate('OrderController@nonsense')))->toBe("This endpoint is not open to a driver's own sign-in. It is for the organization's API key.")
        ->and(covPay_gate('Closure', [], [], 'GET', ''))->toBeNull()
        ->and(covPay_gate(''))->toBeNull();

    // As a route middleware: a refusal stops the request, else the next handler answers.
    $next = fn () => 'next';
    $req  = covPay_personRequest();
    $req->setRouteResolver(fn () => null);
    expect((new RestrictDriverToken())->handle($req, $next))->toBe('next');

    $refused = covPay_personRequest();
    $refused->setRouteResolver(fn () => new class {
        public function getActionName()
        {
            return 'Fleetbase\\FleetOps\\Http\\Controllers\\Api\\v1\\DriverController@query';
        }

        public function parameter($key, $default = null)
        {
            return $default;
        }
    });
    expect((new RestrictDriverToken())->handle($refused, $next)->getStatusCode())->toBe(403);
});

test('a person removed from the organization is told so', function () {
    $db = covPay_gateWorld();
    $db->table('drivers')->where('uuid', 'driver-ann')->update(['deleted_at' => '2026-12-01 00:00:00']);

    $refusal = covPay_gate('OrderController@find', ['id' => 'order_mine']);
    expect($refusal->getStatusCode())->toBe(403)
        ->and(json_decode($refusal->getContent(), true))->toBe(['error' => 'You are no longer a driver for this organization.', 'code' => DriverSessions::REMOVED_FROM_ORGANIZATION]);

    // A person who never drove here, or an API key: not touched.
    session(['user' => 'user-nobody']);
    expect(covPay_gate('OrderController@find', ['id' => 'order_mine']))->toBeNull();
    session(['user' => null]);
    expect(covPay_gate('OrderController@find', ['id' => 'order_mine']))->toBeNull();

    // The driver table unreadable: let through for the controller to answer.
    session(['user' => 'user-ann']);
    $request = covPay_personRequest();
    $request->attributes->set('fleetops.token_driver', false);
    $request->setRouteResolver(fn () => null);
    $db->getSchemaBuilder()->drop('drivers');
    expect(RestrictDriverToken::gate($request))->toBeNull();
});

test('allow, deny, self and the driver\'s own fields', function () {
    covPay_gateWorld();

    expect(covPay_gate('DriverController@login'))->toBeNull()
        ->and(covPay_refused(covPay_gate('DriverController@create')))->toBe("A driver's own sign-in cannot do this. It is for dispatch or the organization's API key.")
        ->and(covPay_gate('DriverController@find', ['id' => 'driver_ann']))->toBeNull()
        ->and(covPay_gate('DriverController@find', ['id' => 'driver-ann']))->toBeNull()
        ->and(covPay_refused(covPay_gate('DriverController@find', ['id' => 'driver_bob'])))->toBe('A driver can only reach their own account.')
        ->and(covPay_gate('GeofenceController@driverHistory', ['driverId' => 'driver_ann']))->toBeNull()
        ->and(covPay_gate('GeofenceController@driverHistory', ['driverId' => 'driver_bob'])->getStatusCode())->toBe(403)
        ->and(covPay_gate('DriverController@registerDevice'))->toBeNull()
        ->and(covPay_gate('DriverController@registerDevice', ['id' => 'driver_ann']))->toBeNull()
        ->and(covPay_gate('DriverController@registerDevice', ['id' => 'driver_bob'])->getStatusCode())->toBe(403)
        ->and(covPay_gate('DriverController@update', ['id' => 'driver_ann'], ['name' => 'Ann', 'phone' => '1', 'with' => 'user'], 'PUT'))->toBeNull()
        ->and(covPay_refused(covPay_gate('DriverController@update', ['id' => 'driver_ann'], ['name' => 'Ann', 'status' => 'active', 'vendor' => 'v'], 'PUT')))->toBe('A driver can change their name, contact details, photo and vehicle; status, vendor is for the organization to change.');
});

test('drivers create orders only when the organization lets them', function () {
    covPay_gateWorld();

    $notAllowed = covPay_gate('DriverOrderController@preview');
    expect($notAllowed->getStatusCode())->toBe(403)
        ->and(json_decode($notAllowed->getContent(), true)['code'])->toBe(Fleetbase\FleetOps\Support\DriverOrders::CODE_NOT_ALLOWED)
        ->and(covPay_gate('OrderController@create', [], [], 'POST')->getStatusCode())->toBe(403);
});

test('orders, offers, items and their editable fields', function () {
    covPay_gateWorld();

    expect(covPay_gate('OrderController@completeOrder', ['id' => 'order_mine']))->toBeNull()
        ->and(covPay_refused(covPay_gate('OrderController@completeOrder', ['id' => 'order_nope'])))->toBe('Order resource not found.')
        ->and(covPay_refused(covPay_gate('OrderController@completeOrder', ['id' => 'order_offer'])))->toBe('This order is not assigned to you.')
        ->and(covPay_gate('OrderController@find', ['id' => 'order_offer']))->toBeNull()
        ->and(covPay_gate('OrderController@find', ['id' => 'order_other'])->getStatusCode())->toBe(403)
        ->and(covPay_gate('OrderController@find', ['id' => 'order-mine']))->toBeNull()
        ->and(covPay_gate('OrderController@find')->getStatusCode())->toBe(404);

    expect(covPay_gate('EntityController@find', ['id' => 'entity_mine']))->toBeNull()
        ->and(covPay_refused(covPay_gate('EntityController@find', ['id' => 'entity_nope'])))->toBe('Entity resource not found.')
        ->and(covPay_refused(covPay_gate('EntityController@find', ['id' => 'entity_other'])))->toBe('This item is not on an order assigned to you.')
        ->and(covPay_gate('EntityController@update', ['id' => 'entity_mine'], ['name' => 'Box', 'damaged' => true, 'expand' => 'x'], 'PUT'))->toBeNull()
        ->and(covPay_refused(covPay_gate('EntityController@update', ['id' => 'entity_mine'], ['weight' => 3, 'price' => 1], 'PUT')))->toBe('A driver can change only the fields this order type lets drivers edit; weight, price is for dispatch to change.');

    $probe = new covPay_RestrictProbe();
    $ann   = Driver::where('uuid', 'driver-ann')->first();
    expect($probe->callEntityFields(Request::create('/'), $ann, null)->getStatusCode())->toBe(404)
        ->and($probe->callEntityFields(Request::create('/', 'PUT', ['name' => 'x']), $ann, Fleetbase\FleetOps\Models\Entity::where('uuid', 'entity-other')->first())->getStatusCode())->toBe(403);
});

test('editableEntityFields reads the setting by order type uuid or public id, in each shape', function () {
    covPay_gateWorld();
    $order = fn (?string $config) => tap(new Order(), fn ($o) => $o->order_config_uuid = $config);

    expect(RestrictDriverToken::editableEntityFields($order('cfg-1')))->toBe(['name'])
        ->and(RestrictDriverToken::editableEntityFields($order(null)))->toBe([])
        ->and(RestrictDriverToken::editableEntityFields($order('cfg-1'), ['cfg-1' => ['name', 7, 'weight']]))->toBe(['name', 'weight'])
        ->and(RestrictDriverToken::editableEntityFields($order('cfg-1'), ['cfg-1' => ['is_editable' => false, 'fields' => ['name']]]))->toBe([])
        ->and(RestrictDriverToken::editableEntityFields($order('cfg-1'), ['cfg-1' => ['is_editable' => true, 'fields' => ['sku']]]))->toBe(['sku'])
        ->and(RestrictDriverToken::editableEntityFields($order('cfg-1'), ['cfg-1' => ['editable' => 'all']]))->toBe([])
        ->and(RestrictDriverToken::editableEntityFields($order('cfg-1'), ['cfg-1' => 'name']))->toBe([])
        ->and(RestrictDriverToken::editableEntityFields($order('cfg-2'), ['order_config_two' => ['editable_entity_fields' => ['notes']]]))->toBe(['notes'])
        ->and(RestrictDriverToken::editableEntityFields($order('cfg-3'), ['order_config_two' => ['x']]))->toBe([]);
});

test('the vehicle, issues, fuel reports and inspections must be the driver\'s', function () {
    covPay_gateWorld();

    expect(covPay_gate('VehicleController@track', ['id' => 'vehicle_one']))->toBeNull()
        ->and(covPay_refused(covPay_gate('VehicleController@track', ['id' => 'vehicle_two'])))->toBe('This is not the vehicle you are assigned to.')
        ->and(covPay_refused(covPay_gate('VehicleController@track', ['id' => 'vehicle_nope'])))->toBe('Vehicle resource not found.')
        ->and(covPay_gate('IssueController@find', ['id' => 'issue_reported']))->toBeNull()
        ->and(covPay_refused(covPay_gate('IssueController@find', ['id' => 'issue_other'])))->toBe('This issue is not one you reported.')
        ->and(covPay_refused(covPay_gate('IssueController@find', ['id' => 'issue_nope'])))->toBe('Issue resource not found.')
        ->and(covPay_gate('FuelReportController@find', ['id' => 'fuel_report_mine']))->toBeNull()
        ->and(covPay_refused(covPay_gate('FuelReportController@find', ['id' => 'fuel_report_other'])))->toBe('This fuel report is not yours.')
        ->and(covPay_refused(covPay_gate('FuelReportController@find', ['id' => 'fuel_report_nope'])))->toBe('FuelReport resource not found.')
        ->and(covPay_gate('InspectionController@find', ['id' => 'inspection_mine']))->toBeNull()
        ->and(covPay_gate('InspectionController@find', ['id' => 'inspection_vehicle']))->toBeNull()
        ->and(covPay_refused(covPay_gate('InspectionController@find', ['id' => 'inspection_other'])))->toBe('This inspection is not yours or of your vehicle.')
        ->and(covPay_refused(covPay_gate('InspectionController@find', ['id' => 'inspection_nope'])))->toBe('Inspection resource not found.');
});

test('work orders, service quotes, hand-overs and delivery attempts must be the driver\'s', function () {
    covPay_gateWorld();

    expect(covPay_gate('WorkOrderController@find', ['id' => 'work_order_vehicle']))->toBeNull()
        ->and(covPay_gate('WorkOrderController@find', ['id' => 'work_order_order']))->toBeNull()
        ->and(covPay_refused(covPay_gate('WorkOrderController@find', ['id' => 'work_order_other'])))->toBe('This work order is not on your vehicle or one of your orders.')
        ->and(covPay_refused(covPay_gate('WorkOrderController@find', ['id' => 'work_order_nope'])))->toBe('WorkOrder resource not found.')
        ->and(covPay_gate('ServiceQuoteController@find', ['id' => 'quote_payload']))->toBeNull()
        ->and(covPay_gate('ServiceQuoteController@find', ['id' => 'quote_rate']))->toBeNull()
        ->and(covPay_refused(covPay_gate('ServiceQuoteController@find', ['id' => 'quote_none'])))->toBe('This quote is not for an order assigned to you.')
        ->and(covPay_refused(covPay_gate('ServiceQuoteController@find', ['id' => 'quote_nope'])))->toBe('ServiceQuote resource not found.')
        ->and(covPay_gate('CashHandoverController@find', ['id' => 'cash_handover_mine']))->toBeNull()
        ->and(covPay_refused(covPay_gate('CashHandoverController@find', ['id' => 'cash_handover_other'])))->toBe('A driver can only reach their own cash hand-overs.')
        ->and(covPay_refused(covPay_gate('CashHandoverController@find', ['id' => 'cash_handover_nope'])))->toBe('Cash hand-over resource not found.')
        ->and(covPay_gate('DeliveryAttemptController@find', ['id' => 'attempt_mine']))->toBeNull()
        ->and(covPay_refused(covPay_gate('DeliveryAttemptController@find', ['id' => 'attempt_other'])))->toBe('A driver can only reach their own delivery attempts.')
        ->and(covPay_refused(covPay_gate('DeliveryAttemptController@find', ['id' => 'attempt_nope'])))->toBe('Delivery attempt resource not found.');
});

test('a driver changes only today\'s route of their own', function () {
    covPay_gateWorld();

    $later = covPay_gate('ManifestController@optimize', ['id' => 'manifest_later']);
    expect(covPay_gate('ManifestController@optimize', ['id' => 'manifest_today']))->toBeNull()
        ->and($later->getStatusCode())->toBe(403)
        ->and(json_decode($later->getContent(), true))->toBe(['error' => "A driver can change the order of today's route only. Dispatch plans later days.", 'code' => 'manifest_not_today'])
        ->and(covPay_refused(covPay_gate('ManifestController@optimize', ['id' => 'manifest_other'])))->toBe('This route is not yours.')
        ->and(covPay_refused(covPay_gate('ManifestController@optimize', ['id' => 'manifest_nope'])))->toBe('Manifest resource not found.');

    expect(covPay_gate('ManifestController@updateStop', ['id' => 'stop_later']))->toBeNull()
        ->and(covPay_gate('ManifestController@updateStop', ['id' => 'stop_today'], ['locked' => true], 'PUT'))->toBeNull()
        ->and(covPay_refused(covPay_gate('ManifestController@updateStop', ['id' => 'stop_later'], ['locked' => true], 'PUT')))->toBe("A driver can pin waypoints on today's route only. Dispatch plans later days.")
        ->and(covPay_refused(covPay_gate('ManifestController@removeStop', ['id' => 'stop_later'])))->toBe("A driver can change today's route only. Dispatch plans later days.")
        ->and(covPay_refused(covPay_gate('ManifestController@removeStop', ['id' => 'stop_other'])))->toBe('This waypoint is not on your route.')
        ->and(covPay_refused(covPay_gate('ManifestController@removeStop', ['id' => 'stop_orphan'])))->toBe('Manifest stop resource not found.')
        ->and(covPay_refused(covPay_gate('ManifestController@removeStop', ['id' => 'stop_nope'])))->toBe('Manifest stop resource not found.');
});

test('what a driver sends must name themselves, their vehicle and their orders', function () {
    covPay_gateWorld();

    expect(covPay_gate('InspectionController@submit', [], ['driver' => 'driver_ann', 'vehicle' => 'vehicle_one', 'order' => 'order_mine'], 'POST'))->toBeNull()
        ->and(covPay_gate('InspectionController@submit', [], [], 'POST'))->toBeNull()
        ->and(covPay_refused(covPay_gate('InspectionController@submit', [], ['driver' => 'driver_bob'], 'POST')))->toBe('A driver can only file as themselves.')
        ->and(covPay_refused(covPay_gate('InspectionController@submit', [], ['driver' => ['id' => 'driver_ann']], 'POST')))->toBe('A driver can only file as themselves.')
        ->and(covPay_refused(covPay_gate('InspectionController@submit', [], ['vehicle' => 'vehicle_two'], 'POST')))->toBe('A driver can only file for the vehicle they are assigned to.')
        ->and(covPay_refused(covPay_gate('InspectionController@submit', [], ['vehicle' => ['vehicle_one']], 'POST')))->toBe('A driver can only file for the vehicle they are assigned to.')
        ->and(covPay_refused(covPay_gate('InspectionController@submit', [], ['order' => 'order_other'], 'POST')))->toBe('A driver can only file about an order assigned to them.')
        ->and(covPay_refused(covPay_gate('InspectionController@submit', [], ['order' => 5], 'POST')))->toBe('A driver can only file about an order assigned to them.');
});

test('listings are narrowed to the driver, their orders, offers and vehicle', function () {
    covPay_gateWorld();

    $request = covPay_personRequest('/v1/issues', 'GET', ['driver' => 'driver_bob']);
    $request->setRouteResolver(fn () => new class {
        public function getActionName()
        {
            return 'Fleetbase\\FleetOps\\Http\\Controllers\\Api\\v1\\IssueController@query';
        }

        public function parameter($key, $default = null)
        {
            return $default;
        }
    });
    expect(RestrictDriverToken::gate($request))->toBeNull()
        ->and($request->input('driver'))->toBe('driver_ann')
        ->and($request->query('driver'))->toBe('driver_ann');

    expect(covPay_gate('OrderController@query'))->toBeNull()
        ->and(covPay_gate('OrderController@query', [], ['nearby' => 'driver_ann']))->toBeNull()
        ->and(covPay_refused(covPay_gate('OrderController@query', [], ['nearby' => 'driver-ann'])))->toBe('A driver can only look for the orders offered near themselves.');

    expect(covPay_gate('InspectionController@query'))->toBeNull()
        ->and(covPay_gate('InspectionController@query', [], ['driver' => 'driver_ann']))->toBeNull()
        ->and(covPay_gate('InspectionController@query', [], ['vehicle' => 'vehicle_one']))->toBeNull()
        ->and(covPay_refused(covPay_gate('InspectionController@query', [], ['driver' => 'driver_bob'])))->toBe('A driver can only list their own inspections.')
        ->and(covPay_refused(covPay_gate('InspectionController@query', [], ['vehicle' => 'vehicle_two'])))->toBe('A driver can only list the inspections of the vehicle they are assigned to.')
        ->and(covPay_refused(covPay_gate('InspectionController@query', [], ['vehicle' => ['x']])))->toBe('A driver can only list the inspections of the vehicle they are assigned to.');

    expect(covPay_gate('WorkOrderController@query'))->toBeNull()
        ->and(covPay_gate('WorkOrderController@query', [], ['order' => 'order_mine']))->toBeNull()
        ->and(covPay_refused(covPay_gate('WorkOrderController@query', [], ['order' => 'order_other'])))->toBe('A driver can only list the work orders of an order assigned to them.')
        ->and(covPay_refused(covPay_gate('WorkOrderController@query', [], ['order' => ['x']])))->toBe('A driver can only list the work orders of an order assigned to them.')
        ->and(covPay_gate('WorkOrderController@query', [], ['vehicle' => 'vehicle_one']))->toBeNull()
        ->and(covPay_refused(covPay_gate('WorkOrderController@query', [], ['vehicle' => 'vehicle_two'])))->toBe('A driver can only list what is on the vehicle they are assigned to.');

    session(['user' => 'user-nocar']);
    expect(covPay_refused(covPay_gate('WorkOrderController@query')))->toBe('You have no vehicle assigned.');
});

test('tracking statuses are listed only for the driver\'s own numbers', function () {
    covPay_gateWorld();

    expect(covPay_gate('TrackingStatusController@query', [], ['tracking_number' => 'tracking_mine']))->toBeNull()
        ->and(covPay_gate('TrackingStatusController@query', [], ['tracking_number_uuid' => 'tn-entity']))->toBeNull()
        ->and(covPay_refused(covPay_gate('TrackingStatusController@query')))->toBe('A driver lists the statuses of one tracking number of their own orders (`tracking_number`).')
        ->and(covPay_refused(covPay_gate('TrackingStatusController@query', [], ['tracking_number' => 'tracking_other'])))->toBe('This tracking number is not on an order assigned to you.')
        ->and(covPay_refused(covPay_gate('TrackingStatusController@query', [], ['tracking_number' => 'tracking_nope'])))->toBe('This tracking number is not on an order assigned to you.');
});

test('a rule nobody wrote a check for is refused', function () {
    covPay_gateWorld();

    expect(covPay_refused((new covPay_RestrictProbe())->callCheck('bogus', Request::create('/'), Driver::where('uuid', 'driver-ann')->first())))->toBe("This endpoint is not open to a driver's own sign-in.");
});

test('core comments and files must be about the driver\'s own records', function () {
    covPay_gateWorld();
    $core = 'Fleetbase\\Http\\Controllers\\Api\\v1\\';

    expect(covPay_gate('CommentController@create', [], ['subject' => ['type' => Order::class, 'id' => 'order_mine']], 'POST', $core))->toBeNull()
        ->and(covPay_gate('CommentController@create', [], ['subject_type' => Order::class, 'subject_uuid' => 'order-other'], 'POST', $core)->getStatusCode())->toBe(403)
        ->and(covPay_gate('CommentController@create', [], ['subject_type' => Order::class, 'subject_id' => 'order_mine'], 'POST', $core))->toBeNull()
        ->and(covPay_gate('CommentController@create', [], [], 'POST', $core))->toBeNull()
        ->and(covPay_gate('CommentController@create', [], ['parent' => 'comment_one'], 'POST', $core)->getStatusCode())->toBe(403)
        ->and(covPay_gate('CommentController@create', [], ['parent_comment_uuid' => 'comment-nope'], 'POST', $core))->toBeNull()
        ->and(covPay_gate('FileController@create', [], ['subject_type' => Fleetbase\FleetOps\Models\Vehicle::class, 'subject_uuid' => 'vehicle-1'], 'POST', $core))->toBeNull()
        ->and(covPay_gate('FileController@update', [], ['subject_type' => Fleetbase\FleetOps\Models\Vehicle::class, 'subject_id' => 'vehicle_two'], 'PUT', $core)->getStatusCode())->toBe(403)
        ->and(covPay_gate('FileController@createFromBase64', [], [], 'POST', $core))->toBeNull()
        ->and(covPay_gate('UserController@me', [], [], 'GET', $core))->toBeNull();
});

test('a comment or file subject is reached the way its record is', function () {
    covPay_gateWorld();
    $probe = new covPay_RestrictProbe();
    $ann   = Driver::where('uuid', 'driver-ann')->first();
    $ok    = fn ($type, $id) => $probe->callSubject($ann, $type, $id) === null;

    expect($ok(Fleetbase\FleetOps\Models\Issue::class, 'issue_reported'))->toBeTrue()
        ->and($ok(Fleetbase\FleetOps\Models\FuelReport::class, 'fuel_report_mine'))->toBeTrue()
        ->and($ok(Fleetbase\FleetOps\Models\FuelReport::class, 'fuel_report_other'))->toBeFalse()
        ->and($ok(Driver::class, 'driver_ann'))->toBeTrue()
        ->and($ok(Driver::class, 'driver_bob'))->toBeFalse()
        ->and($ok(Fleetbase\FleetOps\Models\Entity::class, 'entity_mine'))->toBeTrue()
        ->and($ok(Fleetbase\FleetOps\Models\InspectionSubmission::class, 'inspection_vehicle'))->toBeTrue()
        ->and($ok(Fleetbase\Models\ChatChannel::class, 'chat-mine'))->toBeTrue()
        ->and($ok(Fleetbase\Models\ChatChannel::class, 'chat-other'))->toBeFalse()
        ->and($ok(Fleetbase\Models\User::class, 'user-ann'))->toBeTrue()
        ->and($ok(Fleetbase\Models\User::class, 'user_ann'))->toBeTrue()
        ->and($ok(Fleetbase\Models\User::class, 'user-bob'))->toBeFalse()
        ->and($ok(Order::class, 'order_missing'))->toBeTrue()
        ->and($ok(Fleetbase\Models\Company::class, 'company_covpay'))->toBeFalse()
        ->and($ok(['not a type'], 'x'))->toBeFalse()
        ->and($ok(Order::class, 5))->toBeFalse()
        ->and($ok('fleet-ops:order', 'order_mine'))->toBeTrue()
        ->and($ok(new stdClass(), 'x'))->toBeFalse();
});

test('find looks a record up by id, then by uuid inside the organization', function () {
    $db    = covPay_gateWorld();
    $probe = new class extends RestrictDriverToken {
        public function lookup(string $class, string $id)
        {
            return $this->find($class, $id);
        }
    };

    expect($probe->lookup(Order::class, 'order_mine')->uuid)->toBe('order-mine')
        ->and($probe->lookup(Order::class, 'order-mine')->uuid)->toBe('order-mine')
        ->and($probe->lookup(Order::class, ''))->toBeNull()
        ->and($probe->lookup(Fleetbase\Models\ChatChannel::class, 'chat-mine')->uuid)->toBe('chat-mine')
        ->and($probe->lookup('Covpay\\NoSuchModel', 'x'))->toBeNull();

    // Another organization's record is not found by its uuid.
    $db->table('orders')->where('uuid', 'order-other')->update(['company_uuid' => 'other-co']);
    expect($probe->lookup(Order::class, 'order-other'))->toBeNull();
});
