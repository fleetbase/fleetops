<?php

require_once __DIR__ . '/covOrdersHarness.php';

use Fleetbase\FleetOps\Models\Contact;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Manifest;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\OrderConfig;
use Fleetbase\FleetOps\Models\Payload;
use Fleetbase\FleetOps\Support\DriverOrders;
use Fleetbase\FleetOps\Support\Manifests\ManifestSequencer;
use Fleetbase\FleetOps\Support\Manifests\ManifestStops;
use Fleetbase\FleetOps\Support\NavigatorSettings;
use Fleetbase\LaravelMysqlSpatial\Types\Point;
use Fleetbase\Models\Setting;
use Illuminate\Database\Eloquent\Model as EloquentModel;
use Illuminate\Http\Request;

/** The route sequencer and stop fitter, recorded instead of planning a real route. */
if (!class_exists('covOrders_DOSequencer', false)) {
    class covOrders_DOSequencer extends ManifestSequencer
    {
        public array $validated = [];
        public array $applied   = [];
        public bool $valid      = true;

        public function validate(Manifest $manifest, array $stopIds, array $options = []): array
        {
            $this->validated[] = $stopIds;

            return [$this->valid ? $stopIds : null, []];
        }

        public function apply(Manifest $manifest, array $ordered, string $by, string $source, ?Point $from = null, array $meta = [], ?array $proposal = null): Manifest
        {
            $this->applied[] = ['ordered' => $ordered, 'by' => $by, 'source' => $source, 'meta' => $meta];

            return $manifest;
        }
    }
}

if (!class_exists('covOrders_DOStops', false)) {
    class covOrders_DOStops extends ManifestStops
    {
        public int $position = 1;
        public array $asked  = [];

        public function fit(Manifest $manifest, Point $point, int $serviceS = 0, ?Point $from = null, ?array $bounds = null): array
        {
            $this->asked[] = [$point->getLat(), $point->getLng()];

            return ['position' => $this->position];
        }
    }
}

if (!function_exists('covOrders_doWorld')) {
    function covOrders_doWorld(array $settings = ['allowDriverCreateOrders' => true], array $driver = []): object
    {
        covOrders_db();
        $sequencer = new covOrders_DOSequencer();
        $stops     = new covOrders_DOStops();
        app()->instance(ManifestSequencer::class, $sequencer);
        app()->instance(ManifestStops::class, $stops);

        covOrders_insert('companies', ['uuid' => 'company-1', 'public_id' => 'company_one', 'name' => 'Purbeck Couriers', 'currency' => 'GBP']);
        covOrders_insert('order_configs', ['uuid' => 'config-default', 'public_id' => 'order_config_default', 'company_uuid' => 'company-1', 'name' => 'Transport', 'key' => 'transport', 'namespace' => 'system:order-config:transport']);
        covOrders_insert('order_configs', ['uuid' => 'config-parcel', 'public_id' => 'order_config_parcel', 'company_uuid' => 'company-1', 'name' => '', 'key' => 'parcel', 'namespace' => 'company:parcel']);
        covOrders_insert('order_configs', ['uuid' => 'config-other', 'public_id' => 'order_config_other', 'company_uuid' => 'company-2', 'name' => 'Theirs', 'key' => 'theirs', 'namespace' => 'company:theirs']);
        covOrders_insert('users', ['uuid' => 'user-driver', 'public_id' => 'user_driver', 'company_uuid' => 'company-1', 'name' => 'Jamie Driver', 'type' => 'driver']);
        covOrders_insert('drivers', array_merge(['uuid' => 'driver-1', 'public_id' => 'driver_one', 'company_uuid' => 'company-1', 'user_uuid' => 'user-driver'], $driver));
        Setting::withoutEvents(fn () => NavigatorSettings::save('company-1', $settings));

        return (object) ['driver' => Driver::where('uuid', 'driver-1')->first(), 'sequencer' => $sequencer, 'stops' => $stops];
    }
}

if (!function_exists('covOrders_doRequest')) {
    function covOrders_doRequest(array $input): Request
    {
        return Request::create('/v1/orders', 'POST', $input);
    }
}

if (!function_exists('covOrders_doError')) {
    function covOrders_doError($response): array
    {
        return [$response->getStatusCode(), json_decode($response->getContent(), true)];
    }
}

test('the organisation\'s settings are read with their defaults, and nothing when they cannot be read', function () {
    covOrders_doWorld(['allowDriverCreateOrders' => true, 'driverCreateOrderTypes' => ['order_config_parcel'], 'driverCreateOrderPickupFrom' => 'depot', 'driverCreateOrderCodLimit' => 0, 'driverCreatedOrdersNeedReview' => true]);

    $settings = DriverOrders::settings('company-1');
    expect($settings)->toBe([
        'allowed'          => true,
        'types'            => ['order_config_parcel'],
        'pickup'           => 'depot',
        'depot'            => null,
        'cash_on_delivery' => true,
        'cash_limit'       => null,
        'tracking_text'    => true,
        'review'           => true,
    ])
        ->and(DriverOrders::allows('company-1'))->toBeTrue()
        ->and(DriverOrders::dispatchesOnCreate('company-1'))->toBeFalse()
        ->and(DriverOrders::settings(null)['allowed'])->toBeFalse();

    EloquentModel::resolveConnection()->getSchemaBuilder()->drop('settings');
    expect(DriverOrders::settings('company-1')['allowed'])->toBeFalse()
        ->and(DriverOrders::dispatchesOnCreate('company-1'))->toBeTrue();
});

test('a driver of an organisation that does not allow it is refused', function () {
    $w = covOrders_doWorld([]);

    [$status, $body] = covOrders_doError(DriverOrders::refusal(covOrders_doRequest([]), $w->driver));

    expect($status)->toBe(403)
        ->and($body['code'])->toBe(DriverOrders::CODE_NOT_ALLOWED);
});

test('only the organisation\'s default type is allowed when it chose none', function () {
    $w = covOrders_doWorld();

    [$status, $body] = covOrders_doError(DriverOrders::refusal(covOrders_doRequest(['type' => 'parcel']), $w->driver));
    expect($status)->toBe(422)->and($body['code'])->toBe(DriverOrders::CODE_TYPE);

    $settings = DriverOrders::settings('company-1');
    expect(DriverOrders::configFor(covOrders_doRequest([]), $settings, 'company-1')->uuid)->toBe('config-default')
        ->and(DriverOrders::configFor(covOrders_doRequest(['order_config' => 'transport']), $settings, 'company-1')->uuid)->toBe('config-default');

    OrderConfig::where('uuid', 'config-default')->delete();
    expect(DriverOrders::configFor(covOrders_doRequest([]), $settings, 'company-1'))->toBeNull();
});

test('a type is one of those drivers may use, and the organisation\'s own', function () {
    covOrders_doWorld(['allowDriverCreateOrders' => true, 'driverCreateOrderTypes' => ['order_config_parcel', 'config-other']]);
    $settings = DriverOrders::settings('company-1');

    expect(DriverOrders::configFor(covOrders_doRequest([]), $settings, 'company-1')->uuid)->toBe('config-parcel')
        ->and(DriverOrders::configFor(covOrders_doRequest(['type' => 'transport']), $settings, 'company-1'))->toBeNull()
        ->and(DriverOrders::configFor(covOrders_doRequest(['type' => 'missing']), $settings, 'company-1'))->toBeNull()
        // Another organisation's config, found without a company to hold it to.
        ->and(DriverOrders::configFor(covOrders_doRequest(['type' => 'config-other']), $settings, null))->toBeNull();

    session(['company' => 'company-2']);
    expect(DriverOrders::configFor(covOrders_doRequest(['type' => 'config-other']), ['types' => ['config-other']], 'company-1'))->toBeNull();
});

test('the type\'s required fields are asked for', function () {
    $w      = covOrders_doWorld();
    $config = OrderConfig::where('uuid', 'config-default')->first();
    $config->customFields()->create(['company_uuid' => 'company-1', 'name' => 'gate_code', 'label' => 'Gate Code', 'required' => true]);
    $config->customFields()->create(['company_uuid' => 'company-1', 'name' => 'notes', 'label' => 'Notes', 'required' => false]);
    $config->customFields()->create(['company_uuid' => 'company-1', 'name' => 'floor', 'label' => null, 'required' => true]);

    [$status, $body] = covOrders_doError(DriverOrders::refusal(covOrders_doRequest(['custom_fields' => ['gate_code' => '  ', 'floor' => []]]), $w->driver));
    expect($status)->toBe(422)
        ->and($body['code'])->toBe(DriverOrders::CODE_FIELDS)
        ->and($body['error'])->toBe('Transport needs Gate Code, floor.')
        ->and($body['fields'])->toBe([['name' => 'gate_code', 'label' => 'Gate Code'], ['name' => 'floor', 'label' => 'floor']]);

    expect(DriverOrders::missingFields($config, ['Gate Code' => '1234', 'floor' => '2']))->toBe([])
        ->and(DriverOrders::missingFields($config, ['gate_code' => '1', 'floor' => 3]))->toBe([]);

    // The parcel type has no name: the message says "This order type".
    $parcel = OrderConfig::where('uuid', 'config-parcel')->first();
    $parcel->customFields()->create(['company_uuid' => 'company-1', 'name' => 'size', 'label' => 'Size', 'required' => true]);
    Setting::withoutEvents(fn () => NavigatorSettings::save('company-1', ['allowDriverCreateOrders' => true, 'driverCreateOrderTypes' => ['order_config_parcel']]));
    [, $body] = covOrders_doError(DriverOrders::refusal(covOrders_doRequest([]), $w->driver));
    expect($body['error'])->toBe('This order type needs Size.');

    EloquentModel::resolveConnection()->getSchemaBuilder()->drop('custom_fields');
    expect(DriverOrders::missingFields($config, []))->toBe([]);
});

test('cash on delivery is held to what the organisation allows', function () {
    $w               = covOrders_doWorld(['allowDriverCreateOrders' => true, 'driverCreateOrderAllowCod' => false]);
    [$status, $body] = covOrders_doError(DriverOrders::refusal(covOrders_doRequest(['cod_amount' => 500]), $w->driver));
    expect($status)->toBe(422)->and($body['code'])->toBe(DriverOrders::CODE_CASH);

    Setting::withoutEvents(fn () => NavigatorSettings::save('company-1', ['allowDriverCreateOrders' => true, 'driverCreateOrderCodLimit' => 1000]));
    [, $body] = covOrders_doError(DriverOrders::refusal(covOrders_doRequest(['payload' => ['cod_amount' => '1500.4']]), $w->driver));
    expect($body['code'])->toBe(DriverOrders::CODE_CASH_LIMIT)
        ->and($body['limit'])->toBe(1000)
        ->and($body['currency'])->toBe('GBP');

    expect(DriverOrders::cashOf(covOrders_doRequest(['cod_amount' => 'lots'])))->toBeNull()
        ->and(DriverOrders::currencyOf(null))->toBeNull();
    EloquentModel::resolveConnection()->getSchemaBuilder()->drop('companies');
    expect(DriverOrders::currencyOf('company-1'))->toBeNull();
});

test('a saved place must be the organisation\'s, and a missing pickup is filled or asked for', function () {
    $w = covOrders_doWorld();
    covOrders_insert('places', ['uuid' => 'place-1', 'public_id' => 'place_abc1234', 'company_uuid' => 'company-1']);
    covOrders_insert('places', ['uuid' => 'place-2', 'public_id' => 'place_xyz9876', 'company_uuid' => 'company-2']);

    $response = DriverOrders::refusal(covOrders_doRequest(['dropoff' => 'place_xyz9876', 'cod_amount' => 0]), $w->driver);
    expect($response->getStatusCode())->toBe(422);

    $response = DriverOrders::refusal(covOrders_doRequest(['waypoints' => [['place' => ['id' => 'place_xyz9876']], 'x']]), $w->driver);
    expect($response->getStatusCode())->toBe(422);

    // Two waypoints of its own: nothing to fill.
    expect(DriverOrders::refusal(covOrders_doRequest(['waypoints' => [['place' => ['public_id' => 'place_abc1234']], ['place' => 7]]]), $w->driver))->toBeNull();

    // Only a drop-off, and the driver is nowhere: the app must choose the pickup.
    [$status, $body] = covOrders_doError(DriverOrders::refusal(covOrders_doRequest(['dropoff' => 'place_abc1234']), $w->driver));
    expect($status)->toBe(422)->and($body['code'])->toBe(DriverOrders::CODE_NO_PICKUP);

    // Where the driver is.
    $w->driver->setAttribute('location', new Point(51.5, -0.12));
    $request = covOrders_doRequest(['dropoff' => 'place_abc1234']);
    expect(DriverOrders::refusal($request, $w->driver))->toBeNull()
        ->and($request->input('pickup'))->toBe(['name' => 'Pickup', 'latitude' => 51.5, 'longitude' => -0.12]);
});

test('preparing makes the create the driver\'s own', function () {
    $w = covOrders_doWorld(['allowDriverCreateOrders' => true, 'driverCreatedOrdersNeedReview' => true, 'driverCreateOrderPickupFrom' => 'depot']);
    covOrders_insert('contacts', ['uuid' => 'contact-1', 'public_id' => 'contact_one', 'company_uuid' => 'company-1', 'name' => 'Sam Customer', 'phone' => '+447700900123', 'type' => 'customer']);
    covOrders_insert('vendors', ['uuid' => 'vendor-1', 'public_id' => 'acme', 'company_uuid' => 'company-1', 'name' => 'Acme']);

    $request = covOrders_doRequest([
        'pickup'      => ['name' => 'Here'],
        'facilitator' => 'vendor_x',
        'status'      => 'completed',
        'type'        => 'transport',
        'customer'    => 'contact_one',
        'waypoints'   => [
            ['customer_id' => 'acme'],
            ['customer' => ['name' => 'Sam Customer', 'phone' => '+447700900123']],
            ['customer' => 'stranger'],
            ['customer_uuid' => 'contact-1', 'customer_type' => 'fleet-ops:contact'],
            ['place' => 'keep'],
            'not a waypoint',
        ],
        'meta'        => ['note' => 'side door'],
    ]);

    expect(DriverOrders::prepare($request, $w->driver))->toBeNull();

    $waypoints = $request->input('waypoints');
    expect($request->input('driver'))->toBe('driver_one')
        ->and($request->input('order_config'))->toBe('order_config_default')
        ->and($request->request->has('type'))->toBeFalse()
        ->and($request->request->has('facilitator'))->toBeFalse()
        ->and($request->request->has('status'))->toBeFalse()
        ->and($request->input('customer'))->toBe('contact_one')
        ->and($waypoints[0])->toBe(['customer_id' => 'acme', 'customer_type' => 'fleetops:vendor'])
        ->and($waypoints[1])->toBe(['customer_id' => 'contact_one', 'customer_type' => 'fleetops:contact'])
        ->and($waypoints[2])->toBe([])
        ->and($waypoints[3])->toBe([])
        ->and($waypoints[4])->toBe(['place' => 'keep'])
        ->and($request->input('meta'))->toBe(['note' => 'side door', 'created_by_driver' => 'driver_one', 'created_from' => 'navigator', 'driver_order_review' => 'pending']);
});

test('a customer named by an id that is not the organisation\'s is dropped, and one given by name is found or made', function () {
    $w = covOrders_doWorld(['allowDriverCreateOrders' => true, 'driverCreateOrderTypes' => ['order_config_none']]);
    $w->driver->setAttribute('location', new Point(51.5, -0.12));
    covOrders_insert('users', ['uuid' => 'user-other-driver', 'company_uuid' => 'company-1', 'type' => 'driver']);
    covOrders_insert('drivers', ['uuid' => 'driver-2', 'company_uuid' => 'company-1', 'user_uuid' => 'user-other-driver']);
    covOrders_insert('contacts', ['uuid' => 'contact-driver', 'public_id' => 'contact_driver', 'company_uuid' => 'company-1', 'user_uuid' => 'user-other-driver', 'name' => 'A Driver', 'type' => 'driver']);

    $request = covOrders_doRequest(['customer' => 'contact_driver', 'dropoff' => ['name' => 'There']]);
    DriverOrders::prepare($request, $w->driver);
    expect($request->has('customer'))->toBeFalse()
        ->and($request->input('order_config'))->toBeNull()
        ->and($request->input('pickup'))->toBe(['name' => 'Pickup', 'latitude' => 51.5, 'longitude' => -0.12]);

    $made = covOrders_doRequest(['customer' => ['name' => '  Lee Customer ', 'email' => 'LEE@example.com '], 'pickup' => 'x']);
    DriverOrders::prepare($made, $w->driver);
    $contact = Contact::where('public_id', $made->input('customer'))->first();
    expect($contact->name)->toBe('Lee Customer')
        ->and($contact->email)->toBe('lee@example.com')
        ->and($contact->type)->toBe('customer')
        ->and($made->attributes->get('driver_order_customer'))->toBe(['name' => '  Lee Customer ', 'email' => 'LEE@example.com ']);

    // The same email under someone else's name opens no record: a new one is made.
    $other = covOrders_doRequest(['customer' => ['name' => 'Someone Else', 'email' => 'lee@example.com'], 'pickup' => 'x']);
    DriverOrders::prepare($other, $w->driver);
    expect($other->input('customer'))->not->toBe($made->input('customer'));

    // A phone number alone: a contact named by it.
    $phoneOnly = covOrders_doRequest(['customer' => ['phone' => '07700 900999'], 'pickup' => 'x']);
    DriverOrders::prepare($phoneOnly, $w->driver);
    expect(Contact::where('public_id', $phoneOnly->input('customer'))->value('name'))->toBe('07700 900999');

    // Nothing to go on: no customer, and the name kept on the order's meta.
    $empty = covOrders_doRequest(['customer' => ['name' => '', 'phone' => 5], 'pickup' => 'x']);
    DriverOrders::prepare($empty, $w->driver);
    expect($empty->request->has('customer'))->toBeFalse()
        ->and($empty->input('meta.customer_name'))->toBe('')
        ->and($empty->input('meta.customer_phone'))->toBe(5);
});

test('a customer that cannot be made leaves the order without one', function () {
    $w = covOrders_doWorld();
    EloquentModel::resolveConnection()->getSchemaBuilder()->drop('contacts');

    $request = covOrders_doRequest(['customer' => ['name' => 'Lee'], 'pickup' => 'x']);
    DriverOrders::prepare($request, $w->driver);

    expect($request->request->has('customer'))->toBeFalse()
        ->and($request->input('meta.customer_name'))->toBe('Lee');
});

test('preparing refuses a create with nowhere to start', function () {
    $w = covOrders_doWorld();

    [$status, $body] = covOrders_doError(DriverOrders::prepare(covOrders_doRequest(['dropoff' => ['name' => 'There']]), $w->driver));

    expect($status)->toBe(422)->and($body['code'])->toBe(DriverOrders::CODE_NO_PICKUP);

    // A depot pickup the organisation has not set up yet: still nowhere to start.
    Setting::withoutEvents(fn () => NavigatorSettings::save('company-1', ['allowDriverCreateOrders' => true, 'driverCreateOrderPickupFrom' => 'depot']));
    $w->driver->setAttribute('location', new Point(51.5, -0.12));
    [$status] = covOrders_doError(DriverOrders::prepare(covOrders_doRequest(['dropoff' => ['name' => 'There']]), $w->driver));
    expect($status)->toBe(422);
});

test('an order the driver already has for the same customer or drop-off is found', function () {
    $w = covOrders_doWorld();
    covOrders_insert('contacts', ['uuid' => 'contact-1', 'public_id' => 'contact_one', 'company_uuid' => 'company-1', 'name' => 'Sam Customer', 'phone' => '+44 7700 900123', 'email' => 'sam@example.com', 'type' => 'customer']);
    covOrders_place(['uuid' => 'drop-1', 'public_id' => 'place_drop1234', 'name' => 'Sam\'s house', 'location' => new Point(51.5, -0.12)]);
    covOrders_insert('payloads', ['uuid' => 'payload-1', 'company_uuid' => 'company-1', 'dropoff_uuid' => 'drop-1']);
    covOrders_insert('payloads', ['uuid' => 'payload-2', 'company_uuid' => 'company-1']);
    covOrders_insert('orders', ['uuid' => 'order-1', 'public_id' => 'order_one', 'company_uuid' => 'company-1', 'driver_assigned_uuid' => 'driver-1', 'payload_uuid' => 'payload-1', 'status' => 'started', 'customer_uuid' => 'contact-1', 'customer_type' => Contact::class]);
    covOrders_insert('orders', ['uuid' => 'order-2', 'public_id' => 'order_two', 'company_uuid' => 'company-1', 'driver_assigned_uuid' => 'driver-1', 'payload_uuid' => 'payload-2', 'status' => 'created', 'created_at' => now()->subHour()->toDateTimeString()]);
    covOrders_insert('orders', ['uuid' => 'order-old', 'company_uuid' => 'company-1', 'driver_assigned_uuid' => 'driver-1', 'status' => 'started', 'customer_uuid' => 'contact-1', 'customer_type' => Contact::class, 'created_at' => now()->subDay()->toDateTimeString()]);

    expect(DriverOrders::duplicateOf(covOrders_doRequest([]), $w->driver))->toBeNull()
        ->and(DriverOrders::duplicateOf(covOrders_doRequest(['customer' => 'contact_one']), $w->driver)?->uuid)->toBe('order-1')
        ->and(DriverOrders::duplicateOf(covOrders_doRequest(['customer' => 'contact_two']), $w->driver))->toBeNull()
        ->and(DriverOrders::duplicateOf(covOrders_doRequest(['customer' => ['phone' => '07700-900123']]), $w->driver)?->uuid)->toBe('order-1')
        ->and(DriverOrders::duplicateOf(covOrders_doRequest(['customer' => ['email' => ' SAM@example.com']]), $w->driver)?->uuid)->toBe('order-1')
        ->and(DriverOrders::duplicateOf(covOrders_doRequest(['customer' => ['name' => 'sam customer']]), $w->driver)?->uuid)->toBe('order-1')
        ->and(DriverOrders::duplicateOf(covOrders_doRequest(['customer' => ['name' => 'Nobody', 'phone' => '12']]), $w->driver))->toBeNull()
        ->and(DriverOrders::duplicateOf(covOrders_doRequest(['customer' => []]), $w->driver))->toBeNull()
        ->and(DriverOrders::duplicateOf(covOrders_doRequest(['dropoff' => ['latitude' => 51.5002, 'longitude' => -0.12]]), $w->driver)?->uuid)->toBe('order-1')
        ->and(DriverOrders::duplicateOf(covOrders_doRequest(['dropoff' => 'place_drop1234']), $w->driver)?->uuid)->toBe('order-1')
        ->and(DriverOrders::duplicateOf(covOrders_doRequest(['waypoints' => [['place' => ['latitude' => 10, 'longitude' => 10]]]]), $w->driver))->toBeNull();

    // A customer the request resolved to an id (prepare merged it), matched against the given name.
    $request = covOrders_doRequest(['customer' => 'contact_one']);
    $request->attributes->set('driver_order_customer', ['name' => 'Someone else']);
    app()->instance('request', $request);
    expect(DriverOrders::duplicateOf($request, $w->driver)?->uuid)->toBe('order-1');

    $payload = DriverOrders::duplicatePayload(Order::where('uuid', 'order-1')->first());
    expect($payload['id'])->toBe('order_one')
        ->and($payload['customer_name'])->toBe('Sam Customer')
        ->and($payload['dropoff_name'])->toBe('Sam\'s house')
        ->and($payload['tracking_number'])->toBeNull();
});

test('after the create: cash on its payload, its place on today\'s route, and the tracking text', function () {
    $w = covOrders_doWorld(['allowDriverCreateOrders' => true, 'driverCreateOrderSendTrackingLink' => true]);
    $w->driver->setAttribute('location', new Point(51.5, -0.12));
    $today = Fleetbase\FleetOps\Support\Manifests\ManifestBuilder::today($w->driver);
    covOrders_insert('contacts', ['uuid' => 'contact-1', 'public_id' => 'contact_one', 'company_uuid' => 'company-1', 'name' => 'Sam Customer', 'email' => 'sam@example.com', 'type' => 'customer']);
    covOrders_insert('payloads', ['uuid' => 'payload-1', 'company_uuid' => 'company-1']);
    covOrders_insert('orders', ['uuid' => 'order-1', 'public_id' => 'order_one', 'company_uuid' => 'company-1', 'payload_uuid' => 'payload-1', 'driver_assigned_uuid' => 'driver-1', 'customer_uuid' => 'contact-1', 'customer_type' => Contact::class, 'status' => 'dispatched']);
    covOrders_place(['uuid' => 'place-new', 'public_id' => 'place_new', 'location' => new Point(51.51, -0.11)]);
    covOrders_insert('manifests', ['uuid' => 'manifest-1', 'public_id' => 'manifest_one', 'company_uuid' => 'company-1', 'driver_uuid' => 'driver-1', 'status' => 'active', 'scheduled_date' => $today]);
    covOrders_insert('manifest_stops', ['uuid' => 's-done', 'public_id' => 'stop_done', 'manifest_uuid' => 'manifest-1', 'sequence' => 1, 'status' => 'completed']);
    covOrders_insert('manifest_stops', ['uuid' => 's-locked', 'public_id' => 'stop_locked', 'manifest_uuid' => 'manifest-1', 'sequence' => 2, 'status' => 'pending', 'locked' => 1]);
    covOrders_insert('manifest_stops', ['uuid' => 's-rest', 'public_id' => 'stop_rest', 'manifest_uuid' => 'manifest-1', 'sequence' => 3, 'status' => 'pending']);
    covOrders_insert('manifest_stops', ['uuid' => 's-mine', 'public_id' => 'stop_mine', 'manifest_uuid' => 'manifest-1', 'order_uuid' => 'order-1', 'place_uuid' => 'place-new', 'sequence' => 4, 'status' => 'pending', 'estimated_arrival_at' => '2026-12-02 15:00:00']);
    $order = Order::where('uuid', 'order-1')->first();

    $result = DriverOrders::afterCreate($order, $w->driver, covOrders_doRequest(['cod_amount' => 1250, 'join' => 'best']));

    expect((int) Payload::where('uuid', 'payload-1')->first()->cod_amount)->toBe(1250)
        ->and(Payload::where('uuid', 'payload-1')->first()->cod_currency)->toBe('GBP')
        ->and($w->stops->asked)->toBe([[51.51, -0.11]])
        ->and($w->sequencer->applied[0]['ordered'])->toBe(['stop_done', 'stop_locked', 'stop_mine', 'stop_rest'])
        ->and($w->sequencer->applied[0]['meta'])->toBe(['order' => 'order_one', 'join' => 'best'])
        ->and($result['manifest_id'])->toBe('manifest_one')
        ->and($result['stop_id'])->toBe('stop_mine')
        ->and($result['day'])->toBe($today)
        ->and($result['position'])->toBe(4)
        ->and($result['stop_count'])->toBe(4)
        ->and($result['eta'])->toStartWith('2026-12-02T15:00:00')
        ->and($result['review'])->toBeFalse()
        ->and($result['tracking_text_sent'])->toBeTrue()
        ->and(covOrders_Recorder::$mails[0]['to'])->toBe(['sam@example.com']);

    // Next: right after the locked head; a sequence that does not validate is not applied.
    $w->sequencer->valid = false;
    $next                = DriverOrders::afterCreate($order, $w->driver, covOrders_doRequest(['join' => 'next', 'notify_customer' => false]));
    expect($w->sequencer->validated[1])->toBe(['stop_done', 'stop_locked', 'stop_mine', 'stop_rest'])
        ->and($w->sequencer->applied)->toHaveCount(1)
        ->and($next['tracking_text_sent'])->toBeFalse();

    // End (or an unknown join, which is best, with the fit at the end): nothing moves.
    DriverOrders::afterCreate($order, $w->driver, covOrders_doRequest(['join' => 'end', 'notify_customer' => false]));
    $w->stops->position = 9;
    DriverOrders::afterCreate($order, $w->driver, covOrders_doRequest(['join' => 'sideways', 'notify_customer' => false]));
    expect($w->sequencer->validated)->toHaveCount(2);
});

test('an order on no route of the driver\'s gets its day; one whose manifest is gone gets nothing', function () {
    $w = covOrders_doWorld(['allowDriverCreateOrders' => true, 'driverCreatedOrdersNeedReview' => true]);
    covOrders_insert('orders', ['uuid' => 'order-1', 'public_id' => 'order_one', 'company_uuid' => 'company-1', 'status' => 'created', 'scheduled_at' => '2099-01-02 10:00:00']);
    $order = Order::where('uuid', 'order-1')->first();

    $result = DriverOrders::afterCreate($order, $w->driver, covOrders_doRequest(['cod_amount' => 100]));
    expect($result)->toBe(['review' => true, 'tracking_text_sent' => false, 'day' => '2099-01-02']);

    // The stop's manifest is there for the route query but not when read by its id (it went
    // between the two): nothing to say. Here the stop names it in another case, which only its
    // case-blind column matches.
    $connection = EloquentModel::resolveConnection();
    $connection->getSchemaBuilder()->drop('manifest_stops');
    $connection->statement('create table manifest_stops (id integer primary key autoincrement, uuid text, public_id text, _key text, company_uuid text, meta text, manifest_uuid text collate nocase, order_uuid text, place_uuid text, waypoint_uuid text, role text, status text, sequence text, locked text, estimated_arrival_at text, created_at text, updated_at text, deleted_at text)');
    covOrders_insert('manifests', ['uuid' => 'manifest-1', 'company_uuid' => 'company-1', 'driver_uuid' => 'driver-1', 'status' => 'active']);
    covOrders_insert('manifest_stops', ['uuid' => 's-mine', 'manifest_uuid' => 'MANIFEST-1', 'order_uuid' => 'order-1', 'status' => 'pending']);

    expect(covOrders_call(DriverOrders::class, 'join', $order, $w->driver, 'best'))->toBe([]);
});

test('placing on the route and setting cash never fail the create', function () {
    $w     = covOrders_doWorld(['allowDriverCreateOrders' => true, 'driverRouteChangesNeedApproval' => true]);
    $today = Fleetbase\FleetOps\Support\Manifests\ManifestBuilder::today($w->driver);
    covOrders_insert('payloads', ['uuid' => 'payload-1', 'company_uuid' => 'company-1']);
    covOrders_insert('orders', ['uuid' => 'order-1', 'public_id' => 'order_one', 'company_uuid' => 'company-1', 'payload_uuid' => 'payload-1', 'status' => 'dispatched']);
    covOrders_insert('manifests', ['uuid' => 'manifest-1', 'public_id' => 'manifest_one', 'company_uuid' => 'company-1', 'driver_uuid' => 'driver-1', 'status' => 'active', 'scheduled_date' => $today]);
    covOrders_insert('manifest_stops', ['uuid' => 's-mine', 'public_id' => 'stop_mine', 'manifest_uuid' => 'manifest-1', 'order_uuid' => 'order-1', 'sequence' => 1, 'status' => 'pending']);
    $order = Order::where('uuid', 'order-1')->first();
    $order->load('payload');

    // Route changes wait for dispatch: the stop stays where it was appended.
    $result = DriverOrders::afterCreate($order, $w->driver, covOrders_doRequest(['join' => 'next']));
    expect($result['position'])->toBe(1)
        ->and($w->sequencer->validated)->toBe([])
        // No customer: no tracking text.
        ->and($result['tracking_text_sent'])->toBeFalse();

    $schema = EloquentModel::resolveConnection()->getSchemaBuilder();
    $schema->drop('payloads');
    $schema->drop('manifest_stops');
    $result = DriverOrders::afterCreate($order, $w->driver, covOrders_doRequest(['cod_amount' => 100]));
    expect($result)->toBe(['review' => false, 'tracking_text_sent' => false]);
});

test('the tracking text goes by text, by email, or not at all', function () {
    $w = covOrders_doWorld();
    covOrders_insert('contacts', ['uuid' => 'contact-1', 'public_id' => 'contact_one', 'company_uuid' => 'company-1', 'name' => 'Sam', 'type' => 'customer']);
    covOrders_insert('orders', ['uuid' => 'order-1', 'public_id' => 'order_one', 'company_uuid' => 'company-1', 'customer_uuid' => 'contact-1', 'customer_type' => Contact::class]);
    $order = Order::where('uuid', 'order-1')->first();
    $send  = fn () => covOrders_call(DriverOrders::class, 'sendTrackingText', $order);

    // A customer with neither phone nor email.
    expect($send())->toBeFalse();

    // A phone, and texts are set up: by text, which here cannot be sent.
    Contact::where('uuid', 'contact-1')->update(['phone' => '+447700900123']);
    $order->unsetRelation('customer');
    config(['services.twilio' => ['sid' => 'AC1', 'token' => 't']]);
    app()->instance(Fleetbase\Services\SmsService::class, new class {
        public function send(...$arguments)
        {
            throw new RuntimeException('sms down');
        }
    });
    expect($send())->toBeFalse();
});

test('the route preview measures the points in order, and finds the quickest', function () {
    covOrders_doWorld();

    expect(DriverOrders::preview([['latitude' => 1, 'longitude' => 1], 'x'], false, 'company-1'))->toBe(['error' => 'Every waypoint needs a location.']);

    $points = [
        ['latitude' => 51.50, 'longitude' => -0.10],
        ['latitude' => 51.60, 'longitude' => -0.10],
        ['latitude' => 51.51, 'longitude' => -0.10],
        ['latitude' => 51.55, 'longitude' => -0.10],
    ];
    $asGiven = DriverOrders::preview($points, false, 'company-1');
    $best    = DriverOrders::preview($points, true, 'company-1');

    expect($asGiven['order'])->toBe([0, 1, 2, 3])
        ->and($asGiven['measured'])->toBe('straight_line')
        ->and($best['order'])->toBe([0, 2, 3, 1])
        ->and($best['distance_m'])->toBeLessThan($asGiven['distance_m']);

    $many = [];
    foreach ([0, 9, 1, 8, 2, 7, 3, 6, 4] as $step) {
        $many[] = ['latitude' => 51.5 + $step / 100, 'longitude' => -0.1];
    }
    expect(DriverOrders::preview($many, true, 'company-1')['order'])->toBe([0, 2, 4, 6, 8, 7, 5, 3, 1]);

    expect(covOrders_call(DriverOrders::class, 'bestOrder', [], 2))->toBe([0, 1]);
});
