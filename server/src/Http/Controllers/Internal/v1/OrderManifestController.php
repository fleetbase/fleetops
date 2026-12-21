<?php

namespace Fleetbase\FleetOps\Http\Controllers\Internal\v1;

use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Manifest;
use Fleetbase\FleetOps\Models\ManifestStop;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\Vehicle;
use Fleetbase\FleetOps\Support\Dispatch\DispatchDate;
use Fleetbase\FleetOps\Support\Dispatch\InsertionEstimator;
use Fleetbase\FleetOps\Support\Dispatch\RouteReassignment;
use Fleetbase\FleetOps\Support\Manifests\ManifestBuilder;
use Fleetbase\FleetOps\Support\Manifests\ManifestEvents;
use Fleetbase\FleetOps\Support\Manifests\ManifestPins;
use Fleetbase\FleetOps\Support\Manifests\ManifestSequencer;
use Fleetbase\FleetOps\Support\Manifests\ManifestStops;
use Fleetbase\FleetOps\Traits\AuthorizesMethods;
use Fleetbase\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * An order and the manifest it is on: a driver's round for a day. Where it would fit on each
 * one is `manifests/best-fit`; this is what the order's own sheet asks and does.
 *
 * fleet-ops/int/v1/orders/{id}/manifest
 */
class OrderManifestController extends Controller
{
    use AuthorizesMethods;

    public function __construct()
    {
        $this->authorizeMethods([
            'show' => 'view order',
            'fit'  => 'view order',
            'add'  => 'assign-driver-for order',
            'undo' => 'assign-driver-for order',
        ]);
    }

    /**
     * The manifest the order is on and which of its stops are the order's; with `suggest`, for an
     * order on none, the one it adds least to.
     */
    public function show(string $id, Request $request): JsonResponse
    {
        $order    = $this->findOrder($id);
        $manifest = $this->reassignment()->routeOf($order);
        if ($manifest) {
            $stops = ManifestStop::where('manifest_uuid', $manifest->uuid)->orderBy('sequence')->orderBy('created_at')->get(['uuid', 'order_uuid'])->values();

            return response()->json([
                'manifest' => $this->row($manifest),
                'stops'    => $stops->filter(fn (ManifestStop $stop) => $stop->order_uuid === $order->uuid)->keys()->map(fn (int $index) => $index + 1)->values(),
            ]);
        }

        return response()->json(['manifest' => null, 'stops' => [], 'suggestion' => $request->boolean('suggest') ? $this->suggestion($order) : null]);
    }

    /** Every place the order could have on one manifest, and when each stop is reached then. */
    public function fit(string $id, string $manifestId): JsonResponse
    {
        $order    = $this->findOrder($id);
        $manifest = $this->findManifest($manifestId);
        if (!$manifest) {
            return response()->json(['error' => 'No manifest found.'], 404);
        }

        try {
            $fit = ManifestStops::make()->fitOrder($manifest, $order);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        $moment = fn (?float $time) => $fit['is_timed'] && $time ? Carbon::createFromTimestamp((int) round($time))->toISOString() : null;
        $times  = fn (array $arrives) => array_map(fn (ManifestStop $stop) => $moment($arrives[$stop->uuid] ?? null), $fit['stops']);
        $stop   = function (ManifestStop $stop) use ($fit, $moment) {
            $point  = ManifestSequencer::pointOf($stop->place);
            $window = $fit['windows'][$stop->uuid] ?? null;

            return [
                'id'       => $stop->public_id ?? $stop->uuid,
                'name'     => ManifestPins::nameOf($stop),
                'role'     => $stop->role,
                'locked'   => (bool) $stop->locked,
                'location' => $point ? ['latitude' => (float) $point->getLat(), 'longitude' => (float) $point->getLng()] : null,
                'closes'   => $moment($window[1] ?? null),
            ];
        };
        $passed = ManifestStop::where('manifest_uuid', $manifest->uuid)->whereIn('status', [...ManifestStop::DONE_STATUSES, 'arrived'])->count();

        return response()->json([
            'manifest' => $this->row($manifest),
            'passed'   => $passed,
            'origin'   => $fit['origin'] ? ['latitude' => (float) $fit['origin']->getLat(), 'longitude' => (float) $fit['origin']->getLng()] : null,
            'stops'    => array_map($stop, $fit['stops']),
            'own'      => array_map($stop, $fit['own']),
            'arrives'  => $times($fit['now']['arrives']),
            'position' => $fit['position'],
            'measured' => $fit['measured'],
            'runs'     => array_map(fn (array $run) => [
                ...$run,
                'arrives'     => $times($run['arrives']),
                'own_arrives' => array_map(fn (ManifestStop $stop) => $moment($run['arrives'][$stop->uuid] ?? null), $fit['own']),
            ], $fit['runs']),
        ]);
    }

    /**
     * Puts the order on a manifest (`manifest`, `position`), or on a new draft made for `driver`
     * on `date`. It takes the manifest's driver, vehicle and day, and leaves the one it was on. The
     * driver of a published manifest is told at once; nobody is told of a draft.
     */
    public function add(string $id, Request $request): JsonResponse
    {
        $order = $this->findOrder($id);
        if (in_array($order->status, ['completed', 'canceled', 'cancelled'], true)) {
            return response()->json(['error' => sprintf('A %s order cannot be added to a manifest.', $order->status)], 422);
        }

        $before = $this->before($order);
        $made   = null;
        if ($request->filled('manifest')) {
            $manifest = $this->findManifest((string) $request->input('manifest'));
            if (!$manifest || !$manifest->isOpen()) {
                return response()->json(['error' => 'That manifest is finished or gone. Pick another one.'], 422);
            }
        } else {
            $manifest = $made = $this->make($request, $order);
            if ($manifest instanceof JsonResponse) {
                return $manifest;
            }
        }

        $position = filter_var($request->input('position'), FILTER_VALIDATE_INT);
        $this->reassignment()->reassign($order, null, [
            'manifest' => $manifest,
            'silent'   => $manifest->isDraft(),
            ...($position !== false && $position >= 0 ? ['position' => $position] : []),
        ]);

        return response()->json(['before' => [...$before, 'made' => $made?->public_id]] + $this->show($id, $request)->getData(true));
    }

    /** Back to where the order was before `add`: `before` is what that answered. */
    public function undo(string $id, Request $request): JsonResponse
    {
        $order   = $this->findOrder($id);
        $before  = (array) $request->input('before', []);
        $company = fn (string $model, string $key) => empty($before[$key]) ? null : $model::where('company_uuid', $order->company_uuid)->where('uuid', $before[$key])->first();
        $earlier = empty($before['manifest']) ? null : $this->findManifest((string) $before['manifest']);
        $vehicle = $company(Vehicle::class, 'vehicle');

        $order->vehicle_assigned_uuid = $vehicle?->uuid;
        $order->scheduled_at          = DispatchDate::moment($before['scheduled_at'] ?? null);
        $this->reassignment()->reassign($order, $earlier?->isOpen() ? null : $company(Driver::class, 'driver'), array_filter([
            'manifest' => $earlier?->isOpen() ? $earlier : null,
            'position' => $earlier?->isOpen() && isset($before['position']) ? (int) $before['position'] : null,
            'vehicle'  => $vehicle,
        ], fn ($value) => $value !== null));

        // The draft made for this order alone has nothing left on it.
        $made = empty($before['made']) ? null : $this->findManifest((string) $before['made']);
        if ($made?->isDraft() && $made->getMeta('origin') === 'order' && !$made->stops()->exists()) {
            $made->cancel();
        }

        return $this->show($id, $request);
    }

    /** What `undo` needs to put the order back. */
    protected function before(Order $order): array
    {
        $manifest = $this->reassignment()->routeOf($order);
        $position = null;
        if ($manifest) {
            $rest     = ManifestStop::where('manifest_uuid', $manifest->uuid)->whereNotIn('status', [...ManifestStop::DONE_STATUSES, 'arrived'])->orderBy('sequence')->orderBy('created_at')->pluck('order_uuid');
            $position = $rest->search($order->uuid);
        }

        return [
            'driver'       => $order->driver_assigned_uuid,
            'vehicle'      => $order->vehicle_assigned_uuid,
            'scheduled_at' => $order->scheduled_at ? Carbon::parse($order->scheduled_at)->toISOString() : null,
            'manifest'     => $manifest?->public_id,
            'position'     => $position === false ? null : $position,
        ];
    }

    /** A draft for a driver who has no manifest that day. */
    protected function make(Request $request, Order $order): Manifest|JsonResponse
    {
        $find    = fn (string $model, string $key) => $request->filled($key) ? $model::where('company_uuid', $order->company_uuid)->where(fn ($query) => $query->where('uuid', $request->input($key))->orWhere('public_id', $request->input($key)))->first() : null;
        $driver  = $find(Driver::class, 'driver');
        $vehicle = $find(Vehicle::class, 'vehicle');
        $date    = DispatchDate::normalize($request->input('date'));
        if (!$driver || !$date) {
            return response()->json(['error' => 'Choose a driver and a day for the new manifest.'], 422);
        }
        if ($date < ManifestBuilder::today($driver)) {
            return response()->json(['error' => 'That day is over.'], 422);
        }
        if (Manifest::where('company_uuid', $order->company_uuid)->open()->where('driver_uuid', $driver->uuid)->whereDate('scheduled_date', $date)->exists()) {
            return response()->json(['error' => sprintf('%s has a manifest for that day already. Pick it from the list.', $driver->name)], 422);
        }

        $startsAt = $request->input('starts_at');

        return DB::transaction(function () use ($order, $driver, $vehicle, $date, $startsAt) {
            $manifest = Manifest::create([
                'company_uuid'   => $order->company_uuid,
                'driver_uuid'    => $driver->uuid,
                'vehicle_uuid'   => $vehicle?->uuid ?? $driver->vehicle_uuid,
                'status'         => Manifest::STATUS_DRAFT,
                'revision'       => 0,
                'scheduled_date' => $date,
                'stop_count'     => 0,
                'meta'           => array_filter(['origin' => 'order', 'starts_at' => is_string($startsAt) && preg_match('/^\d{2}:\d{2}$/', $startsAt) ? $startsAt : null]),
            ]);
            ManifestEvents::record($manifest, ManifestEvents::TYPE_CREATED, ManifestEvents::SOURCE_DISPATCH, null, null, ['scheduled_date' => $date, 'driver' => $driver->public_id]);

            return $manifest;
        });
    }

    protected function suggestion(Order $order): ?array
    {
        $estimator = new InsertionEstimator();
        $manifests = Manifest::where('company_uuid', $order->company_uuid)
            ->open()
            ->whereNotNull('driver_uuid')
            ->whereDate('scheduled_date', ManifestBuilder::dayFor($order, null))
            ->with(['driver', 'vehicle', 'stops.place'])
            ->limit(200)
            ->get();

        return $estimator->bestFit($order, $estimator->closest($order, $manifests))[0] ?? null;
    }

    protected function row(Manifest $manifest): array
    {
        return [
            'id'          => $manifest->public_id,
            'number'      => $manifest->internal_id ?? $manifest->public_id,
            'status'      => $manifest->status,
            'date'        => $manifest->scheduled_date?->toDateString(),
            'driver_id'   => $manifest->driver?->public_id,
            'driver_name' => $manifest->driver?->name,
            'vehicle'     => $manifest->vehicle?->display_name,
            'stop_count'  => (int) $manifest->stop_count,
        ];
    }

    protected function findOrder(string $id): Order
    {
        return Order::where('company_uuid', session('company'))->where(fn ($query) => $query->where('uuid', $id)->orWhere('public_id', $id))->firstOrFail();
    }

    protected function findManifest(string $id): ?Manifest
    {
        return Manifest::where('company_uuid', session('company'))->where('public_id', $id)->with(['driver', 'vehicle'])->first();
    }

    protected function reassignment(): RouteReassignment
    {
        return new RouteReassignment();
    }
}
