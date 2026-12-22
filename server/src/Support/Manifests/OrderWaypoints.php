<?php

namespace Fleetbase\FleetOps\Support\Manifests;

use Fleetbase\FleetOps\Models\Entity;
use Fleetbase\FleetOps\Models\Manifest;
use Fleetbase\FleetOps\Models\ManifestStop;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\Place;
use Fleetbase\FleetOps\Models\ServiceArea;
use Fleetbase\FleetOps\Models\Waypoint;
use Fleetbase\FleetOps\Support\ManifestStopRole;
use Fleetbase\LaravelMysqlSpatial\Types\Point;
use Illuminate\Support\Facades\Log;

/**
 * A waypoint a driver adds to one of their orders (Navigator, "Add a waypoint", one modal):
 * a pickup or a drop-off, with the order's items left or collected there, new items, a
 * customer and a note.
 *
 *   - where it may go on the route (bounds()): never before the order's pickup still to do
 *     (a drop-off also never before a pickup waypoint of its order still to do), never after
 *     the order's drop-off or return still to do; the gaps outside are refused with a reason;
 *   - whether it must go to dispatch even when the organisation lets it apply at once: the
 *     place is outside every service area the organisation drew, or dispatch locked the
 *     order's waypoints (lockedByDispatch(), outsideServiceArea());
 *   - applying it (apply()): added to the order's waypoints where it falls among the order's
 *     own points on the route, placed on the route at the chosen gap, and marked as the
 *     driver's (`added_by: driver`, `meta.driver_added`), so the driver can take it off again
 *     (undo()) until they arrive at it.
 */
class OrderWaypoints
{
    public const ROLES = ['pickup', 'dropoff'];

    public static function make(): static
    {
        return app(static::class);
    }

    protected static function isFixed(ManifestStop $stop): bool
    {
        return in_array($stop->status, [...ManifestStop::DONE_STATUSES, 'arrived'], true);
    }

    /** The manifest's stops in their order. */
    protected function stops(Manifest $manifest): array
    {
        return ManifestStop::where('manifest_uuid', $manifest->uuid)->orderBy('sequence')->orderBy('created_at')->with('place')->get()->all();
    }

    /**
     * Where among the stops still to do a new waypoint of `$order` with `$role` may go:
     * positions `min`..`max`, with the stop that bounds each side and why.
     *
     * @return array{min: int, max: int, min_stop: ?ManifestStop, max_stop: ?ManifestStop, min_reason: ?string, max_reason: ?string}
     */
    public function bounds(Manifest $manifest, Order $order, string $role): array
    {
        $rest  = array_values(array_filter($this->stops($manifest), fn ($stop) => !static::isFixed($stop)));
        $types = $order->payload_uuid ? Waypoint::where('payload_uuid', $order->payload_uuid)->pluck('type', 'uuid')->all() : [];

        $min     = 0;
        $max     = count($rest);
        $minStop = $maxStop = null;
        foreach ($rest as $index => $stop) {
            if ($stop->order_uuid !== $order->uuid) {
                continue;
            }
            $pickup = $stop->role === ManifestStopRole::PICKUP
                || ($role === 'dropoff' && $stop->waypoint_uuid && ($types[$stop->waypoint_uuid] ?? null) === 'pickup');
            if ($pickup) {
                $min     = $index + 1;
                $minStop = $stop;
            }
            if (in_array($stop->role, [ManifestStopRole::DROPOFF, ManifestStopRole::RETURN], true) && $maxStop === null) {
                $max     = $index;
                $maxStop = $stop;
            }
        }
        if ($min > $max) {
            $max     = count($rest);
            $maxStop = null;
        }

        return [
            'min'        => $min,
            'max'        => $max,
            'min_stop'   => $minStop,
            'max_stop'   => $maxStop,
            // A drop-off before the pickup; anything before the order's start.
            'min_reason' => $minStop ? 'pickup_first' : null,
            // Anything after the order's last point.
            'max_reason' => $maxStop ? 'order_ends_there' : null,
        ];
    }

    /** Whether dispatch locked one of the order's waypoints still to do: the order's waypoints are dispatch's. */
    public function lockedByDispatch(Manifest $manifest, Order $order): bool
    {
        foreach ($this->stops($manifest) as $stop) {
            if ($stop->order_uuid === $order->uuid && !static::isFixed($stop) && $stop->locked && ManifestPins::lockedBy($stop) === ManifestPins::BY_DISPATCH) {
                return true;
            }
        }

        return false;
    }

    /**
     * When the organisation drew service areas and the point is in none of them: the name of
     * the one (or the first) it serves. Null when it is inside one, or there are none.
     */
    public function outsideServiceArea(Point $point, string $companyUuid): ?array
    {
        try {
            $areas = ServiceArea::where('company_uuid', $companyUuid)->whereNotNull('border')->where(fn ($q) => $q->whereNull('status')->orWhere('status', 'active'));
            if (!(clone $areas)->exists()) {
                return null;
            }
            $wkt    = sprintf('POINT(%s %s)', $point->getLng(), $point->getLat());
            $inside = (clone $areas)->whereRaw('ST_Contains(`border`, ST_GeomFromText(?))', [$wkt])->exists();
            if ($inside) {
                return null;
            }
            $first = (clone $areas)->orderBy('created_at')->first(['uuid', 'public_id', 'name']);

            return ['id' => $first?->public_id, 'name' => $first?->name];
        } catch (\Throwable $e) {
            Log::info('The service area check could not be made.', ['error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * The order's items named by id (public id or uuid). Unknown ids are left out.
     *
     * @return Entity[]
     */
    public function itemsOf(Order $order, array $ids): array
    {
        $ids = array_values(array_filter($ids, 'is_string'));
        if (!$ids || !$order->payload_uuid) {
            return [];
        }

        return Entity::where('payload_uuid', $order->payload_uuid)->where(fn ($q) => $q->whereIn('public_id', $ids)->orWhereIn('uuid', $ids))->get()->all();
    }

    /**
     * The customer for the new waypoint, when it is the order's customer or the customer of
     * one of its waypoints (the app's Contact tab offers only those): [uuid, type].
     */
    public function customerOf(Order $order, ?string $id): ?array
    {
        if (!is_string($id) || $id === '') {
            return null;
        }
        $candidates = [];
        if ($order->customer_uuid) {
            $candidates[] = [$order->customer_uuid, $order->customer_type];
        }
        if ($order->payload_uuid) {
            foreach (Waypoint::where('payload_uuid', $order->payload_uuid)->whereNotNull('customer_uuid')->get(['customer_uuid', 'customer_type']) as $w) {
                $candidates[] = [$w->customer_uuid, $w->getRawOriginal('customer_type')];
            }
        }
        foreach ($candidates as [$uuid, $type]) {
            $model = is_string($type) && class_exists($type) ? $type : \Fleetbase\FleetOps\Models\Contact::class;
            try {
                $match = $model::where('uuid', $uuid)->where(fn ($q) => $q->where('public_id', $id)->orWhere('uuid', $id))->exists();
            } catch (\Throwable) {
                $match = false;
            }
            if ($match) {
                return [$uuid, $model];
            }
        }

        return null;
    }

    /**
     * Add the waypoint to the order and put it on the route at `$position` among the stops
     * still to do (null: where the builder puts it, at the end of the order's waypoints).
     *
     * @param array{role?: string, items?: array, new_items?: array, customer?: ?array, note?: ?string} $input
     */
    public function apply(Manifest $manifest, Order $order, Place $place, array $input, ?int $position, string $by, array $meta = []): ?ManifestStop
    {
        $payload = $order->payload;
        if (!$payload) {
            return null;
        }
        $role  = in_array($input['role'] ?? null, static::ROLES, true) ? $input['role'] : 'dropoff';
        $all   = $this->stops($manifest);
        $fixed = array_values(array_filter($all, fn ($stop) => static::isFixed($stop)));
        $rest  = array_values(array_filter($all, fn ($stop) => !static::isFixed($stop)));
        if ($position !== null) {
            $position = max(0, min($position, count($rest)));
        }

        // Where it goes among the order's own waypoints: after those the route reaches first.
        $existing = Waypoint::where('payload_uuid', $payload->uuid)->orderBy('order')->orderBy('created_at')->get();
        $index    = $existing->count();
        if ($position !== null) {
            $ahead = array_flip(array_filter(array_map(fn ($s) => $s->order_uuid === $order->uuid ? $s->waypoint_uuid : null, [...$fixed, ...array_slice($rest, 0, $position)])));
            $index = $existing->filter(fn ($w) => isset($ahead[$w->uuid]))->count();
        }

        $customer = $input['customer'] ?? null;
        $list     = $existing->map(fn ($w) => ['place_uuid' => $w->place_uuid, 'type' => $w->type ?: 'dropoff', 'customer_uuid' => $w->customer_uuid])->values()->all();
        array_splice($list, $index, 0, [array_filter(['place_uuid' => $place->uuid, 'type' => $role, 'customer_uuid' => $customer[0] ?? null])]);
        $payload->updateWaypoints($list);

        $new = Waypoint::where('payload_uuid', $payload->uuid)->where('place_uuid', $place->uuid)->orderByDesc('created_at')->first();
        if (!$new) {
            return null;
        }
        $note = $input['note'] ?? null;
        $set  = array_filter(['notes' => $note, 'type' => $role], fn ($v) => $v !== null);
        if ($customer && $customer[1] !== \Fleetbase\FleetOps\Models\Contact::class) {
            $set['customer_uuid'] = $customer[0];
            $set['customer_type'] = $customer[1];
        }
        Waypoint::where('uuid', $new->uuid)->update($set);

        // The items left (or collected) here.
        $items        = $this->itemsOf($order, (array) ($input['items'] ?? []));
        $destinations = [];
        if ($role === 'dropoff') {
            $entities = Entity::where('payload_uuid', $payload->uuid)->get(['uuid', 'public_id', 'destination_uuid']);
            $chosen   = array_flip(array_map(fn ($e) => $e->uuid, $items));
            $anyBound = $entities->contains(fn ($e) => !empty($e->destination_uuid));
            foreach ($entities as $entity) {
                if (isset($chosen[$entity->uuid])) {
                    $destinations[$entity->uuid] = $entity->destination_uuid;
                    Entity::where('uuid', $entity->uuid)->update(['destination_uuid' => $place->uuid]);
                } elseif (!$anyBound && $items && $payload->dropoff_uuid) {
                    // Binding one item to a place makes every item bound: the rest stay with the order's drop-off.
                    $destinations[$entity->uuid] = null;
                    Entity::where('uuid', $entity->uuid)->update(['destination_uuid' => $payload->dropoff_uuid]);
                }
            }
        }

        // New items, photographed or scanned at the waypoint.
        $created = [];
        foreach (array_slice((array) ($input['new_items'] ?? []), 0, 20) as $item) {
            if (!is_array($item)) {
                continue;
            }
            try {
                $entity = Entity::create(array_filter([
                    'company_uuid'     => $order->company_uuid,
                    'payload_uuid'     => $payload->uuid,
                    'name'             => is_string($item['name'] ?? null) && trim($item['name']) !== '' ? mb_substr(trim($item['name']), 0, 120) : 'New item',
                    'internal_id'      => is_string($item['code'] ?? null) ? mb_substr($item['code'], 0, 120) : null,
                    'photo_uuid'       => $item['photo_uuid'] ?? null,
                    'destination_uuid' => $role === 'dropoff' ? $place->uuid : null,
                    'meta'             => array_filter(['added_by_driver' => true, 'code' => $item['code'] ?? null, 'collected_at_waypoint' => $role === 'pickup' ? $new->public_id : null]),
                ], fn ($v) => $v !== null));
                $created[] = $entity->uuid;
            } catch (\Throwable $e) {
                Log::warning('A new item could not be added to an order.', ['order' => $order->public_id, 'error' => $e->getMessage()]);
            }
        }

        // The builder puts the new point on the driver's route (at the end) ...
        ManifestBuilder::make()->placeOrder($order->fresh(), $by);
        $manifest = $manifest->fresh() ?? $manifest;
        $stop     = ManifestStop::where('manifest_uuid', $manifest->uuid)->where('waypoint_uuid', $new->uuid)->first()
            ?? ManifestStop::where('order_uuid', $order->uuid)->where('waypoint_uuid', $new->uuid)->first();
        if (!$stop) {
            return null;
        }

        // ... and moves to the gap that was chosen, else right after the point it follows on the order.
        $now   = $this->stops(Manifest::where('uuid', $stop->manifest_uuid)->first() ?? $manifest);
        $ids   = array_values(array_map(fn ($s) => $s->public_id, array_filter($now, fn ($s) => $s->uuid !== $stop->uuid)));
        $after = null;
        if ($position !== null) {
            $after = $position > 0 ? ($rest[$position - 1] ?? null) : (end($fixed) ?: null);
        } else {
            foreach ($now as $s) {
                if ($s->uuid !== $stop->uuid && $s->order_uuid === $order->uuid && $s->waypoint_uuid && isset(array_flip(array_slice($existing->pluck('uuid')->all(), 0, $index))[$s->waypoint_uuid])) {
                    $after = $s;
                }
            }
        }
        $at = $after ? array_search($after->public_id, $ids, true) : false;
        $at = $at === false ? count(array_filter($now, fn ($s) => $s->uuid !== $stop->uuid && static::isFixed($s))) : $at + 1;
        array_splice($ids, $at, 0, [$stop->public_id]);
        $target = Manifest::where('uuid', $stop->manifest_uuid)->first();
        if ($target && $ids !== array_map(fn ($s) => $s->public_id, $now)) {
            $sequencer           = ManifestSequencer::make();
            [$ordered, $refusal] = $sequencer->validate($target, $ids, ['dispatch' => true]);
            if ($ordered) {
                $sequencer->apply($target, $ordered, $by, ManifestSequencer::SOURCE_MANUAL, null, array_filter(array_merge(['order_waypoint' => true], $meta), fn ($v) => $v !== null));
            } else {
                Log::info('An added order waypoint stays where the builder put it.', ['manifest' => $target->public_id, 'refusal' => $refusal]);
            }
        }

        $stopMeta = array_merge((array) ($stop->meta ?? []), array_filter([
            'driver_added'      => $by === ManifestEvents::SOURCE_DRIVER ?: null,
            'waypoint_type'     => $role,
            'items'             => array_map(fn ($e) => $e->public_id, $items) ?: null,
            'item_destinations' => $destinations ?: null,
            'new_items'         => $created ?: null,
            'note'              => $note,
        ], fn ($v) => $v !== null), $meta);
        ManifestStop::withoutEvents(fn () => ManifestStop::where('uuid', $stop->uuid)->update([
            'added_by' => $by === ManifestEvents::SOURCE_DRIVER ? ManifestStop::ADDED_BY_DRIVER : ($by === ManifestEvents::SOURCE_DISPATCH ? ManifestStop::ADDED_BY_DISPATCH : $stop->added_by),
            'meta'     => json_encode($stopMeta),
        ]));

        return $stop->fresh();
    }

    /** Whether a driver may take this order waypoint off again: one they added at once, still to do. */
    public static function isDriversOwn(ManifestStop $stop): bool
    {
        return $stop->order_uuid && $stop->waypoint_uuid && $stop->added_by === ManifestStop::ADDED_BY_DRIVER && (bool) data_get($stop->meta, 'driver_added');
    }

    /**
     * Take an order waypoint the driver added back off: off the order (its items go back
     * where they were bound, new items go), and so off the route.
     */
    public function undo(ManifestStop $stop, string $by): ?Manifest
    {
        $order    = Order::where('uuid', $stop->order_uuid)->first();
        $manifest = Manifest::where('uuid', $stop->manifest_uuid)->first();
        $payload  = $order?->payload;
        if (!$order || !$payload) {
            ManifestBuilder::make()->removeStop($stop, $by, 'driver_removed');

            return $manifest?->fresh();
        }

        $meta = (array) ($stop->meta ?? []);
        foreach ((array) ($meta['item_destinations'] ?? []) as $uuid => $destination) {
            Entity::where('uuid', $uuid)->where('payload_uuid', $payload->uuid)->update(['destination_uuid' => $destination]);
        }
        foreach ((array) ($meta['new_items'] ?? []) as $uuid) {
            Entity::where('uuid', $uuid)->where('payload_uuid', $payload->uuid)->first()?->delete();
        }

        $list = Waypoint::where('payload_uuid', $payload->uuid)->where('uuid', '!=', $stop->waypoint_uuid)->orderBy('order')->orderBy('created_at')->get()
            ->map(fn ($w) => ['place_uuid' => $w->place_uuid, 'type' => $w->type ?: 'dropoff', 'customer_uuid' => $w->customer_uuid])->values()->all();
        $payload->updateWaypoints($list);

        // The builder takes the point that is gone off the route.
        ManifestBuilder::make()->placeOrder($order->fresh(), $by);
        if (ManifestStop::where('uuid', $stop->uuid)->exists()) {
            ManifestBuilder::make()->removeStop($stop->fresh() ?? $stop, $by, 'driver_removed');
        }

        $manifest = $manifest ? Manifest::where('uuid', $manifest->uuid)->first() : null;
        if ($manifest) {
            ManifestSequencer::make()->recompute($manifest);
        }

        return $manifest;
    }
}
