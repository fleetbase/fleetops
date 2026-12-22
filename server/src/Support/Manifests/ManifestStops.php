<?php

namespace Fleetbase\FleetOps\Support\Manifests;

use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\DriverBreak;
use Fleetbase\FleetOps\Models\FuelReport;
use Fleetbase\FleetOps\Models\Manifest;
use Fleetbase\FleetOps\Models\ManifestStop;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\Place;
use Fleetbase\FleetOps\Models\Waypoint;
use Fleetbase\FleetOps\Support\DriverShifts;
use Fleetbase\FleetOps\Support\Geocoding;
use Fleetbase\FleetOps\Support\NavigatorSettings;
use Fleetbase\FleetOps\Support\Routing\MatrixProvider;
use Fleetbase\LaravelMysqlSpatial\Types\Point;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Stops of no order on a manifest: fuel, a break, the depot, another place (route
 * optimisation phase 3).
 *
 * Adding. A stop goes where it adds least time (`best`), or right after a named stop:
 *
 *   - never ahead of the stop the driver is at, nor ahead of the waypoints locked at the
 *     head of what is left (a driver's "Do this one next" pin, or a dispatch lock there);
 *     a locked waypoint further on keeps its place relative to the waypoints around it;
 *   - an order's points keep their order: a stop of no order has no place among them, so
 *     no position breaks it;
 *   - "least time" is the drive added on the organisation's road matrix (MatrixProvider:
 *     Valhalla, OSRM or Google; straight line when there is none, and the answer says so),
 *     plus a heavy charge for each second a later waypoint would be late for its window.
 *
 * Afterwards the stops are renumbered, legs, arrival estimates and totals worked out again,
 * the revision bumped and a `stop_added` event written.
 *
 * Removing. Only a stop of no order. A driver only their own (`added_by: driver`) and only
 * while it is still to do.
 *
 * Finishing. A stop of no order is marked done from the app like any other; besides that:
 *   - a **fuel** stop is done when the driver logs a fill-up (a fuel report) at it: the one
 *     they are at, else the nearest still to do within FUEL_RADIUS_M of the fill-up;
 *   - a **break** stop is done when a break the driver took from the app ends: the one they
 *     are at, else the first still to do (the break it was planned for has been taken).
 */
class ManifestStops
{
    public const KINDS = ['fuel', 'break', 'depot', 'custom'];

    /** How close a fill-up must be to a fuel stop still to do to finish it. */
    public const FUEL_RADIUS_M = 1000;

    /** Seconds a stop is planned for when the driver says nothing: a fill-up. */
    public const DEFAULT_FUEL_S = 600;

    /** The longest a stop may be planned for. */
    public const MAX_DURATION_S = 43200;

    /** What a second of lateness at a later waypoint costs, in seconds of driving. */
    protected const LATE_WEIGHT = 60.0;

    public static function make(): static
    {
        return app(static::class);
    }

    /** Seconds a break stop is planned for when the driver says nothing: the organisation's hours rules. */
    public static function defaultBreakSeconds(?string $companyUuid): int
    {
        return NavigatorSettings::hoursRules($companyUuid) === 'us_fmcsa' ? 1800 : 2700;
    }

    public static function defaultDuration(string $kind, ?string $companyUuid): ?int
    {
        return match ($kind) {
            'break' => static::defaultBreakSeconds($companyUuid),
            'fuel'  => static::DEFAULT_FUEL_S,
            default => null,
        };
    }

    /* -- Where it goes -------------------------------------------------------------------- */

    /**
     * Where a stop at `$point` taking `$serviceS` fits best on the manifest, and what it adds.
     *
     * @return array{position: int, after: ?ManifestStop, before: ?ManifestStop, added_duration_s: ?int, added_distance_m: ?int, added_late_s: ?int, measured: string}
     *                                                                                                                                                                 `position` is the index among the stops still to do (0 = first)
     */
    public function fit(Manifest $manifest, Point $point, int $serviceS = 0, ?Point $from = null, ?array $bounds = null): array
    {
        $sequencer = ManifestSequencer::make();
        $state     = $sequencer->state($manifest, $from);
        $rest      = $this->rest($state['all']);
        $minimum   = $this->firstFreeIndex($rest);
        $origin    = $state['origin'] ?? $point;

        // Matrix index 0: the start; then every stop still to do that has a place; last: the new one.
        $points  = [$origin];
        $indexOf = [];
        foreach ($rest as $stop) {
            $p = ManifestSequencer::pointOf($stop->place);
            if ($p) {
                $indexOf[$stop->uuid] = count($points);
                $points[]             = $p;
            }
        }
        $newIndex = count($points);
        $points[] = $point;

        $matrix = MatrixProvider::matrix($points, $manifest->company_uuid, 'manifest-add:' . $manifest->uuid . ':' . (int) $manifest->revision);

        $baseline = $this->walk($rest, null, 0, $indexOf, $newIndex, $serviceS, $matrix, $state);
        $best     = null;
        $gaps     = [];
        $lastFix  = $this->lastFixed($state['all']);
        // Every gap is priced for the whole day; the ones the new stop may not take say why.
        for ($position = 0; $position <= count($rest); $position++) {
            $run     = $this->walk($rest, $position, 1, $indexOf, $newIndex, $serviceS, $matrix, $state);
            $cost    = ($run['drive'] - $baseline['drive']) + max(0, $run['late'] - $baseline['late']) * static::LATE_WEIGHT;
            $reason  = null;
            $because = null;
            if ($position < $minimum) {
                $reason  = 'locked';
                $because = $rest[$minimum - 1] ?? null;
            } elseif ($bounds && $position < $bounds['min']) {
                $reason  = $bounds['min_reason'] ?? 'precedence';
                $because = $bounds['min_stop'] ?? null;
            } elseif ($bounds && $position > $bounds['max']) {
                $reason  = $bounds['max_reason'] ?? 'precedence';
                $because = $bounds['max_stop'] ?? null;
            }
            $after  = $position > 0 ? $rest[$position - 1] : $lastFix;
            $gaps[] = [
                'position'         => $position,
                'after_stop_id'    => $after?->public_id,
                'after_name'       => $after ? ManifestPins::nameOf($after) : null,
                'before_stop_id'   => ($rest[$position] ?? null)?->public_id,
                'added_duration_s' => (int) round($run['drive'] - $baseline['drive']),
                'added_distance_m' => (int) round($run['distance'] - $baseline['distance']),
                'added_late_s'     => (int) round(max(0, $run['late'] - $baseline['late'])),
                'finish_at'        => static::iso($run['end']),
                'allowed'          => $reason === null,
                'reason'           => $reason,
                'reason_stop_id'   => $because?->public_id,
                'reason_stop_name' => $because ? ManifestPins::nameOf($because) : null,
            ];
            if ($reason === null && ($best === null || $cost < $best['cost'] - 1e-6)) {
                $best = ['cost' => $cost, 'position' => $position, 'run' => $run];
            }
        }
        if ($best === null) {
            // No gap may take it: last, as before.
            $position = count($rest);
            $best     = ['cost' => 0, 'position' => $position, 'run' => $this->walk($rest, $position, 1, $indexOf, $newIndex, $serviceS, $matrix, $state)];
        }

        $position = $best['position'];
        foreach ($gaps as $i => $gap) {
            $gaps[$i]['best'] = $gap['position'] === $position && $gap['allowed'];
        }

        return [
            'gaps'             => $gaps,
            'finish_at'        => static::iso($baseline['end']),
            'position'         => $position,
            'after'            => $position > 0 ? $rest[$position - 1] : ($this->lastFixed($state['all'])),
            'before'           => $rest[$position] ?? null,
            'added_duration_s' => (int) round($best['run']['drive'] - $baseline['drive']),
            'added_distance_m' => (int) round($best['run']['distance'] - $baseline['distance']),
            'added_late_s'     => (int) round(max(0, $best['run']['late'] - $baseline['late'])),
            'measured'         => $matrix['engine'] === 'haversine' ? 'straight_line' : 'road',
            'matrix'           => $matrix['engine'],
        ];
    }

    /**
     * Where an order fits on the manifest: every place its stops could go, kept together and
     * in their own order, with what each adds and when every stop is then reached. The order's
     * own stops still on the manifest are left out: it is the order that is being placed.
     *
     * A day to come starts when the driver does (the manifest's own start, their shift, else
     * the first of its orders); without any of these there are no times, only the driving.
     *
     * @return array{stops: ManifestStop[], own: ManifestStop[], windows: array<string, ?array>, origin: ?Point, is_timed: bool, now: array, runs: array<int, array>, position: int, measured: string}
     */
    public function fitOrder(Manifest $manifest, Order $order): array
    {
        $sequencer = ManifestSequencer::make();
        $state     = $sequencer->state($manifest);
        $rest      = array_values(array_filter($this->rest($state['all']), fn ($stop) => $stop->order_uuid !== $order->uuid));
        $minimum   = $this->firstFreeIndex($rest);
        $own       = $this->stopsOf($order);
        foreach ($own as $stop) {
            $state['windows'][$stop->uuid] = $sequencer->windowOf($stop);
            $state['service'][$stop->uuid] = $sequencer->serviceOf($stop);
        }

        $startsAt = $this->startsAt($manifest, $state);
        $origin   = $state['origin'];
        if ($startsAt !== $state['startTs']) {
            // Where the driver is now says nothing about where they set off another day.
            $origin = ManifestSequencer::pointOf(($rest[0] ?? null)?->place);
        }
        $state['startTs'] = $startsAt ?? 0;
        if ($startsAt === null) {
            $state['windows'] = [];
        }

        $points  = [];
        $indexOf = [];
        foreach ([...$rest, ...$own] as $stop) {
            $point = ManifestSequencer::pointOf($stop->place);
            if ($point) {
                $indexOf[$stop->uuid] = count($points) + 1;
                $points[]             = $point;
            }
        }
        if (!$points || !array_intersect_key($indexOf, array_flip(array_column($own, 'uuid')))) {
            throw new \InvalidArgumentException('The order has no place on the map to measure from.');
        }
        array_unshift($points, $origin ?? $points[0]);
        $matrix = MatrixProvider::matrix($points, $manifest->company_uuid, 'manifest-order:' . $manifest->uuid . ':' . (int) $manifest->revision);
        $walk   = fn (array $stops) => $this->walk($stops, null, 0, $indexOf, -1, 0, $matrix, $state);

        $now  = $walk($rest);
        $runs = [];
        $best = null;
        for ($position = 0; $position <= count($rest); $position++) {
            $run             = $walk([...array_slice($rest, 0, $position), ...$own, ...array_slice($rest, $position)]);
            $drive           = $run['drive'] - $now['drive'];
            $late            = max(0, $run['late'] - $now['late']);
            $runs[$position] = [
                'position'         => $position,
                'allowed'          => $position >= $minimum,
                'added_duration_s' => (int) round($drive),
                'added_distance_m' => (int) round($run['distance'] - $now['distance']),
                'added_late_s'     => (int) round($late),
                'added_total_s'    => (int) round($run['end'] - $now['end']),
                'arrives'          => $run['arrives'],
            ];
            $cost = $drive + $late * static::LATE_WEIGHT;
            if ($position >= $minimum && ($best === null || $cost < $best['cost'] - 1e-6)) {
                $best = ['cost' => $cost, 'position' => $position];
            }
        }

        return [
            'stops'    => $rest,
            'own'      => $own,
            'windows'  => $state['windows'],
            'origin'   => $origin,
            'is_timed' => $startsAt !== null,
            'now'      => $now,
            'runs'     => $runs,
            'position' => $best['position'],
            'measured' => $matrix['engine'] === 'haversine' ? 'straight_line' : 'road',
        ];
    }

    /** The stops an order would have on a manifest: not saved, only to measure with. */
    protected function stopsOf(Order $order): array
    {
        $points = ManifestBuilder::make()->pointsFor($order);
        $places = Place::whereIn('uuid', array_column($points, 'place_uuid'))->get()->keyBy('uuid');

        return array_map(function (array $point) use ($order, $places) {
            $stop = new ManifestStop();
            $stop->setRawAttributes(['uuid' => 'new:' . $point['key'], 'order_uuid' => $order->uuid, ...collect($point)->except('key')->all()], true);
            $stop->setRelation('order', $order);
            $stop->setRelation('place', $places->get($point['place_uuid']));
            $stop->setRelation('waypoint', $point['waypoint_uuid'] ? Waypoint::where('uuid', $point['waypoint_uuid'])->first() : null);

            return $stop;
        }, $points);
    }

    /** When what is left of the manifest starts, in unix seconds; null when nobody has said yet. */
    protected function startsAt(Manifest $manifest, array $state): ?int
    {
        $driver   = $manifest->driver;
        $timezone = ManifestBuilder::timezoneOf($driver);
        $day      = $manifest->scheduled_date?->toDateString();
        if (!$day || $day <= ManifestBuilder::today($driver)) {
            return $state['startTs'];
        }

        $says = $manifest->getMeta('starts_at');
        if (is_string($says) && preg_match('/^\d{2}:\d{2}$/', $says)) {
            return Carbon::parse("$day $says", $timezone)->timestamp;
        }
        try {
            $shift = $driver ? DriverShifts::todayFor($driver, $timezone, Carbon::parse("$day 00:00", $timezone)) : null;
            if ($shift?->start_at) {
                return Carbon::parse($shift->start_at)->timestamp;
            }
        } catch (\Throwable) {
        }
        $first = collect($state['all'])->map(fn ($stop) => $stop->order?->scheduled_at)->filter()->min();

        return $first ? Carbon::parse($first)->timestamp : null;
    }

    /**
     * What taking an order's stops still to do off the route saves, priced as fit() prices
     * an insertion: the same start, the same matrix (road, else straight line) and the
     * same walk, once with the order's stops and once without them. Null when the route
     * holds none of the order's stops still to do.
     *
     * @return array{saved_duration_s: int, saved_distance_m: int, saved_late_s: int, stops: int, measured: ?string, matrix: ?string}|null
     */
    public function saving(Manifest $manifest, string $orderUuid): ?array
    {
        $state   = ManifestSequencer::make()->state($manifest);
        $rest    = $this->rest($state['all']);
        $without = array_values(array_filter($rest, fn ($stop) => $stop->order_uuid !== $orderUuid));
        $removed = count($rest) - count($without);
        if ($removed === 0) {
            return null;
        }

        $points  = [];
        $indexOf = [];
        foreach ($rest as $stop) {
            $p = ManifestSequencer::pointOf($stop->place);
            if ($p) {
                $indexOf[$stop->uuid] = count($points) + 1;
                $points[]             = $p;
            }
        }
        $origin = $state['origin'] ?? ($points[0] ?? null);
        if (!$origin || !$points) {
            // Nothing to drive to: taking the stops off saves no driving.
            return ['saved_duration_s' => 0, 'saved_distance_m' => 0, 'saved_late_s' => 0, 'stops' => $removed, 'measured' => null, 'matrix' => null];
        }
        array_unshift($points, $origin);

        $matrix = MatrixProvider::matrix($points, $manifest->company_uuid, 'manifest-remove:' . $manifest->uuid . ':' . (int) $manifest->revision);
        $with   = $this->walk($rest, null, 0, $indexOf, -1, 0, $matrix, $state);
        $less   = $this->walk($without, null, 0, $indexOf, -1, 0, $matrix, $state);

        return [
            'saved_duration_s' => (int) round(max(0, $with['drive'] - $less['drive'])),
            'saved_distance_m' => (int) round(max(0, $with['distance'] - $less['distance'])),
            'saved_late_s'     => (int) round(max(0, $with['late'] - $less['late'])),
            'stops'            => $removed,
            'measured'         => $matrix['engine'] === 'haversine' ? 'straight_line' : 'road',
            'matrix'           => $matrix['engine'],
        ];
    }

    /**
     * Drive the stops still to do in order, the new one at `$insertAt` (null: not at all).
     * Stops with no place are passed over. Returns drive seconds, metres and seconds late.
     */
    protected function walk(array $rest, ?int $insertAt, int $count, array $indexOf, int $newIndex, int $serviceS, array $matrix, array $state): array
    {
        $durations = $matrix['durations'];
        $distances = $matrix['distances'];
        $time      = (float) $state['startTs'];
        $drive     = 0.0;
        $distance  = 0.0;
        $late      = 0.0;
        $prev      = 0;
        $arrives   = [];

        $sequence = [];
        foreach ($rest as $index => $stop) {
            if ($insertAt === $index) {
                $sequence[] = null;
            }
            $sequence[] = $stop;
        }
        if ($insertAt !== null && $insertAt >= count($rest)) {
            $sequence[] = null;
        }

        foreach ($sequence as $stop) {
            $to = $stop === null ? $newIndex : ($indexOf[$stop->uuid] ?? null);
            if ($to === null) {
                continue;
            }
            $drive += (float) $durations[$prev][$to];
            $distance += (float) $distances[$prev][$to];
            $time += (float) $durations[$prev][$to];
            if ($stop !== null) {
                $arrives[$stop->uuid] = $time;
                $window               = $state['windows'][$stop->uuid] ?? null;
                if ($window && $window[0] && $time < $window[0]) {
                    $time = (float) $window[0];
                }
                if ($window && $window[1] && $time > $window[1]) {
                    $late += $time - $window[1];
                }
                $time += (int) ($state['service'][$stop->uuid] ?? 0);
            } else {
                $time += $serviceS;
            }
            $prev = $to;
        }

        return ['drive' => $drive, 'distance' => $distance, 'late' => $late, 'end' => $time, 'arrives' => $arrives];
    }

    protected static function iso($ts): ?string
    {
        return is_numeric($ts) && $ts > 0 ? Carbon::createFromTimestamp((int) round($ts))->toISOString() : null;
    }

    /** The stops still to do (not done, not the one the driver is at), in their order. */
    protected function rest(array $all): array
    {
        return array_values(array_filter($all, fn ($stop) => !in_array($stop->status, [...ManifestStop::DONE_STATUSES, 'arrived'], true)));
    }

    /** The first index among the stops still to do that is not held by a lock at the head of the route. */
    protected function firstFreeIndex(array $rest): int
    {
        $index = 0;
        while (isset($rest[$index]) && $rest[$index]->locked) {
            $index++;
        }

        return $index;
    }

    /** The stop the driver is at, else the last one done: what a stop put first comes after. */
    protected function lastFixed(array $all): ?ManifestStop
    {
        $fixed = array_values(array_filter($all, fn ($stop) => in_array($stop->status, [...ManifestStop::DONE_STATUSES, 'arrived'], true)));

        return $fixed ? end($fixed) : null;
    }

    /**
     * The index among the stops still to do a stop goes at when it is to come right after
     * `$afterId`. Null when that stop is not on the manifest.
     */
    public function positionAfter(Manifest $manifest, string $afterId): ?int
    {
        $all  = ManifestStop::where('manifest_uuid', $manifest->uuid)->orderBy('sequence')->orderBy('created_at')->get()->all();
        $rest = $this->rest($all);
        foreach ($all as $stop) {
            if ($stop->public_id === $afterId || $stop->uuid === $afterId) {
                if (in_array($stop->status, [...ManifestStop::DONE_STATUSES, 'arrived'], true)) {
                    return 0;
                }
                foreach ($rest as $index => $r) {
                    if ($r->uuid === $stop->uuid) {
                        return $index + 1;
                    }
                }
            }
        }

        return null;
    }

    /** The first index a stop may be put at: after the waypoints locked at the head of what is left. */
    public function firstAllowedPosition(Manifest $manifest): int
    {
        $all = ManifestStop::where('manifest_uuid', $manifest->uuid)->orderBy('sequence')->orderBy('created_at')->get()->all();

        return $this->firstFreeIndex($this->rest($all));
    }

    /* -- Adding ----------------------------------------------------------------------------- */

    /**
     * Put a stop of no order on the manifest at `$position` among the stops still to do,
     * renumber, work the legs out again, bump the revision and record `stop_added`.
     *
     * @param array{kind: string, place: Place, label?: ?string, planned_duration_s?: ?int} $attributes
     */
    public function add(Manifest $manifest, array $attributes, int $position, string $by, ?Point $from = null, array $meta = []): ManifestStop
    {
        $addedBy = match ($by) {
            ManifestEvents::SOURCE_DRIVER       => ManifestStop::ADDED_BY_DRIVER,
            ManifestEvents::SOURCE_DISPATCH     => ManifestStop::ADDED_BY_DISPATCH,
            ManifestEvents::SOURCE_ORCHESTRATOR => ManifestStop::ADDED_BY_ORCHESTRATOR,
            default                             => ManifestStop::ADDED_BY_SYSTEM,
        };

        $stop = DB::transaction(function () use ($manifest, $attributes, $position, $addedBy) {
            $all  = ManifestStop::where('manifest_uuid', $manifest->uuid)->orderBy('sequence')->orderBy('created_at')->lockForUpdate()->get()->all();
            $done = array_values(array_filter($all, fn ($stop) => in_array($stop->status, [...ManifestStop::DONE_STATUSES, 'arrived'], true)));
            $rest = $this->rest($all);

            $stop = ManifestStop::create([
                'manifest_uuid'      => $manifest->uuid,
                'order_uuid'         => null,
                'place_uuid'         => $attributes['place']->uuid,
                'kind'               => $attributes['kind'],
                'role'               => null,
                'label'              => $attributes['label'] ?? null,
                'planned_duration_s' => $attributes['planned_duration_s'] ?? null,
                'added_by'           => $addedBy,
                'status'             => 'pending',
                'locked'             => false,
                'sequence'           => count($all) + 1,
            ]);

            $position = max(0, min($position, count($rest)));
            array_splice($rest, $position, 0, [$stop]);
            $sequence = 0;
            foreach ([...$done, ...$rest] as $s) {
                $sequence++;
                if ((int) $s->sequence !== $sequence) {
                    ManifestStop::withoutEvents(fn () => ManifestStop::where('uuid', $s->uuid)->update(['sequence' => $sequence]));
                    $s->sequence = $sequence;
                }
            }

            return $stop;
        });

        if ($manifest->status === 'completed') {
            $manifest->reopen();
        }
        $manifest->bumpRevision();
        $manifest->recount();
        $totals = ManifestSequencer::make()->recompute($manifest, $from);

        $stop->refresh();
        ManifestEvents::record($manifest, ManifestEvents::TYPE_STOP_ADDED, $by, $stop, null, ManifestEvents::snapshot($stop), [
            'meta' => array_filter(array_merge(['position' => $position, 'totals' => $totals], $meta), fn ($value) => $value !== null),
        ]);

        return $stop;
    }

    /**
     * Hold a driver's new stop for dispatch to approve (driverRouteChangesNeedApproval). The
     * route does not change; a `proposed` event marked pending carries what would be added.
     */
    public function propose(Manifest $manifest, array $attributes, int $position, ?string $afterStopId, string $by, array $meta = []): array
    {
        $place = $attributes['place'];
        $event = ManifestEvents::record($manifest, 'proposed', $by, null, null, [
            'change' => 'stop_added',
            'stop'   => array_filter([
                'kind'               => $attributes['kind'],
                'label'              => $attributes['label'] ?? null,
                'planned_duration_s' => $attributes['planned_duration_s'] ?? null,
                'place'              => $place->uuid,
                'place_id'           => $place->public_id,
                'position'           => $position,
                'after_stop_id'      => $afterStopId,
            ], fn ($value) => $value !== null),
        ], [
            'meta' => array_filter(array_merge(['status' => 'pending', 'change' => 'stop_added', 'source' => 'add_stop'], $meta), fn ($value) => $value !== null),
        ]);

        return ['pending' => true, 'proposal_id' => $event?->uuid, 'revision' => (int) $manifest->revision];
    }

    /* -- Removing ---------------------------------------------------------------------------- */

    /** Take a stop of no order off its manifest, and work the legs out again. */
    public function remove(ManifestStop $stop, string $by): ?Manifest
    {
        $manifest = Manifest::where('uuid', $stop->manifest_uuid)->first();
        ManifestBuilder::make()->removeStop($stop, $by, $by === ManifestEvents::SOURCE_DRIVER ? 'driver_removed' : 'removed');

        $manifest = $manifest ? Manifest::where('uuid', $manifest->uuid)->first() : null;
        if ($manifest) {
            ManifestSequencer::make()->recompute($manifest);
        }

        return $manifest;
    }

    /* -- Places ------------------------------------------------------------------------------- */

    /**
     * The place a new stop is at: an existing place of the organisation (`place`), or a new
     * one at `latitude` / `longitude` with an optional `name` and `address`.
     *
     * @return array{0: ?Place, 1: ?array} the place, or [code, message] when there is none to use
     */
    public function placeFrom(array $input, string $companyUuid, ?Driver $driver = null): array
    {
        $placeId = $input['place'] ?? null;
        if (is_string($placeId) && $placeId !== '') {
            $place = Place::where('company_uuid', $companyUuid)
                ->where(fn ($query) => $query->where('public_id', $placeId)->orWhere('uuid', $placeId))
                ->first();
            if (!$place) {
                return [null, ['unknown_place', 'That place is not one of your organisation\'s.', 422]];
            }
            if (!ManifestSequencer::pointOf($place)) {
                return [null, ['place_has_no_location', 'That place has no location on the map, so it cannot go on a route.', 422]];
            }

            return [$place, null];
        }

        $lat = $input['latitude'] ?? null;
        $lng = $input['longitude'] ?? null;
        if (!is_numeric($lat) || !is_numeric($lng)) {
            return [null, ['place_required', 'Say where the waypoint is: a place, or latitude and longitude.', 422]];
        }
        $point = new Point((float) $lat, (float) $lng);
        if (!ManifestSequencer::validPoint($point)) {
            return [null, ['place_has_no_location', 'Those coordinates are not a place on the map.', 422]];
        }

        $name    = static::clean($input['name'] ?? null, 120);
        $address = static::clean($input['address'] ?? null, 190);

        $attributes = [
            'company_uuid' => $companyUuid,
            'name'         => $name,
            'street1'      => $address,
            'location'     => $point,
            'meta'         => ['added_from' => 'navigator_route_stop'],
        ];
        if ($driver) {
            $attributes['owner_uuid'] = $driver->uuid;
            $attributes['owner_type'] = Driver::class;
        }

        // No address given ("Here"): the street, when a geocoder can tell it from the point.
        if (!$address && Geocoding::canGeocode('reverse')) {
            try {
                $found = Geocoding::lookupCoordinates((float) $lat, (float) $lng)->first();
                if ($found) {
                    $geo = Place::createFromAddress($found);
                    foreach (['street1', 'street2', 'city', 'province', 'postal_code', 'neighborhood', 'district', 'country'] as $key) {
                        if (!empty($geo->{$key})) {
                            $attributes[$key] = $geo->{$key};
                        }
                    }
                }
            } catch (\Throwable $e) {
                Log::info('A route stop\'s address could not be looked up.', ['error' => $e->getMessage()]);
            }
        }

        $place = Place::create($attributes);

        return [$place, null];
    }

    protected static function clean($value, int $max): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $value = trim($value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }

    /* -- Finishing fuel and break stops --------------------------------------------------------- */

    /** A fill-up was logged: the fuel stop it was made at is done. */
    public function afterFillUp(FuelReport $report): void
    {
        try {
            $driver = $report->driver_uuid ? Driver::where('uuid', $report->driver_uuid)->first() : null;
            if (!$driver) {
                return;
            }
            $stops = $this->openStopsOfKind($driver, 'fuel');
            if (!$stops) {
                return;
            }

            $at   = array_values(array_filter($stops, fn ($stop) => $stop->status === 'arrived'));
            $stop = $at[0] ?? null;
            if (!$stop) {
                $where = ManifestSequencer::pointOf($report->location) ?? ManifestSequencer::pointOf($driver);
                if ($where) {
                    $nearest = null;
                    foreach ($stops as $candidate) {
                        $p = ManifestSequencer::pointOf($candidate->place);
                        $m = $p ? MatrixProvider::metres($where, $p) : null;
                        if ($m !== null && $m <= static::FUEL_RADIUS_M && (!$nearest || $m < $nearest[1])) {
                            $nearest = [$candidate, $m];
                        }
                    }
                    $stop = $nearest[0] ?? null;
                }
            }
            if ($stop) {
                ManifestStopSync::make()->mark($stop, 'completed', ManifestEvents::SOURCE_DRIVER);
                $this->noteFinishedBy($stop, ['finished_by' => 'fuel_report', 'fuel_report' => $report->public_id]);
            }
        } catch (\Throwable $e) {
            Log::warning('A fuel stop could not be finished from a fill-up.', ['report' => $report->public_id ?? null, 'error' => $e->getMessage()]);
        }
    }

    /** A break ended: the break stop it was planned for is done. */
    public function afterBreak(DriverBreak $break): void
    {
        try {
            if (!$break->ended_at) {
                return;
            }
            $driver = Driver::where('uuid', $break->driver_uuid)->first();
            if (!$driver) {
                return;
            }
            $stops = $this->openStopsOfKind($driver, 'break');
            if (!$stops) {
                return;
            }
            $at   = array_values(array_filter($stops, fn ($stop) => $stop->status === 'arrived'));
            $stop = $at[0] ?? $stops[0];
            ManifestStopSync::make()->mark($stop, 'completed', ManifestEvents::SOURCE_DRIVER);
            $this->noteFinishedBy($stop, ['finished_by' => 'break', 'break_started_at' => Carbon::parse($break->started_at)->toISOString()]);
        } catch (\Throwable $e) {
            Log::warning('A break stop could not be finished from a break.', ['break' => $break->uuid ?? null, 'error' => $e->getMessage()]);
        }
    }

    /** The driver's open stops of a kind on today's manifest (or one still open), in their order. */
    protected function openStopsOfKind(Driver $driver, string $kind): array
    {
        $manifests = Manifest::where('driver_uuid', $driver->uuid)
            ->whereIn('status', Manifest::OPEN_STATUSES)
            ->whereDate('scheduled_date', '<=', ManifestBuilder::today($driver))
            ->pluck('uuid');
        if ($manifests->isEmpty()) {
            return [];
        }

        return ManifestStop::whereIn('manifest_uuid', $manifests)
            ->whereNull('order_uuid')
            ->where('kind', $kind)
            ->whereIn('status', ['pending', 'arrived'])
            ->with(['place', 'manifest'])
            ->orderBy('sequence')
            ->get()
            ->all();
    }

    protected function noteFinishedBy(ManifestStop $stop, array $note): void
    {
        $meta = array_merge((array) ($stop->meta ?? []), $note);
        ManifestStop::withoutEvents(fn () => ManifestStop::where('uuid', $stop->uuid)->update(['meta' => json_encode($meta)]));
    }
}
