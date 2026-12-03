<?php

namespace Fleetbase\FleetOps\Support\Manifests;

use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\ManifestEvent;
use Fleetbase\FleetOps\Models\ManifestStop;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\Place;
use Fleetbase\Models\User;

/**
 * A manifest's history read by people: who made each change, and one line saying what it
 * was ("Ana Lima reordered the route · 3 waypoints moved"). Used by the console's History
 * tab, the approval queue, the `manifest.changed` broadcast and the notifications.
 *
 * Words for stops are "waypoint" throughout (the drivers' word); a stop of no order is
 * named by its place, else its label, else its kind.
 */
class ManifestHistory
{
    /** Who a change is attributed to on the wire: driver | dispatch | system | orchestrator. */
    public static function byOf(?string $source): string
    {
        return match ($source) {
            ManifestEvents::SOURCE_DRIVER       => 'driver',
            ManifestEvents::SOURCE_DISPATCH     => 'dispatch',
            ManifestEvents::SOURCE_ORCHESTRATOR => 'orchestrator',
            default                             => 'system',
        };
    }

    /** Types an event can be reverted from, when it was made by the driver or dispatch. */
    public const REVERTABLE = [ManifestEvents::TYPE_SEQUENCED, ManifestEvents::TYPE_STOP_ADDED, ManifestEvents::TYPE_STOP_REMOVED, ManifestPins::TYPE_STOP_PINNED, ManifestPins::TYPE_STOP_UNPINNED];

    /**
     * Events as the console lists them.
     *
     * @param ManifestEvent[] $events
     */
    public static function present(iterable $events): array
    {
        $events = is_array($events) ? $events : iterator_to_array($events);
        $names  = static::namesFor($events);

        return array_map(fn (ManifestEvent $event) => static::row($event, $names), $events);
    }

    public static function row(ManifestEvent $event, ?array $names = null): array
    {
        $names ??= static::namesFor([$event]);
        $meta  = (array) ($event->meta ?? []);

        return [
            'id'               => $event->uuid,
            'type'             => $event->type,
            'source'           => $event->source,
            'by'               => static::byOf($event->source),
            'who'              => static::whoOf($event, $names),
            'summary'          => static::summary($event, $names),
            'revision'         => $event->revision,
            'stop_id'          => data_get($event->after, 'id') ?? data_get($event->before, 'id'),
            'status'           => $event->type === 'proposed' ? ($meta['status'] ?? 'pending') : null,
            'change'           => $event->type === 'proposed' ? static::changeOf($event) : null,
            'moved'            => isset($meta['moved']) && is_numeric($meta['moved']) ? (int) $meta['moved'] : null,
            'distance_delta_m' => $event->distance_delta_m,
            'duration_delta_s' => $event->duration_delta_s,
            'revertable'       => static::revertable($event),
            'reverted'         => !empty($meta['reverted_at']),
            'reverts'          => $meta['reverts'] ?? null,
            'decided_by'       => $meta['decided_by_name'] ?? null,
            'decided_at'       => $meta['decided_at'] ?? null,
            'reason'           => $meta['decline_reason'] ?? null,
            'created_at'       => $event->created_at?->toISOString(),
        ];
    }

    /** What a proposal would change: sequence | pin | stop_added | order_waypoint. */
    public static function changeOf(ManifestEvent $event): string
    {
        $meta   = (array) ($event->meta ?? []);
        $change = $meta['change'] ?? null;
        if ($change === 'stop_added' || $change === 'order_waypoint') {
            return $change;
        }

        return ($meta['source'] ?? null) === ManifestPins::SOURCE_PIN || isset($meta['pinned']) ? 'pin' : 'sequence';
    }

    public static function revertable(ManifestEvent $event): bool
    {
        if (!in_array($event->type, static::REVERTABLE, true) || !in_array($event->source, [ManifestEvents::SOURCE_DRIVER, ManifestEvents::SOURCE_DISPATCH], true)) {
            return false;
        }
        $meta = (array) ($event->meta ?? []);
        if (!empty($meta['reverted_at'])) {
            return false;
        }
        // An order's waypoint comes and goes with the order, not from the history.
        if (in_array($event->type, [ManifestEvents::TYPE_STOP_ADDED, ManifestEvents::TYPE_STOP_REMOVED], true)) {
            return !data_get($event->after, 'order') && !data_get($event->before, 'order');
        }
        if ($event->type === ManifestEvents::TYPE_SEQUENCED) {
            return is_array(data_get($event->before, 'stops'));
        }

        return true;
    }

    /** "Ana Lima", "Dispatch", "The orchestrator", "System". */
    public static function whoOf(ManifestEvent $event, array $names = []): string
    {
        if ($event->driver_uuid && isset($names['drivers'][$event->driver_uuid])) {
            return $names['drivers'][$event->driver_uuid];
        }
        if ($event->user_uuid && isset($names['users'][$event->user_uuid])) {
            return $names['users'][$event->user_uuid];
        }

        return match (static::byOf($event->source)) {
            'driver'       => 'The driver',
            'dispatch'     => 'Dispatch',
            'orchestrator' => 'The orchestrator',
            default        => $event->source === ManifestEvents::SOURCE_ORDER_FLOW ? 'The order flow' : 'System',
        };
    }

    /** One line for dispatch: what the event did. */
    public static function summary(ManifestEvent $event, array $names = []): string
    {
        $who   = static::whoOf($event, $names);
        $meta  = (array) ($event->meta ?? []);
        $snap  = (array) ($event->after ?? $event->before ?? []);
        $name  = static::nameOf($snap, $names);
        $moved = isset($meta['moved']) && is_numeric($meta['moved']) ? (int) $meta['moved'] : null;
        $line  = match ($event->type) {
            ManifestEvents::TYPE_SEQUENCED => match ($meta['source'] ?? null) {
                ManifestSequencer::SOURCE_OPTIMISE => $who . ' optimised the route',
                ManifestPins::SOURCE_PIN           => $who . ' moved a waypoint up to do it next',
                'revert'                           => $who . ' put the route back as it was',
                default                            => !empty($meta['order_waypoint']) ? $who . ' put the new order waypoint in its place' : (
                    $event->source === ManifestEvents::SOURCE_ORCHESTRATOR ? 'The orchestrator planned the route' : $who . ' reordered the route'),
            } . (empty($meta['order_waypoint']) && $moved ? ' · ' . static::plural($moved, 'waypoint') . ' moved' : '') . (!empty($meta['approved_proposal']) ? ' (approved by dispatch)' : ''),

            ManifestEvents::TYPE_STOP_ADDED   => $who . ' added ' . $name,
            ManifestEvents::TYPE_STOP_REMOVED => $who . ' removed ' . $name . static::reasonSuffix($meta['reason'] ?? null),
            ManifestEvents::TYPE_STOP_STATUS  => ucfirst($name) . ': ' . str_replace('_', ' ', (string) data_get($event->after, 'status', 'changed')),
            ManifestEvents::TYPE_STOP_MOVED   => ucfirst($name) . ' moved to the end of the route',
            ManifestPins::TYPE_STOP_PINNED    => ($meta['locked_by'] ?? null) === ManifestPins::BY_DRIVER ? $who . ' pinned ' . $name . ' to do next' : $who . ' locked ' . $name . ' in place',
            ManifestPins::TYPE_STOP_UNPINNED  => ($meta['locked_by'] ?? null) === ManifestPins::BY_DRIVER ? $who . ' unpinned ' . $name : $who . ' unlocked ' . $name,
            ManifestEvents::TYPE_CREATED      => 'Route created',
            ManifestEvents::TYPE_STATUS       => 'Route ' . str_replace('_', ' ', (string) data_get($event->after, 'status', 'changed')),
            ManifestEvents::TYPE_REBUILT      => 'Route rebuilt with one waypoint per order point',
            'proposed'                        => static::proposalLine($event, $who, $names),
            default                           => $who . ' changed the route',
        };

        if (!empty($meta['reverts'])) {
            $line = 'Reverted: ' . $line;
        }

        return $line;
    }

    protected static function proposalLine(ManifestEvent $event, string $who, array $names): string
    {
        $meta  = (array) ($event->meta ?? []);
        $after = (array) ($event->after ?? []);
        $line  = match (static::changeOf($event)) {
            'stop_added'     => $who . ' asked to add ' . static::nameOf((array) ($after['stop'] ?? []), $names),
            'order_waypoint' => $who . ' asked to add a waypoint to order ' . ($names['orders'][$after['order'] ?? ''] ?? ($after['order_id'] ?? '')) . (isset($after['place']) && isset($names['places'][$after['place']]) ? ' at ' . $names['places'][$after['place']] : ''),
            'pin'            => $who . ' asked to do ' . static::stopNameById($meta['pinned'] ?? null, $names) . ' next',
            default          => $who . ' proposed a new order' . (isset($meta['moved']) && $meta['moved'] ? ' · ' . static::plural((int) $meta['moved'], 'waypoint') . ' moved' : ''),
        };

        $status = $meta['status'] ?? 'pending';

        return $line . match ($status) {
            'approved' => ' · approved',
            'declined' => ' · declined',
            'pending'  => ' · waiting for approval',
            default    => ' · ' . $status,
        };
    }

    /** The driver's one line about a change someone else made to their route. */
    public static function driverLine(string $reason, string $by, int $moved, ?string $name = null): string
    {
        $who = in_array($by, ['dispatch', 'orchestrator'], true) ? 'Dispatch' : 'Your organisation';

        return match ($reason) {
            ManifestEvents::TYPE_SEQUENCED    => $who . ' reordered your route' . ($moved ? ' · ' . static::plural($moved, 'waypoint') . ' moved' : ''),
            ManifestEvents::TYPE_STOP_ADDED   => $who . ' added ' . ($name ?: 'a waypoint') . ' to your route',
            ManifestEvents::TYPE_STOP_REMOVED => $who . ' removed ' . ($name ?: 'a waypoint') . ' from your route',
            ManifestEvents::TYPE_STOP_MOVED   => $who . ' moved ' . ($name ?: 'a waypoint') . ' on your route',
            ManifestPins::TYPE_STOP_PINNED    => $who . ' locked ' . ($name ?: 'a waypoint') . ' in place',
            ManifestPins::TYPE_STOP_UNPINNED  => $who . ' unlocked ' . ($name ?: 'a waypoint'),
            default                           => $who . ' changed your route',
        };
    }

    /* -- Names ----------------------------------------------------------------------------- */

    /** Names of the people, places, orders and stops the events mention, looked up once. */
    public static function namesFor(array $events): array
    {
        $userIds = $driverIds = $placeIds = $orderIds = $stopIds = [];
        foreach ($events as $event) {
            if ($event->user_uuid) {
                $userIds[] = $event->user_uuid;
            }
            if ($event->driver_uuid) {
                $driverIds[] = $event->driver_uuid;
            }
            foreach ([(array) ($event->after ?? []), (array) ($event->before ?? []), (array) data_get($event->after, 'stop', [])] as $snap) {
                if (is_string($snap['place'] ?? null)) {
                    $placeIds[] = $snap['place'];
                }
                if (is_string($snap['order'] ?? null)) {
                    $orderIds[] = $snap['order'];
                }
            }
            if (is_string(data_get($event->meta, 'pinned'))) {
                $stopIds[] = data_get($event->meta, 'pinned');
            }
        }

        $names = ['users' => [], 'drivers' => [], 'places' => [], 'orders' => [], 'stops' => []];
        try {
            if ($userIds) {
                $names['users'] = User::whereIn('uuid', array_unique($userIds))->pluck('name', 'uuid')->filter()->all();
            }
            if ($driverIds) {
                foreach (Driver::whereIn('uuid', array_unique($driverIds))->withoutGlobalScopes()->with('user')->get() as $driver) {
                    $names['drivers'][$driver->uuid] = $driver->name ?: $driver->public_id;
                }
            }
            if ($placeIds) {
                foreach (Place::whereIn('uuid', array_unique($placeIds))->get(['uuid', 'name', 'street1']) as $place) {
                    $names['places'][$place->uuid] = $place->name ?: $place->street1;
                }
            }
            if ($orderIds) {
                foreach (Order::whereIn('uuid', array_unique($orderIds))->withoutGlobalScopes()->with('trackingNumber')->get() as $order) {
                    $names['orders'][$order->uuid] = $order->trackingNumber?->tracking_number ?? $order->public_id;
                }
            }
            if ($stopIds) {
                foreach (ManifestStop::whereIn('public_id', array_unique($stopIds))->withTrashed()->with('place')->get() as $stop) {
                    $names['stops'][$stop->public_id] = ManifestPins::nameOf($stop);
                }
            }
        } catch (\Throwable) {
        }

        return $names;
    }

    /** A stop's name from an event's snapshot: its place, else its label, else what it is. */
    public static function nameOf(array $snap, array $names = []): string
    {
        $place = is_string($snap['place'] ?? null) ? ($names['places'][$snap['place']] ?? null) : null;
        if ($place) {
            return $place;
        }
        if (!empty($snap['label'])) {
            return (string) $snap['label'];
        }

        return match ($snap['kind'] ?? null) {
            'fuel'  => 'a fuel waypoint',
            'break' => 'a break',
            'depot' => 'the depot',
            default => match ($snap['role'] ?? null) {
                'pickup'  => 'a pickup',
                'dropoff' => 'a drop-off',
                'return'  => 'a return',
                default   => 'a waypoint',
            },
        };
    }

    protected static function stopNameById(?string $id, array $names): string
    {
        return $id && isset($names['stops'][$id]) ? $names['stops'][$id] : 'a waypoint';
    }

    protected static function reasonSuffix(?string $reason): string
    {
        return match ($reason) {
            'order_canceled'   => ' (order canceled)',
            'order_unassigned' => ' (order unassigned)',
            'order_reassigned' => ' (order given to another driver)',
            'order_deleted'    => ' (order deleted)',
            'point_removed'    => ' (taken off the order)',
            default            => '',
        };
    }

    public static function plural(int $count, string $word): string
    {
        return $count . ' ' . $word . ($count === 1 ? '' : 's');
    }
}
