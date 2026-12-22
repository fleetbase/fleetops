<?php

namespace Fleetbase\FleetOps\Http\Controllers\Api\v1;

use Fleetbase\FleetOps\Http\Resources\v1\Manifest as ManifestResource;
use Fleetbase\FleetOps\Http\Resources\v1\ManifestStop as ManifestStopResource;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Manifest;
use Fleetbase\FleetOps\Models\ManifestStop;
use Fleetbase\FleetOps\Support\DriverToken;
use Fleetbase\FleetOps\Support\Manifests\ManifestBuilder;
use Fleetbase\FleetOps\Support\Manifests\ManifestEvents;
use Fleetbase\FleetOps\Support\Manifests\ManifestPins;
use Fleetbase\FleetOps\Support\Manifests\ManifestSequencer;
use Fleetbase\FleetOps\Support\Manifests\ManifestStops;
use Fleetbase\FleetOps\Support\Manifests\ManifestStopSync;
use Fleetbase\FleetOps\Support\NavigatorSettings;
use Fleetbase\FleetOps\Support\Utils;
use Fleetbase\FleetOps\Tracking\ManifestRouteService;
use Fleetbase\Http\Controllers\Controller;
use Fleetbase\LaravelMysqlSpatial\Types\Point;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Driver-facing manifests.
 *
 * A manifest is a driver's route: an order-agnostic sequence of stops, which
 * may span several orders or none the driver has seen as an order. Everything a
 * driver app needs to *run* a route lived only behind the console's internal
 * namespace, so a driver could be assigned a route they had no way to read.
 *
 * These endpoints are deliberately narrow. A driver may read their own
 * manifests, update the stops on them, and re-sequence the ones they have not
 * done yet. They may not create, cancel or delete a manifest — that is dispatch
 * work, and it stays on the internal namespace.
 *
 * Only routes that were published reach a driver's own token: `published`, `active`,
 * `in_progress`, `completed`, and `cancelled` when it had been published. A draft is the
 * dispatcher's working copy; every endpoint here answers a driver 404 for one,
 * exactly as for a manifest that does not exist. The organisation's own key
 * (dispatch, integrations) sees every status.
 */
class ManifestController extends Controller
{
    /**
     * GET /v1/drivers/{id}/manifests.
     *
     * Defaults to what a driver actually needs on shift — today and anything
     * still unfinished — rather than their whole history, which on a busy fleet
     * is thousands of rows nobody asked for.
     */
    public function forDriver(Request $request, string $id)
    {
        $driver = static::findDriverRecord($id);
        if (!$driver) {
            return response()->apiError('Driver resource not found.', 404);
        }

        // `ensure=today`: today's manifest is built from the orders the driver holds when it
        // has not been yet, and kept in step with them (ManifestBuilder::ensureDay).
        if ($request->input('ensure') === 'today') {
            try {
                static::builder()->ensureDay($driver, null, ManifestEvents::requestSource());
            } catch (\Throwable $e) {
                Log::warning('Today\'s manifest could not be ensured.', ['driver' => $driver->public_id, 'error' => $e->getMessage()]);
            }
        }

        $query = static::manifestsFor($driver);

        if ($request->filled('status')) {
            $query->whereIn('status', Utils::arrayFrom($request->input('status')));
        }

        if ($request->filled('on')) {
            $query->whereDate('scheduled_date', $request->input('on'));
        }

        return ManifestResource::collection($query->limit((int) $request->input('limit', 30))->get());
    }

    /**
     * GET /v1/manifests/{id} — the route, with its stops in sequence.
     */
    public function show(string $id)
    {
        $manifest = static::findManifest($id);
        if (!$manifest) {
            return response()->apiError('Manifest resource not found.', 404);
        }

        try {
            // What the order flow finished since the last read shows as done.
            if (in_array($manifest->status, [...Manifest::OPEN_STATUSES, 'completed'], true)) {
                ManifestStopSync::make()->syncManifest($manifest);
            }
            // The driver opening today's route makes it active.
            if (DriverToken::isPersonToken() && $manifest->status === Manifest::STATUS_PUBLISHED && $manifest->driver_uuid
                && $manifest->scheduled_date?->toDateString() <= ManifestBuilder::today($manifest->driver)) {
                static::builder()->activate($manifest, ManifestEvents::SOURCE_DRIVER);
            }
        } catch (\Throwable $e) {
            Log::warning('Manifest could not be brought up to date on read.', ['manifest' => $manifest->public_id, 'error' => $e->getMessage()]);
        }

        $manifest->refresh();
        $manifest->load(['driver', 'vehicle', 'stops' => fn ($q) => $q->orderBy('sequence')->with(['place', 'waypoint', 'order.trackingNumber', 'order.payload'])]);

        return new ManifestResource($manifest);
    }

    protected static function builder(): ManifestBuilder
    {
        return app(ManifestBuilder::class);
    }

    /**
     * GET /v1/manifests/{id}/route — the road the stops are joined by.
     *
     * Without this a driver app can only join a manifest's stops with straight
     * lines, which cross rivers and buildings and say nothing about the drive.
     * The line comes from the organisation's routing engine, the same one that
     * draws a single order's route.
     *
     * `remaining=1` routes only through the stops still to do, from the driver's
     * last known position when there is one, so a map can draw "from here".
     *
     * A map without a road line is still a usable map, so a routing engine that
     * is missing or failing is answered with `polyline: null` and a warning, not
     * an error: the app then draws its own straight lines.
     */
    public function route(Request $request, string $id)
    {
        $manifest = static::findManifest($id);
        if (!$manifest) {
            return response()->apiError('Manifest resource not found.', 404);
        }

        $remaining = $request->boolean('remaining');

        try {
            return response()->json(app(ManifestRouteService::class)->route($manifest, $remaining));
        } catch (\Throwable $e) {
            Log::warning('Manifest route could not be built.', ['manifest' => $manifest->public_id, 'error' => $e->getMessage()]);

            return response()->json(ManifestRouteService::unavailable(['route_unavailable'], $remaining));
        }
    }

    /**
     * PATCH /v1/manifest-stops/{id}.
     *
     * Status changes go through the model's own transitions rather than being
     * written as a column, because arriving and completing carry side effects —
     * timestamps, the manifest starting on its first arrival and completing itself
     * once its last stop does.
     *
     * Completing a stop that stands for an order's point goes through the order flow
     * (ManifestStopSync): when the order's next step there completes it and needs
     * nothing captured, it is run; when the order needs proof, an inspection or an
     * earlier step, the answer is 409 with `code` and the reason, and nothing changes.
     *
     * `locked` (bool) pins or unpins the stop (ManifestPins), and the answer is then the
     * manifest, as GET manifests/{id}, with the new order, arrival estimates and revision:
     *
     *   A driver's own token: "Do this one next". Only a waypoint still to do; pinning moves
     *   it to right after the one they are at and locks it there (one pin at a time: a new
     *   pin replaces the old); unpinning leaves it where it is. Optional `revision` (409
     *   `revision_changed` when the route changed since). Refused with a `code`:
     *   403 reorder_not_allowed, 403 locked_by_dispatch, 422 stop_not_pending,
     *   422 precedence (with `must_come_first: {id, role, name}`). 202 `{pending: true}`
     *   when the organisation holds drivers' route changes for dispatch.
     *   Dispatch (an API key): locks or unlocks any stop where it stands.
     */
    public function updateStop(Request $request, string $id)
    {
        $stop = static::findStop($id);
        if (!$stop) {
            return response()->apiError('Manifest stop resource not found.', 404);
        }

        if ($request->has('locked')) {
            $locked = filter_var($request->input('locked'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($locked === null) {
                return response()->apiError('locked must be true or false.', 422, ['code' => 'invalid_locked']);
            }
            $manifest = Manifest::where('uuid', $stop->manifest_uuid)->first();
            $pins     = ManifestPins::make();

            if (ManifestEvents::requestSource() !== ManifestEvents::SOURCE_DRIVER) {
                $pins->dispatchSetLocked($manifest, $stop, $locked);

                return $this->show($manifest->public_id);
            }

            $revision = is_numeric($request->input('revision')) ? (int) $request->input('revision') : null;
            try {
                $result = $pins->driverSetLocked($manifest, $stop, $locked, $revision);
            } catch (\Throwable $e) {
                Log::warning('Manifest stop could not be pinned.', ['stop' => $stop->public_id, 'error' => $e->getMessage()]);

                return response()->apiError('The waypoint could not be pinned. Your route is unchanged.', 500, ['code' => 'pin_failed']);
            }

            return match ($result[0]) {
                'refused' => $result[1] === 409
                    ? response()->json(['error' => $result[3], 'code' => $result[2], ...$result[4]], 409)
                    : response()->apiError($result[3], $result[1], ['code' => $result[2], ...$result[4]]),
                'pending' => response()->json($result[1], 202),
                default   => $this->show($manifest->public_id),
            };
        }

        $status = $request->input('status');
        if ($status) {
            // Checked before it is applied: an unknown status must change
            // nothing, not fall through a match and then be refused.
            if (!in_array($status, ['arrived', 'completed', 'skipped'], true)) {
                return response()->apiError('Status must be one of: arrived, completed, skipped.', 422);
            }

            [$stop, $refusal] = ManifestStopSync::make()->applyStopStatus($stop, $status);
            if ($refusal) {
                return response()->json($refusal, 409);
            }
        }

        if ($request->filled('meta')) {
            // Who locked the stop is not the caller's to rewrite: a driver could otherwise lift dispatch's lock.
            $kept = array_intersect_key((array) ($stop->meta ?? []), ['locked_by' => true, 'locked_at' => true]);
            $stop->update(['meta' => array_merge((array) $request->input('meta'), $kept)]);
        }

        $stop->refresh();
        $stop->load(['place', 'waypoint', 'order.trackingNumber', 'order.payload']);

        return new ManifestStopResource($stop);
    }

    /**
     * POST /v1/manifests/{id}/optimize — re-sequence the stops still to do.
     *
     * This is the *driver's* optimise, not the orchestrator's: it reorders the stops on one
     * manifest that is already assigned (ManifestSequencer — VROOM when the organisation
     * runs it, else the built-in solver on a road matrix).
     *
     * `dry_run=1` (the app's preview) writes nothing: it answers with the proposal — the
     * revision it was made against, a `proposal_token` to apply it with, the engine, road
     * distance and time before and after, each stop's move and arrival estimate, and what
     * cannot be met. The driver applies it with `POST manifests/{id}/sequence`.
     *
     * Without `dry_run` (apps from before the preview) the proposal is applied at once.
     *
     * Body: `latitude`, `longitude` (where the driver is), `objective`: time (default), distance,
     * or windows (every window met even if the day is longer). What to optimise: `scope` all
     * (default) | from (with `from_stop_id`: the ones before it keep their order) | next (with
     * `count`: the rest keep theirs); `keep_next` keeps the stop the driver is heading to first;
     * `end_at_depot` true or false for this run (left out: the vehicle's return-to-depot).
     *
     * `progress_key` (8–64 letters, digits, `-` or `_`): each step is written as it is reached,
     * for `GET manifests/{id}/optimize/progress/{key}` to read while the client waits. A dry run
     * also answers with the duration matrix it solved on (`matrix_ids`, `durations`, `distances`,
     * `start_at`) and each stop's `service_s`, so a hand-made order can be priced on it.
     */
    public function optimize(Request $request, string $id)
    {
        $manifest = static::findManifest($id);
        if (!$manifest) {
            return response()->apiError('Manifest resource not found.', 404);
        }

        if ($refusal = static::driverMayNotOptimise($manifest)) {
            return $refusal;
        }

        $from      = static::pointFrom($request);
        $objective = in_array($request->input('objective'), ManifestSequencer::OBJECTIVES, true) ? $request->input('objective') : 'time';
        $sequencer = ManifestSequencer::make();

        $scope = $request->input('scope', 'all');
        if (!in_array($scope, ['all', 'from', 'next'], true)) {
            return response()->apiError('scope must be all, from or next.', 422, ['code' => 'invalid_scope']);
        }
        if ($scope === 'from' && !is_string($request->input('from_stop_id'))) {
            return response()->apiError('from_stop_id names the first waypoint to optimise.', 422, ['code' => 'invalid_scope']);
        }
        if ($scope === 'next' && (!is_numeric($request->input('count')) || (int) $request->input('count') < 1)) {
            return response()->apiError('count is how many of the next waypoints to optimise.', 422, ['code' => 'invalid_scope']);
        }

        $options = [
            'from'           => $from,
            'objective'      => $objective,
            'scope'          => $scope,
            'from_stop'      => $request->input('from_stop_id'),
            'count'          => $scope === 'next' ? (int) $request->input('count') : null,
            'keep_next'      => $request->boolean('keep_next'),
            'end_at_depot'   => $request->has('end_at_depot') && $request->input('end_at_depot') !== null ? $request->boolean('end_at_depot') : null,
            'include_matrix' => $request->boolean('dry_run'),
        ];
        $progressKey = static::progressKey($manifest, $request->input('progress_key'));
        if ($progressKey) {
            $options['progress'] = function (array $step) use ($progressKey) {
                Cache::put($progressKey, $step + ['at' => now()->toISOString()], 120);
            };
        }

        try {
            $plan = $sequencer->plan($manifest, $options);
        } catch (\InvalidArgumentException $e) {
            return response()->apiError('That waypoint is not one still to do on this route.', 422, ['code' => 'invalid_scope']);
        } catch (\Throwable $e) {
            if ($progressKey) {
                Cache::put($progressKey, ['phase' => 'failed', 'at' => now()->toISOString()], 120);
            }
            Log::warning('Manifest could not be optimised.', ['manifest' => $manifest->public_id, 'error' => $e->getMessage()]);

            return response()->apiError('The route could not be optimised. Try again in a moment.', 503, ['code' => 'optimise_failed']);
        }

        if ($request->boolean('dry_run')) {
            unset($plan['stop_ids']);

            return response()->json($plan);
        }

        if (!$plan['unchanged']) {
            [$ordered, $refusal] = $sequencer->validate($manifest, $plan['stop_ids']);
            if ($ordered) {
                $sequencer->apply($manifest, $ordered, ManifestEvents::requestSource(), ManifestSequencer::SOURCE_OPTIMISE, $from, ['legacy' => true], $sequencer->proposal($plan['proposal_token'], $manifest));
            } else {
                Log::warning('An optimised sequence failed its own checks.', ['manifest' => $manifest->public_id, 'refusal' => $refusal]);
            }
        }

        return $this->show($id);
    }

    /**
     * GET /v1/manifests/{id}/optimize/progress/{key} — where a run started with that
     * `progress_key` has got to: `phase` (waiting until the run reports, then matrix, solve,
     * measure, done, or failed), what is known so far (places and pairs, the engine, the
     * solver's time limit) and the steps finished with their times.
     */
    public function optimizeProgress(string $id, string $key)
    {
        $manifest = static::findManifest($id);
        if (!$manifest) {
            return response()->apiError('Manifest resource not found.', 404);
        }

        $cacheKey = static::progressKey($manifest, $key);
        if (!$cacheKey) {
            return response()->apiError('Not a progress key.', 422, ['code' => 'invalid_progress_key']);
        }

        return response()->json(Cache::get($cacheKey) ?? ['phase' => 'waiting', 'phases' => []]);
    }

    /** The cache key a run's progress is kept under, scoped to the manifest; null when the key is not one. */
    protected static function progressKey(Manifest $manifest, $key): ?string
    {
        return is_string($key) && preg_match('/^[A-Za-z0-9_-]{8,64}$/', $key) ? 'manifest_optimise_progress:' . $manifest->uuid . ':' . $key : null;
    }

    /**
     * POST /v1/manifests/{id}/sequence — store a sequence for the stops still to do.
     *
     * Body: `stop_ids` (every stop still to do, in the new order; completed and skipped
     * ones may be left out), `revision` (the manifest's revision the sequence was made
     * against), `source`: optimise | manual, `proposal_token` (from a dry run), and
     * optionally `latitude` / `longitude` for the first leg.
     *
     *   409 `revision_changed`: the route changed since (dispatch, an order assigned or
     *       taken away); the answer carries the current revision. Read it again.
     *   422 with a `code`: unknown_stop, duplicate_stop, stops_mismatch, arrived_moved,
     *       locked_moved, precedence.
     *   403 `reorder_not_allowed`: a driver's `manual` sequence when the organisation turned
     *       allowDriverReorder off (`optimise_not_allowed` likewise for allowDriverOptimise).
     *   202 `{pending: true}`: the organisation holds drivers' route changes for dispatch
     *       to approve; the proposal is stored and the route is unchanged.
     *
     * Otherwise the stops are renumbered, legs, arrival estimates and totals worked out
     * again, the revision bumped and a `sequenced` event written; the answer is the
     * manifest, as GET manifests/{id}.
     */
    public function sequence(Request $request, string $id)
    {
        $manifest = static::findManifest($id);
        if (!$manifest) {
            return response()->apiError('Manifest resource not found.', 404);
        }

        $stopIds = $request->input('stop_ids');
        if (!is_array($stopIds) || !$stopIds) {
            return response()->apiError('stop_ids must list the waypoints in their new order.', 422, ['code' => 'stop_ids_required']);
        }
        if (!is_numeric($request->input('revision'))) {
            return response()->apiError('revision is required: the revision of the route the sequence was made against.', 422, ['code' => 'revision_required']);
        }
        $source = $request->input('source', ManifestSequencer::SOURCE_MANUAL);
        if (!in_array($source, [ManifestSequencer::SOURCE_OPTIMISE, ManifestSequencer::SOURCE_MANUAL], true)) {
            return response()->apiError('source must be optimise or manual.', 422, ['code' => 'invalid_source']);
        }
        if ($source === ManifestSequencer::SOURCE_OPTIMISE && ($refusal = static::driverMayNotOptimise($manifest))) {
            return $refusal;
        }
        if ($source === ManifestSequencer::SOURCE_MANUAL && DriverToken::isPersonToken() && !NavigatorSettings::allowsDriverReorder($manifest->company_uuid)) {
            return response()->apiError('Your organisation plans the order of your route; changing it from the app is turned off.', 403, ['code' => 'reorder_not_allowed']);
        }

        if ((int) $request->input('revision') !== (int) $manifest->revision) {
            return response()->json([
                'error'    => 'Your route changed since this order was worked out. Read it again.',
                'code'     => 'revision_changed',
                'revision' => (int) $manifest->revision,
            ], 409);
        }

        $sequencer           = ManifestSequencer::make();
        [$ordered, $refusal] = $sequencer->validate($manifest, $stopIds);
        if (!$ordered) {
            return response()->apiError($refusal[1], 422, ['code' => $refusal[0]]);
        }

        $proposal = $sequencer->proposal($request->input('proposal_token'), $manifest);
        if ($proposal && ($proposal['revision'] !== (int) $manifest->revision || $proposal['stop_ids'] !== array_map(fn ($stop) => $stop->public_id, $ordered))) {
            // The token is for a different sequence: what the driver sent is applied, without its numbers.
            $proposal = null;
        }

        $by   = ManifestEvents::requestSource();
        $meta = array_filter(['proposal_token_used' => $proposal ? true : null]);

        if ($by === ManifestEvents::SOURCE_DRIVER && NavigatorSettings::driverRouteChangesNeedApproval($manifest->company_uuid)) {
            // Dispatch approves it (the console's approval screen is still to come); the route stays as it is.
            return response()->json($sequencer->propose($manifest, $ordered, $by, $source, $meta, $proposal), 202);
        }

        try {
            $sequencer->apply($manifest, $ordered, $by, $source, static::pointFrom($request), $meta, $proposal);
        } catch (\Throwable $e) {
            Log::warning('Manifest sequence could not be applied.', ['manifest' => $manifest->public_id, 'error' => $e->getMessage()]);

            return response()->apiError('The new order could not be saved. Your route is unchanged.', 500, ['code' => 'sequence_failed']);
        }

        return $this->show($id);
    }

    /**
     * POST /v1/manifests/{id}/stops — add a stop of no order: fuel, a break, the depot, another place.
     *
     * Body: `kind` (fuel | break | depot | custom), where it is — `place` (a place id of the
     * organisation's) or `latitude` + `longitude` with an optional `name` and `address` (a new
     * place is made) — and optionally `label`, `planned_duration_s` (a break defaults to the
     * organisation's hours rules: 45 minutes, 30 under US FMCSA; fuel to 10 minutes), and
     * `after_stop_id` (right after that stop) or `position: best` (the default: where it adds
     * least time, never ahead of the waypoint the driver is at or one locked at the head of
     * the route; ManifestStops::fit). `driver_latitude` / `driver_longitude`: where the driver is.
     *
     * `dry_run=1` writes nothing and answers where it would go: `{position, after_stop_id,
     * after_name, sequence, added_duration_s, added_distance_m, added_late_s, measured, revision}`,
     * and `gaps`: every gap among the stops still to do with its price for the whole day
     * (`added_duration_s`, `added_distance_m`, `added_late_s`, `finish_at`), `allowed`, `best`,
     * and why not (`reason`: locked | pickup_first | order_ends_there, `reason_stop_id`), with
     * the day's `finish_at` as it is. With `order` (and `role`: pickup | dropoff) it prices a
     * waypoint on that order instead (gaps that would break the order's precedence are not
     * allowed), and says `needs_approval`, `order_locked` and `service_area` (outside one).
     *
     * Otherwise 201 with the manifest (as GET manifests/{id}) and `added: {stop_id, sequence,
     * after_stop_id, added_duration_s, added_distance_m}`. 202 `{pending: true}` when the
     * organisation holds drivers' route changes for dispatch. Refused with a `code`:
     * 403 add_stops_not_allowed; 422 invalid_kind, place_required, unknown_place,
     * place_has_no_location, unknown_stop, locked_ahead, invalid_duration, manifest_closed.
     */
    public function addStop(Request $request, string $id)
    {
        $manifest = static::findManifest($id);
        if (!$manifest) {
            return response()->apiError('Manifest resource not found.', 404);
        }

        $by       = ManifestEvents::requestSource();
        $isDriver = $by === ManifestEvents::SOURCE_DRIVER;
        if ($isDriver && !NavigatorSettings::allowsDriverAddStops($manifest->company_uuid)) {
            return response()->apiError('Your organisation plans your route; adding stops from the app is turned off.', 403, ['code' => 'add_stops_not_allowed']);
        }
        if (in_array($manifest->status, ['cancelled', 'canceled'], true)) {
            return response()->apiError('This route was cancelled.', 422, ['code' => 'manifest_closed']);
        }

        // A waypoint on one of the driver's orders, priced before it is added (dry run only;
        // it is added through POST orders/{id}/waypoint-requests).
        $order  = null;
        $bounds = null;
        $role   = null;
        if ($request->filled('order')) {
            if (!$request->boolean('dry_run')) {
                return response()->apiError('A waypoint on an order is added with POST orders/{id}/waypoint-requests.', 422, ['code' => 'use_waypoint_requests']);
            }
            if ($isDriver && !NavigatorSettings::allowsDriverAddOrderWaypoints($manifest->company_uuid)) {
                return response()->apiError('Your organisation does not let drivers add waypoints to orders.', 403, ['code' => 'waypoint_requests_off']);
            }
            $order = \Fleetbase\FleetOps\Models\Order::where('company_uuid', $manifest->company_uuid)->where(fn ($q) => $q->where('public_id', $request->input('order'))->orWhere('uuid', $request->input('order')))->first();
            if (!$order || ($isDriver && !DriverToken::ownsOrder(DriverToken::driver(), $order))) {
                return response()->apiError('Order resource not found.', 404, ['code' => 'unknown_order']);
            }
            $role = $request->input('role', 'dropoff');
            if (!in_array($role, \Fleetbase\FleetOps\Support\Manifests\OrderWaypoints::ROLES, true)) {
                return response()->apiError('role must be pickup or dropoff.', 422, ['code' => 'invalid_role']);
            }
            $bounds = \Fleetbase\FleetOps\Support\Manifests\OrderWaypoints::make()->bounds($manifest, $order, $role);
            $request->merge(['kind' => 'custom']);
        }

        $kind = $request->input('kind');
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
            $duration = $order ? 0 : ManifestStops::defaultDuration($kind, $manifest->company_uuid);
        }

        $stops   = ManifestStops::make();
        $dryRun  = $request->boolean('dry_run');
        $driver  = $isDriver ? DriverToken::driver() : null;
        $from    = static::pointFrom($request, 'driver_latitude', 'driver_longitude');
        $afterId = $request->input('after_stop_id');

        $minimum  = $stops->firstAllowedPosition($manifest);
        $explicit = null;
        if (is_string($afterId) && $afterId !== '') {
            $explicit = $stops->positionAfter($manifest, $afterId);
            if ($explicit === null) {
                return response()->apiError('after_stop_id is not a waypoint on this route.', 422, ['code' => 'unknown_stop']);
            }
            if ($explicit < $minimum) {
                return response()->apiError('A new stop cannot go ahead of the waypoint locked next on your route.', 422, ['code' => 'locked_ahead']);
            }
        }

        // A dry run does not make a place: it only needs to know where.
        if ($dryRun && !$request->filled('place')) {
            $point = static::pointFrom($request);
            if (!$point) {
                return response()->apiError('Say where the stop is: a place, or latitude and longitude.', 422, ['code' => 'place_required']);
            }
        } else {
            [$place, $refusal] = $stops->placeFrom($request->only(['place', 'latitude', 'longitude', 'name', 'address']), $manifest->company_uuid, $dryRun ? null : $driver);
            if ($refusal) {
                return response()->apiError($refusal[1], $refusal[2], ['code' => $refusal[0]]);
            }
            $point = ManifestSequencer::pointOf($place);
        }

        try {
            $fit = $explicit === null || $dryRun ? $stops->fit($manifest, $point, (int) ($duration ?? 0), $from, $bounds) : null;
        } catch (\Throwable $e) {
            Log::warning('Where a new stop fits could not be worked out; it goes last.', ['manifest' => $manifest->public_id, 'error' => $e->getMessage()]);
            $fit = null;
        }
        if ($explicit === null && $fit === null) {
            // No matrix: last, which never moves anything locked.
            $explicit = max($minimum, count(array_filter(ManifestStop::where('manifest_uuid', $manifest->uuid)->pluck('status')->all(), fn ($s) => !in_array($s, [...ManifestStop::DONE_STATUSES, 'arrived'], true))));
        }
        $position = $explicit ?? $fit['position'];

        if ($dryRun) {
            // Asked for a gap: its own price, not the best one's.
            if ($explicit !== null && $fit && isset($fit['gaps'][$explicit])) {
                $fit = array_merge($fit, array_intersect_key($fit['gaps'][$explicit], array_flip(['added_duration_s', 'added_distance_m', 'added_late_s'])), ['before' => null]);
            }
            $waypoints = $order ? \Fleetbase\FleetOps\Support\Manifests\OrderWaypoints::make() : null;
            $outside   = $waypoints?->outsideServiceArea($point, $manifest->company_uuid);
            $locked    = $waypoints ? $waypoints->lockedByDispatch($manifest, $order) : false;
            $extra     = [
                // Every gap with its price for the day, whether it may be taken and why not.
                'gaps'           => $fit['gaps'] ?? [],
                'finish_at'      => $fit['finish_at'] ?? null,
                'service_area'   => $outside ? ['inside' => false, 'name' => $outside['name']] : null,
                'order_locked'   => $order ? $locked : null,
                // Whether adding it goes to dispatch: a driver's route changes held for approval, an order waypoint
                // the organisation approves, outside the service area, or on an order dispatch locked.
                'needs_approval' => $order
                    ? (NavigatorSettings::driverOrderWaypointsNeedApproval($manifest->company_uuid) || (bool) $outside || $locked)
                    : NavigatorSettings::driverRouteChangesNeedApproval($manifest->company_uuid),
            ];
            $after = $fit['after'] ?? null;
            if ($explicit !== null) {
                $after = $explicit > 0 ? ManifestStop::where('manifest_uuid', $manifest->uuid)->whereNotIn('status', [...ManifestStop::DONE_STATUSES, 'arrived'])->orderBy('sequence')->skip($explicit - 1)->first() : null;
            }

            return response()->json([
                'manifest'           => $manifest->public_id,
                'revision'           => (int) $manifest->revision,
                'position'           => $position,
                'after_stop_id'      => $after?->public_id,
                'after_name'         => $after ? ManifestPins::nameOf($after->loadMissing('place')) : null,
                'before_stop_id'     => ($fit['before'] ?? null)?->public_id,
                'added_duration_s'   => $fit['added_duration_s'] ?? null,
                'added_distance_m'   => $fit['added_distance_m'] ?? null,
                'added_late_s'       => $fit['added_late_s'] ?? null,
                'measured'           => $fit['measured'] ?? null,
                'planned_duration_s' => $duration,
            ] + $extra);
        }

        $label      = is_string($request->input('label')) && trim($request->input('label')) !== '' ? mb_substr(trim($request->input('label')), 0, 120) : null;
        $attributes = ['kind' => $kind, 'place' => $place, 'label' => $label, 'planned_duration_s' => $duration];
        $meta       = array_filter([
            'placed'           => $explicit === null ? 'best' : 'after',
            'added_duration_s' => $fit['added_duration_s'] ?? null,
            'added_distance_m' => $fit['added_distance_m'] ?? null,
            'measured'         => $fit['measured'] ?? null,
        ], fn ($value) => $value !== null);

        if ($isDriver && NavigatorSettings::driverRouteChangesNeedApproval($manifest->company_uuid)) {
            return response()->json($stops->propose($manifest, $attributes, $position, is_string($afterId) ? $afterId : null, $by, $meta), 202);
        }

        try {
            $stop = $stops->add($manifest, $attributes, $position, $by, $from, $meta);
        } catch (\Throwable $e) {
            Log::warning('A stop could not be added to a manifest.', ['manifest' => $manifest->public_id, 'error' => $e->getMessage()]);

            return response()->apiError('The stop could not be added. Your route is unchanged.', 500, ['code' => 'add_stop_failed']);
        }

        $after = ManifestStop::where('manifest_uuid', $manifest->uuid)->where('sequence', (int) $stop->sequence - 1)->first();

        return $this->show($manifest->public_id)->additional(['added' => [
            'stop_id'          => $stop->public_id,
            'sequence'         => (int) $stop->sequence,
            'after_stop_id'    => $after?->public_id,
            'added_duration_s' => $fit['added_duration_s'] ?? null,
            'added_distance_m' => $fit['added_distance_m'] ?? null,
        ]])->response()->setStatusCode(201);
    }

    /**
     * DELETE /v1/manifest-stops/{id} — take a stop of no order off the route.
     *
     * A driver's own token: only a stop they added themselves (`added_by: driver`), still to
     * do — 403 `not_your_stop`, 422 `stop_not_pending`. That includes a waypoint they added to
     * one of their orders at once (POST orders/{id}/waypoint-requests, 201): it comes off the
     * order too, its items go back where they were bound and new items with it. An API key: any stop of no order
     * still to do (an order's waypoints come off with the order: 422 `order_stop`).
     * The stops are renumbered, legs and totals worked out again, the revision bumped and a
     * `stop_removed` event written; the answer is the manifest, as GET manifests/{id}.
     */
    public function removeStop(string $id)
    {
        $stop = static::findStop($id);
        if (!$stop) {
            return response()->apiError('Manifest stop resource not found.', 404);
        }

        $by = ManifestEvents::requestSource();
        // A waypoint the driver added to their order at once comes off the order again (Undo).
        if ($stop->order_uuid && \Fleetbase\FleetOps\Support\Manifests\OrderWaypoints::isDriversOwn($stop)) {
            if ($stop->status !== 'pending') {
                return response()->apiError($stop->status === 'arrived' ? 'You are at this waypoint: mark it done or skip it instead.' : 'This waypoint is done already.', 422, ['code' => 'stop_not_pending']);
            }
            $manifestId = Manifest::where('uuid', $stop->manifest_uuid)->value('public_id');
            try {
                $manifest = \Fleetbase\FleetOps\Support\Manifests\OrderWaypoints::make()->undo($stop, $by);
            } catch (\Throwable $e) {
                Log::warning('An order waypoint could not be taken off.', ['stop' => $stop->public_id, 'error' => $e->getMessage()]);

                return response()->apiError('The waypoint could not be removed. Your route is unchanged.', 500, ['code' => 'remove_stop_failed']);
            }

            return $manifest ? $this->show($manifest->public_id) : response()->json(['id' => $manifestId, 'deleted' => true, 'stops' => []]);
        }
        if ($stop->order_uuid) {
            return $by === ManifestEvents::SOURCE_DRIVER
                ? response()->apiError('This waypoint is part of an order. Use Can\'t deliver or Skip instead.', 403, ['code' => 'not_your_stop'])
                : response()->apiError('This waypoint is part of an order; it comes off the route with the order.', 422, ['code' => 'order_stop']);
        }
        if ($by === ManifestEvents::SOURCE_DRIVER && $stop->added_by !== ManifestStop::ADDED_BY_DRIVER) {
            return response()->apiError('Dispatch put this stop on your route; only dispatch can take it off.', 403, ['code' => 'not_your_stop']);
        }
        if ($stop->status !== 'pending') {
            return response()->apiError($stop->status === 'arrived' ? 'You are at this stop: mark it done or skip it instead.' : 'This stop is done already.', 422, ['code' => 'stop_not_pending']);
        }

        $manifestId = Manifest::where('uuid', $stop->manifest_uuid)->value('public_id');
        try {
            $manifest = ManifestStops::make()->remove($stop, $by);
        } catch (\Throwable $e) {
            Log::warning('A stop could not be taken off a manifest.', ['stop' => $stop->public_id, 'error' => $e->getMessage()]);

            return response()->apiError('The stop could not be removed. Your route is unchanged.', 500, ['code' => 'remove_stop_failed']);
        }

        // The builder deletes an untouched route left with nothing on it.
        if (!$manifest) {
            return response()->json(['id' => $manifestId, 'deleted' => true, 'stops' => []]);
        }

        return $this->show($manifest->public_id);
    }

    /**
     * DELETE /v1/manifests/{id}/proposals/{proposal} — take back a route change waiting for
     * dispatch (an organisation with driverRouteChangesNeedApproval holds a driver's pin or new
     * order of waypoints as a `proposed` event; `pending_proposals` on the manifest's read lists
     * them by id). Nothing about the route changes: the proposal is marked withdrawn, leaves
     * dispatch's queue, and the manifest is answered as it is now.
     *
     * 404 no such proposal on this route; 409 `proposal_decided` when dispatch already decided it;
     * 403 `not_your_proposal` for a driver withdrawing someone else's.
     */
    public function withdrawProposal(string $id, string $proposal)
    {
        $manifest = static::findManifest($id);
        if (!$manifest) {
            return response()->apiError('Manifest resource not found.', 404);
        }

        $event = \Fleetbase\FleetOps\Models\ManifestEvent::where('manifest_uuid', $manifest->uuid)
            ->where('type', 'proposed')
            ->where('uuid', $proposal)
            ->first();
        if (!$event) {
            return response()->apiError('Route change not found.', 404, ['code' => 'proposal_not_found']);
        }

        $meta   = (array) ($event->meta ?? []);
        $status = $meta['status'] ?? null;
        if ($status !== 'pending') {
            return response()->apiError('Dispatch has already answered this change.', 409, ['code' => 'proposal_decided', 'status' => $status]);
        }
        if (DriverToken::isPersonToken()) {
            $driverUuid = DriverToken::driver()?->uuid;
            if ($event->driver_uuid && $event->driver_uuid !== $driverUuid) {
                return response()->apiError('Only the driver who asked can withdraw this change.', 403, ['code' => 'not_your_proposal']);
            }
        }

        $meta = array_merge($meta, array_filter([
            'status'       => 'withdrawn',
            'decided_at'   => now()->toISOString(),
            'withdrawn_by' => ManifestEvents::requestSource(),
            'decided_by'   => session('user') ?: null,
        ], fn ($value) => $value !== null));
        \Fleetbase\FleetOps\Models\ManifestEvent::where('uuid', $event->uuid)->update(['meta' => json_encode($meta)]);

        // The manifest names the proposal it is holding; that is cleared too.
        $manifestMeta = (array) ($manifest->meta ?? []);
        if (data_get($manifestMeta, 'pending_proposal.event') === $event->uuid) {
            unset($manifestMeta['pending_proposal']);
            Manifest::withoutEvents(fn () => Manifest::where('uuid', $manifest->uuid)->update(['meta' => $manifestMeta ? json_encode($manifestMeta) : null]));
        }

        // Dispatch's open views drop it from the queue (manifest.changed, route optimisation phase 4).
        if (class_exists(\Fleetbase\FleetOps\Support\Manifests\ManifestBroadcasts::class) && method_exists(\Fleetbase\FleetOps\Support\Manifests\ManifestBroadcasts::class, 'reason')) {
            try {
                \Fleetbase\FleetOps\Support\Manifests\ManifestBroadcasts::reason($manifest, 'proposal_withdrawn', ManifestEvents::requestSource());
            } catch (\Throwable $e) {
                Log::warning('A withdrawn route change could not be broadcast.', ['manifest' => $manifest->public_id, 'error' => $e->getMessage()]);
            }
        }

        return $this->show($manifest->public_id);
    }

    /** A driver whose organisation turned driver optimising off is refused, with a code. */
    protected static function driverMayNotOptimise(Manifest $manifest)
    {
        if (DriverToken::isPersonToken() && !NavigatorSettings::allowsDriverOptimise($manifest->company_uuid)) {
            return response()->apiError('Your organisation plans your route; optimising it from the app is turned off.', 403, ['code' => 'optimise_not_allowed']);
        }

        return null;
    }

    /** `latitude` and `longitude` from the request, when both are there and make a place. */
    protected static function pointFrom(Request $request, string $latKey = 'latitude', string $lngKey = 'longitude'): ?Point
    {
        if (!$request->filled([$latKey, $lngKey]) || !is_numeric($request->input($latKey)) || !is_numeric($request->input($lngKey))) {
            return null;
        }
        $point = new Point((float) $request->input($latKey), (float) $request->input($lngKey));

        return ManifestSequencer::validPoint($point) ? $point : null;
    }

    /** The driver's manifests, newest first. Separated so it can be stubbed. */
    protected static function manifestsFor(Driver $driver)
    {
        return static::visibleToCaller(static::scopedToCompany(Manifest::where('driver_uuid', $driver->uuid)))
            ->with(['driver', 'vehicle'])
            ->orderBy('scheduled_date', 'desc');
    }

    protected static function findDriverRecord(string $id): ?Driver
    {
        /** @var Driver|null $driver */
        $driver = static::scopedToCompany(static::matchingIdentifier(Driver::query(), $id))->first();

        // A driver's own token reads that driver's routes and no one else's.
        if ($driver && DriverToken::isPersonToken() && $driver->user_uuid !== session('user')) {
            return null;
        }

        return $driver;
    }

    protected static function findManifest(string $id): ?Manifest
    {
        /** @var Manifest|null $manifest */
        $manifest = static::visibleToCaller(static::scopedToCaller(static::scopedToCompany(static::matchingIdentifier(Manifest::query(), $id))))->first();

        return $manifest;
    }

    /**
     * A stop carries no company of its own, so it belongs to the caller only
     * through its manifest.
     */
    protected static function findStop(string $id): ?ManifestStop
    {
        /** @var ManifestStop|null $stop */
        $stop = static::matchingIdentifier(ManifestStop::query(), $id)
            ->whereHas('manifest', fn (Builder $query) => static::visibleToCaller(static::scopedToCaller(static::scopedToCompany($query))))
            ->first();

        return $stop;
    }

    /**
     * Match a public_id or uuid, grouped so a constraint added afterwards
     * applies to both arms — ungrouped it would read as `public_id = ? OR
     * (uuid = ? AND company_uuid = ?)` and still resolve another
     * organization's records.
     */
    protected static function matchingIdentifier(Builder $query, string $id): Builder
    {
        return $query->where(fn (Builder $query) => $query->where('public_id', $id)->orWhere('uuid', $id));
    }

    /**
     * Constrain a manifest query to the routes the caller may run.
     *
     * An organization's API key may read and run any of its manifests. A driver
     * signed in with their own token only their own: without this, any driver
     * could open, re-order or complete a colleague's route by its id.
     */
    /**
     * A driver signed in with their own token sees only routes that were published to them
     * (Manifest::scopeVisibleToDriver): a draft is the dispatcher's working copy. The
     * organisation's own key (dispatch, integrations, the Orchestrator API that made the
     * draft) sees every status.
     */
    protected static function visibleToCaller(Builder $query): Builder
    {
        return DriverToken::isPersonToken() ? $query->visibleToDriver() : $query;
    }

    protected static function scopedToCaller(Builder $query): Builder
    {
        if (!DriverToken::isPersonToken()) {
            return $query;
        }

        $driverUuid = DriverToken::driver()?->uuid;
        if (!$driverUuid) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where($query->getModel()->qualifyColumn('driver_uuid'), $driverUuid);
    }

    /**
     * Constrain a query to the caller's company.
     *
     * Nothing upstream does this: there is no global company scope, and the API
     * middleware authenticates the caller without narrowing which records an
     * identifier may resolve to. A missing company session fails closed instead
     * of letting the query run across every tenant.
     */
    protected static function scopedToCompany(Builder $query): Builder
    {
        $companyUuid = session('company');
        if (!$companyUuid) {
            $query->whereRaw('1 = 0');

            return $query;
        }

        return $query->where($query->getModel()->qualifyColumn('company_uuid'), $companyUuid);
    }
}
