<?php

namespace Fleetbase\FleetOps\Support\Manifests;

use Fleetbase\FleetOps\Models\Manifest;
use Fleetbase\FleetOps\Models\ManifestEvent;
use Fleetbase\FleetOps\Models\ManifestStop;
use Illuminate\Support\Facades\DB;

/**
 * Dispatch puts a change back: a reorder (`sequenced`), a stop added or removed, a pin or
 * unpin. What is restored is checked against the route as it is now:
 *
 *   sequenced     the waypoints still to do go back into the order they had before; any
 *                 added since keep their place after the waypoint they follow now. Refused
 *                 when a waypoint the change moved has since been completed or skipped.
 *   stop_added    the stop comes off again, when it is still to do (not one of an order).
 *   stop_removed  the stop comes back, still to do, where it was (not one of an order).
 *   stop_pinned   the pin (or lock) is lifted; a pin that moved the waypoint up also puts
 *                 the order back, when the reorder it made is the route's latest.
 *   stop_unpinned the pin (or lock) is put back.
 *
 * The new change is recorded like any other, with `meta.reverts` naming the event, and the
 * event is marked reverted (who, when) so it is not put back twice.
 */
class ManifestRevert
{
    public static function make(): static
    {
        return app(static::class);
    }

    /** ['reverted', Manifest] or ['refused', status, code, message]. */
    public function revert(ManifestEvent $event): array
    {
        if (!ManifestHistory::revertable($event)) {
            return ['refused', 422, 'not_revertable', !empty(data_get($event->meta, 'reverted_at')) ? 'This change was put back already.' : 'This change cannot be put back from the history.'];
        }
        $manifest = Manifest::where('uuid', $event->manifest_uuid)->first();
        if (!$manifest || in_array($manifest->status, ['cancelled', 'canceled'], true)) {
            return ['refused', 409, 'manifest_closed', 'This route was cancelled or deleted.'];
        }

        $result = match ($event->type) {
            ManifestEvents::TYPE_SEQUENCED    => $this->revertSequence($manifest, $event),
            ManifestEvents::TYPE_STOP_ADDED   => $this->revertAdded($manifest, $event),
            ManifestEvents::TYPE_STOP_REMOVED => $this->revertRemoved($manifest, $event),
            ManifestPins::TYPE_STOP_PINNED    => $this->revertPinned($manifest, $event),
            ManifestPins::TYPE_STOP_UNPINNED  => $this->revertUnpinned($manifest, $event),
            default                           => ['refused', 422, 'not_revertable', 'This change cannot be put back.'],
        };
        if ($result[0] !== 'applied') {
            return $result;
        }

        $meta = array_merge((array) ($event->meta ?? []), ['reverted_at' => now()->toISOString(), 'reverted_by' => session('user') ?: null]);
        ManifestEvent::where('uuid', $event->uuid)->update(['meta' => json_encode($meta)]);
        ManifestBroadcasts::reason($manifest, 'reverted', 'dispatch');

        return ['reverted', $manifest->fresh() ?? $manifest];
    }

    protected function revertSequence(Manifest $manifest, ManifestEvent $event): array
    {
        $before = array_values(array_filter((array) data_get($event->before, 'stops', []), 'is_string'));
        $after  = array_values(array_filter((array) data_get($event->after, 'stops', []), 'is_string'));
        if (!$before) {
            return ['refused', 422, 'not_revertable', 'The order before this change was not recorded.'];
        }

        $all    = ManifestStop::where('manifest_uuid', $manifest->uuid)->orderBy('sequence')->orderBy('created_at')->with('place')->get();
        $byId   = $all->keyBy('public_id');

        // A waypoint the change moved that has been done since: the old order no longer means anything for it.
        $moved = [];
        foreach ($after as $index => $id) {
            if (($before[$index] ?? null) !== $id) {
                $moved[] = $id;
            }
        }
        $doneSince = array_values(array_filter($moved, fn ($id) => isset($byId[$id]) && in_array($byId[$id]->status, ManifestStop::DONE_STATUSES, true)
            && ($event->created_at === null || ($byId[$id]->updated_at && $byId[$id]->updated_at->greaterThan($event->created_at)))));
        if ($doneSince) {
            $names = array_map(fn ($id) => ManifestPins::nameOf($byId[$id]), $doneSince);

            return ['refused', 409, 'done_since', 'This can no longer be put back: ' . implode(', ', $names) . (count($names) === 1 ? ' has' : ' have') . ' been done since.'];
        }

        $open    = $all->filter(fn ($s) => !in_array($s->status, ManifestStop::DONE_STATUSES, true))->values();
        $arrived = $open->filter(fn ($s) => $s->status === 'arrived')->pluck('public_id')->all();
        $openIds = $open->pluck('public_id')->all();

        // The old order of what is still to do ...
        $result = array_values(array_filter($before, fn ($id) => in_array($id, $openIds, true) && !in_array($id, $arrived, true)));
        // ... with what was added since after the waypoint it follows now.
        foreach ($openIds as $position => $id) {
            if (in_array($id, $result, true) || in_array($id, $arrived, true)) {
                continue;
            }
            $at = 0;
            for ($p = $position - 1; $p >= 0; $p--) {
                $found = array_search($openIds[$p], $result, true);
                if ($found !== false) {
                    $at = $found + 1;
                    break;
                }
            }
            array_splice($result, $at, 0, [$id]);
        }
        $result = [...$arrived, ...$result];

        if ($result === $openIds) {
            return ['refused', 409, 'nothing_to_revert', 'The route is already in that order.'];
        }

        $sequencer           = ManifestSequencer::make();
        [$ordered, $refusal] = $sequencer->validate($manifest, $result, ['dispatch' => true]);
        if (!$ordered) {
            return ['refused', 409, $refusal[0], 'This can no longer be put back: ' . $refusal[1]];
        }
        $sequencer->apply($manifest, $ordered, ManifestEvents::SOURCE_DISPATCH, 'revert', null, ['reverts' => $event->uuid]);

        return ['applied'];
    }

    protected function revertAdded(Manifest $manifest, ManifestEvent $event): array
    {
        $stop = $event->manifest_stop_uuid ? ManifestStop::where('uuid', $event->manifest_stop_uuid)->first() : null;
        if (!$stop) {
            return ['refused', 409, 'stop_gone', 'That waypoint is not on the route any more.'];
        }
        if ($stop->order_uuid) {
            return ['refused', 422, 'order_stop', 'This waypoint is part of an order; it comes off the route with the order.'];
        }
        if ($stop->status !== 'pending') {
            return ['refused', 409, 'done_since', $stop->status === 'arrived' ? 'The driver is at this waypoint now.' : 'This waypoint has been done since.'];
        }

        ManifestBuilder::make()->removeStop($stop, ManifestEvents::SOURCE_DISPATCH, 'reverted');
        $fresh = Manifest::where('uuid', $manifest->uuid)->first();
        if ($fresh) {
            ManifestSequencer::make()->recompute($fresh);
        }
        // The removal names what it reverts.
        $this->tagLatest($manifest, ManifestEvents::TYPE_STOP_REMOVED, $stop->uuid, $event->uuid);

        return ['applied'];
    }

    protected function revertRemoved(Manifest $manifest, ManifestEvent $event): array
    {
        $stop = $event->manifest_stop_uuid ? ManifestStop::withTrashed()->where('uuid', $event->manifest_stop_uuid)->first() : null;
        if (!$stop) {
            return ['refused', 409, 'stop_gone', 'That waypoint cannot be found.'];
        }
        if ($stop->order_uuid) {
            return ['refused', 422, 'order_stop', 'This waypoint is part of an order; it comes back with the order.'];
        }
        if (!$stop->trashed()) {
            return ['refused', 409, 'nothing_to_revert', 'That waypoint is on the route already.'];
        }

        $was = (int) data_get($event->before, 'sequence', 0);
        DB::transaction(function () use ($manifest, $stop, $was) {
            $stop->restore();
            ManifestStop::withoutEvents(fn () => ManifestStop::where('uuid', $stop->uuid)->update(['status' => 'pending']));

            // Back where it was: before the stop that now holds its old number, never ahead of what is done or under way.
            $all      = ManifestStop::where('manifest_uuid', $manifest->uuid)->where('uuid', '!=', $stop->uuid)->orderBy('sequence')->orderBy('created_at')->get()->all();
            $fixed    = array_values(array_filter($all, fn ($s) => in_array($s->status, [...ManifestStop::DONE_STATUSES, 'arrived'], true)));
            $rest     = array_values(array_filter($all, fn ($s) => !in_array($s->status, [...ManifestStop::DONE_STATUSES, 'arrived'], true)));
            $position = max(0, min(count($rest), $was - 1 - count($fixed)));
            array_splice($rest, $position, 0, [$stop]);
            $n = 0;
            foreach ([...$fixed, ...$rest] as $s) {
                $n++;
                ManifestStop::withoutEvents(fn () => ManifestStop::where('uuid', $s->uuid)->update(['sequence' => $n]));
            }
        });

        $manifest->reopen();
        $manifest->bumpRevision();
        $manifest->recount();
        $totals = ManifestSequencer::make()->recompute($manifest);
        $stop->refresh();
        ManifestEvents::record($manifest, ManifestEvents::TYPE_STOP_ADDED, ManifestEvents::SOURCE_DISPATCH, $stop, null, ManifestEvents::snapshot($stop), [
            'meta' => array_filter(['reverts' => $event->uuid, 'totals' => $totals]),
        ]);

        return ['applied'];
    }

    protected function revertPinned(Manifest $manifest, ManifestEvent $event): array
    {
        $stop = $event->manifest_stop_uuid ? ManifestStop::where('uuid', $event->manifest_stop_uuid)->first() : null;
        if (!$stop) {
            return ['refused', 409, 'stop_gone', 'That waypoint is not on the route any more.'];
        }
        if (in_array($stop->status, ManifestStop::DONE_STATUSES, true)) {
            return ['refused', 409, 'done_since', 'This waypoint has been done since.'];
        }

        // The reorder the pin made, when nothing reordered the route after it.
        $latestSequence = ManifestEvent::where('manifest_uuid', $manifest->uuid)->where('type', ManifestEvents::TYPE_SEQUENCED)->orderByDesc('created_at')->first();
        $pinSequence    = $latestSequence && data_get($latestSequence->meta, 'source') === ManifestPins::SOURCE_PIN && data_get($latestSequence->meta, 'pinned') === $stop->public_id
            && empty(data_get($latestSequence->meta, 'reverted_at')) ? $latestSequence : null;

        if ($stop->locked) {
            ManifestPins::make()->writeLock($stop, null);
            $manifest->bumpRevision();
            ManifestEvents::record($manifest, ManifestPins::TYPE_STOP_UNPINNED, ManifestEvents::SOURCE_DISPATCH, $stop, null, ManifestEvents::snapshot($stop), [
                'meta' => ['locked_by' => data_get($event->meta, 'locked_by', ManifestPins::BY_DISPATCH), 'reverts' => $event->uuid],
            ]);
        }
        if ($pinSequence) {
            $result = $this->revertSequence($manifest->fresh(), $pinSequence);
            if ($result[0] === 'applied') {
                $meta = array_merge((array) ($pinSequence->meta ?? []), ['reverted_at' => now()->toISOString(), 'reverted_by' => session('user') ?: null]);
                ManifestEvent::where('uuid', $pinSequence->uuid)->update(['meta' => json_encode($meta)]);
            }
        }

        return ['applied'];
    }

    protected function revertUnpinned(Manifest $manifest, ManifestEvent $event): array
    {
        $stop = $event->manifest_stop_uuid ? ManifestStop::where('uuid', $event->manifest_stop_uuid)->first() : null;
        if (!$stop) {
            return ['refused', 409, 'stop_gone', 'That waypoint is not on the route any more.'];
        }
        if (in_array($stop->status, ManifestStop::DONE_STATUSES, true)) {
            return ['refused', 409, 'done_since', 'This waypoint has been done since.'];
        }
        if ($stop->locked) {
            return ['refused', 409, 'nothing_to_revert', 'That waypoint is locked already.'];
        }

        $by = data_get($event->meta, 'locked_by') === ManifestPins::BY_DRIVER ? ManifestPins::BY_DRIVER : ManifestPins::BY_DISPATCH;
        ManifestPins::make()->writeLock($stop, $by);
        $manifest->bumpRevision();
        ManifestEvents::record($manifest, ManifestPins::TYPE_STOP_PINNED, ManifestEvents::SOURCE_DISPATCH, $stop, null, ManifestEvents::snapshot($stop), [
            'meta' => ['locked_by' => $by, 'reverts' => $event->uuid],
        ]);

        return ['applied'];
    }

    /** Mark the latest event of a type about a stop as reverting `$reverts`. */
    protected function tagLatest(Manifest $manifest, string $type, string $stopUuid, string $reverts): void
    {
        $latest = ManifestEvent::where('manifest_uuid', $manifest->uuid)->where('type', $type)->where('manifest_stop_uuid', $stopUuid)->orderByDesc('created_at')->first();
        if ($latest) {
            $latest->meta = array_merge((array) ($latest->meta ?? []), ['reverts' => $reverts]);
            ManifestEvent::where('uuid', $latest->uuid)->update(['meta' => json_encode($latest->meta)]);
        }
    }
}
