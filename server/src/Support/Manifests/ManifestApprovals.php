<?php

namespace Fleetbase\FleetOps\Support\Manifests;

use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Manifest;
use Fleetbase\FleetOps\Models\ManifestEvent;
use Fleetbase\FleetOps\Models\ManifestStop;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\Place;
use Fleetbase\FleetOps\Models\Waypoint;
use Fleetbase\FleetOps\Notifications\RouteProposalDecided;
use Fleetbase\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Dispatch's approval queue: the changes drivers proposed to their routes.
 *
 * A proposal is a `proposed` manifest event with `meta.status: pending` (written by
 * ManifestSequencer::propose, ManifestStops::propose and the order waypoint request).
 * `changeOf()` tells them apart:
 *
 *   sequence        a new order of waypoints (`after.stops`), from a drag or an optimise
 *   pin             "Do this one next" (`meta.pinned`): the new order, and the driver's pin
 *   stop_added      a stop of the driver's own (`after.stop`: kind, label, place, position)
 *   order_waypoint  a waypoint on a customer's order (`after`: order, place, after_waypoint, note)
 *
 * Approving applies it — a sequence made against an older route is checked again against
 * the route as it is now, and applied when it still holds — and declining leaves the route
 * as it is. Either way the event records the decision, who made it and when, the manifest's
 * `meta.pending_proposal` is cleared, and the driver is told (push, socket, their list).
 */
class ManifestApprovals
{
    public static function make(): static
    {
        return app(static::class);
    }

    /** Pending proposals of a company (optionally one manifest, or the manifests of one day). */
    public static function pendingQuery(?string $companyUuid, ?Manifest $manifest = null)
    {
        $query = ManifestEvent::where('type', 'proposed')
            ->where('meta->status', 'pending')
            ->orderBy('created_at');
        if ($manifest) {
            $query->where('manifest_uuid', $manifest->uuid);
        } else {
            $query->where('company_uuid', $companyUuid);
        }

        return $query;
    }

    public static function pendingCount(Manifest $manifest): int
    {
        try {
            return static::pendingQuery($manifest->company_uuid, $manifest)->count();
        } catch (\Throwable) {
            return 0;
        }
    }

    /** Pending counts keyed by manifest uuid. */
    public static function pendingCounts(array $manifestUuids): array
    {
        if (!$manifestUuids) {
            return [];
        }

        return ManifestEvent::where('type', 'proposed')
            ->where('meta->status', 'pending')
            ->whereIn('manifest_uuid', $manifestUuids)
            ->selectRaw('manifest_uuid, COUNT(*) as n')
            ->groupBy('manifest_uuid')
            ->pluck('n', 'manifest_uuid')
            ->map(fn ($n) => (int) $n)
            ->all();
    }

    /**
     * A proposal as the console shows it: who, what, when, and the detail of the change
     * (the waypoints before and after, the stop to add, the order and place).
     */
    public function present(ManifestEvent $event): array
    {
        $row      = ManifestHistory::row($event);
        $manifest = $event->manifest;
        $after    = (array) ($event->after ?? []);
        $change   = ManifestHistory::changeOf($event);
        $detail   = [];

        if ($change === 'sequence' || $change === 'pin') {
            $ids    = array_values(array_unique([...((array) data_get($event->before, 'stops', [])), ...((array) data_get($event->after, 'stops', []))]));
            $stops  = ManifestStop::whereIn('public_id', $ids)->withTrashed()->with('place')->get()->keyBy('public_id');
            $named  = fn ($list) => array_map(fn ($id) => ['id' => $id, 'name' => isset($stops[$id]) ? ManifestPins::nameOf($stops[$id]) : $id, 'status' => $stops[$id]->status ?? null], (array) $list);
            $detail = [
                'before'        => $named(data_get($event->before, 'stops', [])),
                'after'         => $named(data_get($event->after, 'stops', [])),
                'before_totals' => data_get($event->before, 'totals'),
                'after_totals'  => data_get($event->after, 'totals'),
                'pinned'        => data_get($event->meta, 'pinned'),
                'stale'         => $manifest && (int) $event->revision !== (int) $manifest->revision,
            ];
        } elseif ($change === 'stop_added') {
            $stop   = (array) ($after['stop'] ?? []);
            $place  = !empty($stop['place']) ? Place::where('uuid', $stop['place'])->first() : null;
            $detail = [
                'kind'               => $stop['kind'] ?? null,
                'label'              => $stop['label'] ?? null,
                'planned_duration_s' => $stop['planned_duration_s'] ?? null,
                'place'              => $place ? ['id' => $place->public_id, 'name' => $place->name, 'address' => $place->address, 'location' => static::locationOf($place)] : null,
                'after_stop_id'      => $stop['after_stop_id'] ?? null,
                'position'           => $stop['position'] ?? null,
            ];
        } elseif ($change === 'order_waypoint') {
            $order  = !empty($after['order']) ? Order::where('uuid', $after['order'])->with('trackingNumber')->first() : null;
            $place  = !empty($after['place']) ? Place::where('uuid', $after['place'])->first() : null;
            $detail = [
                'order'          => $order ? ['id' => $order->public_id, 'tracking_number' => $order->trackingNumber?->tracking_number] : ['id' => $after['order_id'] ?? null],
                'place'          => $place ? ['id' => $place->public_id, 'name' => $place->name, 'address' => $place->address, 'location' => static::locationOf($place)] : null,
                'after_waypoint' => $after['after_waypoint'] ?? null,
                'after_stop_id'  => $after['after_stop_id'] ?? null,
                'role'           => $after['role'] ?? null,
                'items'          => $after['items'] ?? [],
                'new_items'      => count((array) ($after['new_items'] ?? [])),
                'note'           => $after['note'] ?? null,
                'why'            => data_get($event->meta, 'why'),
            ];
        }

        $driver = $manifest?->driver_uuid ? Driver::where('uuid', $manifest->driver_uuid)->withoutGlobalScopes()->first() : null;

        return array_merge($row, [
            'manifest_id' => $manifest?->public_id,
            'driver'      => $driver ? ['id' => $driver->public_id, 'name' => $driver->name] : null,
            'change'      => $change,
            'detail'      => $detail,
        ]);
    }

    /** What the driver's app shows as "Waiting for dispatch to approve". */
    public static function forDriver(Manifest $manifest): array
    {
        try {
            $events = static::pendingQuery($manifest->company_uuid, $manifest)->get();
            $names  = ManifestHistory::namesFor($events->all());

            return $events->map(function (ManifestEvent $event) use ($names) {
                $change = ManifestHistory::changeOf($event);
                $after  = (array) ($event->after ?? []);
                $stop   = (array) ($after['stop'] ?? []);

                return array_filter([
                    'id'         => $event->uuid,
                    'change'     => $change,
                    'summary'    => ManifestHistory::summary($event, $names),
                    'created_at' => $event->created_at?->toISOString(),
                    'stop_ids'   => in_array($change, ['sequence', 'pin'], true) ? array_values((array) ($after['stops'] ?? [])) : null,
                    'moved'      => is_numeric(data_get($event->meta, 'moved')) ? (int) data_get($event->meta, 'moved') : null,
                    'pinned'     => $change === 'pin' ? data_get($event->meta, 'pinned') : null,
                    'stop'       => $change === 'stop_added' ? array_filter([
                        'kind'  => $stop['kind'] ?? null,
                        'label' => $stop['label'] ?? null,
                        'name'  => isset($stop['place']) ? ($names['places'][$stop['place']] ?? null) : null,
                    ]) : null,
                    'order'      => $change === 'order_waypoint' ? array_filter([
                        'id'              => $after['order_id'] ?? null,
                        'tracking_number' => isset($after['order']) ? ($names['orders'][$after['order']] ?? null) : null,
                        'place'           => isset($after['place']) ? ($names['places'][$after['place']] ?? null) : null,
                    ]) : null,
                ], fn ($value) => $value !== null);
            })->values()->all();
        } catch (\Throwable) {
            return [];
        }
    }

    protected static function locationOf(Place $place): ?array
    {
        $point = ManifestSequencer::pointOf($place);

        return $point ? ['latitude' => (float) $point->getLat(), 'longitude' => (float) $point->getLng()] : null;
    }

    /* -- Deciding ---------------------------------------------------------------------- */

    /**
     * Apply a proposal. Returns ['approved', Manifest] or ['refused', status, code, message].
     */
    public function approve(ManifestEvent $event): array
    {
        if ($refusal = $this->refuseIfDecided($event)) {
            return $refusal;
        }
        $manifest = Manifest::where('uuid', $event->manifest_uuid)->first();
        if (!$manifest || in_array($manifest->status, ['cancelled', 'canceled'], true)) {
            return ['refused', 409, 'manifest_closed', 'This route was cancelled or deleted; the proposal cannot be applied.'];
        }

        $change = ManifestHistory::changeOf($event);
        try {
            $result = match ($change) {
                'stop_added'     => $this->approveStop($manifest, $event),
                'order_waypoint' => $this->approveOrderWaypoint($manifest, $event),
                default          => $this->approveSequence($manifest, $event, $change === 'pin'),
            };
        } catch (\Throwable $e) {
            Log::warning('A route proposal could not be applied.', ['event' => $event->uuid, 'error' => $e->getMessage()]);

            return ['refused', 500, 'approve_failed', 'The change could not be applied. The route is unchanged.'];
        }
        if ($result[0] !== 'applied') {
            return $result;
        }

        $this->decide($manifest, $event, 'approved');

        return ['approved', $manifest->fresh() ?? $manifest];
    }

    public function decline(ManifestEvent $event, ?string $reason = null): array
    {
        if ($refusal = $this->refuseIfDecided($event)) {
            return $refusal;
        }
        $manifest = Manifest::withTrashed()->where('uuid', $event->manifest_uuid)->first();
        $this->decide($manifest, $event, 'declined', $reason);

        return ['declined', $manifest];
    }

    protected function refuseIfDecided(ManifestEvent $event): ?array
    {
        $status = data_get($event->meta, 'status');
        if ($event->type !== 'proposed') {
            return ['refused', 422, 'not_a_proposal', 'This is not a proposal.'];
        }
        if ($status !== 'pending') {
            return ['refused', 409, 'already_decided', 'This proposal was ' . ($status ?: 'decided') . ' already.'];
        }

        return null;
    }

    /** A new order of waypoints, checked against the route as it is now. */
    protected function approveSequence(Manifest $manifest, ManifestEvent $event, bool $pin): array
    {
        $proposed  = array_values(array_filter((array) data_get($event->after, 'stops', []), 'is_string'));
        $sequencer = ManifestSequencer::make();
        $stale     = (int) $event->revision !== (int) $manifest->revision;

        $current   = ManifestStop::where('manifest_uuid', $manifest->uuid)->orderBy('sequence')->get(['uuid', 'public_id', 'status']);
        $currentBy = $current->keyBy('public_id');
        // Waypoints gone since are left out; finished ones may be (validate puts them first).
        $ids = array_values(array_filter($proposed, fn ($id) => isset($currentBy[$id]) && !in_array($currentBy[$id]->status, ManifestStop::DONE_STATUSES, true)));
        // Waypoints added since the driver proposed: the proposal says nothing of them.
        $unknown = $current->filter(fn ($stop) => !in_array($stop->status, ManifestStop::DONE_STATUSES, true) && !in_array($stop->public_id, $proposed, true));
        if ($unknown->isNotEmpty()) {
            return ['refused', 409, 'proposal_stale', 'The route changed since the driver proposed this: waypoints were added. Decline it, or ask the driver to send it again.'];
        }

        [$ordered, $refusal] = $sequencer->validate($manifest, $ids);
        if (!$ordered) {
            return ['refused', $stale ? 409 : 422, $stale ? 'proposal_stale' : $refusal[0], ($stale ? 'The route changed since the driver proposed this, and the proposal no longer fits it: ' : '') . $refusal[1]];
        }

        $pinned = $pin ? ManifestStop::where('manifest_uuid', $manifest->uuid)->where('public_id', data_get($event->meta, 'pinned'))->first() : null;
        if ($pin && $pinned && ManifestPins::lockedBy($pinned) === ManifestPins::BY_DISPATCH) {
            return ['refused', 409, 'locked_by_dispatch', 'Dispatch locked that waypoint in place since; the pin no longer applies.'];
        }

        $source = (string) (data_get($event->meta, 'source') ?: ManifestSequencer::SOURCE_MANUAL);
        $meta   = ['approved_proposal' => $event->uuid, 'approved_by' => session('user') ?: null, 'stale_revision' => $stale ? (int) $event->revision : null];
        if ($pin && $pinned) {
            $meta['pinned'] = $pinned->public_id;
        }

        $changed = array_map(fn ($stop) => $stop->public_id, $ordered) !== $current->pluck('public_id')->all();
        if ($changed) {
            // Recorded as the driver's change, approved: it is their order of work.
            // Measured afresh when the route moved on since; else the proposal's own numbers.
            $sequencer->apply($manifest, $ordered, ManifestEvents::SOURCE_DRIVER, $source, null, array_filter($meta, fn ($v) => $v !== null), $stale ? ['engine' => data_get($event->meta, 'engine')] : [
                'before' => data_get($event->before, 'totals'),
                'after'  => data_get($event->after, 'totals'),
                'engine' => data_get($event->meta, 'engine'),
            ]);
            // The change is the driver's: their name on it, dispatch's approval in its meta.
            ManifestEvent::where('manifest_uuid', $manifest->uuid)->where('type', ManifestEvents::TYPE_SEQUENCED)->where('meta->approved_proposal', $event->uuid)
                ->update(['driver_uuid' => $manifest->driver_uuid]);
        }

        if ($pin && $pinned) {
            $pins = ManifestPins::make();
            DB::transaction(function () use ($pins, $manifest, $pinned) {
                foreach (ManifestStop::where('manifest_uuid', $manifest->uuid)->where('locked', true)->where('uuid', '!=', $pinned->uuid)->get() as $other) {
                    if (ManifestPins::lockedBy($other) === ManifestPins::BY_DRIVER) {
                        $pins->writeLock($other, null);
                    }
                }
                $pins->writeLock($pinned, ManifestPins::BY_DRIVER);
            });
            if (!$changed) {
                $manifest->bumpRevision();
            }
            ManifestEvents::record($manifest, ManifestPins::TYPE_STOP_PINNED, ManifestEvents::SOURCE_DRIVER, $pinned, null, ManifestEvents::snapshot($pinned->fresh() ?? $pinned), [
                'driver_uuid' => $manifest->driver_uuid,
                'meta'        => ['locked_by' => ManifestPins::BY_DRIVER, 'approved_proposal' => $event->uuid],
            ]);
        }

        return ['applied'];
    }

    /** The driver's own stop, where they asked for it (or where it fits now). */
    protected function approveStop(Manifest $manifest, ManifestEvent $event): array
    {
        $stop  = (array) data_get($event->after, 'stop', []);
        $place = !empty($stop['place']) ? Place::where('uuid', $stop['place'])->first() : null;
        if (!$place) {
            return ['refused', 409, 'place_gone', 'The place the driver chose is no longer there.'];
        }
        $kind = in_array($stop['kind'] ?? null, ManifestStops::KINDS, true) ? $stop['kind'] : 'custom';

        $stops    = ManifestStops::make();
        $position = null;
        if (!empty($stop['after_stop_id'])) {
            $position = $stops->positionAfter($manifest, (string) $stop['after_stop_id']);
        }
        if ($position === null) {
            try {
                $point    = ManifestSequencer::pointOf($place);
                $position = $point ? $stops->fit($manifest, $point, (int) ($stop['planned_duration_s'] ?? 0))['position'] : null;
            } catch (\Throwable) {
                $position = null;
            }
        }
        $position ??= is_numeric($stop['position'] ?? null) ? (int) $stop['position'] : PHP_INT_MAX;
        $position = max($position, $stops->firstAllowedPosition($manifest));

        $stops->add($manifest, [
            'kind'               => $kind,
            'place'              => $place,
            'label'              => $stop['label'] ?? null,
            'planned_duration_s' => $stop['planned_duration_s'] ?? null,
        ], $position, ManifestEvents::SOURCE_DISPATCH, null, ['approved_proposal' => $event->uuid, 'proposed_by' => 'driver']);

        return ['applied'];
    }

    /**
     * A waypoint on a customer's order: added to the order itself (after the point the
     * driver named, else before the drop-off), then placed on the route right after the
     * point it follows.
     */
    protected function approveOrderWaypoint(Manifest $manifest, ManifestEvent $event): array
    {
        $after = (array) ($event->after ?? []);
        $order = !empty($after['order']) ? Order::where('uuid', $after['order'])->first() : null;
        $place = !empty($after['place']) ? Place::where('uuid', $after['place'])->first() : null;
        if (!$order || !$place) {
            return ['refused', 409, 'order_gone', 'The order or the place is no longer there.'];
        }
        if (in_array($order->status, ManifestBuilder::TERMINAL_STATUSES, true)) {
            return ['refused', 409, 'order_finished', 'This order is finished; a waypoint can no longer be added to it.'];
        }
        $payload = $order->payload;
        if (!$payload) {
            return ['refused', 409, 'order_has_no_payload', 'This order has no route to add a waypoint to.'];
        }

        // Asked with the app's one modal (role, items, a gap on the route): applied as the driver
        // would have had it at once, by OrderWaypoints, at the gap they chose while it still holds.
        if (isset($after['role']) || isset($after['after_stop_id']) || isset($after['position'])) {
            $role     = in_array($after['role'] ?? null, OrderWaypoints::ROLES, true) ? $after['role'] : 'dropoff';
            $stops    = ManifestStops::make();
            $bounds   = OrderWaypoints::make()->bounds($manifest, $order, $role);
            $position = !empty($after['after_stop_id']) ? $stops->positionAfter($manifest, (string) $after['after_stop_id']) : null;
            if ($position !== null && ($position < $bounds['min'] || $position > $bounds['max'] || $position < $stops->firstAllowedPosition($manifest))) {
                $position = null;
            }
            if ($position === null && ($point = ManifestSequencer::pointOf($place))) {
                try {
                    $position = $stops->fit($manifest, $point, 0, null, $bounds)['position'];
                } catch (\Throwable) {
                    $position = null;
                }
            }
            $items = array_map(fn ($e) => $e->uuid, OrderWaypoints::make()->itemsOf($order, (array) ($after['items'] ?? [])));
            $stop  = OrderWaypoints::make()->apply($manifest, $order, $place, [
                'role'      => $role,
                'items'     => $items,
                'new_items' => (array) ($after['new_items'] ?? []),
                'customer'  => !empty($after['customer']) ? [$after['customer'], $after['customer_type'] ?? \Fleetbase\FleetOps\Models\Contact::class] : null,
                'note'      => $after['note'] ?? null,
            ], $position, ManifestEvents::SOURCE_DISPATCH, ['approved_proposal' => $event->uuid, 'proposed_by' => 'driver']);

            return $stop ? ['applied'] : ['refused', 500, 'approve_failed', 'The waypoint could not be added. The order is unchanged.'];
        }

        // An older request (place and note): the order's waypoints as they are, with the new one where it was asked for.
        $existing   = Waypoint::where('payload_uuid', $payload->uuid)->orderBy('order')->orderBy('created_at')->get();
        $list       = $existing->map(fn ($w) => ['place_uuid' => $w->place_uuid, 'type' => $w->type ?: 'dropoff', 'customer_uuid' => $w->customer_uuid])->values()->all();
        $afterPoint = (array) ($after['after_waypoint'] ?? []);
        $index      = count($list);
        if (($afterPoint['role'] ?? null) === 'pickup') {
            $index = 0;
        } elseif (!empty($afterPoint['waypoint'])) {
            foreach ($existing->values() as $i => $w) {
                if ($w->uuid === $afterPoint['waypoint']) {
                    $index = $i + 1;
                }
            }
        }

        // A pickup-and-drop-off order with no waypoints of its own gets its first: between the two.
        array_splice($list, $index, 0, [['place_uuid' => $place->uuid, 'type' => 'dropoff']]);

        $payload->updateWaypoints($list);

        $new = Waypoint::where('payload_uuid', $payload->uuid)->where('place_uuid', $place->uuid)->orderByDesc('created_at')->first();

        // The builder puts the new point on the driver's route (at the end) ...
        ManifestBuilder::make()->placeOrder($order->fresh(), ManifestEvents::SOURCE_DISPATCH);

        // ... and it moves up to right after the point it follows on the order.
        $manifest  = $manifest->fresh();
        $stops     = ManifestStop::where('manifest_uuid', $manifest->uuid)->orderBy('sequence')->get();
        $newStop   = $new ? $stops->first(fn ($s) => $s->waypoint_uuid === $new->uuid) : null;
        if ($newStop && !in_array($newStop->status, ManifestStop::DONE_STATUSES, true)) {
            $ranks    = ManifestSequencer::make()->ranks($stops->all());
            $previous = null;
            foreach ($stops as $s) {
                if ($s->uuid !== $newStop->uuid && $s->order_uuid === $order->uuid && isset($ranks[$s->uuid], $ranks[$newStop->uuid]) && $ranks[$s->uuid] < $ranks[$newStop->uuid]) {
                    if (!$previous || $ranks[$s->uuid] > $ranks[$previous->uuid]) {
                        $previous = $s;
                    }
                }
            }
            $ids = $stops->pluck('public_id')->reject(fn ($id) => $id === $newStop->public_id)->values()->all();
            $at  = $previous ? array_search($previous->public_id, $ids, true) + 1 : 0;
            array_splice($ids, $at, 0, [$newStop->public_id]);
            $sequencer           = ManifestSequencer::make();
            [$ordered, $refusal] = $sequencer->validate($manifest, $ids, ['dispatch' => true]);
            if ($ordered && $ids !== $stops->pluck('public_id')->all()) {
                $sequencer->apply($manifest, $ordered, ManifestEvents::SOURCE_DISPATCH, ManifestSequencer::SOURCE_MANUAL, null, ['approved_proposal' => $event->uuid, 'order_waypoint' => true]);
            } elseif ($refusal) {
                Log::info('An approved order waypoint stays at the end of the route.', ['manifest' => $manifest->public_id, 'refusal' => $refusal]);
            }
        }

        return ['applied'];
    }

    /** Record the decision on the event, clear the manifest's pending proposal, tell the driver. */
    protected function decide(?Manifest $manifest, ManifestEvent $event, string $decision, ?string $reason = null): void
    {
        $userUuid = session('user') ?: null;
        $meta     = (array) ($event->meta ?? []);
        $meta     = array_merge($meta, array_filter([
            'status'          => $decision,
            'decided_at'      => now()->toISOString(),
            'decided_by'      => $userUuid,
            'decided_by_name' => $userUuid ? User::where('uuid', $userUuid)->value('name') : null,
            'decline_reason'  => $reason,
        ], fn ($value) => $value !== null));
        ManifestEvent::where('uuid', $event->uuid)->update(['meta' => json_encode($meta)]);
        $event->meta = $meta;

        if (!$manifest) {
            return;
        }

        $manifestMeta = (array) (Manifest::withTrashed()->where('uuid', $manifest->uuid)->first()?->meta ?? []);
        if (data_get($manifestMeta, 'pending_proposal.event') === $event->uuid) {
            unset($manifestMeta['pending_proposal']);
            Manifest::withoutEvents(fn () => Manifest::withTrashed()->where('uuid', $manifest->uuid)->update(['meta' => $manifestMeta ? json_encode($manifestMeta) : null]));
        }

        ManifestBroadcasts::reason($manifest, 'proposal_' . $decision, 'dispatch');

        try {
            $driver    = $manifest->driver_uuid ? Driver::where('uuid', $manifest->driver_uuid)->withoutGlobalScopes()->first() : null;
            $placeUuid = data_get($event->after, 'place') ?? data_get($event->after, 'stop.place');
            $driver?->notify(new RouteProposalDecided($manifest->fresh() ?? $manifest, $driver, $decision, $this->whatWasProposed($event), $reason, [
                'proposal'   => $event->uuid,
                'change'     => ManifestHistory::changeOf($event),
                'decided_by' => $meta['decided_by_name'] ?? null,
                'decided_at' => $meta['decided_at'] ?? null,
                'place'      => $placeUuid ? Place::where('uuid', $placeUuid)->value('name') : null,
            ]));
        } catch (\Throwable $e) {
            Log::warning('The driver could not be told about a route proposal decision.', ['event' => $event->uuid, 'error' => $e->getMessage()]);
        }
    }

    /** "your new order of waypoints", "the fuel waypoint at Shell Orchard", "the waypoint you asked for on order TRK123". */
    public function whatWasProposed(ManifestEvent $event): string
    {
        $names = ManifestHistory::namesFor([$event]);

        return match (ManifestHistory::changeOf($event)) {
            'stop_added'     => 'the waypoint you asked for (' . ManifestHistory::nameOf((array) data_get($event->after, 'stop', []), $names) . ')',
            'order_waypoint' => 'the waypoint you asked for on order ' . ($names['orders'][data_get($event->after, 'order')] ?? data_get($event->after, 'order_id', '')),
            'pin'            => 'doing ' . ($names['stops'][data_get($event->meta, 'pinned')] ?? 'that waypoint') . ' next',
            default          => 'your new order of waypoints',
        };
    }
}
