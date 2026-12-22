<?php

namespace Fleetbase\FleetOps\Support;

use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\Vehicle;
use Fleetbase\FleetOps\Orchestration\Support\OrchestrationPayloadBuilder;
use Fleetbase\FleetOps\Support\AdhocDispatch\AdhocDispatch;
use Fleetbase\FleetOps\Support\Manifests\ManifestSequencer;
use Fleetbase\FleetOps\Support\Routing\MatrixProvider;
use Fleetbase\LaravelMysqlSpatial\Types\Point;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Who could take an order, and with what: every driver (or vehicle) of the company with what a
 * dispatcher weighs up before choosing. How long the drive to the order's first open stop is, on
 * the company's road engine; what is on the vehicle already; the job at hand; when the shift
 * ends; the skills and the vehicle type the order asks for.
 *
 * It states facts and refuses nobody: a dispatcher may assign anyone.
 */
class AssignCandidates
{
    /** The most candidates in one answer, nearest first. Searching reaches the others. */
    public const MOST = 60;

    /** Only the nearest are asked of the road engine; the rest get a straight-line estimate. */
    public const TIMED = 15;

    protected ?Point $start = null;

    /** What an order that is still being written needs: `weight_kg`, `window_start`, `window_end`. */
    protected array $draft = [];

    public function __construct(protected Order $order)
    {
        if ($order->exists) {
            $order->loadMissing(['payload.entities', 'payload.waypoints', 'payload.pickup', 'payload.dropoff']);
            $this->start = ManifestSequencer::pointOf($this->startPlace());
        }
    }

    /** For an order that is not made yet, from what its form says so far. Nothing is saved. */
    public static function forDraft(string $companyUuid, ?Point $start, array $needs = []): static
    {
        $order                        = new Order();
        $order->company_uuid          = $companyUuid;
        $order->required_vehicle_type = $needs['vehicle_types'] ?? null;
        $order->required_skills       = $needs['skills'] ?? [];

        $candidates        = new static($order);
        $candidates->start = $start;
        $candidates->draft = $needs;

        return $candidates;
    }

    public static function for(Order $order): static
    {
        return new static($order);
    }

    /** What the order needs, once for the whole list. */
    public function needs(): array
    {
        [$from, $to] = $this->window();

        return [
            'weight_kg'     => $this->order->exists ? OrchestrationPayloadBuilder::orderWeight($this->order)['value'] : (float) ($this->draft['weight_kg'] ?? 0),
            'vehicle_types' => DriverMatching::vehicleClasses($this->order),
            'skills'        => static::skills($this->order->required_skills),
            'strategy'      => AdhocDispatch::nameFor($this->order),
            'start'         => $this->start ? static::position($this->start) : null,
            'window_start'  => $from?->toIso8601String(),
            'window_end'    => $to?->toIso8601String(),
        ];
    }

    /** @param string|null $include One who is listed however far away they are (the driver chosen already) */
    public function drivers(?string $search = null, ?string $include = null, int $most = self::MOST): Collection
    {
        $query = Driver::query()->with(['user', 'vehicle', 'currentJob']);
        DriverMatching::inCompany($query, $this->order->company_uuid);
        $query->applyDirectivesForPermissions('fleet-ops list driver');

        if (filled($search)) {
            $like = '%' . trim($search) . '%';
            $query->where(function ($query) use ($like) {
                $query->whereHas('user', fn ($user) => $user->where('name', 'like', $like)->orWhere('phone', 'like', $like))
                    ->orWhereHas('vehicle', fn ($vehicle) => $vehicle->where('plate_number', 'like', $like)->orWhere('name', 'like', $like));
            });
        }

        return $this->describe($query, $include, $most);
    }

    /**
     * The drivers an offer would go to within that many metres, in the order it would reach them:
     * the search the offer itself makes (DriverMatching::nearby).
     */
    public function nearby(int $metres): Collection
    {
        $pickup = ManifestSequencer::pointOf($this->order->payload?->getPickupOrFirstWaypoint());
        if (!$pickup) {
            return collect();
        }
        $order                 = clone $this->order;
        $order->adhoc_distance = $metres;
        $inReach               = DriverMatching::nearby($order, $pickup)->pluck('uuid');

        return $this->describe(Driver::query()->with(['user', 'vehicle', 'currentJob'])->whereIn('uuid', $inReach));
    }

    protected function describe($query, ?string $include = null, int $most = self::MOST): Collection
    {
        // Those on duty first, each group nearest first.
        $drivers  = $this->nearest(
            $query->limit(500)->get(),
            fn (Driver $driver) => ManifestSequencer::pointOf($driver),
            fn (Driver $driver) => $driver->uuid === $include ? 0 : ($driver->online ? 1 : 2),
            $most
        );
        // The driver's own relation leaves out what the vehicle can carry.
        $vehicles = Vehicle::whereIn('uuid', $drivers->pluck('vehicle_uuid')->filter()->unique()->values())->get()->keyBy('uuid');
        $drives   = $this->drives($drivers->map(fn (Driver $driver) => ManifestSequencer::pointOf($driver)));
        $open     = $this->openOrders('driver_assigned_uuid', $drivers->pluck('uuid')->all());
        $statuses = DriverMatching::freeJobStatuses($this->order->company_uuid);

        return $drivers->map(function (Driver $driver, int $index) use ($vehicles, $drives, $open, $statuses) {
            $vehicle = $vehicles->get($driver->vehicle_uuid);
            $theirs  = $open->get($driver->uuid, collect());
            $job     = $driver->currentJob;
            $job     = $job && $job->uuid !== $this->order->uuid && !in_array($job->status, $statuses, true) ? $job : $theirs->firstWhere('started', true);
            $point   = ManifestSequencer::pointOf($driver);
            $shift   = DriverShifts::todayFor($driver, DriverShifts::timezone($driver));

            return [
                'id'            => $driver->uuid,
                'public_id'     => $driver->public_id,
                'name'          => $driver->name,
                'phone'         => $driver->phone,
                'online'        => (bool) $driver->online,
                'on_break'      => (bool) $driver->break_started_at,
                'location'      => $point ? static::position($point) : null,
                'vehicle'       => $vehicle ? $this->vehicle($vehicle) : null,
                'job'           => $job ? static::job($job) : null,
                'open_orders'   => $theirs->count(),
                'carrying_kg'   => static::weigh($theirs),
                'drive'         => $drives[$index] ?? null,
                'shift_ends_at' => $shift?->end_at?->toIso8601String(),
                'skills'        => array_values(array_unique([...static::skills($driver->skills), ...static::skills($vehicle?->skills)])),
            ];
        });
    }

    public function vehicles(?string $search = null): Collection
    {
        $query = Vehicle::where('company_uuid', $this->order->company_uuid)->with(['driver.user'])->applyDirectivesForPermissions('fleet-ops list vehicle');

        if (filled($search)) {
            $like = '%' . trim($search) . '%';
            $query->where(function ($query) use ($like) {
                foreach (['plate_number', 'name', 'make', 'model', 'type'] as $column) {
                    $query->orWhere($column, 'like', $like);
                }
            });
        }

        $at       = fn (Vehicle $vehicle) => ManifestSequencer::pointOf($vehicle) ?? ManifestSequencer::pointOf($vehicle->driver);
        $vehicles = $this->nearest($query->limit(500)->get(), $at);
        $drives   = $this->drives($vehicles->map($at));
        $open     = $this->openOrders('vehicle_assigned_uuid', $vehicles->pluck('uuid')->all());

        return $vehicles->map(function (Vehicle $vehicle, int $index) use ($at, $drives, $open) {
            $point = $at($vehicle);
            $its   = $open->get($vehicle->uuid, collect());

            return [
                ...$this->vehicle($vehicle),
                'status'      => $vehicle->status,
                'location'    => $point ? static::position($point) : null,
                'driver'      => $vehicle->driver ? ['id' => $vehicle->driver->uuid, 'name' => $vehicle->driver->name, 'online' => (bool) $vehicle->driver->online] : null,
                'open_orders' => $its->count(),
                'carrying_kg' => static::weigh($its),
                'drive'       => $drives[$index] ?? null,
            ];
        });
    }

    protected function vehicle(Vehicle $vehicle): array
    {
        $capacity = (float) $vehicle->payload_capacity;

        return [
            'id'          => $vehicle->uuid,
            'public_id'   => $vehicle->public_id,
            'name'        => $vehicle->display_name,
            'plate'       => $vehicle->plate_number,
            'type'        => $vehicle->type,
            'capacity_kg' => $capacity > 0 ? $capacity : null,
        ];
    }

    protected static function job(Order $order): array
    {
        // When its route should be driven, from when it set off. Unknown once that has passed.
        $from   = $order->started_at ?? null;
        $freeAt = $from && $order->time ? Carbon::parse($from)->addSeconds((int) $order->time) : null;

        return ['id' => $order->public_id, 'tracking' => $order->tracking ?? $order->public_id, 'free_at' => $freeAt?->isFuture() ? $freeAt->toIso8601String() : null];
    }

    /** Where the order starts, or where it goes next once it is under way. */
    protected function startPlace()
    {
        $payload = $this->order->payload;

        return $payload ? ($this->order->started ? $payload->getPickupOrCurrentWaypoint() : null) ?? $payload->getPickupOrFirstWaypoint() : null;
    }

    /** @return array{0: ?Carbon, 1: ?Carbon} */
    protected function window(): array
    {
        if (!$this->order->exists) {
            return [static::moment($this->draft['window_start'] ?? null), static::moment($this->draft['window_end'] ?? null)];
        }
        $first = $this->order->payload?->waypointMarkers?->sortBy('order')->first();

        return $first ? [$first->time_window_start, $first->time_window_end] : [null, null];
    }

    protected static function moment(mixed $value): ?Carbon
    {
        try {
            return is_string($value) && $value !== '' ? Carbon::parse($value) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    protected function nearest(Collection $records, callable $at, ?callable $group = null, int $most = self::MOST): Collection
    {
        $metres = fn ($record) => $this->start && ($point = $at($record)) ? MatrixProvider::metres($point, $this->start) : INF;

        return $records->sortBy($metres)->sortBy($group ?? fn () => 0)->take(min($most, static::MOST))->values();
    }

    /**
     * How far each point is from the start by road, in the same order. A straight line where
     * there is no road engine, or for those further away than it was asked about.
     *
     * @return array<int, ?array{seconds: int, metres: int, is_estimate: bool}>
     */
    protected function drives(Collection $points): array
    {
        if (!$this->start) {
            return [];
        }

        $known  = $points->filter();
        $timed  = $known->take(static::TIMED);
        $matrix = $timed->isEmpty() ? null : MatrixProvider::matrix([$this->start, ...$timed->values()->all()], $this->order->company_uuid);
        $rows   = array_flip($timed->keys()->all());

        return $known->map(function (Point $point, int $index) use ($matrix, $rows) {
            if (isset($rows[$index])) {
                $row = $rows[$index] + 1;

                return [
                    'seconds'     => (int) round($matrix['durations'][$row][0]),
                    'metres'      => (int) round($matrix['distances'][$row][0]),
                    'is_estimate' => $matrix['engine'] === 'haversine',
                ];
            }
            $metres = MatrixProvider::metres($point, $this->start) * MatrixProvider::DETOUR_FACTOR;

            return ['seconds' => (int) round($metres / MatrixProvider::STRAIGHT_LINE_SPEED), 'metres' => (int) round($metres), 'is_estimate' => true];
        })->all();
    }

    /** Orders already given out and not over, by whom they are given to. */
    protected function openOrders(string $key, array $uuids): Collection
    {
        if (!$uuids) {
            return collect();
        }

        return Order::where('company_uuid', $this->order->company_uuid)
            ->whereIn($key, $uuids)
            ->when($this->order->uuid, fn ($query, $uuid) => $query->where('uuid', '!=', $uuid))
            ->where(fn ($query) => $query->where('dispatched', 1)->orWhere('started', 1))
            ->whereNotIn('status', DriverMatching::freeJobStatuses($this->order->company_uuid))
            ->with(['payload.entities', 'trackingNumber'])
            ->limit(500)
            ->get()
            ->groupBy($key);
    }

    protected static function weigh(Collection $orders): float
    {
        return round($orders->sum(fn (Order $order) => OrchestrationPayloadBuilder::orderWeight($order)['value']), 1);
    }

    /** Skills are kept as words or as options with a value. */
    public static function skills(mixed $skills): array
    {
        return collect(is_array($skills) ? $skills : [])
            ->map(fn ($skill) => is_array($skill) ? ($skill['value'] ?? $skill['label'] ?? null) : $skill)
            ->filter(fn ($skill) => is_string($skill) && $skill !== '')
            ->values()
            ->all();
    }

    protected static function position(Point $point): array
    {
        return ['latitude' => (float) $point->getLat(), 'longitude' => (float) $point->getLng()];
    }
}
