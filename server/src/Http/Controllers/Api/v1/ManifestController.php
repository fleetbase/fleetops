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
use Fleetbase\FleetOps\Support\Manifests\ManifestStopSync;
use Fleetbase\FleetOps\Support\NavigatorSettings;
use Fleetbase\FleetOps\Support\Utils;
use Fleetbase\FleetOps\Tracking\ManifestRouteService;
use Fleetbase\Http\Controllers\Controller;
use Fleetbase\LaravelMysqlSpatial\Types\Point;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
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
            if (DriverToken::isPersonToken() && $manifest->status === 'draft' && $manifest->driver_uuid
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
     * Body: `latitude`, `longitude` (where the driver is), `objective`: time (default) or distance.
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
        $objective = $request->input('objective') === 'distance' ? 'distance' : 'time';
        $sequencer = ManifestSequencer::make();

        try {
            $plan = $sequencer->plan($manifest, ['from' => $from, 'objective' => $objective]);
        } catch (\Throwable $e) {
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

    /** A driver whose organisation turned driver optimising off is refused, with a code. */
    protected static function driverMayNotOptimise(Manifest $manifest)
    {
        if (DriverToken::isPersonToken() && !NavigatorSettings::allowsDriverOptimise($manifest->company_uuid)) {
            return response()->apiError('Your organisation plans your route; optimising it from the app is turned off.', 403, ['code' => 'optimise_not_allowed']);
        }

        return null;
    }

    /** `latitude` and `longitude` from the request, when both are there and make a place. */
    protected static function pointFrom(Request $request): ?Point
    {
        if (!$request->filled(['latitude', 'longitude']) || !is_numeric($request->input('latitude')) || !is_numeric($request->input('longitude'))) {
            return null;
        }
        $point = new Point((float) $request->input('latitude'), (float) $request->input('longitude'));

        return ManifestSequencer::validPoint($point) ? $point : null;
    }

    /** The driver's manifests, newest first. Separated so it can be stubbed. */
    protected static function manifestsFor(Driver $driver)
    {
        return static::scopedToCompany(Manifest::where('driver_uuid', $driver->uuid))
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
        $manifest = static::scopedToCaller(static::scopedToCompany(static::matchingIdentifier(Manifest::query(), $id)))->first();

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
            ->whereHas('manifest', fn (Builder $query) => static::scopedToCaller(static::scopedToCompany($query)))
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
