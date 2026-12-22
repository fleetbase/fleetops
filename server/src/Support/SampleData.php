<?php

namespace Fleetbase\FleetOps\Support;

use Fleetbase\FleetOps\Models\Contact;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Entity;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\Payload;
use Fleetbase\FleetOps\Models\Place;
use Fleetbase\FleetOps\Models\TrackingNumber;
use Fleetbase\FleetOps\Models\TrackingStatus;
use Fleetbase\FleetOps\Models\Vehicle;
use Fleetbase\FleetOps\Models\Waypoint;
use Fleetbase\LaravelMysqlSpatial\Types\Point;
use Fleetbase\Models\Company;
use Fleetbase\Models\User;
use Fleetbase\Support\ApiModelCache;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Sample data: a small fleet that looks live, so a new organization can see how
 * FleetOps works before it has drivers of its own.
 *
 * Three drivers, three vehicles, two customers and six orders around one depot,
 * every record marked `meta.sample = true`. Sample drivers have no password and no
 * phone, so they cannot sign in and nothing is ever texted or emailed to them.
 * Orders, customers and places are written without their model events, so no
 * order-config trigger, customer-portal invitation or geocoding runs. Billing
 * leaves sample drivers and vehicles out of the count.
 *
 * The drivers with work drive between the depot and their stop for as long as
 * the sample stays (`fleetops:move-sample-fleet`). It stays until someone in the
 * organization removes it.
 */
class SampleData
{
    /** Where the fleet goes when the console sends no centre and the organization has no places. */
    public const FALLBACK_CENTER = [1.2868, 103.8545];

    public const DRIVERS = [
        ['name' => 'Ali Khan', 'vehicle' => 'Sample van 1', 'plate' => 'SMP 101'],
        ['name' => 'Jo Tan', 'vehicle' => 'Sample van 2', 'plate' => 'SMP 102'],
        ['name' => 'Rui Barros', 'vehicle' => 'Sample van 3', 'plate' => 'SMP 103'],
    ];

    public const CUSTOMERS = ['Harbour Café', 'Kopi Corner'];

    /** Each stop as metres north and east of the depot. */
    public const STOPS = [
        ['name' => 'Harbour Café, Bayfront', 'north' => 1800, 'east' => 2400],
        ['name' => 'Kopi Corner, Riverside', 'north' => -2100, 'east' => 1500],
        ['name' => 'Harbour Café, Hillview', 'north' => 2600, 'east' => -1700],
        ['name' => 'Harbour Café, Marina', 'north' => -1200, 'east' => 3100],
        ['name' => 'Kopi Corner, Northpoint', 'north' => 3200, 'east' => 600],
        ['name' => 'Kopi Corner, Westgate', 'north' => -600, 'east' => -2900],
    ];

    /**
     * The six orders: their number, status, driver (index or null), customer and stop.
     * Drivers 0, 1 and 2 drive to the stops of orders SMP-0005, SMP-0002 and SMP-0003.
     */
    public const ORDERS = [
        ['code' => 'SMP-0001', 'status' => 'completed', 'driver' => 0, 'customer' => 0, 'stop' => 0],
        ['code' => 'SMP-0002', 'status' => 'started', 'driver' => 1, 'customer' => 1, 'stop' => 1],
        ['code' => 'SMP-0003', 'status' => 'started', 'driver' => 2, 'customer' => 0, 'stop' => 2],
        ['code' => 'SMP-0004', 'status' => 'dispatched', 'driver' => 1, 'customer' => 0, 'stop' => 3],
        ['code' => 'SMP-0005', 'status' => 'dispatched', 'driver' => 0, 'customer' => 1, 'stop' => 4],
        ['code' => 'SMP-0006', 'status' => 'created', 'driver' => null, 'customer' => 1, 'stop' => 5],
    ];

    /** The stop each driver drives to and from, by driver index. */
    public const ROUTES = [0 => 4, 1 => 1, 2 => 2];

    public function __construct(protected Company $company)
    {
    }

    public static function forCompany(Company $company): static
    {
        return new static($company);
    }

    /**
     * Records of a model that are sample data.
     */
    public static function scope(Builder $query): Builder
    {
        return $query->where($query->getModel()->getTable() . '.meta->sample', true);
    }

    /**
     * Records of a model that are not sample data, including those with no meta at all.
     */
    public static function exclude(Builder $query): Builder
    {
        $column = $query->getModel()->getTable() . '.meta->sample';

        // Not `= false`: MySQL compares a JSON true with false as equal. Negating the
        // test scope() uses behaves the same on MySQL and SQLite.
        return $query->where(fn ($where) => $where->whereNull($column)->orWhereNot(fn ($not) => $not->where($column, true)));
    }

    public function exists(): bool
    {
        return static::scope(Driver::where('company_uuid', $this->company->uuid))->exists()
            || static::scope(Order::where('company_uuid', $this->company->uuid))->exists();
    }

    /**
     * What the sample holds now, for the console.
     */
    public function status(): array
    {
        $count = fn (string $model) => static::scope($model::where('company_uuid', $this->company->uuid))->count();

        $counts = [
            'drivers'   => $count(Driver::class),
            'vehicles'  => $count(Vehicle::class),
            'orders'    => $count(Order::class),
            'customers' => $count(Contact::class),
        ];

        return [
            'added'  => array_sum($counts) > 0,
            'counts' => $counts,
        ];
    }

    /**
     * Where the depot goes: the centre the console sent, the organization's newest
     * place, or the fallback.
     */
    public function center(?float $latitude = null, ?float $longitude = null): array
    {
        if (static::isCoordinate($latitude, $longitude)) {
            return [$latitude, $longitude];
        }

        $place = static::exclude(Place::where('company_uuid', $this->company->uuid))->whereNotNull('location')->latest()->first();
        if ($place && $place->location instanceof Point && static::isCoordinate($place->location->getLat(), $place->location->getLng())) {
            return [$place->location->getLat(), $place->location->getLng()];
        }

        return static::FALLBACK_CENTER;
    }

    /**
     * The point `$north` and `$east` metres from a centre.
     *
     * @return array{0: float, 1: float}
     */
    public static function offset(array $center, float $north, float $east): array
    {
        [$latitude, $longitude] = $center;
        $metresPerDegree        = 111320;

        return [
            round($latitude + $north / $metresPerDegree, 7),
            round($longitude + $east / ($metresPerDegree * max(cos(deg2rad($latitude)), 0.01)), 7),
        ];
    }

    /**
     * Adds the sample, unless it is already there.
     *
     * @return array the status after adding
     */
    public function add(?float $latitude = null, ?float $longitude = null): array
    {
        if ($this->exists()) {
            return $this->status();
        }

        $center = $this->center($latitude, $longitude);

        // TrackingNumber::insertGetUuid() and the live caches read the company from the session.
        $previousCompany = session('company');
        session(['company' => $this->company->uuid]);

        try {
            DB::transaction(fn () => $this->create($center));
        } finally {
            session(['company' => $previousCompany]);
        }

        // After the commit: a list read while the transaction ran would otherwise stay cached without the sample.
        static::refreshLiveMap($this->company->uuid);

        // Routes come from the road network, outside the transaction: a slow or
        // failed lookup only leaves the driver to drive in straight lines.
        foreach ($this->movingDrivers() as $driver) {
            SampleFleetMovement::plan($driver);
        }

        return $this->status();
    }

    /**
     * Removes every sample record. What the organization made itself stays.
     *
     * @return array the status after removing
     */
    public function remove(): array
    {
        $companyUuid = $this->company->uuid;

        DB::transaction(function () use ($companyUuid) {
            $orders      = static::scope(Order::withoutGlobalScopes()->where('company_uuid', $companyUuid))->get(['uuid', 'payload_uuid', 'tracking_number_uuid']);
            $payloadUuid = $orders->pluck('payload_uuid')->filter()->values()->all();

            if ($payloadUuid) {
                DB::table('waypoints')->whereIn('payload_uuid', $payloadUuid)->delete();
                DB::table('entities')->whereIn('payload_uuid', $payloadUuid)->delete();
                Payload::withoutGlobalScopes()->whereIn('uuid', $payloadUuid)->forceDelete();
            }

            $trackingNumbers = $orders->pluck('tracking_number_uuid')->filter()->values()->all();
            if ($trackingNumbers) {
                DB::table('tracking_statuses')->whereIn('tracking_number_uuid', $trackingNumbers)->delete();
                TrackingNumber::withoutGlobalScopes()->whereIn('uuid', $trackingNumbers)->forceDelete();
            }

            Order::withoutGlobalScopes()->whereIn('uuid', $orders->pluck('uuid')->all())->forceDelete();

            $drivers = static::scope(Driver::withoutGlobalScopes()->where('company_uuid', $companyUuid))->get(['uuid', 'user_uuid']);
            DB::table('positions')->whereIn('subject_uuid', $drivers->pluck('uuid')->all())->delete();
            Driver::withoutGlobalScopes()->whereIn('uuid', $drivers->pluck('uuid')->all())->forceDelete();
            static::scope(User::withoutGlobalScopes()->whereIn('uuid', $drivers->pluck('user_uuid')->filter()->all()))->forceDelete();

            foreach ([Vehicle::class, Contact::class, Place::class] as $model) {
                static::scope($model::withoutGlobalScopes()->where('company_uuid', $companyUuid))->forceDelete();
            }
        });

        static::refreshLiveMap($companyUuid);

        return $this->status();
    }

    /**
     * The sample drivers that drive, in the order of DRIVERS.
     *
     * @return \Illuminate\Support\Collection<int, Driver>
     */
    public function movingDrivers()
    {
        return static::scope(Driver::where('company_uuid', $this->company->uuid))
            ->whereNotNull('meta->sample_stop')
            ->get();
    }

    protected function create(array $center): void
    {
        $companyUuid = $this->company->uuid;
        $meta        = ['sample' => true];

        $depot = $this->quietly(Place::class, [
            'company_uuid' => $companyUuid,
            'name'         => 'Sample depot',
            'street1'      => 'Sample depot',
            'location'     => new Point(...$center),
            'type'         => 'depot',
            'meta'         => $meta,
        ]);

        $stops = [];
        foreach (static::STOPS as $index => $stop) {
            $point         = static::offset($center, $stop['north'], $stop['east']);
            $stops[$index] = $this->quietly(Place::class, [
                'company_uuid' => $companyUuid,
                'name'         => $stop['name'],
                'street1'      => $stop['name'],
                'location'     => new Point(...$point),
                'meta'         => $meta,
            ]);
        }

        $customers = [];
        foreach (static::CUSTOMERS as $index => $name) {
            $customers[$index] = $this->quietly(Contact::class, [
                'company_uuid' => $companyUuid,
                'name'         => $name,
                'type'         => 'customer',
                'meta'         => $meta,
            ]);
        }

        $drivers = [];
        foreach (static::DRIVERS as $index => $definition) {
            $vehicle = new Vehicle();
            $vehicle->forceFill([
                'company_uuid' => $companyUuid,
                'name'         => $definition['vehicle'],
                'make'         => 'Toyota',
                'model'        => 'HiAce',
                'year'         => '2025',
                'type'         => 'van',
                'status'       => 'available',
                'online'       => true,
                'plate_number' => $definition['plate'],
                'location'     => new Point(...$center),
                'meta'         => $meta,
            ])->save();

            // No password and no phone: a sample driver cannot sign in, and nothing reaches it.
            $user = $this->quietly(User::class, [
                'company_uuid' => $companyUuid,
                'name'         => $definition['name'],
                'email'        => 'sample-' . Str::lower(Str::random(12)) . '@sample.fleetbase.invalid',
                'type'         => 'driver',
                'status'       => 'inactive',
                'meta'         => $meta,
            ]);

            $stop             = static::ROUTES[$index] ?? null;
            $drivers[$index]  = $driver = new Driver();
            $driver->forceFill([
                'company_uuid'   => $companyUuid,
                'user_uuid'      => $user->uuid,
                'vehicle_uuid'   => $vehicle->uuid,
                'location'       => new Point(...$center),
                'online'         => true,
                'status'         => 'active',
                'current_status' => 'available',
                'meta'           => array_filter([
                    'sample'      => true,
                    'sample_stop' => $stop === null ? null : $stops[$stop]->uuid,
                ], fn ($value) => $value !== null),
            ])->save();
        }

        $orderConfig = FleetOps::createTransportConfig($this->company);
        $minutesAgo  = count(static::ORDERS) * 12;

        foreach (static::ORDERS as $definition) {
            $minutesAgo -= 12;
            $driver   = $definition['driver'] === null ? null : $drivers[$definition['driver']];
            $at       = now()->subMinutes($minutesAgo + 10);
            $started  = in_array($definition['status'], ['started', 'completed'], true);
            $assigned = $driver !== null;

            $payload = $this->quietly(Payload::class, [
                'company_uuid' => $companyUuid,
                'pickup_uuid'  => $depot->uuid,
                'dropoff_uuid' => $stops[$definition['stop']]->uuid,
                'type'         => 'transport',
                'meta'         => $meta,
            ]);

            $order = $this->quietly(Order::class, [
                'company_uuid'          => $companyUuid,
                'internal_id'           => $definition['code'],
                'payload_uuid'          => $payload->uuid,
                'order_config_uuid'     => $orderConfig->uuid,
                'customer_uuid'         => $customers[$definition['customer']]->uuid,
                'customer_type'         => Contact::class,
                'driver_assigned_uuid'  => $driver?->uuid,
                'vehicle_assigned_uuid' => $driver?->vehicle_uuid,
                'driver_assigned_at'    => $assigned ? $at : null,
                'dispatched'            => $assigned,
                'dispatched_at'         => $assigned ? $at : null,
                'started'               => $started,
                'started_at'            => $started ? $at->copy()->addMinutes(4) : null,
                'type'                  => 'transport',
                'status'                => $definition['status'],
                'notes'                 => 'Sample order. It goes when the sample data is removed.',
                'meta'                  => $meta,
                'created_at'            => $at,
                'updated_at'            => $at,
            ]);

            $trackingNumber = TrackingNumber::insertGetUuid(['region' => $this->company->country ?: 'SG', 'owner_public_id' => $order->public_id], $order);
            // Creating the tracking number writes "created" into its owner's row directly,
            // so the sample's own status is written back the same way.
            Order::where('uuid', $order->uuid)->toBase()->update(array_filter([
                'tracking_number_uuid' => $trackingNumber ?: null,
                'status'               => $definition['status'],
            ]));

            // The rest of the order's history: the tracking number wrote its "created" step.
            if ($trackingNumber) {
                $this->history($companyUuid, $trackingNumber, $definition['status'], $at, $depot->location, $stops[$definition['stop']]->location);
            }
        }
    }

    /**
     * Saves a record without its model events, giving it the ids those events would have.
     */
    /** Each step an order of this status has been through, a few minutes apart. */
    public const HISTORY = [
        'created'    => ['CREATED'],
        'dispatched' => ['CREATED', 'DISPATCHED'],
        'started'    => ['CREATED', 'DISPATCHED', 'STARTED'],
        'completed'  => ['CREATED', 'DISPATCHED', 'STARTED', 'COMPLETED'],
    ];

    protected const HISTORY_TEXT = [
        'CREATED'    => ['Order Created', 'New order created.'],
        'DISPATCHED' => ['Order Dispatched', 'Order has been dispatched to the driver.'],
        'STARTED'    => ['Order Started', 'The driver has started the order.'],
        'COMPLETED'  => ['Order Completed', 'Order has been delivered.'],
    ];

    protected function history(string $companyUuid, string $trackingNumberUuid, string $status, $at, ?Point $from, ?Point $to): void
    {
        // The tracking number wrote "created" just now: it happened when the order did.
        DB::table('tracking_statuses')->where('tracking_number_uuid', $trackingNumberUuid)->update(['created_at' => $at, 'updated_at' => $at]);

        $latest = null;
        foreach (static::HISTORY[$status] ?? ['CREATED'] as $index => $code) {
            if ($code === 'CREATED') {
                continue;
            }
            [$title, $details] = static::HISTORY_TEXT[$code];
            $when              = $at->copy()->addMinutes($index * 4);
            $latest            = $this->quietly(TrackingStatus::class, [
                'company_uuid'         => $companyUuid,
                'tracking_number_uuid' => $trackingNumberUuid,
                'status'               => $title,
                'details'              => $details,
                'code'                 => $code,
                'complete'             => $code === 'COMPLETED',
                'location'             => ($code === 'COMPLETED' ? $to : $from) ?? new Point(0, 0),
                'created_at'           => $when,
                'updated_at'           => $when,
            ]);
        }

        // The tracking number points at where the order is now.
        if ($latest) {
            DB::table('tracking_numbers')->where('uuid', $trackingNumberUuid)->update(['status_uuid' => $latest->uuid]);
        }
    }

    protected function quietly(string $model, array $attributes)
    {
        $record = new $model();
        $type   = $model::getPublicIdType();

        $record->forceFill(array_merge([
            'uuid'      => (string) Str::uuid(),
            'public_id' => $model::generatePublicId($type),
        ], $attributes));

        $model::withoutEvents(fn () => $record->save());

        return $record;
    }

    /**
     * The live map caches what it shows; a stale cache only delays the change, so a failure here is not passed on.
     */
    protected static function refreshLiveMap(string $companyUuid): void
    {
        try {
            LiveCacheService::invalidateMultiple(['drivers', 'vehicles', 'orders', 'places', 'operations-monitor'], $companyUuid);
        } catch (\Throwable $e) {
            static::report($e, 'refreshing the live map');
        }

        // Most sample records are saved without model events, which is what normally moves the API's
        // cached lists on: without this the orders list keeps showing what it cached before (or nothing).
        foreach (static::CACHED_MODELS as $model) {
            try {
                ApiModelCache::invalidateModelCache(new $model(), $companyUuid);
            } catch (\Throwable $e) {
                static::report($e, 'refreshing the cached ' . class_basename($model) . ' lists');
            }
        }
    }

    /** Every kind of record the sample adds or removes. */
    protected const CACHED_MODELS = [
        Order::class, Payload::class, Place::class, Contact::class, Driver::class, Vehicle::class,
        TrackingNumber::class, TrackingStatus::class, Waypoint::class, Entity::class, User::class,
    ];

    protected static function isCoordinate(?float $latitude, ?float $longitude): bool
    {
        return $latitude !== null && $longitude !== null
            && abs($latitude) <= 90 && abs($longitude) <= 180
            && !($latitude == 0.0 && $longitude == 0.0);
    }

    /**
     * Logs and swallows, for the parts that must never stop a sign-up.
     */
    public static function report(\Throwable $e, string $what): void
    {
        Log::warning('[FleetOps] Sample data: ' . $what . ' failed', ['error' => $e->getMessage()]);
    }
}
