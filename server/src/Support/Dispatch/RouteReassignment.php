<?php

namespace Fleetbase\FleetOps\Support\Dispatch;

use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Manifest;
use Fleetbase\FleetOps\Models\ManifestStop;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\Vehicle;
use Fleetbase\FleetOps\Support\Manifests\ManifestBuilder;
use Fleetbase\FleetOps\Support\Manifests\ManifestEvents;
use Fleetbase\FleetOps\Support\Manifests\ManifestSequencer;
use Illuminate\Support\Carbon;

/**
 * The one way the console moves an order to another driver or another route.
 *
 * The stops themselves are ManifestBuilder's: an order saved with a new driver or a
 * new day has its stops still to do taken off the old route (which closes up) and
 * its points put on the new driver's route for the order's day (made when there is
 * none), each change written to the route's history, which sends `manifest.changed`.
 * The order observer sends `order.driver_unassigned` to the driver who lost it and
 * `order.driver_assigned` to the one who got it.
 *
 * What this adds on top, for the entry points that did not go through a model save
 * (bulk assign wrote the column directly, the Scheduler saved quietly) and for
 * dispatch moving an order onto a particular route:
 *   - the order's vehicle follows (the route's, else the new driver's);
 *   - `date` moves the order to another day, keeping its time of day, and its stops
 *     to the driver's route for that day (made when there is none);
 *   - `manifest` puts the order's stops on that route even when it is not the
 *     driver's first open route of the day, and `position` puts them at an index
 *     among the stops still to do (0 = next), never ahead of a lock at the head;
 *   - the builder runs even when nothing it watches changed, so a route that had
 *     fallen out of step with its order is brought back in step.
 *
 * Finished stops stay on the route they were driven on.
 */
class RouteReassignment
{
    /**
     * Move an order to a driver, or off every driver with `$driver = null`.
     *
     * Options:
     *   manifest  Manifest|null  the route to put the order on; its driver
     *                            when `$driver` is null, its day and vehicle.
     *   position  int|null       index among the route's stops still to do
     *                            (0 = next). The end when omitted.
     *   vehicle   Vehicle|null   the vehicle when no route decides it.
     *   date      string|null    move the order to this day (Y-m-d).
     *   silent    bool           don't send the new driver the per-order
     *                            assigned notice (a caller that notifies in bulk).
     *   source    string         who made the change, for the route history
     *                            (ManifestEvents::SOURCE_*); dispatch by default.
     *
     * @return array{order: Order, from: Manifest|null, to: Manifest|null}
     */
    public function reassign(Order $order, ?Driver $driver, array $options = []): array
    {
        $target = $options['manifest'] ?? null;
        $source = $options['source'] ?? ManifestEvents::SOURCE_DISPATCH;
        if ($target instanceof Manifest && !$driver && $target->driver_uuid) {
            $driver = $this->findDriver($target->driver_uuid);
        }

        $from = $this->routeOf($order);
        $day  = $target?->scheduled_date?->toDateString() ?? ($options['date'] ?? null);

        $changes = [
            'driver_assigned_uuid'  => $driver?->uuid,
            'vehicle_assigned_uuid' => $target?->vehicle_uuid ?? ($options['vehicle'] ?? null)?->uuid ?? $driver?->vehicle_uuid ?? $order->vehicle_assigned_uuid,
        ];
        if ($day) {
            $changes['scheduled_at'] = $this->onDay($order, $day);
        }

        // Written only when they change, so a save carries no column the move did not touch.
        foreach ($changes as $column => $value) {
            if ($this->differs($order->getAttribute($column), $value)) {
                $order->setAttribute($column, $value);
            }
        }

        $order->silentDriverAssignment = (bool) ($options['silent'] ?? false);
        try {
            $order->save();
        } finally {
            $order->silentDriverAssignment = false;
        }

        $this->builder()->placeOrder($order, $source);

        // Moved to another day: the builder keeps an order on the route its stops are on,
        // so the stops are taken to the driver's route for the new day (made when none).
        if (!$target && $driver && !empty($options['date'])) {
            $day     = ManifestBuilder::dayFor($order, $driver);
            $current = $this->routeOf($order);
            if ($current && $current->scheduled_date?->toDateString() !== $day) {
                $target = $this->builder()->openFor($driver, $day, true, $order->company_uuid, $source);
            }
        }

        if ($target instanceof Manifest && $driver) {
            $this->moveOnto($order, $target, $source);
            if (isset($options['position'])) {
                $this->position($order, $target, (int) $options['position'], $source);
            }
        }

        // The builder sets an order's route only when it had none: point it at where its
        // stops are now, or at nothing when it left every route.
        $to = $this->routeOf($order);
        if ($order->manifest_uuid !== $to?->uuid && ($to || $from)) {
            Order::withoutEvents(fn () => Order::where('uuid', $order->uuid)->update(['manifest_uuid' => $to?->uuid]));
            $order->setRawAttributes(array_merge($order->getAttributes(), ['manifest_uuid' => $to?->uuid]), true);
        }

        return ['order' => $order, 'from' => $from, 'to' => $to];
    }

    /**
     * The position just after `$afterId` among the route's stops still to do, counted
     * without the order's own stops (they are what is being placed). 0 when that stop is
     * done or the driver is at it; null when it is not on the route.
     */
    public function positionAfter(Manifest $manifest, Order $order, string $afterId): ?int
    {
        $all   = ManifestStop::where('manifest_uuid', $manifest->uuid)->orderBy('sequence')->orderBy('created_at')->get();
        $after = $all->first(fn (ManifestStop $stop) => $stop->public_id === $afterId || $stop->uuid === $afterId);
        if (!$after) {
            return null;
        }
        if (in_array($after->status, [...ManifestStop::DONE_STATUSES, 'arrived'], true)) {
            return 0;
        }

        $rest = $all->reject(fn (ManifestStop $stop) => in_array($stop->status, [...ManifestStop::DONE_STATUSES, 'arrived'], true) || ($stop->order_uuid === $order->uuid && $stop->uuid !== $after->uuid))->values();

        return $rest->search(fn (ManifestStop $stop) => $stop->uuid === $after->uuid) + 1;
    }

    /**
     * The open route holding the order's stops still to do, in the order's company.
     */
    public function routeOf(Order $order): ?Manifest
    {
        $stop = ManifestStop::where('order_uuid', $order->uuid)
            ->whereNotIn('status', ManifestStop::DONE_STATUSES)
            ->whereHas('manifest', fn ($query) => $query->where('company_uuid', $order->company_uuid)->open())
            ->with('manifest')
            ->orderBy('sequence')
            ->first();

        return $stop?->manifest;
    }

    /**
     * The order's stops still to do that the builder put on another of the driver's
     * routes come over to `$manifest`, at its end, with their history on both.
     */
    protected function moveOnto(Order $order, Manifest $manifest, string $source): void
    {
        $elsewhere = ManifestStop::where('order_uuid', $order->uuid)
            ->where('manifest_uuid', '!=', $manifest->uuid)
            ->whereIn('status', ['pending'])
            ->whereHas('manifest', fn ($query) => $query->where('company_uuid', $order->company_uuid)->open())
            ->orderBy('sequence')
            ->get();

        if ($elsewhere->isEmpty()) {
            return;
        }

        $points = $elsewhere->map(fn (ManifestStop $stop) => [
            'kind'               => $stop->kind ?? ManifestStop::KIND_ORDER_POINT,
            'role'               => $stop->role,
            'place_uuid'         => $stop->place_uuid,
            'waypoint_uuid'      => $stop->waypoint_uuid,
            'planned_duration_s' => $stop->planned_duration_s,
        ])->all();

        foreach ($elsewhere as $stop) {
            $this->builder()->removeStop($stop, $source, 'moved');
        }

        $this->builder()->appendStops($manifest, $order, $points, $source);
    }

    /**
     * Put the order's stops still to do at `$index` among the route's stops still
     * to do, keeping their own order. An index ahead of the stops locked at the
     * head of the route moves to just after them.
     */
    public function position(Order $order, Manifest $manifest, int $index, string $source = ManifestEvents::SOURCE_DISPATCH): void
    {
        $all     = ManifestStop::where('manifest_uuid', $manifest->uuid)->orderBy('sequence')->orderBy('created_at')->get();
        $fixed   = $all->filter(fn (ManifestStop $stop) => in_array($stop->status, [...ManifestStop::DONE_STATUSES, 'arrived'], true))->values();
        $rest    = $all->reject(fn (ManifestStop $stop) => in_array($stop->status, [...ManifestStop::DONE_STATUSES, 'arrived'], true))->values();
        $moving  = $rest->filter(fn (ManifestStop $stop) => $stop->order_uuid === $order->uuid)->values();
        $others  = $rest->reject(fn (ManifestStop $stop) => $stop->order_uuid === $order->uuid)->values();
        if ($moving->isEmpty()) {
            return;
        }

        $locked = 0;
        while ($others->has($locked) && $others[$locked]->locked) {
            $locked++;
        }
        $index = min(max($index, $locked), $others->count());

        $ordered = $fixed->concat($others->slice(0, $index))->concat($moving)->concat($others->slice($index))->values();
        $changed = false;
        foreach ($ordered as $offset => $stop) {
            if ((int) $stop->sequence !== $offset + 1) {
                ManifestStop::withoutEvents(fn () => ManifestStop::where('uuid', $stop->uuid)->update(['sequence' => $offset + 1]));
                $changed = true;
            }
        }

        // Already there: nothing moved, nobody is told.
        if (!$changed) {
            return;
        }

        $manifest->bumpRevision();
        foreach ($moving as $stop) {
            ManifestEvents::record($manifest, ManifestEvents::TYPE_STOP_MOVED, $source, $stop->refresh(), null, ManifestEvents::snapshot($stop), ['meta' => ['position' => $index]]);
        }
        $this->recompute($manifest);
    }

    /**
     * The order's `scheduled_at` on another day, keeping its time of day; the start of
     * that day when it had none.
     */
    protected function onDay(Order $order, string $day): Carbon
    {
        $current = $order->scheduled_at ? Carbon::parse($order->scheduled_at) : null;
        if ($current) {
            return $current->toDateString() === $day ? $current : Carbon::parse($day . ' ' . $current->format('H:i:s'), $current->getTimezone());
        }

        return Carbon::parse($day)->startOfDay();
    }

    protected function differs(mixed $current, mixed $next): bool
    {
        if ($current instanceof \DateTimeInterface || $next instanceof \DateTimeInterface) {
            return !$current || !$next || Carbon::parse($current)->ne(Carbon::parse($next));
        }

        return $current !== $next;
    }

    /** Legs, arrival estimates and totals after a re-order; a routing engine that fails changes nothing else. */
    protected function recompute(Manifest $manifest): void
    {
        try {
            ManifestSequencer::make()->recompute($manifest);
        } catch (\Throwable) {
        }
    }

    protected function builder(): ManifestBuilder
    {
        return ManifestBuilder::make();
    }

    protected function findDriver(string $uuid): ?Driver
    {
        /** @var Driver|null $driver */
        $driver = Driver::where('uuid', $uuid)->first();

        return $driver;
    }
}
