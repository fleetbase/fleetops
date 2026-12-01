<?php

namespace Fleetbase\FleetOps\Support\Manifests;

use Fleetbase\FleetOps\Models\Manifest;
use Fleetbase\FleetOps\Models\ManifestStop;
use Fleetbase\FleetOps\Support\NavigatorSettings;
use Illuminate\Support\Facades\DB;

/**
 * Locking a manifest's stops in place.
 *
 * Two kinds of lock, told apart by `meta.locked_by`:
 *
 *   driver    "Do this one next". A driver pins one waypoint still to do: it moves to
 *             right after the waypoint they are at (after any dispatch-locked waypoint
 *             holding that place) and is locked there. One driver pin at a time: a new
 *             pin replaces the old, which stays where it is, unlocked. Unpinning leaves
 *             the waypoint where it is. An order's points keep their order, so a
 *             drop-off cannot be pinned ahead of its pickup.
 *   dispatch  Dispatch locks any stop where it stands (the console, or an API key). A
 *             driver can neither move nor unlock it.
 *
 * A lock with no `locked_by` (the Orchestrator, older data) counts as dispatch's.
 *
 * Every change bumps the manifest's revision and is written to its history.
 */
class ManifestPins
{
    public const BY_DRIVER   = 'driver';
    public const BY_DISPATCH = 'dispatch';

    public const SOURCE_PIN = 'pin';

    public const TYPE_STOP_PINNED   = 'stop_pinned';
    public const TYPE_STOP_UNPINNED = 'stop_unpinned';

    public static function make(): static
    {
        return new static();
    }

    /** Who locked a stop (driver | dispatch), or null when it is not locked. */
    public static function lockedBy(ManifestStop $stop): ?string
    {
        if (!$stop->locked) {
            return null;
        }

        return data_get($stop->meta, 'locked_by') === static::BY_DRIVER ? static::BY_DRIVER : static::BY_DISPATCH;
    }

    /**
     * A driver pins or unpins a waypoint on their manifest.
     *
     * Returns one of:
     *   ['applied', Manifest]
     *   ['pending', array]  the organisation holds drivers' route changes for dispatch (202)
     *   ['refused', int $status, string $code, string $message, array $extra]
     */
    public function driverSetLocked(Manifest $manifest, ManifestStop $stop, bool $locked, ?int $revision = null): array
    {
        if (!NavigatorSettings::allowsDriverReorder($manifest->company_uuid)) {
            return ['refused', 403, 'reorder_not_allowed', 'Your organisation plans the order of your route; changing it from the app is turned off.', []];
        }
        if ($revision !== null && $revision !== (int) $manifest->revision) {
            return ['refused', 409, 'revision_changed', 'Your route changed since. Read it again.', ['revision' => (int) $manifest->revision]];
        }
        if (in_array($stop->status, ManifestStop::DONE_STATUSES, true)) {
            return ['refused', 422, 'stop_not_pending', 'This waypoint is done already.', []];
        }
        if ($stop->status === 'arrived') {
            return ['refused', 422, 'stop_not_pending', 'You are at this waypoint: it is next already.', []];
        }
        if (static::lockedBy($stop) === static::BY_DISPATCH) {
            return ['refused', 403, 'locked_by_dispatch', 'Dispatch locked this waypoint in place.', []];
        }

        return $locked ? $this->pin($manifest, $stop) : $this->unpin($manifest, $stop);
    }

    /** Dispatch locks or unlocks any stop where it stands. */
    public function dispatchSetLocked(Manifest $manifest, ManifestStop $stop, bool $locked, string $by = ManifestEvents::SOURCE_DISPATCH): Manifest
    {
        if ((bool) $stop->locked === $locked && (!$locked || static::lockedBy($stop) === static::BY_DISPATCH)) {
            return $manifest;
        }

        $this->writeLock($stop, $locked ? static::BY_DISPATCH : null);
        $manifest->bumpRevision();
        ManifestEvents::record($manifest, $locked ? static::TYPE_STOP_PINNED : static::TYPE_STOP_UNPINNED, $by, $stop, null, ManifestEvents::snapshot($stop), [
            'meta' => ['locked_by' => static::BY_DISPATCH],
        ]);

        return $manifest;
    }

    protected function pin(Manifest $manifest, ManifestStop $stop): array
    {
        $all = ManifestStop::where('manifest_uuid', $manifest->uuid)->orderBy('sequence')->orderBy('created_at')->with(['place', 'order', 'waypoint'])->get()->all();

        $done    = array_values(array_filter($all, fn ($s) => in_array($s->status, ManifestStop::DONE_STATUSES, true)));
        $arrived = array_values(array_filter($all, fn ($s) => $s->status === 'arrived'));
        $rest    = array_values(array_filter($all, fn ($s) => !in_array($s->status, [...ManifestStop::DONE_STATUSES, 'arrived'], true)));

        $target = null;
        foreach ($rest as $s) {
            if ($s->uuid === $stop->uuid) {
                $target = $s;
            }
        }
        if (!$target) {
            return ['refused', 422, 'stop_not_pending', 'This waypoint is not one still to do.', []];
        }

        // The driver's earlier pin gives way: it stays where it is, unlocked.
        $replaced = array_values(array_filter($rest, fn ($s) => $s->uuid !== $stop->uuid && static::lockedBy($s) === static::BY_DRIVER));

        // Dispatch's locks keep their places; the pinned waypoint takes the first free one, the rest follow in their order.
        $fixed = [];
        foreach ($rest as $index => $s) {
            if ($s->uuid !== $stop->uuid && static::lockedBy($s) === static::BY_DISPATCH) {
                $fixed[$index] = $s;
            }
        }
        $movable = [$target, ...array_values(array_filter($rest, fn ($s) => $s->uuid !== $stop->uuid && !isset($fixed[array_search($s, $rest, true)])))];
        $newRest = [];
        foreach ($rest as $index => $_) {
            $newRest[] = $fixed[$index] ?? array_shift($movable);
        }
        $ordered = [...$done, ...$arrived, ...$newRest];

        $sequencer = ManifestSequencer::make();
        $ranks     = $sequencer->ranks($all);
        if ($sequencer->precedenceBreaks($ordered, $ranks)) {
            $first = $this->mustComeFirst($ordered, $target, $ranks);

            return ['refused', 422, 'precedence', $first
                ? static::nameOf($first) . ' must come first: an order\'s waypoints keep their order (pickup before drop-off).'
                : 'An order\'s waypoints must keep their order (pickup before drop-off).', array_filter([
                    'must_come_first' => $first ? ['id' => $first->public_id, 'role' => $first->role, 'name' => static::nameOf($first)] : null,
                ])];
        }

        $changed  = array_map(fn ($s) => $s->uuid, $ordered) !== array_map(fn ($s) => $s->uuid, [...$done, ...$arrived, ...$rest]);
        $already  = static::lockedBy($target) === static::BY_DRIVER;
        if ($already && !$changed && !$replaced) {
            return ['applied', $manifest];
        }

        $by = ManifestEvents::SOURCE_DRIVER;
        if (NavigatorSettings::driverRouteChangesNeedApproval($manifest->company_uuid)) {
            return ['pending', $sequencer->propose($manifest, $ordered, $by, static::SOURCE_PIN, ['pinned' => $target->public_id])];
        }

        DB::transaction(function () use ($replaced, $target) {
            foreach ($replaced as $s) {
                $this->writeLock($s, null);
            }
            $this->writeLock($target, static::BY_DRIVER);
        });

        if ($changed) {
            // New sequence numbers, legs, arrival estimates and totals; bumps the revision.
            $sequencer->apply($manifest, $ordered, $by, static::SOURCE_PIN, null, ['pinned' => $target->public_id]);
        } else {
            $manifest->bumpRevision();
        }

        ManifestEvents::record($manifest, static::TYPE_STOP_PINNED, $by, $target, null, ManifestEvents::snapshot($target->fresh() ?? $target), [
            'meta' => array_filter([
                'locked_by' => static::BY_DRIVER,
                'replaced'  => array_map(fn ($s) => $s->public_id, $replaced) ?: null,
                'moved'     => $changed,
            ], fn ($value) => $value !== null),
        ]);

        return ['applied', $manifest];
    }

    protected function unpin(Manifest $manifest, ManifestStop $stop): array
    {
        if (!$stop->locked) {
            return ['applied', $manifest];
        }

        $this->writeLock($stop, null);
        $manifest->bumpRevision();
        ManifestEvents::record($manifest, static::TYPE_STOP_UNPINNED, ManifestEvents::SOURCE_DRIVER, $stop, null, ManifestEvents::snapshot($stop), [
            'meta' => ['locked_by' => static::BY_DRIVER],
        ]);

        return ['applied', $manifest];
    }

    /** Lock a stop for `$by`, or unlock it (null). Who and when go on the stop's meta. */
    protected function writeLock(ManifestStop $stop, ?string $by): void
    {
        $meta = (array) ($stop->meta ?? []);
        if ($by) {
            $meta['locked_by'] = $by;
            $meta['locked_at'] = now()->toISOString();
        } else {
            unset($meta['locked_by'], $meta['locked_at']);
        }

        ManifestStop::withoutEvents(fn () => ManifestStop::where('uuid', $stop->uuid)->update([
            'locked' => (bool) $by,
            'meta'   => $meta ? json_encode($meta) : null,
        ]));
        $stop->locked = (bool) $by;
        $stop->meta   = $meta ?: null;
        $stop->syncOriginalAttributes(['locked', 'meta']);
    }

    /** The earlier point of the pinned stop's order, still to do, that it would now come before. */
    protected function mustComeFirst(array $ordered, ManifestStop $target, array $ranks): ?ManifestStop
    {
        if (!isset($ranks[$target->uuid])) {
            return null;
        }
        $best = null;
        foreach ($ordered as $s) {
            if ($s->uuid !== $target->uuid && $s->order_uuid === $target->order_uuid && isset($ranks[$s->uuid])
                && $ranks[$s->uuid] < $ranks[$target->uuid] && !in_array($s->status, ManifestStop::DONE_STATUSES, true)) {
                if (!$best || $ranks[$s->uuid] < $ranks[$best->uuid]) {
                    $best = $s;
                }
            }
        }

        return $best;
    }

    /** What to call a stop in a message: its place, else its label, else its role. */
    public static function nameOf(ManifestStop $stop): string
    {
        $place = $stop->place;
        $name  = $place ? ($place->name ?: $place->street1) : null;
        if ($name) {
            return $name;
        }
        if ($stop->label) {
            return $stop->label;
        }

        return match ($stop->role) {
            'pickup'  => 'The pickup',
            'dropoff' => 'The drop-off',
            'return'  => 'The return',
            default   => 'An earlier waypoint',
        };
    }
}
