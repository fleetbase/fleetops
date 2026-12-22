<?php

namespace Fleetbase\FleetOps\Http\Controllers\Internal\v1;

use Carbon\Carbon;
use Fleetbase\FleetOps\Models\Manifest;
use Fleetbase\FleetOps\Models\ManifestEvent;
use Fleetbase\FleetOps\Models\ManifestStop;
use Fleetbase\FleetOps\Support\Manifests\ManifestApprovals;
use Fleetbase\FleetOps\Support\Manifests\ManifestEvents;
use Fleetbase\FleetOps\Support\Manifests\ManifestHistory;
use Fleetbase\FleetOps\Support\Manifests\ManifestPins;
use Fleetbase\FleetOps\Support\Manifests\ManifestRevert;
use Fleetbase\FleetOps\Support\Manifests\ManifestSequencer;
use Fleetbase\FleetOps\Support\Manifests\ManifestStops;
use Fleetbase\FleetOps\Support\Manifests\ManifestStopSync;
use Fleetbase\FleetOps\Support\Manifests\ManifestTiming;
use Fleetbase\FleetOps\Support\NavigatorSettings;
use Fleetbase\FleetOps\Tracking\ManifestRouteService;
use Fleetbase\FleetOps\Traits\AuthorizesMethods;
use Fleetbase\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Dispatch's side of drivers' routes (route optimisation phase 4), for the console's
 * Operations › Routes map and the manifest panel.
 *
 *   GET    manifests/day?date=                     the day's routes: driver, vehicle, status,
 *                                                  progress, finish, revision, pending proposals,
 *                                                  road geometry for the map (`geometry=0` leaves it out);
 *                                                  `manifest=` narrows it to that one route
 *   GET    manifests/{id}/plan                     the panel: stops in order (role/kind, status,
 *                                                  arrival estimate, window, locks), proposals
 *   GET    manifests/{id}/events                   the history, newest first, paged, with summaries
 *   GET    manifests/{id}/proposals                its pending proposals
 *   POST   manifests/{id}/sequence                 a new order: { stop_ids, revision, source?,
 *                                                  proposal_token?, allow_arrived? }
 *   POST   manifests/{id}/optimize                 re-optimise with the organisation's engine;
 *                                                  `dry_run=1` answers the proposal, else it is applied
 *   POST   manifests/{id}/stops                    add a stop of no order { kind, place | latitude +
 *                                                  longitude [+ name, address], label?, planned_duration_s?,
 *                                                  after_stop_id? | position? }
 *   DELETE manifests/{id}/stops/{stop}             take a stop of no order off
 *   POST   manifests/{id}/stops/{stop}/lock        { locked } lock or unlock any stop still to do
 *   GET    manifest-proposals?date=                the company's pending proposals
 *   POST   manifest-proposals/{id}/approve         apply one
 *   POST   manifest-proposals/{id}/decline         { reason? }
 *   POST   manifest-events/{id}/revert             put a driver's (or dispatch's) change back
 *
 * Everything that changes a route answers with the panel (as `plan`), with its new revision.
 */
class ManifestDispatchController extends Controller
{
    use AuthorizesMethods;

    public function __construct()
    {
        $this->authorizeMethods([
            'day'               => 'list order',
            'plan'              => 'view order',
            'events'            => 'view order',
            'manifestProposals' => 'view order',
            'proposals'         => 'list order',
            'sequence'          => 'update order',
            'optimize'          => 'update order',
            'addStop'           => 'update order',
            'removeStop'        => 'update order',
            'lockStop'          => 'update order',
            'approve'           => 'update order',
            'decline'           => 'update order',
            'revert'            => 'update order',
        ]);
    }

    /* -- Reading ---------------------------------------------------------------------- */

    public function day(Request $request): JsonResponse
    {
        $date = $this->dateFrom($request->input('date'));
        /*
         * The day's routes, and any route still being driven from an earlier day. A driver who
         * started yesterday's route (or one dated in UTC, a day behind them) is on it today in the
         * app, so dispatch sees it today too, marked as carried over. Not for days to come.
         */
        $carryOver = $date >= now()->subDay()->toDateString() && $date <= now()->addDay()->toDateString();
        $manifests = Manifest::where('company_uuid', session('company'))
            // One route only (`manifest=`): Scope draws the chosen route without the day's geometry.
            ->when($request->filled('manifest'), fn ($query) => $query->where('public_id', $request->input('manifest')))
            ->where(function ($query) use ($date, $carryOver) {
                $query->whereDate('scheduled_date', $date);
                if ($carryOver) {
                    $query->orWhere(fn ($q) => $q->whereDate('scheduled_date', '<', $date)->whereIn('status', ['active', 'in_progress']));
                }
            })
            ->whereNotIn('status', ['cancelled', 'canceled'])
            ->with(['driver', 'vehicle', 'stops' => fn ($q) => $q->orderBy('sequence')->with('place')])
            ->orderBy('created_at')
            ->get();

        $pending  = ManifestApprovals::pendingCounts($manifests->pluck('uuid')->all());
        $geometry = $request->input('geometry', '1') !== '0';
        $routes   = app(ManifestRouteService::class);

        $rows = $manifests->map(function (Manifest $manifest) use ($pending, $geometry, $routes, $date) {
            $row                 = $this->summary($manifest, $pending[$manifest->uuid] ?? 0);
            $row['carried_over'] = $manifest->scheduled_date && $manifest->scheduled_date->toDateString() < $date;
            // Each stop against its plan, and the route as a whole (Scope › Routes, fleetbase#377).
            $timing        = ManifestTiming::of($manifest->stops, $manifest->status);
            $row['state']  = $timing['state'];
            $row['late_s'] = $timing['late_s'];
            $row['stops']  = $manifest->stops->values()->map(fn (ManifestStop $stop, int $index) => [
                'id'                => $stop->public_id,
                'sequence'          => (int) $stop->sequence,
                'status'            => $stop->status,
                'kind'              => $stop->kind,
                'role'              => $stop->role,
                'name'              => ManifestPins::nameOf($stop),
                'location'          => $this->locationOf($stop),
                'estimated_arrival' => $stop->estimated_arrival?->toISOString(),
                'actual_arrival'    => $stop->actual_arrival?->toISOString(),
                'timing'            => $timing['stops'][$index]['timing'] ?? null,
                'late_s'            => $timing['stops'][$index]['late_s'] ?? 0,
            ])->all();
            $row['route'] = null;
            if ($geometry && $manifest->stops->count() >= 2) {
                try {
                    $route        = $routes->route($manifest, false);
                    $row['route'] = ['polyline' => $route['polyline'] ?? null, 'distance_m' => $route['distance_m'] ?? null, 'duration_s' => $route['duration_s'] ?? null, 'provider' => $route['provider'] ?? null];
                } catch (\Throwable $e) {
                    Log::info('A manifest route could not be drawn for the day view.', ['manifest' => $manifest->public_id, 'error' => $e->getMessage()]);
                }
            }

            return $row;
        })->values()->all();

        return response()->json([
            'date'              => $date,
            'manifests'         => $rows,
            'pending_proposals' => array_sum($pending),
        ]);
    }

    public function plan(string $id): JsonResponse
    {
        $manifest = $this->findManifest($id);
        if (!$manifest) {
            return response()->apiError('Manifest not found.', 404);
        }

        return response()->json($this->planOf($manifest));
    }

    public function events(Request $request, string $id): JsonResponse
    {
        $manifest = $this->findManifest($id);
        if (!$manifest) {
            return response()->apiError('Manifest not found.', 404);
        }

        $limit = max(1, min(100, (int) $request->input('limit', 25)));
        $page  = ManifestEvent::where('manifest_uuid', $manifest->uuid)
            ->orderByDesc('created_at')
            ->paginate($limit, ['*'], 'page', max(1, (int) $request->input('page', 1)));

        return response()->json([
            'events' => ManifestHistory::present($page->items()),
            'meta'   => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    public function manifestProposals(string $id): JsonResponse
    {
        $manifest = $this->findManifest($id);
        if (!$manifest) {
            return response()->apiError('Manifest not found.', 404);
        }
        $approvals = ManifestApprovals::make();

        return response()->json(['proposals' => ManifestApprovals::pendingQuery($manifest->company_uuid, $manifest)->with('manifest')->get()->map(fn ($event) => $approvals->present($event))->values()->all()]);
    }

    public function proposals(Request $request): JsonResponse
    {
        $query = ManifestApprovals::pendingQuery(session('company'))->with('manifest');
        if ($request->filled('date')) {
            $date = $this->dateFrom($request->input('date'));
            $query->whereHas('manifest', fn ($q) => $q->whereDate('scheduled_date', $date));
        }
        $approvals = ManifestApprovals::make();

        return response()->json(['proposals' => $query->limit(200)->get()->map(fn ($event) => $approvals->present($event))->values()->all()]);
    }

    /* -- Editing ---------------------------------------------------------------------- */

    /**
     * A new order from dispatch. Same checks as the driver's (every stop still to do once,
     * an order's points in their order), except dispatch may move locked stops; the stop
     * the driver is at moves only with `allow_arrived: true`. Completed and skipped stops
     * stay first. 409 `revision_changed` when the route changed since it was read.
     */
    public function sequence(Request $request, string $id): JsonResponse
    {
        $manifest = $this->findManifest($id);
        if (!$manifest) {
            return response()->apiError('Manifest not found.', 404);
        }
        if ($refusal = $this->refuseClosed($manifest)) {
            return $refusal;
        }

        $stopIds = $request->input('stop_ids');
        if (!is_array($stopIds) || !$stopIds) {
            return response()->apiError('stop_ids must list the waypoints in their new order.', 422, ['code' => 'stop_ids_required']);
        }
        if (!is_numeric($request->input('revision'))) {
            return response()->apiError('revision is required: the revision of the route the order was made against.', 422, ['code' => 'revision_required']);
        }
        if ((int) $request->input('revision') !== (int) $manifest->revision) {
            return $this->revisionChanged($manifest);
        }
        $source = $request->input('source') === ManifestSequencer::SOURCE_OPTIMISE ? ManifestSequencer::SOURCE_OPTIMISE : ManifestSequencer::SOURCE_MANUAL;

        $sequencer           = ManifestSequencer::make();
        [$ordered, $refusal] = $sequencer->validate($manifest, array_values($stopIds), ['dispatch' => true, 'allow_arrived' => $request->boolean('allow_arrived')]);
        if (!$ordered) {
            return response()->apiError($refusal[1], 422, ['code' => $refusal[0]]);
        }

        $proposal = $sequencer->proposal($request->input('proposal_token'), $manifest);
        if ($proposal && ($proposal['revision'] !== (int) $manifest->revision || $proposal['stop_ids'] !== array_map(fn ($stop) => $stop->public_id, $ordered))) {
            $proposal = null;
        }

        try {
            $sequencer->apply($manifest, $ordered, ManifestEvents::SOURCE_DISPATCH, $source, null, array_filter(['proposal_token_used' => $proposal ? true : null]), $proposal);
        } catch (\Throwable $e) {
            Log::warning('A dispatch sequence could not be applied.', ['manifest' => $manifest->public_id, 'error' => $e->getMessage()]);

            return response()->apiError('The new order could not be saved. The route is unchanged.', 500, ['code' => 'sequence_failed']);
        }

        return response()->json($this->planOf($manifest->fresh()));
    }

    /**
     * Re-optimise with the organisation's engine (ManifestSequencer: VROOM when it runs it,
     * else the built-in solver on its road matrix). Locks and the stop the driver is at are
     * kept. `dry_run=1` answers the proposal (before / after on roads, moves, warnings and a
     * `proposal_token`); apply it with `sequence` and `source: optimise`. Without `dry_run`
     * it is applied at once.
     */
    public function optimize(Request $request, string $id): JsonResponse
    {
        $manifest = $this->findManifest($id);
        if (!$manifest) {
            return response()->apiError('Manifest not found.', 404);
        }
        if ($refusal = $this->refuseClosed($manifest)) {
            return $refusal;
        }

        $sequencer = ManifestSequencer::make();
        try {
            $plan = $sequencer->plan($manifest, ['objective' => $request->input('objective') === 'distance' ? 'distance' : 'time']);
        } catch (\Throwable $e) {
            Log::warning('A manifest could not be optimised for dispatch.', ['manifest' => $manifest->public_id, 'error' => $e->getMessage()]);

            return response()->apiError('The route could not be optimised. Try again in a moment.', 503, ['code' => 'optimise_failed']);
        }

        if ($request->boolean('dry_run')) {
            // Names, so the console can say what moved without a second read.
            $names = ManifestStop::where('manifest_uuid', $manifest->uuid)->with('place')->get()->mapWithKeys(fn ($stop) => [$stop->public_id => ManifestPins::nameOf($stop)]);
            foreach ($plan['stops'] as &$row) {
                $row['name'] = $names[$row['id']] ?? null;
            }
            unset($row);

            return response()->json($plan);
        }

        if (!$plan['unchanged']) {
            [$ordered] = $sequencer->validate($manifest, $plan['stop_ids'], ['dispatch' => true]);
            if ($ordered) {
                $sequencer->apply($manifest, $ordered, ManifestEvents::SOURCE_DISPATCH, ManifestSequencer::SOURCE_OPTIMISE, null, [], $sequencer->proposal($plan['proposal_token'], $manifest));
            }
        }

        return response()->json($this->planOf($manifest->fresh()));
    }

    public function addStop(Request $request, string $id): JsonResponse
    {
        $manifest = $this->findManifest($id);
        if (!$manifest) {
            return response()->apiError('Manifest not found.', 404);
        }
        if ($refusal = $this->refuseClosed($manifest)) {
            return $refusal;
        }

        $kind = $request->input('kind', 'custom');
        if (!in_array($kind, ManifestStops::KINDS, true)) {
            return response()->apiError('kind must be one of: ' . implode(', ', ManifestStops::KINDS) . '.', 422, ['code' => 'invalid_kind']);
        }
        $duration = $request->input('planned_duration_s');
        if ($duration !== null && $duration !== '') {
            if (!is_numeric($duration) || (int) $duration < 0 || (int) $duration > ManifestStops::MAX_DURATION_S) {
                return response()->apiError('planned_duration_s must be a number of seconds, up to 12 hours.', 422, ['code' => 'invalid_duration']);
            }
            $duration = (int) $duration;
        } else {
            $duration = ManifestStops::defaultDuration($kind, $manifest->company_uuid);
        }

        $stops             = ManifestStops::make();
        [$place, $refusal] = $stops->placeFrom($request->only(['place', 'latitude', 'longitude', 'name', 'address']), $manifest->company_uuid);
        if ($refusal) {
            return response()->apiError($refusal[1], $refusal[2], ['code' => $refusal[0]]);
        }

        // Dispatch puts it where it says: after a stop, at a position among those still to do, or where it fits best.
        $position = null;
        $afterId  = $request->input('after_stop_id');
        if (is_string($afterId) && $afterId !== '') {
            $position = $stops->positionAfter($manifest, $afterId);
            if ($position === null) {
                return response()->apiError('after_stop_id is not a waypoint on this route.', 422, ['code' => 'unknown_stop']);
            }
        } elseif (is_numeric($request->input('position'))) {
            $position = max(0, (int) $request->input('position'));
        }
        $fit = null;
        if ($position === null) {
            try {
                $fit      = $stops->fit($manifest, ManifestSequencer::pointOf($place), (int) ($duration ?? 0));
                $position = $fit['position'];
            } catch (\Throwable) {
                $position = PHP_INT_MAX;
            }
        }

        $label = is_string($request->input('label')) && trim($request->input('label')) !== '' ? mb_substr(trim($request->input('label')), 0, 120) : null;
        try {
            $stops->add($manifest, ['kind' => $kind, 'place' => $place, 'label' => $label, 'planned_duration_s' => $duration], $position, ManifestEvents::SOURCE_DISPATCH, null, array_filter([
                'placed'           => $fit ? 'best' : 'given',
                'added_duration_s' => $fit['added_duration_s'] ?? null,
                'measured'         => $fit['measured'] ?? null,
            ], fn ($v) => $v !== null));
        } catch (\Throwable $e) {
            Log::warning('Dispatch could not add a stop to a manifest.', ['manifest' => $manifest->public_id, 'error' => $e->getMessage()]);

            return response()->apiError('The waypoint could not be added. The route is unchanged.', 500, ['code' => 'add_stop_failed']);
        }

        return response()->json($this->planOf($manifest->fresh()), 201);
    }

    public function removeStop(string $id, string $stopId): JsonResponse
    {
        $manifest = $this->findManifest($id);
        $stop     = $manifest ? $this->findStop($manifest, $stopId) : null;
        if (!$stop) {
            return response()->apiError('Waypoint not found.', 404);
        }
        if ($stop->order_uuid) {
            return response()->apiError('This waypoint is part of an order; it comes off the route with the order (unassign or edit the order).', 422, ['code' => 'order_stop']);
        }
        if ($stop->status !== 'pending') {
            return response()->apiError($stop->status === 'arrived' ? 'The driver is at this waypoint: it can be marked done or skipped, not removed.' : 'This waypoint is done already.', 422, ['code' => 'stop_not_pending']);
        }

        $after = ManifestStops::make()->remove($stop, ManifestEvents::SOURCE_DISPATCH);
        if (!$after) {
            return response()->json(['id' => $manifest->public_id, 'deleted' => true]);
        }

        return response()->json($this->planOf($after));
    }

    public function lockStop(Request $request, string $id, string $stopId): JsonResponse
    {
        $manifest = $this->findManifest($id);
        $stop     = $manifest ? $this->findStop($manifest, $stopId) : null;
        if (!$stop) {
            return response()->apiError('Waypoint not found.', 404);
        }
        if (in_array($stop->status, ManifestStop::DONE_STATUSES, true)) {
            return response()->apiError('This waypoint is done already.', 422, ['code' => 'stop_not_pending']);
        }
        if (is_numeric($request->input('revision')) && (int) $request->input('revision') !== (int) $manifest->revision) {
            return $this->revisionChanged($manifest);
        }

        ManifestPins::make()->dispatchSetLocked($manifest, $stop, $request->boolean('locked'));

        return response()->json($this->planOf($manifest->fresh()));
    }

    /* -- Approvals and revert ------------------------------------------------------------ */

    public function approve(string $id): JsonResponse
    {
        $event = $this->findEvent($id);
        if (!$event) {
            return response()->apiError('Proposal not found.', 404);
        }

        $result = ManifestApprovals::make()->approve($event);
        if ($result[0] === 'refused') {
            return response()->json(['error' => $result[3], 'errors' => [$result[3]], 'code' => $result[2]], $result[1]);
        }

        return response()->json($this->planOf($result[1]));
    }

    public function decline(Request $request, string $id): JsonResponse
    {
        $event = $this->findEvent($id);
        if (!$event) {
            return response()->apiError('Proposal not found.', 404);
        }
        $reason = $request->input('reason');
        if ($reason !== null && (!is_string($reason) || mb_strlen($reason) > 500)) {
            return response()->apiError('reason must be text, up to 500 characters.', 422, ['code' => 'invalid_reason']);
        }
        $reason = is_string($reason) && trim($reason) !== '' ? trim($reason) : null;

        $result = ManifestApprovals::make()->decline($event, $reason);
        if ($result[0] === 'refused') {
            return response()->json(['error' => $result[3], 'errors' => [$result[3]], 'code' => $result[2]], $result[1]);
        }
        $manifest = $result[1];

        return $manifest && !$manifest->trashed() ? response()->json($this->planOf($manifest->fresh())) : response()->json(['declined' => true]);
    }

    public function revert(string $id): JsonResponse
    {
        $event = $this->findEvent($id);
        if (!$event) {
            return response()->apiError('Change not found.', 404);
        }

        try {
            $result = ManifestRevert::make()->revert($event);
        } catch (\Throwable $e) {
            Log::warning('A manifest change could not be put back.', ['event' => $event->uuid, 'error' => $e->getMessage()]);

            return response()->apiError('The change could not be put back. The route is unchanged.', 500, ['code' => 'revert_failed']);
        }
        if ($result[0] === 'refused') {
            return response()->json(['error' => $result[3], 'errors' => [$result[3]], 'code' => $result[2]], $result[1]);
        }

        return response()->json($this->planOf($result[1]));
    }

    /* -- Shapes ---------------------------------------------------------------------- */

    protected function planOf(Manifest $manifest): array
    {
        try {
            if (in_array($manifest->status, [...Manifest::OPEN_STATUSES, 'completed'], true)) {
                ManifestStopSync::make()->syncManifest($manifest);
            }
        } catch (\Throwable) {
        }
        $manifest->refresh();
        $manifest->load(['driver', 'vehicle', 'stops' => fn ($q) => $q->orderBy('sequence')->with(['place', 'waypoint', 'order.trackingNumber', 'order.payload'])]);

        $sequencer = ManifestSequencer::make();
        $stops     = $manifest->stops->map(function (ManifestStop $stop) use ($sequencer) {
            $window = null;
            try {
                $window = $sequencer->windowOf($stop);
            } catch (\Throwable) {
            }

            return [
                'id'                   => $stop->public_id,
                'sequence'             => (int) $stop->sequence,
                'kind'                 => $stop->kind,
                'role'                 => $stop->role,
                'label'                => $stop->label,
                'name'                 => ManifestPins::nameOf($stop),
                'address'              => $stop->place?->address,
                'location'             => $this->locationOf($stop),
                'status'               => $stop->status,
                'eta'                  => $stop->estimated_arrival ? Carbon::parse($stop->estimated_arrival)->toISOString() : null,
                'actual_arrival'       => $stop->actual_arrival ? Carbon::parse($stop->actual_arrival)->toISOString() : null,
                'window_start'         => $window && $window[0] ? Carbon::createFromTimestamp($window[0])->toISOString() : null,
                'window_end'           => $window && $window[1] ? Carbon::createFromTimestamp($window[1])->toISOString() : null,
                'locked'               => (bool) $stop->locked,
                'locked_by'            => ManifestPins::lockedBy($stop),
                'added_by'             => $stop->added_by,
                'planned_duration_s'   => $stop->planned_duration_s,
                'distance_from_prev_m' => $stop->distance_from_prev_m,
                'duration_from_prev_s' => $stop->duration_from_prev_s,
                'order'                => $stop->order ? ['id' => $stop->order->public_id, 'tracking_number' => $stop->order->trackingNumber?->tracking_number] : null,
                'removable'            => !$stop->order_uuid && $stop->status === 'pending',
            ];
        })->values()->all();

        $approvals = ManifestApprovals::make();
        $proposals = ManifestApprovals::pendingQuery($manifest->company_uuid, $manifest)->with('manifest')->get()->map(fn ($event) => $approvals->present($event))->values()->all();

        return [
            'manifest'  => $this->summary($manifest, count($proposals)),
            'stops'     => $stops,
            'proposals' => $proposals,
            'settings'  => [
                'driver_changes_need_approval' => NavigatorSettings::driverRouteChangesNeedApproval($manifest->company_uuid),
                'kinds'                        => ManifestStops::KINDS,
                // Named in the console's "Asking VROOM for the best order…" while it re-optimises.
                'optimisation_engine'          => $sequencer->usesVroom($manifest) ? 'vroom' : 'builtin',
            ],
        ];
    }

    /** A model's position as { latitude, longitude }, or null when it has none (or sits at 0,0). */
    protected static function positionOf($model): ?array
    {
        $point = $model?->location;
        if (!$point || !method_exists($point, 'getLat')) {
            return null;
        }
        $lat = (float) $point->getLat();
        $lng = (float) $point->getLng();
        if ($lat === 0.0 && $lng === 0.0) {
            return null;
        }

        return ['latitude' => $lat, 'longitude' => $lng];
    }

    protected function summary(Manifest $manifest, int $pending): array
    {
        $stops   = $manifest->relationLoaded('stops') ? $manifest->stops : $manifest->stops()->get();
        $done    = $stops->filter(fn ($s) => in_array($s->status, ManifestStop::DONE_STATUSES, true))->count();
        $open    = $stops->filter(fn ($s) => !in_array($s->status, ManifestStop::DONE_STATUSES, true));
        $last    = $open->last();
        $finish  = $last?->estimated_arrival ? Carbon::parse($last->estimated_arrival)->addSeconds((int) ($last->planned_duration_s ?? 0)) : null;
        $current = $stops->first(fn ($s) => $s->status === 'arrived') ?? $open->first();
        $driver  = $manifest->driver;
        $vehicle = $manifest->vehicle;

        return [
            'id'                => $manifest->public_id,
            'status'            => $manifest->status,
            'revision'          => (int) $manifest->revision,
            'scheduled_date'    => $manifest->scheduled_date?->toDateString(),
            'driver'            => $driver ? [
                'id'        => $driver->public_id,
                'uuid'      => $driver->uuid,
                'name'      => $driver->name,
                'phone'     => $driver->phone,
                'photo_url' => $driver->photo_url,
                'online'    => (bool) $driver->online,
                // Where the driver is, else their vehicle: the Routes page draws them from here and follows the socket.
                'location'  => static::positionOf($driver) ?? ($vehicle ? static::positionOf($vehicle) : null),
                'heading'   => is_numeric($driver->heading) ? (float) $driver->heading : null,
            ] : null,
            'vehicle'           => $vehicle ? ['id' => $vehicle->public_id, 'name' => $vehicle->display_name, 'plate_number' => $vehicle->plate_number] : null,
            'total'             => $stops->count(),
            'done'              => $done,
            'current_stop_id'   => $current?->public_id,
            'finish_at'         => $finish?->toISOString(),
            'total_distance_m'  => $manifest->total_distance_m,
            'total_duration_s'  => $manifest->total_duration_s,
            'optimized_at'      => $manifest->optimized_at?->toISOString(),
            'pending_proposals' => $pending,
            'started_at'        => $manifest->started_at?->toISOString(),
            'completed_at'      => $manifest->completed_at?->toISOString(),
        ];
    }

    protected function locationOf(ManifestStop $stop): ?array
    {
        $point = ManifestSequencer::pointOf($stop->place);

        return $point ? ['latitude' => (float) $point->getLat(), 'longitude' => (float) $point->getLng()] : null;
    }

    /* -- Lookups ---------------------------------------------------------------------- */

    protected function findManifest(string $id): ?Manifest
    {
        $company = session('company');
        if (!$company) {
            return null;
        }

        return Manifest::where('company_uuid', $company)->where(fn ($q) => $q->where('public_id', $id)->orWhere('uuid', $id))->first();
    }

    protected function findStop(Manifest $manifest, string $id): ?ManifestStop
    {
        return ManifestStop::where('manifest_uuid', $manifest->uuid)->where(fn ($q) => $q->where('public_id', $id)->orWhere('uuid', $id))->first();
    }

    protected function findEvent(string $id): ?ManifestEvent
    {
        $company = session('company');
        if (!$company) {
            return null;
        }

        return ManifestEvent::where('uuid', $id)->where('company_uuid', $company)->first();
    }

    protected function dateFrom($value): string
    {
        try {
            return is_string($value) && $value !== '' ? Carbon::parse($value)->toDateString() : now()->toDateString();
        } catch (\Throwable) {
            return now()->toDateString();
        }
    }

    protected function refuseClosed(Manifest $manifest): ?JsonResponse
    {
        return in_array($manifest->status, ['cancelled', 'canceled'], true)
            ? response()->apiError('This route was cancelled.', 422, ['code' => 'manifest_closed'])
            : null;
    }

    protected function revisionChanged(Manifest $manifest): JsonResponse
    {
        return response()->json([
            'error'    => 'The route changed since you opened it. It has been read again.',
            'errors'   => ['The route changed since you opened it. It has been read again.'],
            'code'     => 'revision_changed',
            'revision' => (int) $manifest->revision,
        ], 409);
    }
}
