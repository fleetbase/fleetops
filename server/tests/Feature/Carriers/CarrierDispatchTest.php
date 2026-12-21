<?php

if (!function_exists('Fleetbase\Support\session')) {
    eval('namespace Fleetbase\Support; function session($key = null, $default = null) { if ($key === null) { return new class { public function has($k) { return \session($k) !== null; } public function get($k, $d = null) { return \session($k, $d); } }; } return \session($key, $default); }');
}

if (!function_exists('Fleetbase\Observers\event')) {
    eval('namespace Fleetbase\Observers; function event(...$arguments) { return null; }');
}

if (!function_exists('report')) {
    function report($exception)
    {
        $GLOBALS['fleetopsCarrierReported'][] = $exception;
    }
}

if (!function_exists('rescue')) {
    function rescue(callable $callback, $rescue = null, $report = true)
    {
        try {
            return $callback();
        } catch (Throwable $e) {
            return value($rescue, $e);
        }
    }
}

use Fleetbase\Carriers\Account;
use Fleetbase\Carriers\Accounts;
use Fleetbase\Carriers\BaseCarrier;
use Fleetbase\Carriers\Booking;
use Fleetbase\Carriers\Capability;
use Fleetbase\Carriers\CarrierException;
use Fleetbase\Carriers\CarrierProfile;
use Fleetbase\Carriers\Carriers;
use Fleetbase\Carriers\Rate;
use Fleetbase\Carriers\ShipmentRequest;
use Fleetbase\Carriers\Tracking;
use Fleetbase\Carriers\TrackingEvent;
use Fleetbase\Carriers\TrackingStatus;
use Fleetbase\FleetOps\Console\Commands\FollowCarrierBookings;
use Fleetbase\FleetOps\Http\Controllers\Internal\v1\CarrierController;
use Fleetbase\FleetOps\Models\CarrierBooking;
use Fleetbase\FleetOps\Models\Entity;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\Payload;
use Fleetbase\FleetOps\Models\Place;
use Fleetbase\FleetOps\Support\CarrierDispatch;
use Fleetbase\LaravelMysqlSpatial\Types\Point;
use Fleetbase\Models\CarrierAccount;
use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\Eloquent\Model as EloquentModel;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/*
 * Orders sent to carriers. Fleet-Ops has no carrier of its own, so these
 * tests bring one that exists only here: a courier that answers from what
 * the test tells it and calls nobody.
 */
class FleetOpsFakeCourier extends BaseCarrier
{
    public static array $capabilities = [];
    public static array $countries    = [];
    /** @var array<int, Rate>|\Throwable */
    public static mixed $rates = [];
    /** @var Booking|\Throwable|null */
    public static mixed $books = null;
    /** @var Booking|\Throwable|null */
    public static mixed $finds = null;
    /** @var Tracking|\Throwable|null */
    public static mixed $tracks = null;
    public static ?\Throwable $cancels = null;
    public static array $calls         = [];
    public static ?ShipmentRequest $asked = null;

    public static function reset(): void
    {
        self::$capabilities = [Capability::RATES, Capability::BOOK, Capability::CANCEL, Capability::TRACK, Capability::MULTI_STOP, Capability::LIVE_POSITION];
        self::$countries    = [];
        self::$rates        = [new Rate('car', 'Car', 1980, 'SGD', 'q-1', Carbon::parse('2026-12-21T15:02:00+08:00'))];
        self::$books        = new Booking('LM-88213046', null, 'https://track.test/LM-88213046', [], null, 'SGD', 'car', null, TrackingStatus::PENDING, null, ['quotation' => 'q-1']);
        self::$finds        = null;
        self::$tracks       = new Tracking(TrackingStatus::IN_TRANSIT);
        self::$cancels      = null;
        self::$calls        = [];
        self::$asked        = null;
    }

    public function profile(): CarrierProfile
    {
        return new CarrierProfile('fakecourier', 'Fake Courier', CarrierProfile::COURIER, self::$capabilities, countries: self::$countries, logo: 'https://logo.test/fake.svg');
    }

    protected static function give(mixed $answer): mixed
    {
        if ($answer instanceof \Throwable) {
            throw $answer;
        }

        return $answer;
    }

    public function rates(Account $account, ShipmentRequest $request): array
    {
        self::$calls[] = 'rates';
        self::$asked   = $request;

        return self::give(self::$rates);
    }

    public function book(Account $account, ShipmentRequest $request, Rate $rate): Booking
    {
        self::$calls[] = 'book:' . $request->reference;
        self::$asked   = $request;

        return self::give(self::$books);
    }

    public function find(Account $account, string $reference): ?Booking
    {
        self::$calls[] = 'find:' . $reference;

        return self::give(self::$finds);
    }

    public function cancel(Account $account, Booking $booking): void
    {
        self::$calls[] = 'cancel:' . $booking->reference;
        self::give(self::$cancels);
    }

    public function track(Account $account, Booking $booking): Tracking
    {
        self::$calls[] = 'track:' . $booking->reference;

        return self::give(self::$tracks);
    }
}

/** An order whose side effects on the rest of Fleet-Ops are written down instead of run. */
class FleetOpsCarrierOrder extends Order
{
    public static array $log = [];
    protected $table         = 'orders';

    public function getMorphClass()
    {
        return Order::class;
    }

    public function insertActivity($activity, $location = [], $proof = null): string
    {
        self::$log[] = $activity->get('code') . ': ' . $activity->get('status') . ($activity->get('details') ? ' (' . $activity->get('details') . ')' : '');

        return 'activity';
    }

    public function getLastLocation()
    {
        return null;
    }

    public function complete($proof = null): self
    {
        self::$log[] = 'completed';
        $this->forceFill(['status' => 'completed'])->saveQuietly();

        return $this;
    }

    public function purchaseServiceQuote($serviceQuote, $meta = [])
    {
        self::$log[] = 'priced: ' . $serviceQuote->amount . ' ' . $serviceQuote->currency;
        $this->forceFill(['purchase_rate_uuid' => 'rate-1'])->saveQuietly();

        return $this;
    }
}

/** A place whose point is given as it is, without the spatial column the test database does not have. */
class FleetOpsCarrierPlace extends Place
{
    public ?Point $point = null;

    public function getAttribute($key)
    {
        return $key === 'location' ? $this->point : parent::getAttribute($key);
    }
}

function fleetopsCarrierBoot(): SQLiteConnection
{
    $connection = new SQLiteConnection(new PDO('sqlite::memory:'));
    $resolver   = new ConnectionResolver(['default' => $connection, 'mysql' => $connection]);
    $resolver->setDefaultConnection('mysql');
    EloquentModel::setConnectionResolver($resolver);
    if (!EloquentModel::getEventDispatcher()) {
        EloquentModel::setEventDispatcher(new Illuminate\Events\Dispatcher());
    }
    app()->instance('db', new class($connection) {
        public function __construct(public SQLiteConnection $c)
        {
        }

        public function connection($name = null): SQLiteConnection
        {
            return $this->c;
        }

        public function __call($method, $arguments)
        {
            return $this->c->{$method}(...$arguments);
        }
    });
    app()->instance('db.schema', $connection->getSchemaBuilder());
    Illuminate\Support\Facades\DB::clearResolvedInstance('db');
    app()->instance('responsecache', new class {
        public function __call($method, $arguments)
        {
            return $this;
        }
    });
    Illuminate\Support\Facades\Facade::clearResolvedInstance('responsecache');
    Illuminate\Support\Facades\Schema::clearResolvedInstance('db.schema');

    $schema = $connection->getSchemaBuilder();
    $tables = [
        'orders'              => ['uuid', 'public_id', 'company_uuid', 'payload_uuid', 'order_config_uuid', 'tracking_number_uuid', 'purchase_rate_uuid', 'driver_assigned_uuid', 'status', 'type', 'adhoc', 'dispatched', 'dispatched_at', 'started', 'started_at', 'scheduled_at', 'time_window_end', 'orchestrator_priority', 'pod_required', 'pod_method', 'notes', 'meta', '_key'],
        'carrier_accounts'    => ['uuid', 'public_id', 'company_uuid', 'carrier', 'name', 'credentials', 'credentials_source', 'options', 'modules', 'is_sandbox', 'is_enabled', 'status', 'status_message', 'tested_at', 'created_by_uuid', 'meta'],
        'carrier_bookings'    => ['uuid', 'public_id', 'company_uuid', 'order_uuid', 'carrier_account_uuid', 'carrier', 'carrier_name', 'request_reference', 'reference', 'tracking_number', 'tracking_url', 'service', 'service_name', 'status', 'status_note', 'cost', 'customer_price', 'currency', 'booked_by', 'booked_by_uuid', 'driver', 'position', 'events', 'meta', 'arrives_at', 'status_at', 'checked_at', 'closed_at'],
        'service_quotes'      => ['uuid', 'public_id', 'company_uuid', 'request_id', 'service_rate_uuid', 'payload_uuid', 'amount', 'currency', 'meta', 'expired_at', '_key'],
        'companies'           => ['uuid', 'public_id', 'name', 'currency', 'country'],
        'service_quote_items' => ['uuid', 'public_id', 'service_quote_uuid', 'amount', 'currency', 'details', 'code', '_key'],
    ];
    foreach ($tables as $table => $columns) {
        $schema->create($table, function ($blueprint) use ($columns) {
            $blueprint->increments('id');
            foreach ($columns as $column) {
                $blueprint->string($column)->nullable();
            }
            $blueprint->timestamps();
            $blueprint->timestamp('deleted_at')->nullable();
        });
    }

    $connection->table('companies')->insert(['uuid' => 'company-1', 'name' => 'Harbour Foods', 'currency' => 'myr']);
    config(['app.key' => 'base64:' . base64_encode(str_repeat('k', 32))]);
    session(['company' => 'company-1', 'user' => 'user-1']);
    Carriers::forget();
    CarrierDispatch::flush();
    FleetOpsFakeCourier::reset();
    FleetOpsCarrierOrder::$log = [];
    $GLOBALS['fleetopsCarrierReported'] = [];
    CarrierDispatch::$orders   = FleetOpsCarrierOrder::class;
    Carriers::register(new FleetOpsFakeCourier());
    Carbon::setTestNow(Carbon::parse('2026-12-21T14:10:00+08:00'));
    Illuminate\Support\Str::hasMacro('humanize') || Illuminate\Support\Str::macro('humanize', fn ($value) => (string) $value);

    return $connection;
}

function fleetopsCarrierAccount(array $with = []): CarrierAccount
{
    return CarrierAccount::create($with + ['company_uuid' => 'company-1', 'carrier' => 'fakecourier', 'name' => 'Fake Courier', 'is_enabled' => true, 'status' => 'connected']);
}

function fleetopsCarrierPlace(string $name, ?float $lat, ?float $lng, array $with = []): Place
{
    $place = new FleetOpsCarrierPlace();
    $place->setRawAttributes($with + ['uuid' => 'place-' . strtolower($name), 'name' => $name, 'street1' => "1 {$name} Road", 'city' => 'Singapore', 'postal_code' => '608838', 'country' => 'sg', 'phone' => '+6560000000']);
    $place->point = $lat === null ? null : new Point($lat, $lng);

    return $place;
}

/** An order from the depot to one customer, or to several when `$stops` names more. */
function fleetopsCarrierOrder(array $with = [], int $stops = 1, array $entities = []): FleetOpsCarrierOrder
{
    $order = FleetOpsCarrierOrder::withoutEvents(fn () => (new FleetOpsCarrierOrder())->forceFill($with + ['uuid' => 'order-1', 'public_id' => 'order_20431', 'company_uuid' => 'company-1', 'payload_uuid' => 'payload-1', 'tracking_number_uuid' => 'tn-1', 'status' => 'created']));
    $order->saveQuietly();
    $payload = new Payload();
    $payload->setRawAttributes(['uuid' => 'payload-1']);
    $payload->setRelation('pickup', fleetopsCarrierPlace('Depot', 1.3521, 103.8198));
    $drops = collect(range(1, $stops))->map(fn ($n) => fleetopsCarrierPlace("Customer{$n}", 1.28 + $n / 100, 103.85));
    $payload->setRelation('dropoff', $drops->pop());
    $payload->setRelation('waypoints', $drops);
    $payload->setRelation('entities', collect($entities));
    $order->setRelation('payload', $payload);

    return $order;
}

function fleetopsCarrierEntity(array $with): Entity
{
    $entity = new Entity();
    $entity->setRawAttributes($with);

    return $entity;
}

beforeEach(fn () => fleetopsCarrierBoot());
afterEach(fn () => Carbon::setTestNow());

test('an order becomes a request with its stops, items and what the customer asked for', function () {
    $order = fleetopsCarrierOrder(['scheduled_at' => '2026-12-21 15:00:00', 'time_window_end' => '2026-12-21 16:00:00', 'pod_required' => 1, 'pod_method' => 'photo', 'notes' => 'Ring twice', 'meta' => ['currency' => 'sgd']], 2, [
        fleetopsCarrierEntity(['public_id' => 'entity_1', 'name' => 'Carton', 'weight' => 500, 'weight_unit' => 'g', 'length' => 10, 'width' => 20, 'height' => 30, 'dimensions_unit' => 'in', 'declared_value' => 1200]),
        fleetopsCarrierEntity(['uuid' => 'entity-2', 'description' => 'Loose', 'weight' => 0, 'length' => 0]),
    ]);
    $request = CarrierDispatch::request($order);

    expect($request->reference)->toBe('FO-order_20431-1')->and($request->number)->toBe('order_20431')->and($request->currency)->toBe('SGD')
        ->and($request->from->name)->toBe('Depot')->and($request->from->country)->toBe('SG')->and($request->from->lat)->toBe(1.3521)
        ->and($request->to->name)->toBe('Customer2')->and(count($request->dropoffs()))->toBe(2)->and($request->stops[0]->name)->toBe('Customer1')
        ->and($request->proof)->toBe('photo')->and($request->note)->toBe('Ring twice')->and($request->readyFrom->toDateTimeString())->toBe('2026-12-21 15:00:00')->and($request->readyUntil->toDateTimeString())->toBe('2026-12-21 16:00:00')
        ->and($request->parcels[0]->reference)->toBe('entity_1')->and($request->parcels[0]->weight)->toBe(0.5)->and($request->parcels[0]->length)->toBe(25.4)->and($request->parcels[0]->value)->toBe(1200)->and($request->parcels[0]->description)->toBe('Carton')
        ->and($request->parcels[1]->reference)->toBe('entity-2')->and($request->parcels[1]->weight)->toBeNull()->and($request->parcels[1]->length)->toBeNull()->and($request->parcels[1]->description)->toBe('Loose');

    // one drop-off: no list of stops, one unnamed parcel, any proof that is not a photo is a signature
    $plain = CarrierDispatch::request(fleetopsCarrierOrder(['pod_required' => 1, 'pod_method' => 'scan']), 'again', 'van');
    expect($plain->stops)->toBe([])->and($plain->reference)->toBe('again')->and($plain->service)->toBe('van')->and($plain->proof)->toBe('signature')->and($plain->currency)->toBe('MYR')
        ->and($plain->parcels[0]->reference)->toBe('order_20431')->and($plain->readyFrom)->toBeNull()
        ->and(CarrierDispatch::request(fleetopsCarrierOrder(['uuid' => 'order-9', 'company_uuid' => 'company-9']))->currency)->toBe('USD');
});

test('an order with nowhere to go, or a stop nobody could find, is not asked about', function () {
    $order = fleetopsCarrierOrder();
    $order->payload->setRelation('dropoff', null);
    expect(fn () => CarrierDispatch::request($order))->toThrow(RuntimeException::class, 'needs a place to collect from');

    $order = fleetopsCarrierOrder();
    $order->payload->setRelation('dropoff', fleetopsCarrierPlace('Nowhere', 0.0, 0.0, ['uuid' => 'p', 'name' => 'Nowhere', 'street1' => null]));
    expect(fn () => CarrierDispatch::request($order))->toThrow(RuntimeException::class, 'Nowhere has no address a carrier could find');
    $order->payload->setRelation('dropoff', fleetopsCarrierPlace('Unnamed', null, null, ['uuid' => 'p', 'name' => null, 'street1' => null]));
    expect(fn () => CarrierDispatch::request($order))->toThrow(RuntimeException::class, 'A stop has no address');
});

test('each account that is on quotes the order, with the customer’s price beside the carrier’s', function () {
    $account = fleetopsCarrierAccount(['modules' => ['fleet-ops' => ['markup_percent' => 20, 'markup_min' => 300]]]);
    fleetopsCarrierAccount(['name' => 'Off for Fleet-Ops', 'modules' => ['fleet-ops' => ['is_on' => false]]]);
    $offers = CarrierDispatch::quotes(fleetopsCarrierOrder());

    expect($offers)->toHaveCount(1)->and($offers[0]['account'])->toBe($account->public_id)->and($offers[0]['carrier_name'])->toBe('Fake Courier')->and($offers[0]['cannot'])->toBeNull()
        ->and($offers[0]['rates'][0]['amount'])->toBe(1980)->and($offers[0]['rates'][0]['customer_price'])->toBe(2376)->and($offers[0]['rates'][0]['margin'])->toBe(396)
        ->and($offers[0]['rates'][0]['signature'])->toBeString();
    // the least to add wins over a small percentage
    expect(CarrierDispatch::customerPrice($account, 1000))->toBe(1300)->and(CarrierDispatch::customerPrice(fleetopsCarrierAccount(['name' => 'Plain']), 1000))->toBe(1000);
});

test('an account that cannot take the order is listed with the reason', function () {
    $account = fleetopsCarrierAccount();
    $reason  = fn ($order = null) => CarrierDispatch::quotes($order ?? fleetopsCarrierOrder())[0]['cannot'];

    FleetOpsFakeCourier::$rates = [];
    expect($reason())->toBe('Fake Courier has no service for this order.');
    FleetOpsFakeCourier::$rates = CarrierException::refused('480 kg is over its 400 kg van.');
    expect($reason())->toBe('480 kg is over its 400 kg van.');
    FleetOpsFakeCourier::$rates = new LogicException('boom');
    expect($reason())->toBe('Fake Courier did not answer. Try again in a moment.');

    FleetOpsFakeCourier::reset();
    FleetOpsFakeCourier::$capabilities = [Capability::RATES, Capability::BOOK];
    expect($reason(fleetopsCarrierOrder([], 3)))->toBe('Fake Courier takes one drop-off; this order has 3.');
    FleetOpsFakeCourier::$capabilities = [Capability::BOOK];
    expect($reason())->toBe('Fake Courier gives no price before booking.');

    FleetOpsFakeCourier::reset();
    FleetOpsFakeCourier::$countries = ['MY'];
    expect($reason())->toBe('Fake Courier does not collect in SG.');
    FleetOpsFakeCourier::reset();
    $unplaced = fleetopsCarrierOrder();
    $unplaced->payload->setRelation('dropoff', fleetopsCarrierPlace('Street', null, null));
    expect($reason($unplaced))->toBe('Fake Courier needs every stop placed on the map.');

    // keys the carrier refuses mark the account, and it says so from then on
    FleetOpsFakeCourier::$rates = CarrierException::credentials('The key was revoked.');
    expect($reason())->toBe('The key was revoked.')->and($account->refresh()->status)->toBe('failed');
    FleetOpsFakeCourier::reset();
    expect($reason())->toContain('refused this account’s keys')->and(FleetOpsFakeCourier::$calls)->toBe([]);
});

test('booking sends the order out, keeps the carrier’s answer and prices it for the customer', function () {
    $account = fleetopsCarrierAccount(['modules' => ['fleet-ops' => ['markup_percent' => 20, 'markup_min' => 300]]]);
    $order   = fleetopsCarrierOrder();
    $offer   = CarrierDispatch::quotes($order)[0]['rates'][0];
    $booking = CarrierDispatch::book($order, $account->public_id, $offer);

    expect($booking->reference)->toBe('LM-88213046')->and($booking->status)->toBe('pending')->and($booking->isOpen())->toBeTrue()->and($booking->request_reference)->toBe('FO-order_20431-1')
        ->and($booking->cost)->toBe(1980)->and($booking->customer_price)->toBe(2376)->and($booking->margin())->toBe(396)->and($booking->booked_by)->toBe('person')->and($booking->booked_by_uuid)->toBe('user-1')
        ->and($booking->tracking_url)->toBe('https://track.test/LM-88213046')->and(data_get($booking->meta, 'carrier.quotation'))->toBe('q-1')
        ->and($order->fresh()->status)->toBe('dispatched')->and((bool) $order->dispatched)->toBeTrue()
        ->and(array_map(fn ($e) => $e->getMessage(), $GLOBALS['fleetopsCarrierReported'] ?? []))->toBe([])->and(FleetOpsCarrierOrder::$log)->toBe(['carrier_booked: Sent to Fake Courier (Car · LM-88213046)', 'priced: 2376 SGD'])
        ->and(FleetOpsFakeCourier::$asked->service)->toBe('car')
        ->and(CarrierDispatch::open($order)->uuid)->toBe($booking->uuid)->and($booking->order->uuid)->toBe('order-1')->and($booking->account->uuid)->toBe($account->uuid);

    $lines = Illuminate\Support\Facades\DB::table('service_quote_items')->orderBy('id')->get()->map(fn ($line) => "{$line->code} {$line->amount}")->all();
    expect($lines)->toBe(['CARRIER 1980', 'MARKUP 396']);

    // it is with a carrier now: nobody else is asked, and it cannot be booked again
    expect(CarrierDispatch::quotes($order)[0]['cannot'])->toBe('The order is with Fake Courier already.')
        ->and(fn () => CarrierDispatch::book($order, $account->public_id, $offer))->toThrow(RuntimeException::class, 'with Fake Courier already');
    // what the browser gets leaves out what the driver kept
    $shown = CarrierDispatch::present($booking);
    expect($shown['reference'])->toBe('LM-88213046')->and($shown['can_cancel'])->toBeTrue()->and($shown['logo'])->toBe('https://logo.test/fake.svg')->and($shown['account_name'])->toBe('Fake Courier')->and($shown)->not->toHaveKey('meta');
});

test('an order that was priced already keeps its price, and a rule books without a person', function () {
    $account = fleetopsCarrierAccount();
    $order   = fleetopsCarrierOrder(['purchase_rate_uuid' => 'rate-0']);
    FleetOpsFakeCourier::$books = new Booking('LM-1', 'TRK-1', null, [], 2100, 'SGD', 'van', Carbon::parse('2026-12-21T16:00:00+08:00'), 'weird', ['name' => 'Kumar S.']);
    $booking = CarrierDispatch::book($order, $account->uuid, CarrierDispatch::quotes($order)[0]['rates'][0], CarrierBooking::BY_RULE);

    expect($booking->booked_by)->toBe('rule')->and($booking->booked_by_uuid)->toBeNull()->and($booking->cost)->toBe(2100)->and($booking->service)->toBe('van')->and($booking->status)->toBe('pending')
        ->and($booking->driver['name'])->toBe('Kumar S.')->and($booking->arrives_at->eq(Carbon::parse('2026-12-21T16:00:00+08:00')))->toBeTrue()
        ->and(FleetOpsCarrierOrder::$log)->toBe(['carrier_booked: Sent to Fake Courier (Car · LM-1)']);
});

test('an order cannot go to a carrier when it is over, the account is off, or the price is not the carrier’s', function () {
    $account = fleetopsCarrierAccount();
    $order   = fleetopsCarrierOrder();
    $offer   = CarrierDispatch::quotes($order)[0]['rates'][0];

    expect(fn () => CarrierDispatch::book($order, $account->public_id, ['service' => 'car']))->toThrow(RuntimeException::class, 'Pick one of the carrier’s prices first.')
        ->and(fn () => CarrierDispatch::book($order, $account->public_id, ['amount' => 100] + $offer))->toThrow(RuntimeException::class, 'not one the carrier gave')
        ->and(fn () => CarrierDispatch::book(fleetopsCarrierOrder(['uuid' => 'order-2', 'public_id' => 'order_2', 'status' => 'completed']), $account->public_id, $offer))->toThrow(RuntimeException::class, 'The order is completed.');
    $off = fleetopsCarrierAccount(['name' => 'Off', 'modules' => ['fleet-ops' => ['is_on' => false]]]);
    expect(fn () => CarrierDispatch::book($order, $off->public_id, $offer))->toThrow(RuntimeException::class, 'Off is not switched on for Fleet-Ops.');

    Illuminate\Support\Facades\Schema::drop('carrier_bookings');
    CarrierDispatch::flush();
    expect(fn () => CarrierDispatch::book($order, $account->public_id, $offer))->toThrow(RuntimeException::class, 'carrier tables are not there yet')
        ->and(CarrierDispatch::open($order))->toBeNull()->and(CarrierDispatch::ofOrder($order))->toHaveCount(0)->and(CarrierDispatch::heard('fakecourier', 'company-1', new Tracking('delivered', reference: 'LM-1')))->toBeFalse()
        ->and(CarrierDispatch::reference($order))->toBe('FO-order_20431-1')->and(CarrierDispatch::bookings()['is_ready'])->toBeFalse()->and(CarrierDispatch::shape($account)['open'])->toBe(0);
});

test('a carrier that says no leaves nothing behind; one that does not answer is looked up, never asked twice', function () {
    $account = fleetopsCarrierAccount();
    $order   = fleetopsCarrierOrder();
    $offer   = CarrierDispatch::quotes($order)[0]['rates'][0];

    FleetOpsFakeCourier::$books = CarrierException::refused('The price changed to SGD 23.40.');
    expect(fn () => CarrierDispatch::book($order, $account->public_id, $offer))->toThrow(RuntimeException::class, 'The price changed to SGD 23.40.')
        ->and(CarrierBooking::withTrashed()->count())->toBe(0);
    FleetOpsFakeCourier::$books = CarrierException::credentials('The key was revoked.');
    expect(fn () => CarrierDispatch::book($order, $account->public_id, $offer))->toThrow(RuntimeException::class, 'The key was revoked.')->and($account->refresh()->status)->toBe('failed');
    $account->forceFill(['status' => 'connected'])->save();

    FleetOpsFakeCourier::$books = CarrierException::unavailable();
    $booking                    = CarrierDispatch::book($order, $account->public_id, $offer);
    expect($booking->status)->toBe('unanswered')->and($booking->isUnanswered())->toBeTrue()->and($booking->reference)->toBeNull()->and($booking->status_note)->toContain('did not answer')
        ->and($order->fresh()->status)->toBe('created');
    // it cannot be cancelled while nobody knows whether it exists
    expect(fn () => CarrierDispatch::cancel($booking))->toThrow(RuntimeException::class, 'has not said whether it took the booking');

    // the carrier has it after all: it is taken up under the reference it was sent with
    FleetOpsFakeCourier::$finds = new Booking('LM-77');
    $booking                    = CarrierDispatch::refresh($booking);
    expect($booking->reference)->toBe('LM-77')->and($booking->status)->toBe('pending')->and($order->fresh()->status)->toBe('dispatched')
        ->and(FleetOpsFakeCourier::$calls)->toContain('find:FO-order_20431-1');
});

test('a booking nobody ever answered is given up, and the order is nobody’s again', function () {
    $account                    = fleetopsCarrierAccount();
    $order                      = fleetopsCarrierOrder();
    FleetOpsFakeCourier::$books = new LogicException('timeout');
    $booking                    = CarrierDispatch::book($order, $account->public_id, CarrierDispatch::quotes($order)[0]['rates'][0]);
    expect($booking->status)->toBe('unanswered')->and($booking->status_note)->toBe('Fake Courier did not answer.');

    expect(CarrierDispatch::refresh($booking)->status)->toBe('unanswered');
    Carbon::setTestNow(now()->addMinutes(11));
    $booking = CarrierDispatch::refresh($booking);
    expect($booking->status)->toBe('cancelled')->and($booking->isOpen())->toBeFalse()->and($booking->status_note)->toContain('never took the booking')
        ->and(FleetOpsCarrierOrder::$log)->toContain('carrier_released: Fake Courier no longer has this order (Fake Courier never took the booking. Nothing was charged.)');
    // cancelling one that is given up asks nobody
    FleetOpsFakeCourier::$calls = [];
    expect(CarrierDispatch::cancel($booking)->status)->toBe('cancelled')->and(CarrierDispatch::refresh($booking)->status)->toBe('cancelled')->and(FleetOpsFakeCourier::$calls)->toBe([]);

    // an unanswered booking that turns out to be given up while cancelling is simply over
    Carbon::setTestNow(Carbon::parse('2026-12-21T15:00:00+08:00'));
    $again = CarrierDispatch::book($order, $account->public_id, CarrierDispatch::quotes($order)[0]['rates'][0]);
    expect($again->request_reference)->toBe('FO-order_20431-2');
    Carbon::setTestNow(now()->addMinutes(11));
    expect(CarrierDispatch::cancel($again)->status)->toBe('cancelled');
});

test('what the carrier says goes onto the booking and the order, once and in order', function () {
    $account = fleetopsCarrierAccount();
    $order   = fleetopsCarrierOrder();
    $booking = CarrierDispatch::book($order, $account->public_id, CarrierDispatch::quotes($order)[0]['rates'][0]);
    FleetOpsCarrierOrder::$log = [];
    $accepted = new TrackingEvent(TrackingStatus::IN_TRANSIT, 'Kumar S. accepted', Carbon::parse('2026-12-21T14:12:00+08:00'), id: 'e1');
    $collected = new TrackingEvent(TrackingStatus::IN_TRANSIT, 'Collected', Carbon::parse('2026-12-21T14:19:00+08:00'), location: 'Loyang Depot');

    expect(CarrierDispatch::heard('fakecourier', 'company-2', new Tracking('in_transit', reference: 'LM-88213046')))->toBeFalse()
        ->and(CarrierDispatch::heard('fakecourier', 'company-1', new Tracking('in_transit')))->toBeFalse()
        ->and(CarrierDispatch::heard('fakecourier', 'company-1', new Tracking(
            TrackingStatus::IN_TRANSIT, [$collected, $accepted, 'not an event'], Carbon::parse('2026-12-21T15:06:00+08:00'), ['name' => 'Kumar S.', 'plate' => 'SLK 4821 T', 'phone' => null], null, 'https://track.test/new', 'LM-88213046', 'TRK-9', 2340, 'SGD',
            position: ['lat' => 1.31, 'lng' => 103.84, 'heading' => 90.0, 'at' => Carbon::parse('2026-12-21T14:19:30+08:00')],
        )))->toBeTrue();
    $booking->refresh();
    expect($booking->status)->toBe('in_transit')->and(array_column($booking->events, 'description'))->toBe(['Kumar S. accepted', 'Collected'])->and($booking->driver)->toBe(['name' => 'Kumar S.', 'plate' => 'SLK 4821 T'])
        ->and($booking->cost)->toBe(2340)->and($booking->tracking_number)->toBe('TRK-9')->and($booking->tracking_url)->toBe('https://track.test/new')->and($booking->position['lat'])->toBe(1.31)->and($booking->position['at'])->toBe('2026-12-21T14:19:30+08:00')
        ->and($booking->arrives_at->eq(Carbon::parse('2026-12-21T15:06:00+08:00')))->toBeTrue()
        ->and($order->fresh()->status)->toBe('started')
        ->and(FleetOpsCarrierOrder::$log)->toBe(['carrier_in_transit: Fake Courier: Kumar S. accepted', 'carrier_in_transit: Fake Courier: Collected (Loyang Depot)', 'carrier_price: Fake Courier changed its price (SGD 23.40)']);

    Carbon::setTestNow(Carbon::parse('2026-12-21T14:30:00+08:00'));
    // the same events again add nothing; an older status does not undo a newer one; a position without a time is now
    FleetOpsCarrierOrder::$log = [];
    CarrierDispatch::apply($booking, new Tracking(TrackingStatus::PENDING, [$accepted], position: ['lat' => 1.3, 'lng' => 103.8]));
    expect($booking->refresh()->status)->toBe('in_transit')->and($booking->events)->toHaveCount(2)->and(FleetOpsCarrierOrder::$log)->toBe([])->and($booking->position['at'])->toBe(now()->toIso8601String());
    CarrierDispatch::apply($booking, new Tracking(TrackingStatus::OUT_FOR_DELIVERY));
    expect($booking->refresh()->status)->toBe('out_for_delivery')->and($order->fresh()->status)->toBe('started');

    // delivered: the proof is kept, the order completes, and the booking is over
    CarrierDispatch::apply($booking, new Tracking(TrackingStatus::DELIVERED, proof: ['signed_by' => 'Ada']));
    expect($booking->refresh()->isOpen())->toBeFalse()->and($booking->closed_at)->not->toBeNull()->and(data_get($booking->meta, 'proof.signed_by'))->toBe('Ada')->and($order->fresh()->status)->toBe('completed')
        ->and(CarrierDispatch::present($booking)['proof'])->toBe(['signed_by' => 'Ada']);
    // nothing changes one that is over
    CarrierDispatch::apply($booking, new Tracking(TrackingStatus::EXCEPTION));
    expect($booking->refresh()->status)->toBe('delivered')->and(CarrierDispatch::open($order))->toBeNull();
});

test('a carrier that cancels gives the order back, and one that replaces the booking keeps it', function () {
    $account = fleetopsCarrierAccount();
    $order   = fleetopsCarrierOrder();
    $booking = CarrierDispatch::book($order, $account->public_id, CarrierDispatch::quotes($order)[0]['rates'][0]);
    CarrierDispatch::apply($booking, new Tracking(TrackingStatus::IN_TRANSIT));
    FleetOpsCarrierOrder::$log = [];

    CarrierDispatch::apply($booking, new Tracking(TrackingStatus::CANCELLED, [new TrackingEvent(TrackingStatus::CANCELLED, 'Driver unavailable', now())]));
    expect($booking->refresh()->isOpen())->toBeFalse()->and($order->fresh()->status)->toBe('created')->and((bool) $order->fresh()->dispatched)->toBeFalse()
        ->and(FleetOpsCarrierOrder::$log)->toBe(['carrier_cancelled: Fake Courier: Driver unavailable', 'carrier_released: Fake Courier no longer has this order (It needs a driver or another carrier.)']);

    // a moment later the carrier says the cancel was the first half of a replacement
    CarrierDispatch::apply($booking, new Tracking(TrackingStatus::PENDING, newReference: 'LM-88213077'));
    expect($booking->refresh()->reference)->toBe('LM-88213077')->and($booking->isOpen())->toBeTrue()->and($booking->status)->toBe('pending')
        ->and(FleetOpsCarrierOrder::$log)->toContain('carrier_replaced: Fake Courier moved the booking to a new reference (LM-88213077)');
    // the same reference again is not a replacement
    CarrierDispatch::apply($booking, new Tracking(TrackingStatus::RETURNED, newReference: 'LM-88213077'));
    expect($booking->refresh()->status)->toBe('returned')->and($booking->isOpen())->toBeFalse();

    // an order that finished meanwhile is left as it is
    $order->forceFill(['status' => 'completed'])->saveQuietly();
    $other = CarrierBooking::create(['company_uuid' => 'company-1', 'order_uuid' => 'order-1', 'carrier_account_uuid' => $account->uuid, 'carrier' => 'fakecourier', 'carrier_name' => 'Fake Courier', 'request_reference' => 'x', 'reference' => 'LM-5', 'status' => 'pending']);
    CarrierDispatch::apply($other, new Tracking(TrackingStatus::CANCELLED));
    expect($order->fresh()->status)->toBe('completed');
    // and a booking whose order is gone still takes its updates
    $orphan = CarrierBooking::create(['company_uuid' => 'company-1', 'order_uuid' => 'gone', 'carrier_account_uuid' => $account->uuid, 'carrier' => 'fakecourier', 'carrier_name' => 'Fake Courier', 'request_reference' => 'y', 'reference' => 'LM-6', 'status' => 'pending']);
    CarrierDispatch::apply($orphan, new Tracking(TrackingStatus::DELIVERED, [new TrackingEvent(TrackingStatus::DELIVERED, 'Delivered', now())]));
    expect($orphan->refresh()->status)->toBe('delivered');
});

test('cancelling calls the booking off at the carrier, and keeps the carrier’s words when it will not', function () {
    $account = fleetopsCarrierAccount();
    $order   = fleetopsCarrierOrder();
    $book    = fn () => CarrierDispatch::book($order, $account->public_id, CarrierDispatch::quotes($order)[0]['rates'][0]);

    $booking                      = $book();
    FleetOpsFakeCourier::$cancels = CarrierException::refused('The driver has collected. It cannot be cancelled.');
    expect(fn () => CarrierDispatch::cancel($booking))->toThrow(RuntimeException::class, 'The driver has collected.')->and($booking->refresh()->isOpen())->toBeTrue();
    FleetOpsFakeCourier::$cancels = null;
    $booking                      = CarrierDispatch::cancel($booking, 'Customer changed their mind');
    expect($booking->status)->toBe('cancelled')->and($booking->status_note)->toBe('Customer changed their mind')->and($order->fresh()->status)->toBe('created')
        ->and(FleetOpsFakeCourier::$calls)->toContain('cancel:LM-88213046');

    // a carrier that takes no cancellations, and an account that was removed
    FleetOpsFakeCourier::$capabilities = [Capability::RATES, Capability::BOOK];
    $booking                           = $book();
    expect(fn () => CarrierDispatch::cancel($booking))->toThrow(RuntimeException::class, 'does not take cancellations here')->and(CarrierDispatch::present($booking)['can_cancel'])->toBeFalse();
    FleetOpsFakeCourier::reset();
    $account->delete();
    expect(fn () => CarrierDispatch::cancel($booking->refresh()))->toThrow(RuntimeException::class, 'was removed')->and(CarrierDispatch::refresh($booking)->status)->toBe('pending');
    $account->restore();

    // the order itself is cancelled: the booking goes with it, and the order is not handed back
    FleetOpsCarrierOrder::$log = [];
    CarrierDispatch::orderEnded($order);
    expect($booking->refresh()->status)->toBe('cancelled')->and($booking->status_note)->toBe('The order was cancelled.')->and(FleetOpsCarrierOrder::$log)->toBe([]);
    CarrierDispatch::orderEnded($order);
    // a carrier that will not cancel does not keep the order from ending
    $booking                      = $book();
    FleetOpsFakeCourier::$cancels = CarrierException::refused('Too late.');
    CarrierDispatch::orderEnded($order);
    expect($booking->refresh()->isOpen())->toBeTrue()->and($booking->status_note)->toBe('Not cancelled with the carrier: Too late.');
});

test('asking the carrier takes its answer, and its refusals are kept', function () {
    $account = fleetopsCarrierAccount();
    $order   = fleetopsCarrierOrder();
    $booking = CarrierDispatch::book($order, $account->public_id, CarrierDispatch::quotes($order)[0]['rates'][0]);

    expect(CarrierDispatch::refresh($booking)->status)->toBe('in_transit')->and($booking->checked_at)->not->toBeNull()->and(FleetOpsFakeCourier::$calls)->toContain('track:LM-88213046');
    FleetOpsFakeCourier::$tracks = CarrierException::credentials('The key was revoked.');
    expect(CarrierDispatch::refresh($booking)->status_note)->toBe('The key was revoked.')->and($account->refresh()->status)->toBe('failed');
    FleetOpsFakeCourier::$tracks = new LogicException('boom');
    expect(CarrierDispatch::refresh($booking)->status)->toBe('in_transit');
    // a carrier that cannot be asked is not asked
    FleetOpsFakeCourier::$capabilities = [Capability::RATES, Capability::BOOK];
    FleetOpsFakeCourier::$calls        = [];
    CarrierDispatch::refresh($booking);
    expect(FleetOpsFakeCourier::$calls)->toBe([]);
});

test('the command asks about the open bookings that were not heard of lately', function () {
    $account = fleetopsCarrierAccount();
    $order   = fleetopsCarrierOrder();
    CarrierDispatch::book($order, $account->public_id, CarrierDispatch::quotes($order)[0]['rates'][0]);
    CarrierBooking::query()->update(['checked_at' => null]);
    $command = new class extends FollowCarrierBookings {
        public array $lines = [];

        public function option($key = null)
        {
            return ['stale' => 2, 'limit' => 10][$key];
        }

        public function info($string, $verbosity = null)
        {
            $this->lines[] = $string;
        }
    };
    expect($command->handle())->toBe(0)->and($command->lines)->toBe(['Asked about 1 carrier bookings.'])->and(FleetOpsFakeCourier::$calls)->toContain('track:LM-88213046');
    // asked a moment ago: left alone
    $command->lines = [];
    $command->handle();
    expect($command->lines)->toBe(['Asked about 0 carrier bookings.']);

    Illuminate\Support\Facades\Schema::drop('carrier_bookings');
    CarrierDispatch::flush();
    $command->lines = [];
    expect($command->handle())->toBe(0)->and($command->lines)->toBe([]);
});

test('the bookings list adds up what was spent, charged and kept', function () {
    $account = fleetopsCarrierAccount(['modules' => ['fleet-ops' => ['markup_percent' => 50]]]);
    $order   = fleetopsCarrierOrder();
    $one     = CarrierDispatch::book($order, $account->public_id, CarrierDispatch::quotes($order)[0]['rates'][0]);
    CarrierDispatch::apply($one, new Tracking(TrackingStatus::DELIVERED));
    FleetOpsFakeCourier::$books = new Booking('LM-2');
    $two                        = CarrierDispatch::book($order->forceFill(['status' => 'created']), $account->public_id, CarrierDispatch::quotes($order)[0]['rates'][0]);
    CarrierDispatch::apply($two, new Tracking(TrackingStatus::CANCELLED));
    FleetOpsFakeCourier::$books = new Booking('LM-3');
    $three                      = CarrierDispatch::book($order, $account->public_id, CarrierDispatch::quotes($order)[0]['rates'][0]);
    CarrierDispatch::cancel($three);
    FleetOpsFakeCourier::$books = new Booking('LM-4');
    CarrierDispatch::book($order, $account->public_id, CarrierDispatch::quotes($order)[0]['rates'][0]);
    // another organization's, and an old one
    CarrierBooking::create(['company_uuid' => 'company-2', 'order_uuid' => 'x', 'carrier' => 'fakecourier', 'request_reference' => 'other', 'reference' => 'LM-X', 'status' => 'pending', 'cost' => 9999]);
    $old = CarrierBooking::create(['company_uuid' => 'company-1', 'order_uuid' => 'order-1', 'carrier' => 'fakecourier', 'carrier_name' => 'Fake Courier', 'request_reference' => 'old', 'reference' => 'LM-OLD', 'status' => 'delivered', 'cost' => 1000, 'customer_price' => 1500, 'closed_at' => now()->subDays(3)->addHour(), 'meta' => ['promised_at' => now()->subDays(3)->toIso8601String()]]);
    CarrierBooking::where('uuid', $old->uuid)->update(['created_at' => now()->subDays(3)]);

    $today = CarrierDispatch::bookings();
    expect($today['bookings'])->toHaveCount(4)->and($today['bookings'][0]['reference'])->toBe('LM-4')->and($today['bookings'][0]['order'])->toBe('order_20431')
        ->and($today['summary'])->toMatchArray(['out_now' => 1, 'finding' => 1, 'spent' => 3960, 'charged' => 5940, 'margin' => 1980, 'currency' => 'SGD', 'cancelled' => 1, 'on_time' => 50])
        ->and($today['summary']['by_carrier'])->toBe([['carrier' => 'fakecourier', 'carrier_name' => 'Fake Courier', 'delivered' => 2, 'on_time' => 50]]);

    expect(CarrierDispatch::bookings(['days' => 7])['bookings'])->toHaveCount(5)
        ->and(CarrierDispatch::bookings(['status' => 'open'])['bookings'])->toHaveCount(1)
        ->and(CarrierDispatch::bookings(['status' => 'cancelled'])['bookings'])->toHaveCount(2)
        ->and(CarrierDispatch::bookings(['carrier' => 'nobody'])['bookings'])->toHaveCount(0)
        ->and(CarrierDispatch::bookings(['query' => 'lm-2'])['bookings'])->toHaveCount(1)
        ->and(CarrierDispatch::bookings(['query' => 'ORDER_20431', 'limit' => 2])['bookings'])->toHaveCount(2)
        ->and(CarrierDispatch::ofOrder($order))->toHaveCount(5);
    // nothing delivered on a promise: no figure rather than a wrong one
    expect(CarrierDispatch::summary(collect(), collect()))->toMatchArray(['out_now' => 0, 'spent' => 0, 'on_time' => null, 'currency' => null, 'by_carrier' => []]);
});

test('the Carriers page lists the accounts with what Fleet-Ops keeps about each', function () {
    $account = fleetopsCarrierAccount(['modules' => ['fleet-ops' => ['markup_percent' => 20, 'markup_min' => 300]]]);
    $gone    = fleetopsCarrierAccount(['carrier' => 'uninstalled', 'name' => 'Gone']);
    $order   = fleetopsCarrierOrder();
    CarrierDispatch::book($order, $account->public_id, CarrierDispatch::quotes($order)[0]['rates'][0]);

    $page = CarrierDispatch::page();
    $mine = collect($page['accounts'])->firstWhere('id', $account->public_id);
    expect($page['is_ready'])->toBeTrue()->and($page['carriers'][0]['key'])->toBe('fakecourier')->and($page['accounts'])->toHaveCount(2)
        ->and($mine['fleetops'])->toBe(['is_on' => true, 'markup_percent' => 20.0, 'markup_min' => 300])->and($mine['is_usable'])->toBeTrue()->and($mine['open'])->toBe(1)->and($mine['capabilities'])->toContain('book')
        ->and(collect($page['accounts'])->firstWhere('id', $gone->public_id))->toMatchArray(['is_usable' => false, 'is_missing' => true, 'capabilities' => []]);
});
