<?php

namespace Fleetbase\FleetOps\Support;

use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\Position;
use Fleetbase\FleetOps\Models\Vehicle;
use Fleetbase\FleetOps\Models\Vendor;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Reads what the rows of a list show for the whole page at once.
 *
 * The resources answer a single record as well as a list, so each looks up what it is
 * missing: fine for one, a query or more a row for a page. These run on the page after it is
 * read (from the database or the model cache) and leave on each record what its resource
 * would have looked up, so the answer is the same and the number of queries does not grow
 * with the page.
 */
class ListPreload
{
    /**
     * Order rows (Index\Order): what their driver and vehicle show.
     */
    public static function orders(iterable $orders): void
    {
        $orders = static::models($orders);

        static::indexDrivers($orders->pluck('driverAssigned')->filter());
        static::indexVehicles($orders->pluck('vehicleAssigned')->filter());
    }

    /**
     * Compact driver rows (Index\Driver).
     */
    public static function indexDrivers(iterable $drivers): void
    {
        static::models($drivers)
            ->loadMissing(['user.avatar', 'vehicle', 'currentOrder.trackingNumber'])
            ->loadCount('orders');
    }

    /**
     * Driver rows (Driver), compact or whole. The list's filter loads most of it.
     */
    public static function drivers(iterable $drivers): void
    {
        $drivers = static::models($drivers);
        $drivers->loadMissing(['user.avatar', 'vehicle.photo', 'vehicle.vendor', 'vehicle.customFieldValues.customField', 'company', 'currentOrder.trackingNumber', 'customFieldValues.customField']);

        $named = $drivers->filter(fn ($driver) => $driver->vendor_uuid && !$driver->relationLoaded('vendor'));
        if ($named->isNotEmpty()) {
            $vendors = Vendor::whereIn('uuid', $named->pluck('vendor_uuid')->unique()->values())->get(['uuid', 'public_id', 'name'])->keyBy('uuid');
            $named->each(fn ($driver) => $driver->setRelation('vendor_name_record', $vendors->get($driver->vendor_uuid)));
        }

        // The driver of a driver's vehicle is the driver, unless two share it.
        static::models($drivers->pluck('vehicle')->filter())->loadMissing('driver.user');
        $uncounted = $drivers->filter(fn ($driver) => !isset($driver->orders_count));
        if ($uncounted->isNotEmpty()) {
            $uncounted->loadCount('orders');
        }
    }

    /**
     * Compact vehicle rows (Index\Vehicle): the order under way and the last position too.
     */
    public static function indexVehicles(iterable $vehicles): void
    {
        $vehicles = static::models($vehicles)->loadMissing(['photo', 'driver.user', 'driver.currentOrder.trackingNumber']);
        if ($vehicles->isEmpty()) {
            return;
        }

        static::countVehicleOrders($vehicles);

        $positions  = static::newestPositions($vehicles);
        $openOrders = static::newestOpenOrders($vehicles);
        $orderUuids = $positions->filter()->pluck('order_uuid')->filter()->unique()->values();
        $orders     = $orderUuids->isEmpty() ? collect() : Order::whereIn('uuid', $orderUuids)->with('trackingNumber')->get()->keyBy('uuid');

        foreach ($vehicles as $vehicle) {
            if ($positions->has($vehicle->uuid)) {
                $position = $positions->get($vehicle->uuid);
                $vehicle->setRelation('last_known_position', $position);
                $vehicle->setRelation('last_position_order', $orders->get($position?->order_uuid));
            }
            $vehicle->setRelation('latest_open_order', $openOrders->get($vehicle->uuid));
        }
    }

    /**
     * Each vehicle's newest position, or null when it never had one. A vehicle whose newest one
     * was deleted or belongs to another company is left out, for its resource to look further.
     *
     * The first query reads only the end of each vehicle's part of the (subject_uuid, created_at)
     * index, however many positions there are. A correlated "latest one" subquery does not: MySQL
     * walks the created_at index for it.
     */
    protected static function newestPositions(EloquentCollection $vehicles): Collection
    {
        $newest = Position::query()
            ->withoutGlobalScopes()
            ->toBase()
            ->whereIn('subject_uuid', $vehicles->modelKeys())
            ->groupBy('subject_uuid')
            ->select('subject_uuid')
            ->selectRaw('max(created_at) as newest_at')
            ->pluck('newest_at', 'subject_uuid');

        $found = $newest->isEmpty() ? collect() : Position::query()
            ->where('company_uuid', session('company', $vehicles->first()->company_uuid))
            ->where(function ($query) use ($newest) {
                foreach ($newest as $vehicleUuid => $at) {
                    $query->orWhere(fn ($query) => $query->where('subject_uuid', $vehicleUuid)->where('created_at', $at));
                }
            })
            ->get()
            ->keyBy('subject_uuid');

        return $vehicles->toBase()
            ->filter(fn ($vehicle) => $found->has($vehicle->uuid) || !$newest->has($vehicle->uuid))
            ->mapWithKeys(fn ($vehicle) => [$vehicle->uuid => $found->get($vehicle->uuid)]);
    }

    /**
     * Each vehicle's newest order that is not finished, by vehicle uuid.
     */
    protected static function newestOpenOrders(EloquentCollection $vehicles): Collection
    {
        $open = fn () => Order::query()
            ->whereIn('vehicle_assigned_uuid', $vehicles->modelKeys())
            ->whereNotIn('status', ['completed', 'canceled', 'cancelled']);

        // Only the ids are read for all of them.
        $newest = $open()->toBase()->orderByDesc('created_at')->get(['uuid', 'vehicle_assigned_uuid'])->unique('vehicle_assigned_uuid')->pluck('uuid');

        return $newest->isEmpty() ? collect() : Order::whereIn('uuid', $newest)->with('trackingNumber')->get()->keyBy('vehicle_assigned_uuid');
    }

    /**
     * Vehicle rows (Vehicle): the whole record.
     */
    public static function vehicles(iterable $vehicles): void
    {
        $vehicles = static::models($vehicles);
        $vehicles->loadMissing(['photo', 'vendor', 'driver.user', 'driver.currentOrder.trackingNumber', 'customFieldValues.customField']);
        static::countVehicleOrders($vehicles);

        $devices = static::models($vehicles->filter(fn ($vehicle) => $vehicle->relationLoaded('devices'))->flatMap->devices);
        $devices->loadMissing(['telematic', 'warranty', 'photo', 'attachable']);
        static::models($devices->pluck('attachable')->filter(fn ($attached) => $attached instanceof Vehicle))->loadMissing(['photo', 'vendor', 'driver.user']);

        $drivers = static::models($vehicles->pluck('driver')->filter());
        if ($drivers->isNotEmpty()) {
            static::drivers($drivers);
        }
    }

    /**
     * Place rows (Place).
     */
    public static function places(iterable $places): void
    {
        static::models($places)->loadMissing(['owner', 'customFieldValues.customField']);
    }

    protected static function countVehicleOrders(EloquentCollection $vehicles): void
    {
        if ($vehicles->isEmpty()) {
            return;
        }

        $counts = Order::query()
            ->toBase()
            ->whereIn('vehicle_assigned_uuid', $vehicles->modelKeys())
            ->groupBy('vehicle_assigned_uuid')
            ->select('vehicle_assigned_uuid')
            ->selectRaw('count(*) as aggregate')
            ->pluck('aggregate', 'vehicle_assigned_uuid');

        foreach ($vehicles as $vehicle) {
            $vehicle->setAttribute('orders_count', (int) $counts->get($vehicle->uuid, 0))->syncOriginalAttribute('orders_count');
        }
    }

    /**
     * The records, each once, as a collection that can load their relations together.
     */
    protected static function models(iterable $records): EloquentCollection
    {
        return (new EloquentCollection(collect($records)->filter(fn ($record) => $record instanceof Model)->values()->all()))->unique()->values();
    }
}
