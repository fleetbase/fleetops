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
 * What the carrier tests share. Orders sent to carriers. Fleet-Ops has no carrier of its own, so these
 * tests bring one that exists only here: a courier that answers from what
 * the test tells it and calls nobody.
 */
class FleetOpsFakeCourier extends BaseCarrier
{
    public static array $capabilities = [];
    public static array $countries    = [];
    public static string $kind        = CarrierProfile::COURIER;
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
        self::$kind         = CarrierProfile::COURIER;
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
        return new CarrierProfile('fakecourier', 'Fake Courier', self::$kind, self::$capabilities, countries: self::$countries, logo: 'https://logo.test/fake.svg');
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
    /** Makes the order's own side effects fail, as a broken configuration would. */
    public static bool $broken = false;
    protected $table           = 'orders';

    public function getMorphClass()
    {
        return Order::class;
    }

    public function insertActivity($activity, $location = [], $proof = null): string
    {
        if (self::$broken) {
            throw new LogicException('no activity');
        }
        self::$log[] = $activity->get('code') . ': ' . $activity->get('status') . ($activity->get('details') ? ' (' . $activity->get('details') . ')' : '');

        return 'activity';
    }

    public function getLastLocation()
    {
        return null;
    }

    public function complete($proof = null): self
    {
        if (self::$broken) {
            throw new LogicException('no completion');
        }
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
    // account keys are encrypted with the application's key, which the bare harness does not come with
    app()->instance('encrypter', new Illuminate\Encryption\Encrypter(str_repeat('k', 32), 'AES-256-CBC'));
    Illuminate\Support\Facades\Facade::clearResolvedInstance('encrypter');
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
        'companies'           => ['uuid', 'public_id', 'name', 'currency', 'country', 'timezone'],
        'carrier_rules'       => ['uuid', 'public_id', 'company_uuid', 'name', 'is_enabled', 'sort', 'wait_minutes', 'conditions', 'accounts', 'pick', 'approval_limit', 'daily_budget', 'currency'],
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
    Fleetbase\FleetOps\Support\CarrierOverflow::flush();
    FleetOpsFakeCourier::reset();
    FleetOpsCarrierOrder::$log = [];
    FleetOpsCarrierOrder::$broken = false;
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

/** One order in the database with a pickup and a drop-off, for code that finds the order itself. */
function fleetopsCarrierSeededOrder(): void
{
    $db = Illuminate\Support\Facades\DB::connection();
    foreach (['payloads' => ['uuid', 'public_id', 'company_uuid', 'pickup_uuid', 'dropoff_uuid', 'current_waypoint_uuid', 'meta', 'type'], 'places' => ['uuid', 'public_id', 'company_uuid', 'name', 'street1', 'street2', 'city', 'province', 'postal_code', 'country', 'phone', 'location', 'meta'], 'waypoints' => ['uuid', 'public_id', 'company_uuid', 'payload_uuid', 'place_uuid', 'tracking_number_uuid', 'order', 'type'], 'entities' => ['uuid', 'public_id', 'company_uuid', 'payload_uuid', 'name', 'weight', 'weight_unit']] as $table => $columns) {
        $db->getSchemaBuilder()->create($table, function ($blueprint) use ($columns) {
            $blueprint->increments('id');
            foreach ($columns as $column) {
                $blueprint->string($column)->nullable();
            }
            $blueprint->timestamps();
            $blueprint->timestamp('deleted_at')->nullable();
        });
    }
    $db->table('places')->insert([['uuid' => 'place-a', 'company_uuid' => 'company-1', 'public_id' => 'place_a', 'name' => 'Depot', 'street1' => '1 Depot Road', 'country' => 'SG'], ['uuid' => 'place-b', 'company_uuid' => 'company-1', 'public_id' => 'place_b', 'name' => 'Customer', 'street1' => '12 Duxton Road', 'country' => 'SG']]);
    $db->table('payloads')->insert(['uuid' => 'payload-1', 'company_uuid' => 'company-1', 'pickup_uuid' => 'place-a', 'dropoff_uuid' => 'place-b']);
    $db->table('orders')->insert([
        ['uuid' => 'order-1', 'public_id' => 'order_20431', 'company_uuid' => 'company-1', 'payload_uuid' => 'payload-1', 'status' => 'created'],
        ['uuid' => 'order-2', 'public_id' => 'order_other', 'company_uuid' => 'company-2', 'payload_uuid' => 'payload-1', 'status' => 'created'],
    ]);
    // a courier that needs no point on the map, so that places without the spatial column will do
    FleetOpsFakeCourier::$kind = Fleetbase\Carriers\CarrierProfile::PARCEL;
}

function fleetopsCarrierJson($response): array
{
    return [$response->getStatusCode(), $response->getData(true)];
}
