<?php

require_once __DIR__ . '/covOrdersHarness.php';

use Fleetbase\FleetOps\Http\Controllers\Api\v1\ManifestController;
use Fleetbase\FleetOps\Http\Controllers\Api\v1\OrderWaypointRequestController;
use Fleetbase\FleetOps\Models\Contact;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Entity;
use Fleetbase\FleetOps\Models\Manifest;
use Fleetbase\FleetOps\Models\ManifestEvent;
use Fleetbase\FleetOps\Models\ManifestStop;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\Place;
use Fleetbase\FleetOps\Notifications\DriverWaypointRequested;
use Fleetbase\FleetOps\Support\Manifests\ManifestBroadcasts;
use Fleetbase\FleetOps\Support\Manifests\ManifestBuilder;
use Fleetbase\FleetOps\Support\Manifests\ManifestStops;
use Fleetbase\FleetOps\Support\Manifests\OrderWaypoints;
use Fleetbase\FleetOps\Support\NavigatorSettings;
use Fleetbase\LaravelMysqlSpatial\Types\Point;
use Fleetbase\Models\Setting;
use Fleetbase\Models\User;
use Fleetbase\Support\NotificationRegistry;
use Illuminate\Database\Eloquent\Model as EloquentModel;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Routing\Route;

/** The order's waypoints, items and customers, answered as each test sets them. */
if (!class_exists('covOrders_OWWaypoints', false)) {
    class covOrders_OWWaypoints extends OrderWaypoints
    {
        public array $bounds    = ['min' => 0, 'max' => 10, 'min_stop' => null, 'max_stop' => null, 'min_reason' => null, 'max_reason' => null];
        public ?array $outside  = null;
        public bool $locked     = false;
        public bool $throws     = false;
        public bool $applyNull  = false;
        public array $applied   = [];

        public function itemsOf(Order $order, array $ids): array
        {
            return Entity::whereIn('public_id', $ids)->get()->all();
        }

        public function customerOf(Order $order, ?string $id): ?array
        {
            return $id === 'contact_one' ? ['contact-1', Contact::class] : null;
        }

        public function bounds(Manifest $manifest, Order $order, string $role): array
        {
            return $this->bounds;
        }

        public function outsideServiceArea(Point $point, string $companyUuid): ?array
        {
            return $this->outside;
        }

        public function lockedByDispatch(Manifest $manifest, Order $order): bool
        {
            return $this->locked;
        }

        public function apply(Manifest $manifest, Order $order, Place $place, array $input, ?int $position, string $by, array $meta = []): ?ManifestStop
        {
            if ($this->throws) {
                throw new RuntimeException('route is busy');
            }
            $this->applied[] = ['place' => $place->uuid, 'input' => $input, 'position' => $position, 'by' => $by, 'meta' => $meta];
            if ($this->applyNull) {
                return null;
            }
            covOrders_insert('waypoints', ['uuid' => 'waypoint-new', 'public_id' => 'waypoint_new', 'payload_uuid' => 'payload-1', 'place_uuid' => $place->uuid]);
            covOrders_insert('manifest_stops', ['uuid' => 'stop-new', 'public_id' => 'stop_new', 'manifest_uuid' => $manifest->uuid, 'order_uuid' => $order->uuid, 'waypoint_uuid' => 'waypoint-new', 'status' => 'pending', 'sequence' => 2]);

            return ManifestStop::where('uuid', 'stop-new')->first();
        }
    }
}

/** Where on the route: the place, the positions and the fit, as each test sets them. */
if (!class_exists('covOrders_OWStops', false)) {
    class covOrders_OWStops extends ManifestStops
    {
        public ?array $refusal   = null;
        public bool $located     = true;
        public int $minimum      = 0;
        public array $positions  = ['stop_one' => 1, 'stop_two' => 2];
        public bool $fitThrows   = false;
        public array $fitResult  = ['position' => 1, 'gaps' => [1 => ['added_duration_s' => 240, 'added_distance_m' => 1800, 'finish_at' => '2026-12-02T16:04:00Z']], 'finish_at' => '2026-12-02T16:00:00Z'];
        public array $placeInput = [];

        public function placeFrom(array $input, string $companyUuid, ?Driver $driver = null): array
        {
            $this->placeInput = $input;
            if ($this->refusal) {
                return [null, $this->refusal];
            }
            // One place per request, as the real one makes.
            EloquentModel::resolveConnection()->table('places')->where('uuid', 'place-new')->delete();

            return [$this->located
                ? covOrders_place(['uuid' => 'place-new', 'public_id' => 'place_new', 'company_uuid' => $companyUuid, 'name' => 'Back gate', 'street1' => '1 Quay St', 'location' => new Point(50.71, -1.98)])
                : covOrders_place(['uuid' => 'place-new', 'public_id' => 'place_new', 'company_uuid' => $companyUuid, 'name' => 'Somewhere']), null];
        }

        public function firstAllowedPosition(Manifest $manifest): int
        {
            return $this->minimum;
        }

        public function positionAfter(Manifest $manifest, string $afterId): ?int
        {
            return $this->positions[$afterId] ?? null;
        }

        public function fit(Manifest $manifest, Point $point, int $serviceS = 0, ?Point $from = null, ?array $bounds = null): array
        {
            if ($this->fitThrows) {
                throw new RuntimeException('no road graph');
            }

            return $this->fitResult;
        }
    }
}

/** The order's own points and the driver's day, as each test sets them. */
if (!class_exists('covOrders_OWBuilder', false)) {
    class covOrders_OWBuilder extends ManifestBuilder
    {
        public array $points    = [];
        public bool $dayThrows  = false;
        public ?string $dayUuid = null;

        public function pointsFor(Order $order, bool $withReturn = false): array
        {
            return $this->points;
        }

        public function ensureDay(Driver $driver, ?string $date = null, string $source = 'system'): ?Manifest
        {
            if ($this->dayThrows) {
                throw new RuntimeException('no day');
            }

            return $this->dayUuid ? Manifest::where('uuid', $this->dayUuid)->first() : null;
        }
    }
}

/** The manifest as GET manifests/{id} shows it, kept to its id here. */
if (!class_exists('covOrders_OWManifests', false)) {
    class covOrders_OWManifests extends ManifestController
    {
        public function show(string $id)
        {
            return new JsonResource(['id' => $id]);
        }
    }
}

if (!function_exists('covOrders_owWorld')) {
    function covOrders_owWorld(array $settings = ['allowDriverAddOrderWaypoints' => true, 'driverOrderWaypointsNeedApproval' => false]): object
    {
        covOrders_db();
        ManifestBroadcasts::$enabled = false;
        $waypoints                   = new covOrders_OWWaypoints();
        $stops                       = new covOrders_OWStops();
        $builder                     = new covOrders_OWBuilder();
        app()->instance(OrderWaypoints::class, $waypoints);
        app()->instance(ManifestStops::class, $stops);
        app()->instance(ManifestBuilder::class, $builder);
        app()->instance(ManifestController::class, new covOrders_OWManifests());

        covOrders_insert('users', ['uuid' => 'user-driver', 'public_id' => 'user_driver', 'company_uuid' => 'company-1', 'name' => 'Jamie Driver', 'type' => 'driver']);
        covOrders_insert('users', ['uuid' => 'user-1', 'public_id' => 'user_one', 'company_uuid' => 'company-1', 'name' => 'Dispatcher', 'email' => 'dispatch@example.test']);
        covOrders_insert('drivers', ['uuid' => 'driver-1', 'public_id' => 'driver_one', 'company_uuid' => 'company-1', 'user_uuid' => 'user-driver']);
        covOrders_insert('orders', ['uuid' => 'order-1', 'public_id' => 'order_one', 'company_uuid' => 'company-1', 'payload_uuid' => 'payload-1', 'driver_assigned_uuid' => 'driver-1', 'status' => 'dispatched']);
        covOrders_insert('orders', ['uuid' => 'order-done', 'public_id' => 'order_done', 'company_uuid' => 'company-1', 'status' => 'completed']);
        covOrders_insert('entities', ['uuid' => 'entity-1', 'public_id' => 'entity_one', 'company_uuid' => 'company-1', 'payload_uuid' => 'payload-1', 'name' => 'Box']);
        covOrders_insert('files', ['uuid' => 'file-1', 'public_id' => 'file_one', 'company_uuid' => 'company-1', 'path' => 'p.jpg']);
        covOrders_insert('waypoints', ['uuid' => 'waypoint-1', 'public_id' => 'waypoint_one', 'payload_uuid' => 'payload-1', 'place_uuid' => 'place-drop']);
        covOrders_place(['uuid' => 'place-pick', 'public_id' => 'place_pick', 'company_uuid' => 'company-1', 'name' => 'Depot']);
        covOrders_insert('manifests', ['uuid' => 'manifest-1', 'public_id' => 'manifest_one', 'company_uuid' => 'company-1', 'driver_uuid' => 'driver-1', 'status' => 'active', 'revision' => 3]);
        covOrders_insert('manifest_stops', ['uuid' => 'stop-1', 'public_id' => 'stop_one', 'manifest_uuid' => 'manifest-1', 'order_uuid' => 'order-1', 'place_uuid' => 'place-pick', 'status' => 'pending', 'sequence' => 1, 'created_at' => '2026-12-02 08:00:00']);
        Setting::withoutEvents(fn () => NavigatorSettings::save('company-1', $settings));

        return (object) ['waypoints' => $waypoints, 'stops' => $stops, 'builder' => $builder, 'driver' => Driver::where('uuid', 'driver-1')->first()];
    }
}

if (!function_exists('covOrders_owCreate')) {
    /** POST /v1/orders/{id}/waypoint-requests, from the driver's own token or dispatch's key. */
    function covOrders_owCreate(string $id, array $input, ?Driver $driver = null, bool $routed = true)
    {
        $request = Request::create('/v1/orders/' . $id . '/waypoint-requests', 'POST', $input);
        $request->attributes->set('fleetops.person_token', $driver !== null);
        $request->attributes->set('fleetops.token_driver', $driver ?: false);
        if ($routed) {
            $request->setRouteResolver(fn () => new Route('POST', 'v1/orders/{id}/waypoint-requests', []));
        }
        app()->instance('request', $request);

        $response = (new OrderWaypointRequestController())->create($id, $request);

        return [$response->getStatusCode(), covOrders_apiBody($response)];
    }
}

if (!function_exists('covOrders_owTellDispatch')) {
    /** Dispatch named in the notification settings, so DriverWaypointRequested reaches someone. */
    function covOrders_owTellDispatch(): void
    {
        if (!NotificationRegistry::findNotificationRegistrationByDefinition(DriverWaypointRequested::class)) {
            NotificationRegistry::register(DriverWaypointRequested::class);
        }
        if (!NotificationRegistry::isRegisteredNotifiable(User::class)) {
            NotificationRegistry::registerNotifiable(User::class);
        }
        $key = Illuminate\Support\Str::camel(str_replace('\\', '', DriverWaypointRequested::class)) . '__' . Illuminate\Support\Str::camel(DriverWaypointRequested::$name);
        Setting::withoutEvents(fn () => Setting::configure('company.company-1.notification_settings', [$key => ['notifiables' => [['definition' => User::class, 'primaryKey' => 'uuid', 'key' => 'user-1']]]]));
    }
}

if (!function_exists('covOrders_owSent')) {
    /** @return DriverWaypointRequested[] */
    function covOrders_owSent(): array
    {
        return array_values(array_map(fn ($n) => $n['notification'], array_filter(covOrders_Recorder::$notifications, fn ($n) => $n['notification'] instanceof DriverWaypointRequested)));
    }
}

afterEach(function () {
    ManifestBroadcasts::$enabled = true;
});

test('an order that is not there, or not taking requests, or finished, is refused', function () {
    covOrders_owWorld(['allowDriverAddOrderWaypoints' => false]);

    expect(covOrders_owCreate('order_missing', []))->toBe([404, ['error' => 'Order resource not found.']]);
    [$status, $body] = covOrders_owCreate('order_one', []);
    expect($status)->toBe(403)
        ->and($body['error'])->toBe('Your organisation does not take requests to add waypoints to orders from the app.')
        ->and($body['code'] ?? null)->toBe(covOrders_apiOr('waypoint_requests_off'));

    Setting::withoutEvents(fn () => NavigatorSettings::save('company-1', ['allowDriverAddOrderWaypoints' => true]));
    [$status, $body] = covOrders_owCreate('order_done', []);
    expect([$status, $body])->toBe(covOrders_apiSame([422, ['error' => 'This order is finished.', 'code' => 'order_finished']]));
});

test('what is asked for is checked before anything is kept', function () {
    $w = covOrders_owWorld();

    $refused = fn (array $input) => covOrders_owCreate('order_one', $input, $w->driver);
    $as      = fn (string $error, string $code) => covOrders_apiSame([422, ['error' => $error, 'code' => $code]]);

    expect($refused(['note' => str_repeat('x', 1001)]))->toBe($as('note must be text, up to 1000 characters.', 'invalid_note'))
        ->and($refused(['note' => ['not text']]))->toBe($as('note must be text, up to 1000 characters.', 'invalid_note'))
        ->and($refused(['role' => 'return']))->toBe($as('role must be pickup or dropoff.', 'invalid_role'))
        ->and($refused(['items' => ['entity_one', 'entity_missing']]))->toBe($as('items must be items of this order.', 'unknown_item'))
        ->and($refused(['customer' => 'contact_missing']))->toBe($as('customer must be the order\'s customer or one of its waypoints\'.', 'unknown_customer'))
        ->and($refused(['after_waypoint' => 'waypoint_one']))->toBe($as('after_waypoint is not one of this order\'s waypoints.', 'unknown_waypoint'))
        ->and($refused(['after_stop_id' => 'stop_missing']))->toBe($as('after_stop_id is not a waypoint on this route.', 'unknown_stop'));

    $w->stops->minimum = 2;
    expect($refused(['after_stop_id' => 'stop_one']))->toBe($as('A new waypoint cannot go ahead of the waypoint locked next on your route.', 'locked_ahead'));

    $w->stops->minimum = 0;
    $w->stops->refusal = ['place_needed', 'Say where: a place, or latitude and longitude.', 422];
    [$status, $body]   = covOrders_owCreate('order_one', ['latitude' => 'north'], $w->driver);
    expect([$status, $body])->toBe($as('Say where: a place, or latitude and longitude.', 'place_needed'))
        ->and($w->stops->placeInput)->toBe(['latitude' => 'north'])
        ->and(Place::where('uuid', 'place-new')->exists())->toBeFalse();
});

test('a gap outside the order\'s pickup and drop-off is refused with the stop it must follow or precede', function () {
    $w                    = covOrders_owWorld();
    $w->waypoints->bounds = ['min' => 2, 'max' => 3, 'min_stop' => ManifestStop::where('uuid', 'stop-1')->first(), 'max_stop' => null, 'min_reason' => 'pickup', 'max_reason' => 'dropoff'];

    [$status, $body] = covOrders_owCreate('order_one', ['after_stop_id' => 'stop_one'], $w->driver);
    expect($status)->toBe(422)
        ->and($body['error'])->toBe('Pickup must come before drop-off: put this after Depot.')
        ->and($body['code'] ?? null)->toBe(covOrders_apiOr('precedence'))
        ->and($body['reason'] ?? null)->toBe(covOrders_apiOr('pickup'))
        ->and($body['stop_id'] ?? null)->toBe(covOrders_apiOr('stop_one'))
        ->and($body['position'] ?? null)->toBe(covOrders_apiOr(2));

    $w->waypoints->bounds = ['min' => 0, 'max' => 0, 'min_stop' => null, 'max_stop' => null, 'min_reason' => null, 'max_reason' => 'dropoff'];
    [, $body]             = covOrders_owCreate('order_one', ['after_stop_id' => 'stop_one'], $w->driver);
    expect($body['error'])->toBe('This order ends at its drop-off: put this before it.')
        ->and($body['stop_id'] ?? null)->toBeNull()
        ->and($body['reason'] ?? null)->toBe(covOrders_apiOr('dropoff'));

    $w->waypoints->bounds = ['min' => 2, 'max' => 3, 'min_stop' => null, 'max_stop' => null, 'min_reason' => 'pickup', 'max_reason' => null];
    expect(covOrders_owCreate('order_one', ['after_stop_id' => 'stop_one'], $w->driver)[1]['error'])->toBe('Pickup must come before drop-off: put this after the pickup.');

    $w->waypoints->bounds = ['min' => 0, 'max' => 0, 'min_stop' => ManifestStop::where('uuid', 'stop-1')->first(), 'max_stop' => ManifestStop::where('uuid', 'stop-1')->first(), 'min_reason' => null, 'max_reason' => 'dropoff'];
    expect(covOrders_owCreate('order_one', ['after_stop_id' => 'stop_one'], $w->driver)[1]['error'])->toBe('This order ends at Depot: put this before it.');
});

test('an order on no route has nowhere to keep the request', function () {
    $w = covOrders_owWorld();
    ManifestStop::where('uuid', 'stop-1')->delete();

    // The driver's day cannot be made.
    $w->builder->dayThrows = true;
    expect(covOrders_owCreate('order_one', [], $w->driver))->toBe(covOrders_apiSame([409, ['error' => 'This order is not on a route, so there is nowhere to keep the request.', 'code' => 'no_route']]));

    // Dispatch asking for an order with no driver.
    Order::where('uuid', 'order-1')->update(['driver_assigned_uuid' => null]);
    expect(covOrders_owCreate('order_one', []))->toBe(covOrders_apiSame([409, ['error' => 'This order is not on a route, so there is nowhere to keep the request.', 'code' => 'no_route']]));
});

test('the driver\'s request waits for dispatch when the organisation says so, and dispatch hears', function () {
    $w = covOrders_owWorld(['allowDriverAddOrderWaypoints' => true, 'driverOrderWaypointsNeedApproval' => true]);
    covOrders_owTellDispatch();
    covOrders_insert('manifest_stops', ['uuid' => 'stop-2', 'public_id' => 'stop_two', 'manifest_uuid' => 'manifest-1', 'order_uuid' => 'order-2', 'status' => 'pending', 'sequence' => 2, 'created_at' => '2026-12-02 08:05:00']);
    $w->builder->points = [
        ['role' => 'pickup', 'place_uuid' => 'place-pick', 'waypoint_uuid' => null],
        ['role' => 'dropoff', 'place_uuid' => 'place-drop', 'waypoint_uuid' => 'waypoint-1'],
    ];

    [$status, $body] = covOrders_owCreate('order_one', [
        'place'          => 'place_new',
        'role'           => 'pickup',
        'items'          => ['entity_one'],
        'new_items'      => [['name' => 'Crate', 'code' => 'C-1', 'photo' => 'file_one'], ['name' => 'Bag', 'code' => 7], 'not an item'],
        'customer'       => 'contact_one',
        'after_waypoint' => 'place_pick',
        'note'           => '  Gate code 1234  ',
    ], $w->driver);

    $event = ManifestEvent::query()->first();
    expect($status)->toBe(202)
        ->and($body)->toBe([
            'pending'          => true,
            'status'           => 'pending',
            'request_id'       => $event->uuid,
            'manifest_id'      => 'manifest_one',
            'order'            => 'order_one',
            'after_stop_id'    => 'stop_one',
            'added_duration_s' => 240,
            'added_distance_m' => 1800,
            'place'            => ['id' => 'place_new', 'name' => 'Back gate', 'address' => 'BACK GATE - 1 QUAY ST'],
        ])
        ->and($event->type)->toBe('proposed')
        ->and($event->source)->toBe('driver')
        ->and($event->driver_uuid)->toBe('driver-1')
        ->and($event->after)->toBe([
            'change'         => 'order_waypoint',
            'order'          => 'order-1',
            'order_id'       => 'order_one',
            'place'          => 'place-new',
            'place_id'       => 'place_new',
            'after_waypoint' => ['role' => 'pickup', 'place' => 'place-pick', 'waypoint' => null],
            'after_stop_id'  => 'stop_one',
            'position'       => 1,
            'role'           => 'pickup',
            'items'          => ['entity_one'],
            'new_items'      => [['name' => 'Crate', 'code' => 'C-1', 'photo_uuid' => 'file-1'], ['name' => 'Bag']],
            'customer'       => 'contact-1',
            'customer_type'  => Contact::class,
            'note'           => 'Gate code 1234',
        ])
        ->and($event->meta)->toBe(['status' => 'pending', 'change' => 'order_waypoint', 'order_id' => 'order_one', 'added_duration_s' => 240, 'added_distance_m' => 1800])
        ->and($w->waypoints->applied)->toBe([]);

    $sent = covOrders_owSent();
    expect($sent)->toHaveCount(1)
        ->and($sent[0]->context)->toBe(['manifest_id' => 'manifest_one', 'driver' => 'Jamie Driver', 'address' => 'BACK GATE - 1 QUAY ST', 'note' => 'Gate code 1234', 'request_id' => $event->uuid]);
    $array = $sent[0]->toArray(null);
    expect($array['event'])->toBe('order.waypoint_requested')
        ->and($array['message'])->toBe('Jamie Driver asked to add a waypoint to order order_one.')
        ->and($array['query'])->toBe(['manifest' => 'manifest_one'])
        ->and($array['url'])->toContain('fleet-ops/operations/routes')
        ->and($sent[0]->via(null))->toBe(['mail', 'database']);
    $mail = $sent[0]->toMail(null);
    expect($mail->subject)->toBe('Jamie Driver asked to add a waypoint to order order_one.')
        ->and($mail->introLines)->toBe(['Jamie Driver asked to add a waypoint to order order_one.', 'Where: BACK GATE - 1 QUAY ST', 'Note: Gate code 1234', 'The order is unchanged until you approve the request.']);

    // Named by the order's waypoint, and placed right after a named stop.
    [, $body] = covOrders_owCreate('order_one', ['after_waypoint' => 'waypoint_one', 'after_stop_id' => 'stop_two'], $w->driver);
    $second   = ManifestEvent::where('uuid', $body['request_id'])->first();
    expect($second->after['after_waypoint'])->toBe(['role' => 'dropoff', 'place' => 'place-drop', 'waypoint' => 'waypoint-1'])
        ->and($second->after['after_stop_id'])->toBe('stop_two')
        ->and($second->after['position'])->toBe(2)
        ->and($body['after_stop_id'])->toBe('stop_two')
        ->and($body)->not->toHaveKey('added_duration_s');
});

test('a place outside the service areas, or an order dispatch locked, waits for dispatch and says why', function () {
    $w                     = covOrders_owWorld();
    $w->waypoints->outside = ['name' => 'Poole'];

    [$status, $body] = covOrders_owCreate('order_one', [], $w->driver);
    expect($status)->toBe(202)
        ->and($body['why'])->toBe('outside_service_area')
        ->and($body['service_area'])->toBe(['inside' => false, 'name' => 'Poole'])
        ->and(ManifestEvent::where('uuid', $body['request_id'])->first()->meta['why'])->toBe('outside_service_area');

    $w->waypoints->outside = null;
    $w->waypoints->locked  = true;
    [, $body]              = covOrders_owCreate('order_one', [], $w->driver);
    expect($body['why'])->toBe('order_locked');

    // No dispatch named in the settings: the request is kept, nobody is told.
    expect(covOrders_owSent())->toBe([]);

    // A request that cannot be kept.
    EloquentModel::resolveConnection()->getSchemaBuilder()->drop('manifest_events');
    expect(covOrders_owCreate('order_one', [], $w->driver))->toBe(covOrders_apiSame([500, ['error' => 'The request could not be saved. Try again.', 'code' => 'request_failed']]));
});

test('a place with no point is asked for without a fit, and a fit that cannot be worked out is let go', function () {
    $w                 = covOrders_owWorld(['allowDriverAddOrderWaypoints' => true, 'driverOrderWaypointsNeedApproval' => true]);
    $w->stops->located = false;

    [$status, $body] = covOrders_owCreate('order_one', [], $w->driver);
    expect($status)->toBe(202)
        ->and($body)->not->toHaveKey('after_stop_id')
        ->and($body)->not->toHaveKey('why')
        ->and(ManifestEvent::where('uuid', $body['request_id'])->first()->after)->not->toHaveKey('position');

    $w->stops->located   = true;
    $w->stops->fitThrows = true;
    [$status, $body]     = covOrders_owCreate('order_one', [], $w->driver);
    expect($status)->toBe(202)
        ->and($body)->not->toHaveKey('added_duration_s');
});

test('added at once when the organisation lets it: on the order and the route, dispatch told', function () {
    $w = covOrders_owWorld();
    covOrders_owTellDispatch();

    [$status, $body] = covOrders_owCreate('order_one', ['items' => ['entity_one'], 'note' => '   '], $w->driver);

    expect($status)->toBe(201)
        ->and($body)->toBe(['data' => ['id' => 'manifest_one'], 'added' => [
            'stop_id'          => 'stop_new',
            'waypoint_id'      => 'waypoint_new',
            'sequence'         => 2,
            'after_stop_id'    => 'stop_one',
            'added_duration_s' => 240,
            'added_distance_m' => 1800,
            'finish_at'        => '2026-12-02T16:04:00Z',
            'was_finish_at'    => '2026-12-02T16:00:00Z',
        ]])
        ->and($w->waypoints->applied)->toBe([[
            'place'    => 'place-new',
            'input'    => ['role' => 'dropoff', 'items' => ['entity-1'], 'new_items' => [], 'customer' => null, 'note' => null],
            'position' => 1,
            'by'       => 'driver',
            'meta'     => ['added_duration_s' => 240, 'added_distance_m' => 1800],
        ]])
        ->and(ManifestEvent::query()->count())->toBe(0);

    $sent = covOrders_owSent();
    expect($sent)->toHaveCount(1)
        ->and($sent[0]->context['applied'])->toBeTrue()
        ->and($sent[0]->toArray(null)['event'])->toBe('order.waypoint_added')
        ->and($sent[0]->toArray(null)['message'])->toBe('Jamie Driver added a waypoint to order order_one.')
        ->and(collect($sent[0]->toMail(null)->introLines)->last())->toBe('It is on the order and the driver\'s route now.');
});

test('dispatch adds at once even when the organisation holds the driver\'s requests', function () {
    $w = covOrders_owWorld(['allowDriverAddOrderWaypoints' => true, 'driverOrderWaypointsNeedApproval' => true]);
    ManifestStop::where('uuid', 'stop-1')->delete();
    covOrders_insert('manifests', ['uuid' => 'manifest-day', 'public_id' => 'manifest_day', 'company_uuid' => 'company-1', 'driver_uuid' => 'driver-1', 'status' => 'draft']);
    $w->builder->dayUuid = 'manifest-day';
    $w->stops->located   = false;

    [$status, $body] = covOrders_owCreate('order_one', []);

    expect($status)->toBe(201)
        ->and($body['data'])->toBe(['id' => 'manifest_day'])
        ->and($body['added'])->toBe(['stop_id' => 'stop_new', 'waypoint_id' => 'waypoint_new', 'sequence' => 2])
        ->and($w->waypoints->applied[0]['by'])->toBe('dispatch')
        ->and($w->waypoints->applied[0]['position'])->toBeNull()
        ->and($w->waypoints->applied[0]['meta'])->toBe([]);
});

test('a waypoint that cannot be added leaves the order unchanged', function () {
    $w = covOrders_owWorld();

    $w->waypoints->throws = true;
    expect(covOrders_owCreate('order_one', [], $w->driver))->toBe(covOrders_apiSame([500, ['error' => 'The waypoint could not be added. The order is unchanged.', 'code' => 'add_waypoint_failed']]));

    $w->waypoints->throws    = false;
    $w->waypoints->applyNull = true;
    expect(covOrders_owCreate('order_one', [], $w->driver))->toBe(covOrders_apiSame([500, ['error' => 'The waypoint could not be added. The order is unchanged.', 'code' => 'add_waypoint_failed']]));
});

test('dispatch not being told does not undo the waypoint', function () {
    $w = covOrders_owWorld();
    // Notification settings that name a notifiable whose table is gone: telling dispatch fails.
    covOrders_owTellDispatch();
    EloquentModel::resolveConnection()->getSchemaBuilder()->drop('users');

    [$status, $body] = covOrders_owCreate('order_one', [], $w->driver);

    expect($status)->toBe(201)
        ->and($body['added']['stop_id'])->toBe('stop_new')
        ->and(covOrders_owSent())->toBe([]);
});
