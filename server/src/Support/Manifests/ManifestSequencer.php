<?php

namespace Fleetbase\FleetOps\Support\Manifests;

use Carbon\Carbon;
use Fleetbase\FleetOps\Models\Manifest;
use Fleetbase\FleetOps\Models\ManifestStop;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Orchestration\Support\OrchestratorSettings;
use Fleetbase\FleetOps\Support\DriverShifts;
use Fleetbase\FleetOps\Support\ManifestStopRole;
use Fleetbase\FleetOps\Support\Routing\MatrixProvider;
use Fleetbase\FleetOps\Support\Routing\RoutingProviderPolicy;
use Fleetbase\FleetOps\Support\Utils;
use Fleetbase\FleetOps\Tracking\ManifestRouteService;
use Fleetbase\LaravelMysqlSpatial\Types\Point;
use Fleetbase\Models\Setting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Re-sequences the stops a driver has still to do on one manifest, and applies a sequence.
 *
 * Two engines:
 *   - **VROOM**, when the organisation runs its Orchestrator on VROOM. Each order is a
 *     shipment (first point picked up, last delivered) so the pickup comes first; an
 *     order's points in between are jobs, and are checked after solving, because VROOM
 *     cannot chain more than two points. Anything VROOM gets wrong, leaves out, or fails
 *     on falls back to the built-in solver for the whole route, and the answer says why.
 *   - **The built-in solver**: cheapest feasible insertion, then 2-opt and or-opt moves
 *     under precedence, from several starting orders, on a road duration/distance matrix
 *     from the organisation's routing engine (MatrixProvider). Capped at MAX_STOPS stops
 *     and TIME_LIMIT seconds.
 *
 * What never moves: completed and skipped stops stay first, the stop the driver is at
 * (arrived) stays next, a locked stop keeps its place among the stops still to do, and
 * an order's points keep their own order. Time windows (the waypoint's, else the
 * order's) and service time are counted, as are the driver's shift end and a return to
 * the start when the vehicle returns to depot. What cannot be met is reported, not
 * dropped; stops that cannot be placed at all are listed and kept at the end.
 */
class ManifestSequencer
{
    public const MAX_STOPS  = 50;
    public const TIME_LIMIT = 5.0;

    public const ENGINE_VROOM   = 'vroom';
    public const ENGINE_BUILTIN = 'builtin';

    public const SOURCE_OPTIMISE = 'optimise';
    public const SOURCE_MANUAL   = 'manual';

    /** How long a dry run's proposal can be applied by its token. */
    public const PROPOSAL_TTL = 900;

    protected const PRECEDENCE_PENALTY = 1.0e12;

    /** Penalty per second late, per objective (time is in seconds, distance in metres). */
    protected const LATE_WEIGHT = ['time' => 60.0, 'distance' => 500.0, 'windows' => 100000.0];

    protected const SHIFT_WEIGHT = ['time' => 20.0, 'distance' => 150.0, 'windows' => 20.0];

    /** What a run can aim for: least driving time, fewest km, or every window met even if the day is longer. */
    public const OBJECTIVES = ['time', 'distance', 'windows'];

    /** The steps a run reports while it works ({@see plan()}'s `progress`), in order. */
    public const PHASES = ['matrix', 'solve', 'measure'];

    public static function make(): static
    {
        return app(static::class);
    }

    /* -- Planning ---------------------------------------------------------------------- */

    /**
     * A proposed sequence for the stops still to do. Nothing is written.
     *
     * Scope (all optional): `scope` all | from | next, with `from_stop` (the first stop that may
     * move; the ones before keep their order) or `count` (only the next N move; the rest keep
     * theirs); `keep_next` keeps the stop the driver is heading to first; `end_at_depot` true ends
     * the day at a depot stop on the route (else back at the start), false not at all, null as the
     * vehicle's return-to-depot says. Scoped stops are held in place the way a lock is.
     *
     * `progress`, a callable, is told each step as the run reaches it (matrix, solve, measure,
     * done), with what is known so far; the answer carries each step's time in `phases`.
     * `include_matrix` adds the duration matrix the solver worked on, so a client can price a
     * hand-made order on the same road times.
     *
     * @param array{from?: ?Point, objective?: string, measure?: bool, scope?: ?string, from_stop?: ?string, count?: ?int, keep_next?: bool, end_at_depot?: ?bool, progress?: ?callable, include_matrix?: bool} $options
     *
     * @throws \InvalidArgumentException `from_stop_not_found` when the scope's first stop is not one still to do
     */
    public function plan(Manifest $manifest, array $options = []): array
    {
        $started   = microtime(true);
        $objective = in_array($options['objective'] ?? 'time', static::OBJECTIVES, true) ? $options['objective'] ?? 'time' : 'time';
        $state     = $this->state($manifest, $options['from'] ?? null, $options);
        $warnings  = $state['warnings'];

        // Each step as it is reached, for a client waiting on the answer; and how long each took.
        $phases   = [];
        $progress = is_callable($options['progress'] ?? null) ? $options['progress'] : null;
        $report   = function (string $phase, array $data = []) use (&$phases, $progress) {
            if ($progress) {
                try {
                    $progress(['phase' => $phase, 'phases' => $phases] + $data);
                } catch (\Throwable) {
                }
            }
        };
        $places = count($state['points']);

        $engine         = static::ENGINE_BUILTIN;
        $fallbackReason = null;
        $optimised      = $state['optimise'];

        if (count($state['free']) >= 2) {
            $report('matrix', ['places' => $places, 'pairs' => $places * ($places - 1)]);
            $stepStarted = microtime(true);
            $matrix      = MatrixProvider::matrix($state['points'], $manifest->company_uuid, 'manifest:' . $manifest->uuid . ':' . (int) $manifest->revision);
            $phases[]    = ['key' => 'matrix', 'ms' => (int) round((microtime(true) - $stepStarted) * 1000), 'places' => $places, 'pairs' => $places * ($places - 1), 'engine' => $matrix['engine']];
            $model       = $this->model($state, $matrix, $objective);

            $vroom = $this->usesVroom($manifest);
            $report('solve', ['engine' => $vroom && $state['lockedCount'] === 0 ? static::ENGINE_VROOM : static::ENGINE_BUILTIN, 'time_limit_s' => static::TIME_LIMIT]);
            $stepStarted = microtime(true);

            $order = null;
            if ($vroom) {
                if ($state['lockedCount'] > 0) {
                    // Held in place by the run's own scope rather than by a lock: said as such.
                    $fallbackReason = $state['realLockedCount'] > 0 ? 'locked_waypoints' : 'scoped';
                } else {
                    try {
                        [$order, $fallbackReason] = $this->solveWithVroom($manifest, $model, $objective);
                        if ($order !== null) {
                            $engine = static::ENGINE_VROOM;
                        }
                    } catch (\Throwable $e) {
                        Log::warning('VROOM could not sequence a manifest; the built-in solver is used.', ['manifest' => $manifest->public_id, 'error' => $e->getMessage()]);
                        $fallbackReason = 'vroom_failed';
                    }
                }
            }

            $order ??= $this->solveBuiltIn($model, $started + static::TIME_LIMIT);
            $optimised = $this->merge($model, $order);

            // Never offer a sequence that scores worse than the one the driver has.
            if ($this->cost($model, $this->freeOrderOf($model, $state['optimise'])) < $this->cost($model, $order)) {
                $optimised = $state['optimise'];
            }

            if ($matrix['engine'] === 'haversine') {
                $fallbackReason ??= $matrix['fallback_reason'] ?: 'no_road_matrix';
            } elseif ($matrix['fallback_reason']) {
                $warnings[] = $matrix['fallback_reason'];
            }
            $matrixEngine = $matrix['engine'];
            $phases[]     = ['key' => 'solve', 'ms' => (int) round((microtime(true) - $stepStarted) * 1000), 'engine' => $engine];
        } else {
            $matrix       = null;
            $matrixEngine = null;
        }

        $report('measure');
        $stepStarted = microtime(true);

        $after  = $this->repairPrecedence([...$state['fixed'], ...$optimised, ...$state['tail']], $state['ranks']);
        $before = $state['all'];

        $stopIds = array_map(fn ($stop) => $stop->public_id, $after);
        // What is proposed must pass the checks a sequence is applied under; if it does not, the route stays as it is.
        [, $refusal] = $this->validate($manifest, $stopIds);
        if ($refusal) {
            Log::warning('An optimised manifest sequence failed its own checks; the current order is kept.', ['manifest' => $manifest->public_id, 'refusal' => $refusal]);
            $warnings[] = 'proposal_refused:' . $refusal[0];
            $after      = $before;
            $stopIds    = array_map(fn ($stop) => $stop->public_id, $after);
        }

        $beforeEval = $this->measure($manifest, $state, $this->pendingPart($before), $matrix, $options['measure'] ?? true);
        $afterEval  = $this->measure($manifest, $state, $this->pendingPart($after), $matrix, $options['measure'] ?? true);
        if ($beforeEval['measured'] !== $afterEval['measured']) {
            // Before and after are compared like for like: when the roads answered only one of them, both come from the matrix.
            $beforeEval = $this->measure($manifest, $state, $this->pendingPart($before), $matrix, false);
            $afterEval  = $this->measure($manifest, $state, $this->pendingPart($after), $matrix, false);
        }

        $phases[] = ['key' => 'measure', 'ms' => (int) round((microtime(true) - $stepStarted) * 1000), 'measured' => $afterEval['measured']];

        $beforeSequence = [];
        foreach ($before as $index => $stop) {
            $beforeSequence[$stop->uuid] = $index + 1;
        }

        $stops = [];
        foreach ($after as $index => $stop) {
            $window  = $state['windows'][$stop->uuid] ?? null;
            $eta     = $afterEval['etas'][$stop->uuid] ?? null;
            $stops[] = [
                'id'            => $stop->public_id,
                'from_sequence' => $beforeSequence[$stop->uuid] ?? null,
                'to_sequence'   => $index + 1,
                'eta'           => $eta ? Carbon::createFromTimestamp($eta)->toISOString() : null,
                'window_start'  => $window && $window[0] ? Carbon::createFromTimestamp($window[0])->toISOString() : null,
                'window_end'    => $window && $window[1] ? Carbon::createFromTimestamp($window[1])->toISOString() : null,
                'window_ok'     => $eta && $window && $window[1] ? $eta <= $window[1] : null,
                'locked'        => (bool) $stop->locked || $stop->status === 'arrived',
                // Who keeps it where it is: arrived (the driver is there), dispatch or driver (a lock or a pin), scope (this run left it alone).
                'held_by'       => $stop->status === 'arrived' ? 'arrived' : ($stop->locked ? (ManifestPins::lockedBy($stop) ?? 'dispatch') : (isset($state['scoped'][$stop->uuid]) ? 'scope' : null)),
                'service_s'     => (int) ($state['service'][$stop->uuid] ?? 0),
                'status'        => $stop->status,
            ];
        }

        $violations = [];
        foreach ($stops as $row) {
            if ($row['window_ok'] === false) {
                $late         = Carbon::parse($row['eta'])->timestamp - Carbon::parse($row['window_end'])->timestamp;
                $violations[] = ['type' => 'time_window', 'stop_id' => $row['id'], 'eta' => $row['eta'], 'window_end' => $row['window_end'], 'late_s' => $late];
            }
        }
        if ($state['shiftEnd'] && $afterEval['finish_ts'] && $afterEval['finish_ts'] > $state['shiftEnd']) {
            $violations[] = ['type' => 'shift_end', 'finish_at' => Carbon::createFromTimestamp($afterEval['finish_ts'])->toISOString(), 'shift_end' => Carbon::createFromTimestamp($state['shiftEnd'])->toISOString(), 'over_s' => $afterEval['finish_ts'] - $state['shiftEnd']];
        }
        foreach ($this->precedenceBreaks($after, $state['ranks']) as $stopId) {
            $violations[] = ['type' => 'precedence', 'stop_id' => $stopId];
        }

        $unchanged = $stopIds === array_map(fn ($stop) => $stop->public_id, $before);

        $result = [
            'manifest'        => $manifest->public_id,
            'revision'        => (int) $manifest->revision,
            'proposal_token'  => null,
            'engine'          => $engine,
            'matrix'          => $matrixEngine,
            'fallback_reason' => $fallbackReason,
            'objective'       => $objective,
            'scope'           => $state['scope'],
            'end_at'          => $state['endAt'],
            'unchanged'       => $unchanged,
            'moved'           => count(array_filter($stops, fn ($row) => $row['from_sequence'] !== $row['to_sequence'])),
            'before'          => $this->summary($beforeEval, $state),
            'after'           => $this->summary($afterEval, $state),
            'stop_ids'        => $stopIds,
            'stops'           => $stops,
            'violations'      => $violations,
            'unassignable'    => $state['unassignable'],
            'shift_end'       => $state['shiftEnd'] ? Carbon::createFromTimestamp($state['shiftEnd'])->toISOString() : null,
            'return_to_start' => $state['returnToStart'],
            'warnings'        => array_values(array_unique($warnings)),
            'phases'          => $phases,
            'solved_in_ms'    => (int) round((microtime(true) - $started) * 1000),
        ];

        // The proposed order's road, to draw while the driver decides.
        $result['after_route'] = $afterEval['route'] ?? null;

        if (($options['include_matrix'] ?? false) && $matrix) {
            // The road times the solver worked on: row and column 0 are the start, then the stops by id.
            $result['matrix_ids'] = ['start', ...array_map(fn ($stop) => $stop->public_id, $state['optimise'])];
            $result['durations']  = array_map(fn ($row) => array_map(fn ($v) => (int) round($v), $row), $matrix['durations']);
            $result['distances']  = array_map(fn ($row) => array_map(fn ($v) => (int) round($v), $row), $matrix['distances']);
            $result['start_at']   = Carbon::createFromTimestamp($state['startTs'])->toISOString();
        }

        $report('done', ['phases' => $phases]);

        if (!$unchanged) {
            $result['proposal_token'] = $this->rememberProposal($manifest, $result);
        }

        return $result;
    }

    /**
     * Whether the organisation optimises with VROOM: its Orchestrator runs on VROOM, or its
     * routing settings (or the platform's) name VROOM as the optimisation engine.
     */
    public function usesVroom(Manifest $manifest): bool
    {
        try {
            if (!RoutingProviderPolicy::allows('vroom', $manifest->company_uuid)) {
                return false;
            }
            if (OrchestratorSettings::engineForCompany($manifest->company_uuid) === 'vroom') {
                return true;
            }
            $routing = Setting::lookupForCompany($manifest->company_uuid, 'routing', []);
            $engine  = data_get($routing, 'optimization_engine') ?: data_get(RoutingProviderPolicy::settings(), 'defaults.optimization_engine');

            return $engine === 'vroom';
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Everything the solver needs to know about the manifest: stops split into what is
     * fixed, what is optimised and what cannot be, their windows, service times and
     * ranks, the start and the shift end.
     */
    public function state(Manifest $manifest, ?Point $from = null, array $options = []): array
    {
        $manifest->loadMissing(['driver', 'vehicle']);
        $all = ManifestStop::where('manifest_uuid', $manifest->uuid)->orderBy('sequence')->orderBy('created_at')->with(['place', 'waypoint', 'order'])->get()->all();

        $done    = array_values(array_filter($all, fn ($stop) => in_array($stop->status, ManifestStop::DONE_STATUSES, true)));
        $arrived = array_values(array_filter($all, fn ($stop) => $stop->status === 'arrived'));
        $pending = array_values(array_filter($all, fn ($stop) => !in_array($stop->status, [...ManifestStop::DONE_STATUSES, 'arrived'], true)));

        $warnings     = [];
        $unassignable = [];
        $optimise     = [];
        $tail         = [];
        foreach ($pending as $stop) {
            if (!static::pointOf($stop->place)) {
                $tail[]         = $stop;
                $unassignable[] = ['stop_id' => $stop->public_id, 'reason' => 'no_location'];
            } elseif (count($optimise) >= static::MAX_STOPS) {
                $tail[]         = $stop;
                $unassignable[] = ['stop_id' => $stop->public_id, 'reason' => 'over_limit'];
            } else {
                $optimise[] = $stop;
            }
        }
        // Stops past the cap keep their order, ahead of the ones with no place to go.
        usort($tail, fn ($a, $b) => (static::pointOf($a->place) ? 0 : 1) <=> (static::pointOf($b->place) ? 0 : 1) ?: $a->sequence <=> $b->sequence);

        // Where the route starts: the stop the driver is at, else where they say they are, else their last position.
        $origin      = null;
        $lastArrived = end($arrived) ?: null;
        if ($lastArrived && static::pointOf($lastArrived->place)) {
            $origin = static::pointOf($lastArrived->place);
        } elseif ($from && static::validPoint($from)) {
            $origin = $from;
        } elseif ($manifest->driver && static::pointOf($manifest->driver)) {
            $origin = static::pointOf($manifest->driver);
        }
        if (!$origin) {
            $warnings[] = 'missing_driver_location';
            $origin     = $optimise ? static::pointOf($optimise[0]->place) : null;
        }

        $windows = [];
        $service = [];
        foreach ($all as $stop) {
            $windows[$stop->uuid] = $this->windowOf($stop);
            $service[$stop->uuid] = $this->serviceOf($stop);
        }

        $ranks = $this->ranks($all);

        // End at the depot: a depot stop on the route goes last; without one the day ends back at the start.
        $endAtDepot    = array_key_exists('end_at_depot', $options) && $options['end_at_depot'] !== null ? (bool) $options['end_at_depot'] : null;
        $returnToStart = (bool) $manifest->vehicle?->return_to_depot;
        $endAt         = null;
        $depotStop     = null;
        // Only when asked for: without the option a run ends as the vehicle's setting says, as it always has.
        if ($endAtDepot === true) {
            foreach ($optimise as $stop) {
                if ($stop->kind === 'depot' && !$stop->locked) {
                    $depotStop = $stop;
                }
            }
        }
        if ($depotStop) {
            $optimise      = [...array_values(array_filter($optimise, fn ($stop) => $stop !== $depotStop)), $depotStop];
            $returnToStart = false;
            $endAt         = ['kind' => 'depot', 'stop_id' => $depotStop->public_id, 'name' => $depotStop->label ?: $depotStop->place?->name];
        } elseif ($endAtDepot !== null) {
            $returnToStart = $endAtDepot;
        }
        if (!$endAt && $returnToStart) {
            $endAt = ['kind' => 'start'];
        }

        // What this run leaves where it is, by slot: before the chosen stop, past the first N, the next stop, the depot.
        $scope  = in_array($options['scope'] ?? 'all', ['all', 'from', 'next'], true) ? ($options['scope'] ?? 'all') : 'all';
        $hold   = [];
        if ($scope === 'from') {
            $at = null;
            foreach ($optimise as $index => $stop) {
                if ($stop->public_id === ($options['from_stop'] ?? null) || $stop->uuid === ($options['from_stop'] ?? null)) {
                    $at = $index;
                }
            }
            if ($at === null) {
                throw new \InvalidArgumentException('from_stop_not_found');
            }
            for ($i = 0; $i < $at; $i++) {
                $hold[$i] = true;
            }
        } elseif ($scope === 'next') {
            $count = max(1, (int) ($options['count'] ?? 0));
            for ($i = $count; $i < count($optimise); $i++) {
                $hold[$i] = true;
            }
        }
        if (($options['keep_next'] ?? false) && !$arrived && $optimise) {
            $hold[0] = true;
        }
        if ($depotStop) {
            $hold[count($optimise) - 1] = true;
        }

        $locked     = [];
        $free       = [];
        $scoped     = [];
        $realLocked = 0;
        foreach ($optimise as $index => $stop) {
            if ($stop->locked || isset($hold[$index])) {
                $locked[$index] = $stop;
                if ($stop->locked) {
                    $realLocked++;
                } else {
                    $scoped[$stop->uuid] = true;
                }
            } else {
                $free[] = $stop;
            }
        }

        $points = [$origin ?? new Point(0, 0)];
        foreach ($optimise as $stop) {
            $points[] = static::pointOf($stop->place);
        }

        $shiftEnd = null;
        if ($manifest->driver) {
            try {
                $shift = DriverShifts::todayFor($manifest->driver, ManifestBuilder::timezoneOf($manifest->driver));
                if ($shift && $shift->end_at) {
                    $shiftEnd = Carbon::parse($shift->end_at)->timestamp;
                }
            } catch (\Throwable) {
            }
        }

        return [
            'all'             => $all,
            'fixed'           => [...$done, ...$arrived],
            'optimise'        => $optimise,
            'tail'            => $tail,
            'free'            => $free,
            'locked'          => $locked,
            'lockedCount'     => count($locked),
            'realLockedCount' => $realLocked,
            'scoped'          => $scoped,
            'scope'           => ['type' => $scope, 'from_stop' => $scope === 'from' ? ($options['from_stop'] ?? null) : null, 'count' => $scope === 'next' ? max(1, (int) ($options['count'] ?? 0)) : null, 'keep_next' => (bool) ($options['keep_next'] ?? false)],
            'endAt'           => $endAt,
            'origin'          => $origin,
            'points'          => $points,
            'windows'         => $windows,
            'service'         => $service,
            'ranks'           => $ranks,
            'shiftEnd'        => $shiftEnd,
            'returnToStart'   => $returnToStart,
            'startTs'         => now()->timestamp + ($lastArrived ? (int) ($service[$lastArrived->uuid] ?? 0) : 0),
            'unassignable'    => $unassignable,
            'warnings'        => $warnings,
        ];
    }

    /**
     * The window at a stop as [start, end] unix seconds (either may be null): the
     * waypoint's own, else the order's for a drop-off or a waypoint.
     */
    public function windowOf(ManifestStop $stop): ?array
    {
        $start = null;
        $end   = null;
        try {
            if ($stop->isOrderPoint()) {
                $described = ManifestStopRole::describe($stop);
                $start     = $described['time_window_start'] ?? null;
                $end       = $described['time_window_end'] ?? null;
                if (!$start && !$end && $stop->role === ManifestStopRole::WAYPOINT) {
                    $start = $stop->order?->time_window_start;
                    $end   = $stop->order?->time_window_end;
                }
            }
        } catch (\Throwable) {
        }

        $start = $start ? Carbon::parse($start)->timestamp : null;
        $end   = $end ? Carbon::parse($end)->timestamp : null;

        return $start || $end ? [$start, $end] : null;
    }

    public function serviceOf(ManifestStop $stop): int
    {
        if ($stop->planned_duration_s !== null) {
            return (int) $stop->planned_duration_s;
        }

        return (int) ($stop->waypoint?->service_time ?? 0);
    }

    /**
     * Each order-point stop's place among its order's points (pickup first, waypoints in
     * their order, drop-off, return last), keyed by stop uuid. Stops of no order have none.
     */
    public function ranks(array $stops): array
    {
        $ranks   = [];
        $builder = ManifestBuilder::make();
        $byOrder = [];
        foreach ($stops as $stop) {
            if ($stop->order_uuid && $stop->isOrderPoint()) {
                $byOrder[$stop->order_uuid][] = $stop;
            }
        }
        foreach ($byOrder as $orderUuid => $group) {
            $order = $group[0]->order ?? Order::where('uuid', $orderUuid)->first();
            $keys  = $order ? array_flip(array_column($builder->pointsFor($order, true), 'key')) : [];
            foreach ($group as $stop) {
                $ranks[$stop->uuid] = $keys[ManifestBuilder::stopKey($stop)] ?? match ($stop->role) {
                    ManifestStopRole::PICKUP => -1,
                    ManifestStopRole::RETURN => 1000,
                    default                  => 500,
                };
            }
        }

        return $ranks;
    }

    /* -- The solver's model --------------------------------------------------------------- */

    /**
     * Plain arrays for the inner loops: slot i of the optimised list is matrix index i + 1;
     * matrix index 0 is the start.
     */
    protected function model(array $state, array $matrix, string $objective): array
    {
        $slots    = count($state['optimise']);
        $orderIds = [];
        $nodes    = [];
        foreach ($state['optimise'] as $slot => $stop) {
            $window  = $state['windows'][$stop->uuid] ?? null;
            $orderId = $stop->order_uuid && isset($state['ranks'][$stop->uuid]) ? ($orderIds[$stop->order_uuid] ??= count($orderIds)) : -1;
            $nodes[] = [
                'matrix' => $slot + 1,
                'stop'   => $stop,
                'start'  => $window[0] ?? null,
                'end'    => $window[1] ?? null,
                'svc'    => (int) ($state['service'][$stop->uuid] ?? 0),
                'order'  => $orderId,
                'rank'   => $state['ranks'][$stop->uuid] ?? 0,
            ];
        }

        // Ranks already reached by an order's stops that are done or under way: none of its
        // later points may be placed before them, and those are behind us anyway.
        $free   = [];
        $locked = [];
        foreach ($nodes as $slot => $node) {
            if (isset($state['locked'][$slot])) {
                $locked[$slot] = $slot;
            } else {
                $free[] = $slot;
            }
        }

        return [
            'nodes'     => $nodes,
            'slots'     => $slots,
            'free'      => $free,
            'locked'    => $locked,
            'durations' => $matrix['durations'],
            'distances' => $matrix['distances'],
            'objective' => $objective,
            'startTs'   => $state['startTs'],
            'shiftEnd'  => $state['shiftEnd'],
            'return'    => $state['returnToStart'],
            'orders'    => count($orderIds),
        ];
    }

    /** The full optimised list: locked slots where they are, free slots filled in the given order. */
    protected function mergeSlots(array $model, array $freeOrder): array
    {
        $out  = [];
        $next = 0;
        for ($slot = 0; $slot < $model['slots']; $slot++) {
            $out[] = isset($model['locked'][$slot]) ? $slot : $freeOrder[$next++];
        }

        return $out;
    }

    protected function merge(array $model, array $freeOrder): array
    {
        return array_map(fn ($slot) => $model['nodes'][$slot]['stop'], $this->mergeSlots($model, $freeOrder));
    }

    /** The free slots, in the order the given stops have them. */
    protected function freeOrderOf(array $model, array $stops): array
    {
        $slotOf = [];
        foreach ($model['nodes'] as $slot => $node) {
            $slotOf[$node['stop']->uuid] = $slot;
        }
        $out = [];
        foreach ($stops as $stop) {
            $slot = $slotOf[$stop->uuid] ?? null;
            if ($slot !== null && !isset($model['locked'][$slot])) {
                $out[] = $slot;
            }
        }

        return $out;
    }

    /** What a free order costs: travel (time or distance) plus penalties for lateness, overtime and precedence. */
    protected function cost(array $model, array $freeOrder): float
    {
        $nodes     = $model['nodes'];
        $durations = $model['durations'];
        $distances = $model['distances'];
        $time      = $model['startTs'];
        $distance  = 0.0;
        $late      = 0.0;
        $broken    = 0;
        $seen      = array_fill(0, max(1, $model['orders']), -PHP_INT_MAX);
        $prev      = 0;

        foreach ($this->mergeSlots($model, $freeOrder) as $slot) {
            $node = $nodes[$slot];
            $to   = $node['matrix'];
            $time += $durations[$prev][$to];
            $distance += $distances[$prev][$to];
            if ($node['start'] !== null && $time < $node['start']) {
                $time = $node['start'];
            }
            if ($node['end'] !== null && $time > $node['end']) {
                $late += $time - $node['end'];
            }
            $time += $node['svc'];
            if ($node['order'] >= 0) {
                if ($node['rank'] < $seen[$node['order']]) {
                    $broken++;
                } else {
                    $seen[$node['order']] = $node['rank'];
                }
            }
            $prev = $to;
        }

        if ($model['return']) {
            $time += $durations[$prev][0];
            $distance += $distances[$prev][0];
        }

        $objective = $model['objective'];
        $cost      = $objective === 'distance' ? $distance : ($time - $model['startTs']);
        $cost += $late * static::LATE_WEIGHT[$objective];
        if ($model['shiftEnd'] && $time > $model['shiftEnd']) {
            $cost += ($time - $model['shiftEnd']) * static::SHIFT_WEIGHT[$objective];
        }

        return $cost + $broken * static::PRECEDENCE_PENALTY;
    }

    /* -- The built-in solver ---------------------------------------------------------------- */

    /**
     * Several starting orders (the driver's own, cheapest feasible insertion, earliest
     * deadline first), each improved by or-opt and 2-opt moves until none helps or the
     * time is up. The best one wins.
     */
    protected function solveBuiltIn(array $model, float $deadline): array
    {
        $starts = [
            $model['free'],
            $this->cheapestInsertion($model),
            $this->earliestDeadline($model),
        ];

        $best     = $model['free'];
        $bestCost = $this->cost($model, $best);
        foreach ($starts as $index => $start) {
            // Each start gets a fair share of what time is left.
            $share    = max(0.2, ($deadline - microtime(true)) / (count($starts) - $index));
            $improved = $this->localSearch($model, $start, min($deadline, microtime(true) + $share));
            $cost     = $this->cost($model, $improved);
            if ($cost < $bestCost) {
                $best     = $improved;
                $bestCost = $cost;
            }
            if (microtime(true) >= $deadline) {
                break;
            }
        }

        return $best;
    }

    /** A stop's earlier points on its order that are still free. */
    protected function predecessors(array $model): array
    {
        $before = [];
        foreach ($model['free'] as $a) {
            $before[$a] = [];
            $na         = $model['nodes'][$a];
            if ($na['order'] < 0) {
                continue;
            }
            foreach ($model['free'] as $b) {
                $nb = $model['nodes'][$b];
                if ($a !== $b && $nb['order'] === $na['order'] && $nb['rank'] < $na['rank']) {
                    $before[$a][] = $b;
                }
            }
        }

        return $before;
    }

    /**
     * Build the route one stop at a time: of the stops whose earlier points are placed,
     * the one that adds least where it adds least, never ahead of its own earlier points.
     */
    protected function cheapestInsertion(array $model): array
    {
        $weights = $model['objective'] === 'distance' ? $model['distances'] : $model['durations'];
        $before  = $this->predecessors($model);
        $route   = [];
        $left    = array_flip($model['free']);

        while ($left) {
            $best = null;
            foreach (array_keys($left) as $slot) {
                $earliest = 0;
                foreach ($before[$slot] as $pred) {
                    $at = array_search($pred, $route, true);
                    if ($at === false) {
                        continue 2;
                    }
                    $earliest = max($earliest, $at + 1);
                }
                $m = $model['nodes'][$slot]['matrix'];
                for ($pos = $earliest; $pos <= count($route); $pos++) {
                    $prev  = $pos === 0 ? 0 : $model['nodes'][$route[$pos - 1]]['matrix'];
                    $next  = $pos < count($route) ? $model['nodes'][$route[$pos]]['matrix'] : null;
                    $delta = $weights[$prev][$m] + ($next !== null ? $weights[$m][$next] - $weights[$prev][$next] : 0.0);
                    if ($best === null || $delta < $best[2]) {
                        $best = [$slot, $pos, $delta];
                    }
                }
            }
            if ($best === null) {
                // Only a cycle in the ranks could leave nothing placeable; place what is left as it is.
                foreach (array_keys($left) as $slot) {
                    $route[] = $slot;
                }
                break;
            }
            array_splice($route, $best[1], 0, [$best[0]]);
            unset($left[$best[0]]);
        }

        return $route;
    }

    /** Earliest window end first (no window last), an order's points kept in their order. */
    protected function earliestDeadline(array $model): array
    {
        $free = $model['free'];
        usort($free, function ($a, $b) use ($model) {
            $na = $model['nodes'][$a];
            $nb = $model['nodes'][$b];
            $ea = $na['end'] ?? PHP_INT_MAX;
            $eb = $nb['end'] ?? PHP_INT_MAX;

            return $ea <=> $eb ?: $a <=> $b;
        });

        return $this->repairSlots($model, $free);
    }

    /** Move any stop placed ahead of an earlier point of its order to just after that point. */
    protected function repairSlots(array $model, array $order): array
    {
        $changed = true;
        $guard   = 0;
        while ($changed && $guard++ < 1000) {
            $changed = false;
            foreach ($order as $i => $a) {
                $na = $model['nodes'][$a];
                if ($na['order'] < 0) {
                    continue;
                }
                for ($j = $i + 1; $j < count($order); $j++) {
                    $nb = $model['nodes'][$order[$j]];
                    if ($nb['order'] === $na['order'] && $nb['rank'] < $na['rank']) {
                        $moved = $order[$j];
                        array_splice($order, $j, 1);
                        array_splice($order, $i, 0, [$moved]);
                        $changed = true;
                        break 2;
                    }
                }
            }
        }

        return array_values($order);
    }

    /** First-improvement or-opt (move 1 to 3 stops) and 2-opt (reverse a stretch). */
    protected function localSearch(array $model, array $order, float $deadline): array
    {
        $n = count($order);
        if ($n < 2) {
            return $order;
        }

        $cost     = $this->cost($model, $order);
        $improved = true;
        while ($improved && microtime(true) < $deadline) {
            $improved = false;

            // Or-opt: take a stretch of 1–3 and put it elsewhere.
            for ($len = 1; $len <= 3 && !$improved; $len++) {
                for ($i = 0; $i + $len <= $n && !$improved; $i++) {
                    $segment = array_slice($order, $i, $len);
                    $rest    = $order;
                    array_splice($rest, $i, $len);
                    for ($j = 0; $j <= count($rest); $j++) {
                        if ($j === $i) {
                            continue;
                        }
                        $candidate = $rest;
                        array_splice($candidate, $j, 0, $segment);
                        $c = $this->cost($model, $candidate);
                        if ($c + 1e-6 < $cost) {
                            $order    = $candidate;
                            $cost     = $c;
                            $improved = true;
                            break;
                        }
                    }
                    if (microtime(true) >= $deadline) {
                        return $order;
                    }
                }
            }

            // 2-opt: reverse the stretch between i and j.
            for ($i = 0; $i < $n - 1 && !$improved; $i++) {
                for ($j = $i + 1; $j < $n; $j++) {
                    $candidate = $order;
                    $reversed  = array_reverse(array_slice($order, $i, $j - $i + 1));
                    array_splice($candidate, $i, $j - $i + 1, $reversed);
                    $c = $this->cost($model, $candidate);
                    if ($c + 1e-6 < $cost) {
                        $order    = $candidate;
                        $cost     = $c;
                        $improved = true;
                        break;
                    }
                }
                if (microtime(true) >= $deadline) {
                    return $order;
                }
            }
        }

        return $order;
    }

    /* -- VROOM -------------------------------------------------------------------------------- */

    /**
     * Solve with VROOM on the same matrix. Returns [free order, null] or [null, why not].
     */
    protected function solveWithVroom(Manifest $manifest, array $model, string $objective): array
    {
        $now     = $model['startTs'];
        $rel     = fn (?int $ts) => $ts === null ? null : max(0, $ts - $now);
        $windows = function (array $node) use ($rel) {
            // A window already over cannot be met; it is left to the report, not to VROOM.
            if ($node['end'] !== null && $rel($node['end']) === 0) {
                return null;
            }
            if ($node['start'] === null && $node['end'] === null) {
                return null;
            }

            return [[$rel($node['start']) ?? 0, $rel($node['end']) ?? 10 * 86400]];
        };

        $idOf    = [];
        $slotOf  = [];
        $nextId  = 1;
        $jobs    = [];
        $ships   = [];
        $byOrder = [];
        foreach ($model['free'] as $slot) {
            $node = $model['nodes'][$slot];
            if ($node['order'] >= 0) {
                $byOrder[$node['order']][] = $slot;
            } else {
                $byOrder['s' . $slot] = [$slot];
            }
        }

        $step = function (int $slot) use ($model, $windows, &$idOf, &$slotOf, &$nextId) {
            $node          = $model['nodes'][$slot];
            $id            = $nextId++;
            $idOf[$slot]   = $id;
            $slotOf[$id]   = $slot;
            $out           = ['id' => $id, 'location_index' => $node['matrix'], 'service' => $node['svc']];
            $tw            = $windows($node);
            if ($tw) {
                $out['time_windows'] = $tw;
            }

            return $out;
        };

        foreach ($byOrder as $slots) {
            usort($slots, fn ($a, $b) => $model['nodes'][$a]['rank'] <=> $model['nodes'][$b]['rank']);
            if (count($slots) >= 2) {
                $first   = array_shift($slots);
                $last    = array_pop($slots);
                $ships[] = ['pickup' => $step($first), 'delivery' => $step($last)];
            }
            foreach ($slots as $slot) {
                $jobs[] = $step($slot);
            }
        }

        $vehicle = ['id' => 1, 'start_index' => 0, 'profile' => 'car'];
        if ($model['return']) {
            $vehicle['end_index'] = 0;
        }
        if ($model['shiftEnd'] && $model['shiftEnd'] > $now) {
            $vehicle['time_window'] = [0, $model['shiftEnd'] - $now];
        }
        if ($objective === 'distance') {
            $vehicle['costs'] = ['per_hour' => 0, 'per_km' => 1000];
        }

        $payload = [
            'vehicles' => [$vehicle],
            'matrices' => ['car' => [
                'durations' => array_map(fn ($row) => array_map(fn ($v) => (int) round($v), $row), $model['durations']),
                'distances' => array_map(fn ($row) => array_map(fn ($v) => (int) round($v), $row), $model['distances']),
            ]],
        ];
        if ($jobs) {
            $payload['jobs'] = $jobs;
        }
        if ($ships) {
            $payload['shipments'] = $ships;
        }

        $result = ManifestVroomClient::forCompany($manifest->company_uuid)->solve($payload);

        if (!empty($result['unassigned'])) {
            return [null, 'vroom_unassigned'];
        }

        $order = [];
        foreach ((array) data_get($result, 'routes.0.steps', []) as $s) {
            if (in_array($s['type'] ?? null, ['job', 'pickup', 'delivery'], true) && isset($slotOf[$s['id'] ?? null])) {
                $order[] = $slotOf[$s['id']];
            }
        }
        if (count($order) !== count($model['free'])) {
            return [null, 'vroom_incomplete'];
        }

        // VROOM chains two points per order; the ones in between are checked here.
        foreach ($order as $i => $a) {
            for ($j = $i + 1; $j < count($order); $j++) {
                $na = $model['nodes'][$a];
                $nb = $model['nodes'][$order[$j]];
                if ($na['order'] >= 0 && $na['order'] === $nb['order'] && $nb['rank'] < $na['rank']) {
                    return [null, 'vroom_precedence'];
                }
            }
        }

        return [$order, null];
    }

    /* -- Measuring ------------------------------------------------------------------------------ */

    /** The stops still to do, in order, that a route can drive to. */
    protected function pendingPart(array $stops): array
    {
        return array_values(array_filter($stops, fn ($stop) => !in_array($stop->status, [...ManifestStop::DONE_STATUSES, 'arrived'], true) && static::pointOf($stop->place)));
    }

    /**
     * How a sequence of the stops still to do drives: distance and time on the roads
     * (ManifestRouteService), else from the matrix; then arrival at each stop with waiting
     * for windows and service time, and when the driver finishes.
     */
    public function measure(Manifest $manifest, array $state, array $pending, ?array $matrix, bool $road = true): array
    {
        $legs     = [];
        $provider = null;
        $measured = null;
        $drawn    = null;
        $distance = null;
        $duration = null;

        if ($road && $pending && $state['origin']) {
            try {
                $route = app(ManifestRouteService::class)->routeThrough($manifest, $pending, $state['origin']);
                if (($route['provider'] ?? 'none') !== 'none' && count($route['legs'] ?? []) === count($pending)) {
                    $provider = $route['provider'];
                    $measured = in_array($provider, ['calculated', 'calculate'], true) ? 'straight_line' : 'road';
                    $drawn    = $measured === 'road' ? $route : null;
                    $distance = $route['distance_m'] !== null ? (int) round($route['distance_m']) : null;
                    $duration = $route['duration_s'] !== null ? (int) round($route['duration_s']) : null;
                    foreach ($route['legs'] as $leg) {
                        if ($leg['to_stop']) {
                            $legs[$leg['to_stop']] = ['distance_m' => $leg['distance_m'], 'duration_s' => $leg['duration_s']];
                        }
                    }
                }
            } catch (\Throwable $e) {
                Log::warning('A proposed manifest route could not be measured on the roads.', ['manifest' => $manifest->public_id, 'error' => $e->getMessage()]);
            }
        }

        // Matrix index of each optimised stop, for what the road answer did not cover.
        $index = [];
        foreach ($state['optimise'] as $slot => $stop) {
            $index[$stop->uuid] = $slot + 1;
        }
        $points = $state['points'];

        $time       = $state['startTs'];
        $driveTotal = 0.0;
        $distTotal  = 0.0;
        $etas       = [];
        $prevIndex  = 0;
        $prevPoint  = $state['origin'];
        $missed     = 0;
        foreach ($pending as $stop) {
            $leg = $legs[$stop->public_id] ?? null;
            $to  = $index[$stop->uuid] ?? null;
            if ($leg && $leg['duration_s'] !== null) {
                $legDuration = (float) $leg['duration_s'];
                $legDistance = (float) ($leg['distance_m'] ?? 0);
            } elseif ($matrix && $to !== null && $prevIndex !== null) {
                $legDuration = (float) $matrix['durations'][$prevIndex][$to];
                $legDistance = (float) $matrix['distances'][$prevIndex][$to];
            } else {
                $point       = static::pointOf($stop->place);
                $metres      = $prevPoint && $point ? MatrixProvider::metres($prevPoint, $point) * MatrixProvider::DETOUR_FACTOR : 0.0;
                $legDistance = $metres;
                $legDuration = $metres / MatrixProvider::STRAIGHT_LINE_SPEED;
                $measured ??= 'straight_line';
            }
            $driveTotal += $legDuration;
            $distTotal += $legDistance;
            $time += $legDuration;
            $window = $state['windows'][$stop->uuid] ?? null;
            if ($window && $window[0] && $time < $window[0]) {
                $time = $window[0];
            }
            $etas[$stop->uuid] = (int) round($time);
            if ($window && $window[1] && $time > $window[1]) {
                $missed++;
            }
            $time += (int) ($state['service'][$stop->uuid] ?? 0);
            $prevIndex = $to;
            $prevPoint = static::pointOf($stop->place) ?? $prevPoint;
        }

        if ($state['returnToStart'] && $pending && $state['origin']) {
            $last = end($pending);
            $back = $matrix && isset($index[$last->uuid]) ? (float) $matrix['durations'][$index[$last->uuid]][0] : MatrixProvider::metres(static::pointOf($last->place), $state['origin']) * MatrixProvider::DETOUR_FACTOR / MatrixProvider::STRAIGHT_LINE_SPEED;
            $time += $back;
        }

        $measured ??= $matrix ? ($matrix['engine'] === 'haversine' ? 'straight_line' : 'matrix') : 'straight_line';

        return [
            'distance_m'     => $distance ?? (int) round($distTotal),
            'duration_s'     => $duration ?? (int) round($driveTotal),
            'finish_ts'      => $pending ? (int) round($time) : null,
            'etas'           => $etas,
            'legs'           => $legs,
            'windows_missed' => $missed,
            'measured'       => $measured,
            'provider'       => $provider,
            // The road itself, shaped as GET manifests/{id}/route answers, when the roads answered.
            'route'      => $drawn ? array_intersect_key($drawn, array_flip(['polyline', 'distance_m', 'duration_s', 'provider', 'leg_geometry', 'legs'])) : null,
        ];
    }

    protected function summary(array $eval, array $state): array
    {
        return [
            'distance_m'     => $eval['distance_m'],
            'duration_s'     => $eval['duration_s'],
            'finish_at'      => $eval['finish_ts'] ? Carbon::createFromTimestamp($eval['finish_ts'])->toISOString() : null,
            'windows_missed' => $eval['windows_missed'],
            'measured'       => $eval['measured'],
            'provider'       => $eval['provider'],
        ];
    }

    /* -- Precedence ---------------------------------------------------------------------------- */

    /**
     * Move any stop still to do that sits ahead of an earlier point of its order (only
     * possible around stops that cannot move, or that had no place to go) to just after it.
     */
    public function repairPrecedence(array $stops, array $ranks): array
    {
        $guard = 0;
        do {
            $changed = false;
            foreach ($stops as $i => $a) {
                if (!isset($ranks[$a->uuid]) || in_array($a->status, [...ManifestStop::DONE_STATUSES, 'arrived'], true) || $a->locked) {
                    continue;
                }
                for ($j = $i + 1; $j < count($stops); $j++) {
                    $b = $stops[$j];
                    if ($b->order_uuid === $a->order_uuid && isset($ranks[$b->uuid]) && $ranks[$b->uuid] < $ranks[$a->uuid]
                        && !in_array($b->status, [...ManifestStop::DONE_STATUSES, 'arrived'], true)) {
                        // `a` goes after `b`.
                        array_splice($stops, $i, 1);
                        array_splice($stops, $j, 0, [$a]);
                        $changed = true;
                        break 2;
                    }
                }
            }
        } while ($changed && ++$guard < 500);

        return array_values($stops);
    }

    /** Public ids of stops placed ahead of an earlier point of their order that is still to do. */
    public function precedenceBreaks(array $stops, array $ranks): array
    {
        $breaks = [];
        foreach ($stops as $i => $a) {
            if (!isset($ranks[$a->uuid]) || in_array($a->status, ManifestStop::DONE_STATUSES, true)) {
                continue;
            }
            for ($j = $i + 1; $j < count($stops); $j++) {
                $b = $stops[$j];
                if ($b->order_uuid === $a->order_uuid && isset($ranks[$b->uuid]) && $ranks[$b->uuid] < $ranks[$a->uuid] && !in_array($b->status, ManifestStop::DONE_STATUSES, true)) {
                    $breaks[] = $a->public_id;
                    break;
                }
            }
        }

        return $breaks;
    }

    /* -- Proposals ----------------------------------------------------------------------------- */

    protected function rememberProposal(Manifest $manifest, array $result): string
    {
        $token = Str::random(40);
        Cache::put('manifest_proposal:' . $token, [
            'manifest'   => $manifest->uuid,
            'revision'   => (int) $manifest->revision,
            'stop_ids'   => $result['stop_ids'],
            'engine'     => $result['engine'],
            'matrix'     => $result['matrix'],
            'before'     => $result['before'],
            'after'      => $result['after'],
            'violations' => count($result['violations']),
        ], static::PROPOSAL_TTL);

        return $token;
    }

    public function proposal(?string $token, Manifest $manifest): ?array
    {
        if (!$token) {
            return null;
        }
        $proposal = Cache::get('manifest_proposal:' . $token);

        return is_array($proposal) && ($proposal['manifest'] ?? null) === $manifest->uuid ? $proposal : null;
    }

    /* -- Applying a sequence ---------------------------------------------------------------------- */

    /**
     * Check a sequence sent for a manifest: every stop still to do exactly once, arrived and
     * locked stops where they are, an order's points in their order. Returns
     * [stops in the new order (all of them), null] or [null, [code, message]].
     *
     * @param string[]                                     $stopIds public ids (or uuids); completed and skipped ones may be left out
     * @param array{dispatch?: bool, allow_arrived?: bool} $options dispatch may move locked stops; the stop
     *                                                              the driver is at moves only with allow_arrived
     */
    public function validate(Manifest $manifest, array $stopIds, array $options = []): array
    {
        $dispatch     = (bool) ($options['dispatch'] ?? false);
        $allowArrived = $dispatch && (bool) ($options['allow_arrived'] ?? false);
        $all          = ManifestStop::where('manifest_uuid', $manifest->uuid)->orderBy('sequence')->orderBy('created_at')->with(['place', 'order'])->get()->all();
        $byId         = [];
        foreach ($all as $stop) {
            $byId[$stop->public_id] = $stop;
            $byId[$stop->uuid]      = $stop;
        }

        $done    = array_values(array_filter($all, fn ($stop) => in_array($stop->status, ManifestStop::DONE_STATUSES, true)));
        $current = array_values(array_filter($all, fn ($stop) => !in_array($stop->status, ManifestStop::DONE_STATUSES, true)));

        $given = [];
        $seen  = [];
        foreach ($stopIds as $id) {
            $stop = is_string($id) ? ($byId[$id] ?? null) : null;
            if (!$stop) {
                return [null, ['unknown_stop', 'A waypoint in the sequence is not on this route: ' . (is_string($id) ? $id : '?') . '.']];
            }
            if (isset($seen[$stop->uuid])) {
                return [null, ['duplicate_stop', 'A waypoint is in the sequence twice: ' . $stop->public_id . '.']];
            }
            $seen[$stop->uuid] = true;
            if (!in_array($stop->status, ManifestStop::DONE_STATUSES, true)) {
                $given[] = $stop;
            }
        }

        if (count($given) !== count($current)) {
            return [null, ['stops_mismatch', 'The sequence must hold every waypoint still to do, once.']];
        }

        // The stop the driver is at comes first of what is left; a locked stop keeps its place among the rest.
        $arrived     = array_values(array_filter($current, fn ($stop) => $stop->status === 'arrived'));
        $currentRest = array_values(array_filter($current, fn ($stop) => $stop->status !== 'arrived'));
        if (!$allowArrived) {
            foreach ($arrived as $index => $stop) {
                if ($given[$index]->uuid !== $stop->uuid) {
                    return [null, ['arrived_moved', $dispatch
                        ? 'Waypoint ' . $stop->public_id . ' cannot move: the driver is at it. Move it anyway to change that.'
                        : 'Waypoint ' . $stop->public_id . ' cannot move: you are at it.']];
                }
            }
        }
        if (!$dispatch) {
            $givenRest = array_slice($given, count($arrived));
            foreach ($currentRest as $index => $stop) {
                if ($stop->locked && $givenRest[$index]->uuid !== $stop->uuid) {
                    return [null, ['locked_moved', 'Waypoint ' . $stop->public_id . ' cannot move: it is locked in place.']];
                }
            }
        }

        $breaks = $this->precedenceBreaks([...$done, ...$given], $this->ranks($all));
        if ($breaks) {
            return [null, ['precedence', 'An order\'s waypoints must keep their order (pickup before drop-off): ' . implode(', ', $breaks) . '.']];
        }

        return [[...$done, ...$given], null];
    }

    /**
     * Write a sequence: new sequence numbers, legs and arrival estimates for the stops
     * still to do, the manifest's totals, a new revision and a `sequenced` event.
     *
     * @param ManifestStop[] $ordered every stop, in the new order (from validate())
     */
    public function apply(Manifest $manifest, array $ordered, string $by, string $source, ?Point $from = null, array $meta = [], ?array $proposal = null): Manifest
    {
        $beforeIds = ManifestStop::where('manifest_uuid', $manifest->uuid)->orderBy('sequence')->pluck('public_id')->all();
        $afterIds  = array_map(fn ($stop) => $stop->public_id, $ordered);

        $stateBefore = $this->state($manifest, $from);
        $matrix      = null;
        try {
            if (count($stateBefore['optimise']) >= 2) {
                $matrix = MatrixProvider::matrix($stateBefore['points'], $manifest->company_uuid, 'manifest:' . $manifest->uuid . ':' . (int) $manifest->revision);
            }
        } catch (\Throwable) {
        }

        $beforeEval = $proposal['before'] ?? null;
        if (!$beforeEval) {
            try {
                $beforeEval = $this->summary($this->measure($manifest, $stateBefore, $this->pendingPart($stateBefore['all']), $matrix), $stateBefore);
            } catch (\Throwable) {
                $beforeEval = null;
            }
        }

        DB::transaction(function () use ($ordered) {
            $sequence = 0;
            foreach ($ordered as $stop) {
                $sequence++;
                if ((int) $stop->sequence !== $sequence) {
                    ManifestStop::withoutEvents(fn () => ManifestStop::where('uuid', $stop->uuid)->update(['sequence' => $sequence]));
                    $stop->sequence = $sequence;
                }
            }
        });

        // Legs, arrivals and totals for the new order.
        $afterEval = null;
        try {
            $afterEval = $this->measure($manifest, $stateBefore, $this->pendingPart($ordered), $matrix);
            $this->writeLegs($manifest, $ordered, $afterEval, $stateBefore);
        } catch (\Throwable $e) {
            Log::warning('Legs of a re-sequenced manifest could not be worked out.', ['manifest' => $manifest->public_id, 'error' => $e->getMessage()]);
        }
        $afterSummary = $afterEval ? $this->summary($afterEval, $stateBefore) : null;

        if ($source === static::SOURCE_OPTIMISE) {
            $manifest->update(['optimized_at' => now(), 'optimized_by' => session('user') ?: null]);
        }
        $manifest->bumpRevision();

        // Differences only between like and like: two road answers, or two estimates.
        $comparable    = $beforeEval && $afterSummary && ($beforeEval['measured'] ?? null) === ($afterSummary['measured'] ?? null);
        $distanceDelta = $comparable && isset($beforeEval['distance_m'], $afterSummary['distance_m']) ? (int) $afterSummary['distance_m'] - (int) $beforeEval['distance_m'] : null;
        $durationDelta = $comparable && isset($beforeEval['duration_s'], $afterSummary['duration_s']) ? (int) $afterSummary['duration_s'] - (int) $beforeEval['duration_s'] : null;

        // A proposal waiting for dispatch was made against an older route: it no longer applies.
        $manifestMeta = (array) ($manifest->fresh()?->meta ?? []);
        if (isset($manifestMeta['pending_proposal'])) {
            unset($manifestMeta['pending_proposal']);
            Manifest::withoutEvents(fn () => Manifest::where('uuid', $manifest->uuid)->update(['meta' => json_encode($manifestMeta)]));
        }

        ManifestEvents::record($manifest, ManifestEvents::TYPE_SEQUENCED, $by, null, ['stops' => $beforeIds, 'totals' => $beforeEval], ['stops' => $afterIds, 'totals' => $afterSummary], [
            'distance_delta_m' => $distanceDelta,
            'duration_delta_s' => $durationDelta,
            'meta'             => array_filter(array_merge([
                'source' => $source,
                'engine' => $proposal['engine'] ?? null,
                'matrix' => $proposal['matrix'] ?? null,
                'moved'  => $this->movedCount($beforeIds, $afterIds),
            ], $meta), fn ($value) => $value !== null),
        ]);

        return $manifest;
    }

    /**
     * Hold a driver's sequence for dispatch to approve (driverRouteChangesNeedApproval).
     * Nothing about the route changes; the proposal is a `proposed` event marked pending
     * and is named on the manifest's meta.
     */
    public function propose(Manifest $manifest, array $ordered, string $by, string $source, array $meta = [], ?array $proposal = null): array
    {
        $beforeIds = ManifestStop::where('manifest_uuid', $manifest->uuid)->orderBy('sequence')->pluck('public_id')->all();
        $afterIds  = array_map(fn ($stop) => $stop->public_id, $ordered);

        $event = ManifestEvents::record($manifest, 'proposed', $by, null, ['stops' => $beforeIds, 'totals' => $proposal['before'] ?? null], ['stops' => $afterIds, 'totals' => $proposal['after'] ?? null], [
            'distance_delta_m' => isset($proposal['before']['distance_m'], $proposal['after']['distance_m']) ? (int) $proposal['after']['distance_m'] - (int) $proposal['before']['distance_m'] : null,
            'duration_delta_s' => isset($proposal['before']['duration_s'], $proposal['after']['duration_s']) ? (int) $proposal['after']['duration_s'] - (int) $proposal['before']['duration_s'] : null,
            'meta'             => array_filter(array_merge(['status' => 'pending', 'source' => $source, 'engine' => $proposal['engine'] ?? null, 'moved' => $this->movedCount($beforeIds, $afterIds)], $meta), fn ($value) => $value !== null),
        ]);

        $manifestMeta                     = (array) ($manifest->meta ?? []);
        $manifestMeta['pending_proposal'] = [
            'event'    => $event?->uuid,
            'revision' => (int) $manifest->revision,
            'stop_ids' => $afterIds,
            'source'   => $source,
            'by'       => $by,
            'at'       => now()->toISOString(),
        ];
        Manifest::withoutEvents(fn () => Manifest::where('uuid', $manifest->uuid)->update(['meta' => json_encode($manifestMeta)]));

        return ['pending' => true, 'proposal_id' => $event?->uuid, 'revision' => (int) $manifest->revision];
    }

    protected function movedCount(array $before, array $after): int
    {
        $moved = 0;
        foreach ($after as $index => $id) {
            if (($before[$index] ?? null) !== $id) {
                $moved++;
            }
        }

        return $moved;
    }

    /**
     * Legs, arrival estimates and the manifest's totals worked out again for the stops in
     * the order they stand, after a stop was added or taken off. Returns the totals, or
     * null when they could not be worked out (the stops keep what they had).
     */
    public function recompute(Manifest $manifest, ?Point $from = null): ?array
    {
        try {
            $state  = $this->state($manifest, $from);
            $matrix = null;
            try {
                if (count($state['optimise']) >= 2) {
                    $matrix = MatrixProvider::matrix($state['points'], $manifest->company_uuid, 'manifest:' . $manifest->uuid . ':' . (int) $manifest->revision);
                }
            } catch (\Throwable) {
            }
            $eval = $this->measure($manifest, $state, $this->pendingPart($state['all']), $matrix);
            $this->writeLegs($manifest, $state['all'], $eval, $state);

            return $this->summary($eval, $state);
        } catch (\Throwable $e) {
            Log::warning('Legs of a manifest could not be worked out again.', ['manifest' => $manifest->public_id, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /** Legs from the previous stop, estimated arrivals and the manifest's totals. */
    protected function writeLegs(Manifest $manifest, array $ordered, array $eval, array $state): void
    {
        $index = [];
        foreach ($state['optimise'] as $slot => $stop) {
            $index[$stop->uuid] = $slot + 1;
        }

        $prevPoint = $state['origin'];
        foreach ($this->pendingPart($ordered) as $stop) {
            $leg   = $eval['legs'][$stop->public_id] ?? null;
            $point = static::pointOf($stop->place);
            if ($leg && $leg['distance_m'] !== null) {
                $distance = (int) round($leg['distance_m']);
                $duration = $leg['duration_s'] !== null ? (int) round($leg['duration_s']) : null;
            } else {
                $metres   = $prevPoint && $point ? MatrixProvider::metres($prevPoint, $point) * MatrixProvider::DETOUR_FACTOR : null;
                $distance = $metres !== null ? (int) round($metres) : null;
                $duration = $metres !== null ? (int) round($metres / MatrixProvider::STRAIGHT_LINE_SPEED) : null;
            }
            $eta = $eval['etas'][$stop->uuid] ?? null;
            ManifestStop::withoutEvents(fn () => ManifestStop::where('uuid', $stop->uuid)->update([
                'distance_from_prev_m' => $distance,
                'duration_from_prev_s' => $duration,
                'estimated_arrival'    => $eta ? Carbon::createFromTimestamp($eta) : null,
            ]));
            $prevPoint = $point ?? $prevPoint;
        }

        $totals = ManifestStop::where('manifest_uuid', $manifest->uuid)->selectRaw('SUM(distance_from_prev_m) as d, SUM(duration_from_prev_s) as t')->first();
        Manifest::withoutEvents(fn () => Manifest::where('uuid', $manifest->uuid)->update([
            'total_distance_m' => $totals?->d !== null ? (int) $totals->d : null,
            'total_duration_s' => $totals?->t !== null ? (int) $totals->t : null,
        ]));
    }

    /* -- Points ---------------------------------------------------------------------------------- */

    public static function pointOf($subject): ?Point
    {
        try {
            $point = $subject ? Utils::getPointFromMixed($subject) : null;
        } catch (\Throwable) {
            return null;
        }

        return $point && static::validPoint($point) ? $point : null;
    }

    public static function validPoint(Point $point): bool
    {
        $lat = (float) $point->getLat();
        $lng = (float) $point->getLng();

        return is_finite($lat) && is_finite($lng) && abs($lat) <= 90 && abs($lng) <= 180 && !(abs($lat) < 0.000001 && abs($lng) < 0.000001);
    }
}
