<?php

namespace Fleetbase\FleetOps\Support\Manifests;

use Carbon\Carbon;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Manifest;
use Fleetbase\FleetOps\Models\ManifestStop;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\Payload;
use Fleetbase\FleetOps\Models\Waypoint;
use Fleetbase\FleetOps\Support\ManifestStopRole;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Builds and keeps a driver's manifest: one per driver-day, one stop per point of each
 * order on it.
 *
 * An order produces a stop for its pickup, one for each of its waypoints (in
 * `waypoints.order`) and one for its drop-off, each with its place, its waypoint when it
 * has one, and its `role`. A return leg is not planned up front: most orders carry a
 * return place they never go back to. It is added when an order is actually going back
 * (`addReturnStop`).
 *
 * The manifest for an order is the driver's open one for the day the order is due (in the
 * driver's timezone; an overdue order still in hand is today's), created when there is
 * none. New stops go at the end; re-ordering them is the optimiser's job. Every change
 * writes a `manifest_events` row, and adding or removing stops bumps the revision.
 *
 * `placeOrder()` is the one entry point the observers, the lazy `?ensure=today` read and
 * the backfill all go through: it makes an order's stops match the order (driver, status,
 * points), whatever happened before.
 */
class ManifestBuilder
{
    /** Order statuses that never put an order on a route. */
    public const TERMINAL_STATUSES = ['completed', 'canceled', 'cancelled', 'expired'];

    /** Orders being placed in this request, so the observers do not re-enter. */
    protected static array $placing = [];

    public static function make(): static
    {
        return app(static::class);
    }

    /* -- An order's points ----------------------------------------------------------- */

    /**
     * An order's points in visiting order, as stop attributes (role, place, waypoint,
     * planned duration) plus a `key` that identifies the point within its order.
     */
    public function pointsFor(Order $order, bool $withReturn = false): array
    {
        $payload = $order->payload_uuid ? Payload::where('uuid', $order->payload_uuid)->first() : null;
        if (!$payload) {
            return [];
        }

        $points = [];
        if ($payload->pickup_uuid) {
            $points[] = $this->point(ManifestStopRole::PICKUP, $payload->pickup_uuid);
        }

        $waypoints = Waypoint::where('payload_uuid', $payload->uuid)->orderBy('order')->orderBy('created_at')->get();
        foreach ($waypoints as $waypoint) {
            if (!$waypoint->place_uuid) {
                continue;
            }
            $points[] = $this->point(ManifestStopRole::WAYPOINT, $waypoint->place_uuid, $waypoint->uuid, $waypoint->service_time);
        }

        if ($payload->dropoff_uuid) {
            $service  = $order->getMeta('service_time_seconds');
            $points[] = $this->point(ManifestStopRole::DROPOFF, $payload->dropoff_uuid, null, is_numeric($service) ? (int) $service : null);
        }

        if ($withReturn && $payload->return_uuid) {
            $points[] = $this->point(ManifestStopRole::RETURN, $payload->return_uuid);
        }

        return $points;
    }

    protected function point(string $role, ?string $placeUuid, ?string $waypointUuid = null, ?int $duration = null): array
    {
        return [
            'key'                => static::keyOf($role, $placeUuid, $waypointUuid),
            'kind'               => ManifestStop::KIND_ORDER_POINT,
            'role'               => $role,
            'place_uuid'         => $placeUuid,
            'waypoint_uuid'      => $waypointUuid,
            'planned_duration_s' => $duration,
        ];
    }

    public static function keyOf(?string $role, ?string $placeUuid, ?string $waypointUuid = null): string
    {
        return $waypointUuid ? 'w:' . $waypointUuid : ($role ?: ManifestStopRole::DROPOFF) . ':' . $placeUuid;
    }

    /** The point of its order a stop stands for. A stop from before roles is a drop-off. */
    public static function stopKey(ManifestStop $stop): string
    {
        return static::keyOf($stop->role, $stop->place_uuid, $stop->waypoint_uuid);
    }

    /* -- Days and manifests ------------------------------------------------------------ */

    public static function timezoneOf(?Driver $driver): string
    {
        $candidates = [];
        if ($driver) {
            try {
                $driver->loadMissing('user');
                $candidates[] = data_get($driver, 'user.timezone');
                $candidates[] = data_get($driver->company()->first(['uuid', 'timezone']), 'timezone');
            } catch (\Throwable) {
            }
        }
        $candidates[] = config('app.timezone');

        foreach ($candidates as $timezone) {
            if (is_string($timezone) && $timezone !== '' && in_array($timezone, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true)) {
                return $timezone;
            }
        }

        return 'UTC';
    }

    public static function today(?Driver $driver): string
    {
        return Carbon::now(static::timezoneOf($driver))->toDateString();
    }

    /** The day an order is worked on: the day it is scheduled for, never before today. */
    public static function dayFor(Order $order, ?Driver $driver): string
    {
        $today = static::today($driver);
        if (!$order->scheduled_at) {
            return $today;
        }

        $day = Carbon::parse($order->scheduled_at)->setTimezone(static::timezoneOf($driver))->toDateString();

        return $day > $today ? $day : $today;
    }

    /**
     * The driver's manifest for a day: the one being worked, else one ready, else a draft,
     * else that day's completed one (reopened when work is added). Created when asked to
     * and there is none.
     *
     * A route made here is `published` at once: it is built from orders the driver already
     * holds, so there is nothing for a dispatcher to release. A `draft` found here is an
     * Orchestrator plan for the day not yet published; work for that day joins it and
     * reaches the driver when it is published.
     */
    public function openFor(Driver $driver, string $date, bool $create = false, ?string $companyUuid = null, string $source = ManifestEvents::SOURCE_SYSTEM): ?Manifest
    {
        $companyUuid = $companyUuid ?: $driver->company_uuid;

        $manifest = Manifest::where('company_uuid', $companyUuid)
            ->where('driver_uuid', $driver->uuid)
            ->whereDate('scheduled_date', $date)
            ->whereIn('status', [...Manifest::OPEN_STATUSES, 'completed'])
            ->orderByRaw("FIELD(status, 'in_progress', 'active', 'published', 'draft', 'completed')")
            ->orderBy('created_at')
            ->first();

        if ($manifest || !$create) {
            return $manifest;
        }

        $manifest = Manifest::create([
            'company_uuid'   => $companyUuid,
            'driver_uuid'    => $driver->uuid,
            'vehicle_uuid'   => $driver->vehicle_uuid,
            'status'         => Manifest::STATUS_PUBLISHED,
            'published_at'   => now(),
            'revision'       => 0,
            'scheduled_date' => $date,
            'stop_count'     => 0,
            'meta'           => ['origin' => 'auto'],
        ]);

        ManifestEvents::record($manifest, ManifestEvents::TYPE_CREATED, $source, null, null, ['scheduled_date' => $date, 'driver' => $driver->public_id]);

        return $manifest;
    }

    /* -- Keeping an order's stops ----------------------------------------------------- */

    /**
     * Make an order's stops match the order:
     *   - canceled, deleted, or no driver: its stops still to do come off every route;
     *   - completed: its stops are completed;
     *   - assigned: stops still to do on another driver's route come off, and every point
     *     not yet done that has no stop is added to the end of the driver's manifest for
     *     the order's day; a stop whose point the order no longer has comes off.
     */
    public function placeOrder(Order $order, string $source = ManifestEvents::SOURCE_SYSTEM): ?Manifest
    {
        if (!$order->uuid || isset(static::$placing[$order->uuid])) {
            return null;
        }
        static::$placing[$order->uuid] = true;

        try {
            return $this->place($order, $source);
        } catch (\Throwable $e) {
            Log::warning('Manifest stops for an order could not be kept', ['order' => $order->public_id, 'error' => $e->getMessage()]);

            return null;
        } finally {
            unset(static::$placing[$order->uuid]);
        }
    }

    protected function place(Order $order, string $source): ?Manifest
    {
        $sync  = ManifestStopSync::make();
        $state = $sync->finishedState($order);

        $existing = ManifestStop::where('order_uuid', $order->uuid)
            ->whereHas('manifest', fn ($query) => $query->whereIn('status', [...Manifest::OPEN_STATUSES, 'completed']))
            ->with('manifest')
            ->orderBy('sequence')
            ->get();

        if ($state === 'completed') {
            $sync->syncOrder($order, ManifestEvents::SOURCE_ORDER_FLOW);

            return $existing->first()?->manifest;
        }

        $driver = $order->driver_assigned_uuid ? Driver::where('uuid', $order->driver_assigned_uuid)->first() : null;

        if ($state === 'canceled' || $order->trashed() || !$driver) {
            foreach ($existing as $stop) {
                if (!in_array($stop->status, ManifestStop::DONE_STATUSES, true)) {
                    $this->removeStop($stop, $source, $state === 'canceled' ? 'order_canceled' : ($order->trashed() ? 'order_deleted' : 'order_unassigned'));
                }
            }

            return null;
        }

        // Reassigned: what is still to do comes off the other driver's route.
        $mine = collect();
        foreach ($existing as $stop) {
            if ($stop->manifest?->driver_uuid === $driver->uuid) {
                $mine->push($stop);
            } elseif (!in_array($stop->status, ManifestStop::DONE_STATUSES, true)) {
                $this->removeStop($stop, $source, 'order_reassigned');
            }
        }

        $points = $this->pointsFor($order);
        if (!$points) {
            return $mine->first()?->manifest;
        }

        $target = $mine->first(fn ($stop) => in_array($stop->manifest?->status, Manifest::OPEN_STATUSES, true))?->manifest
            ?? $mine->first()?->manifest;
        if ($target && $target->status === 'completed' && $target->scheduled_date && $target->scheduled_date->toDateString() < static::today($driver)) {
            // A finished route of an earlier day is history, not where today's work goes.
            $target = null;
        }

        $have = $mine->keyBy(fn ($stop) => static::stopKey($stop));
        $done = $sync->doneKeys($order, $points);

        $missing = array_values(array_filter($points, fn ($point) => !$have->has($point['key']) && empty($done[$point['key']])));
        $wanted  = array_flip(array_column($points, 'key'));

        $changed = false;
        foreach ($mine as $stop) {
            if ($stop->status === 'pending' && !isset($wanted[static::stopKey($stop)]) && $stop->role !== ManifestStopRole::RETURN) {
                $this->removeStop($stop, $source, 'point_removed', false);
                $changed = $stop->manifest;
            }
        }

        if ($missing) {
            $target ??= $this->openFor($driver, static::dayFor($order, $driver), true, $order->company_uuid, $source);
            $this->appendStops($target, $order, $missing, $source);
        }

        if ($changed instanceof Manifest) {
            $this->settle($changed);
        }

        $sync->syncOrder($order, ManifestEvents::SOURCE_ORDER_FLOW);

        return $target;
    }

    /**
     * Append an order's points to the end of a manifest.
     *
     * @param array $points from pointsFor()
     */
    public function appendStops(Manifest $manifest, ?Order $order, array $points, string $source, ?string $addedBy = null): Collection
    {
        // An order's points are never the driver's own stops, even when the driver's action
        // (taking an offer) put the order on the route: only stops a driver adds are theirs.
        $addedBy ??= match ($order ? ($source === ManifestEvents::SOURCE_DRIVER ? ManifestEvents::SOURCE_SYSTEM : $source) : $source) {
            ManifestEvents::SOURCE_DRIVER       => ManifestStop::ADDED_BY_DRIVER,
            ManifestEvents::SOURCE_DISPATCH     => ManifestStop::ADDED_BY_DISPATCH,
            ManifestEvents::SOURCE_ORCHESTRATOR => ManifestStop::ADDED_BY_ORCHESTRATOR,
            default                             => ManifestStop::ADDED_BY_SYSTEM,
        };

        $sequence = (int) ManifestStop::where('manifest_uuid', $manifest->uuid)->max('sequence');
        $created  = collect();
        foreach ($points as $point) {
            $stop = ManifestStop::create([
                'manifest_uuid'      => $manifest->uuid,
                'order_uuid'         => $order?->uuid,
                'place_uuid'         => $point['place_uuid'] ?? null,
                'waypoint_uuid'      => $point['waypoint_uuid'] ?? null,
                'kind'               => $point['kind'] ?? ManifestStop::KIND_ORDER_POINT,
                'role'               => $point['role'] ?? null,
                'label'              => $point['label'] ?? null,
                'planned_duration_s' => $point['planned_duration_s'] ?? null,
                'added_by'           => $addedBy,
                'status'             => 'pending',
                'sequence'           => ++$sequence,
            ]);
            $created->push($stop);
        }

        if ($created->isNotEmpty()) {
            $manifest->reopen();
            $manifest->bumpRevision();
            foreach ($created as $stop) {
                ManifestEvents::record($manifest, ManifestEvents::TYPE_STOP_ADDED, $source, $stop, null, ManifestEvents::snapshot($stop));
            }
            if ($order && !$order->manifest_uuid) {
                Order::withoutEvents(fn () => Order::where('uuid', $order->uuid)->update(['manifest_uuid' => $manifest->uuid]));
            }
            $manifest->recount();
        }

        return $created;
    }

    /**
     * Take a stop off its manifest (soft delete), with an event. Settles the manifest
     * (sequence, revision, count, completion) unless the caller will.
     */
    public function removeStop(ManifestStop $stop, string $source, string $reason, bool $settle = true): void
    {
        $manifest = $stop->manifest;
        $before   = ManifestEvents::snapshot($stop);
        $stop->delete();

        if ($manifest) {
            ManifestEvents::record($manifest, ManifestEvents::TYPE_STOP_REMOVED, $source, $stop, $before, null, ['meta' => ['reason' => $reason]]);
            if ($settle) {
                $this->settle($manifest);
            }
        }
    }

    /** After stops came off: dense sequence, new revision, count, maybe complete. */
    public function settle(Manifest $manifest): void
    {
        $this->compact($manifest);
        $manifest->bumpRevision();
        $manifest->recount();

        // A route this builder made and nobody started, left with nothing on it, is not a route.
        if ((int) $manifest->stop_count === 0 && in_array($manifest->status, [Manifest::STATUS_DRAFT, Manifest::STATUS_PUBLISHED], true) && data_get($manifest->meta, 'origin') === 'auto') {
            ManifestEvents::record($manifest, ManifestEvents::TYPE_STATUS, ManifestEvents::SOURCE_SYSTEM, null, ['status' => $manifest->status], ['status' => 'deleted'], ['meta' => ['reason' => 'empty']]);
            $manifest->delete();

            return;
        }

        $manifest->checkAndAutoComplete();
    }

    /** Renumber a manifest's stops 1..n in their current order. */
    public function compact(Manifest $manifest): void
    {
        $stops = ManifestStop::where('manifest_uuid', $manifest->uuid)->orderBy('sequence')->orderBy('created_at')->get(['uuid', 'sequence']);
        $n     = 0;
        foreach ($stops as $stop) {
            $n++;
            if ((int) $stop->sequence !== $n) {
                ManifestStop::withoutEvents(fn () => ManifestStop::where('uuid', $stop->uuid)->update(['sequence' => $n]));
            }
        }
    }

    /* -- A driver's day ---------------------------------------------------------------- */

    /**
     * Today's manifest for a driver, built from the orders they hold when it has not been
     * yet (`GET drivers/{id}/manifests?ensure=today`). Null when they have no work today.
     */
    public function ensureDay(Driver $driver, ?string $date = null, string $source = ManifestEvents::SOURCE_SYSTEM): ?Manifest
    {
        $date ??= static::today($driver);
        $tz    = static::timezoneOf($driver);
        $end   = Carbon::createFromFormat('Y-m-d', $date, $tz)->endOfDay()->utc();

        $orders = Order::where('company_uuid', $driver->company_uuid)
            ->where('driver_assigned_uuid', $driver->uuid)
            ->whereNotIn('status', static::TERMINAL_STATUSES)
            ->where(fn ($query) => $query->whereNull('scheduled_at')->orWhere('scheduled_at', '<=', $end))
            ->orderBy('created_at')
            ->limit(200)
            ->get();

        foreach ($orders as $order) {
            if (ManifestStopSync::make()->finishedState($order) === null) {
                $this->placeOrder($order, $source);
            }
        }

        $manifest = $this->openFor($driver, $date, false);
        if (!$manifest) {
            return null;
        }

        // Stops of orders that left this driver, finished or were canceled behind its back.
        $held = $orders->pluck('uuid')->flip();
        $gone = ManifestStop::where('manifest_uuid', $manifest->uuid)
            ->whereNotNull('order_uuid')
            ->whereIn('status', ['pending', 'arrived'])
            ->pluck('order_uuid')
            ->unique()
            ->reject(fn ($uuid) => $held->has($uuid));
        foreach ($gone as $orderUuid) {
            $order = Order::withTrashed()->where('uuid', $orderUuid)->first();
            if ($order) {
                $this->placeOrder($order, $source);
            }
        }

        ManifestStopSync::make()->syncManifest($manifest);

        return $manifest->fresh();
    }

    /**
     * The driver went online, or opened their route: today's manifest is made sure of and,
     * when it was published, becomes active. A draft stays the dispatcher's.
     */
    public function activateToday(Driver $driver, string $source = ManifestEvents::SOURCE_DRIVER): ?Manifest
    {
        try {
            $manifest = $this->ensureDay($driver, null, $source);
            if ($manifest) {
                $this->activate($manifest, $source);
            }

            return $manifest;
        } catch (\Throwable $e) {
            Log::warning('Today\'s manifest could not be made active', ['driver' => $driver->public_id, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /** published → active, with an event. */
    public function activate(Manifest $manifest, string $source = ManifestEvents::SOURCE_DRIVER): Manifest
    {
        if ($manifest->status === Manifest::STATUS_PUBLISHED) {
            $manifest->activate();
            ManifestEvents::record($manifest, ManifestEvents::TYPE_STATUS, $source, null, ['status' => Manifest::STATUS_PUBLISHED], ['status' => 'active']);
        }

        return $manifest;
    }

    /* -- For other features ------------------------------------------------------------ */

    /**
     * The order is going back: a return stop at the end of the route that holds its stops
     * (the return place, else the pickup). Kept once: a second call changes nothing.
     */
    public function addReturnStop(Order $order, string $source = ManifestEvents::SOURCE_ORDER_FLOW): ?ManifestStop
    {
        $payload = $order->payload_uuid ? Payload::where('uuid', $order->payload_uuid)->first() : null;
        $place   = $payload?->return_uuid ?: $payload?->pickup_uuid;
        $driver  = $order->driver_assigned_uuid ? Driver::where('uuid', $order->driver_assigned_uuid)->first() : null;
        if (!$place || !$driver) {
            return null;
        }

        $held = ManifestStop::where('order_uuid', $order->uuid)
            ->whereHas('manifest', fn ($query) => $query->where('driver_uuid', $driver->uuid)->whereIn('status', [...Manifest::OPEN_STATUSES, 'completed']))
            ->with('manifest')
            ->orderByDesc('created_at')
            ->get();

        $already = $held->first(fn ($stop) => $stop->role === ManifestStopRole::RETURN && !in_array($stop->status, ManifestStop::DONE_STATUSES, true));
        if ($already) {
            return $already;
        }

        $manifest = $held->first()?->manifest ?? $this->openFor($driver, static::today($driver), true, $order->company_uuid, $source);

        return $this->appendStops($manifest, $order, [$this->point(ManifestStopRole::RETURN, $place)], $source)->first();
    }

    /**
     * Send a stop to the end of its route, still to do (a failed delivery to try later).
     */
    public function moveToEnd(ManifestStop $stop, string $source = ManifestEvents::SOURCE_ORDER_FLOW, array $meta = []): ManifestStop
    {
        $manifest = $stop->manifest;
        $before   = ManifestEvents::snapshot($stop);
        $last     = (int) ManifestStop::where('manifest_uuid', $stop->manifest_uuid)->max('sequence');

        $stop->sequence = $last + 1;
        $stop->status   = 'pending';
        if ($meta) {
            $stop->meta = array_merge((array) ($stop->meta ?? []), $meta);
        }
        $stop->save();

        if ($manifest) {
            $this->compact($manifest);
            $manifest->bumpRevision();
            $manifest->reopen();
            $stop->refresh();
            ManifestEvents::record($manifest, ManifestEvents::TYPE_STOP_MOVED, $source, $stop, $before, ManifestEvents::snapshot($stop), ['meta' => $meta ?: null]);
        }

        return $stop;
    }

    /* -- Backfill ---------------------------------------------------------------------- */

    /**
     * Rebuild a manifest made with one drop-off stop per order into one stop per point,
     * keeping the orders in the sequence they had. Returns the number of stops added.
     */
    public function rebuild(Manifest $manifest, string $source = ManifestEvents::SOURCE_BACKFILL): int
    {
        $stops = ManifestStop::where('manifest_uuid', $manifest->uuid)->orderBy('sequence')->get();
        if ($stops->isEmpty() || $stops->every(fn ($stop) => $stop->role !== null)) {
            return 0;
        }

        $sequence = 0;
        $added    = 0;
        $seen     = [];
        foreach ($stops as $stop) {
            if (!$stop->order_uuid || isset($seen[$stop->order_uuid]) || $stop->role !== null) {
                if ($stop->role === null && !$stop->order_uuid) {
                    $stop->kind = $stop->kind ?: 'custom';
                }
                $stop->sequence = ++$sequence;
                $stop->save();
                continue;
            }
            $seen[$stop->order_uuid] = true;

            $order  = Order::withTrashed()->where('uuid', $stop->order_uuid)->first();
            $points = $order ? $this->pointsFor($order) : [];
            if (!$points) {
                $stop->fill(['kind' => ManifestStop::KIND_ORDER_POINT, 'role' => ManifestStopRole::DROPOFF, 'added_by' => $stop->added_by ?? ManifestStop::ADDED_BY_ORCHESTRATOR, 'sequence' => ++$sequence])->save();
                continue;
            }

            // The legacy row stands for the matching point, else the order's last one.
            $legacyKey = static::stopKey($stop);
            $keys      = array_column($points, 'key');
            if (!in_array($legacyKey, $keys, true)) {
                $legacyKey = end($keys);
            }

            foreach ($points as $point) {
                if ($point['key'] === $legacyKey) {
                    $stop->fill([
                        'kind'               => ManifestStop::KIND_ORDER_POINT,
                        'role'               => $point['role'],
                        'place_uuid'         => $point['place_uuid'],
                        'waypoint_uuid'      => $point['waypoint_uuid'],
                        'planned_duration_s' => $point['planned_duration_s'],
                        'added_by'           => $stop->added_by ?? ManifestStop::ADDED_BY_ORCHESTRATOR,
                        'sequence'           => ++$sequence,
                    ])->save();
                    continue;
                }

                $new = ManifestStop::create([
                    'manifest_uuid'      => $manifest->uuid,
                    'order_uuid'         => $order->uuid,
                    'place_uuid'         => $point['place_uuid'],
                    'waypoint_uuid'      => $point['waypoint_uuid'],
                    'kind'               => ManifestStop::KIND_ORDER_POINT,
                    'role'               => $point['role'],
                    'planned_duration_s' => $point['planned_duration_s'],
                    'added_by'           => ManifestStop::ADDED_BY_ORCHESTRATOR,
                    'status'             => 'pending',
                    'sequence'           => ++$sequence,
                ]);
                ManifestEvents::record($manifest, ManifestEvents::TYPE_STOP_ADDED, $source, $new, null, ManifestEvents::snapshot($new));
                $added++;
            }
        }

        $manifest->bumpRevision();
        $manifest->recount();
        ManifestEvents::record($manifest, ManifestEvents::TYPE_REBUILT, $source, null, ['stops' => $stops->count()], ['stops' => $stops->count() + $added]);

        ManifestStopSync::make()->syncManifest($manifest, $source);

        return $added;
    }
}
