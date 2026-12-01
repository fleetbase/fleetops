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
use Fleetbase\FleetOps\Support\Manifests\ManifestStopSync;
use Fleetbase\FleetOps\Support\Utils;
use Fleetbase\FleetOps\Tracking\ManifestRouteService;
use Fleetbase\Http\Controllers\Controller;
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
     */
    public function updateStop(Request $request, string $id)
    {
        $stop = static::findStop($id);
        if (!$stop) {
            return response()->apiError('Manifest stop resource not found.', 404);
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
            $stop->update(['meta' => $request->input('meta')]);
        }

        $stop->refresh();
        $stop->load(['place', 'waypoint', 'order.trackingNumber', 'order.payload']);

        return new ManifestStopResource($stop);
    }

    /**
     * POST /v1/manifests/{id}/optimize — re-sequence the stops still to do.
     *
     * This is the *driver's* optimise, not the orchestrator's. The orchestrator
     * allocates orders across a fleet and produces manifests; this reorders the
     * stops on one manifest that is already assigned, which is a different job
     * with a different owner.
     *
     * **It is a nearest-neighbour heuristic, not a solved routing problem.** It
     * walks from the driver's current position to the closest remaining stop,
     * then to the closest from there, by straight-line distance. That is
     * typically a large improvement over an arbitrary order and is not
     * guaranteed optimal; calling it anything stronger would be a claim the
     * implementation does not support. Completed and skipped stops keep their
     * place — a route already driven is not re-planned.
     */
    public function optimize(Request $request, string $id)
    {
        $manifest = static::findManifest($id);
        if (!$manifest) {
            return response()->apiError('Manifest resource not found.', 404);
        }

        $manifest->load(['stops' => fn ($q) => $q->orderBy('sequence')->with('place')]);

        $done    = $manifest->stops->filter(fn ($s) => in_array($s->status, ['completed', 'skipped'], true))->values();
        $pending = $manifest->stops->reject(fn ($s) => in_array($s->status, ['completed', 'skipped'], true))->values();

        if ($pending->count() < 3) {
            // Two stops have only one order, and one has none. Re-sequencing
            // either is work with no possible result.
            return $this->show($id);
        }

        $from = $request->filled(['latitude', 'longitude'])
            ? ['lat' => (float) $request->input('latitude'), 'lon' => (float) $request->input('longitude')]
            : static::coordinatesOf($pending->first());

        // The stop the driver is at stays next: it is not re-planned.
        $arrived = $pending->filter(fn ($s) => $s->status === 'arrived')->values();
        $pending = $pending->reject(fn ($s) => $s->status === 'arrived')->values();
        $done    = $done->concat($arrived)->values();

        // An order's points keep their own order (pickup before drop-off): a stop can be
        // chosen only once the stops before it on its order are placed.
        $rank = static::pointRanks($pending);

        $remaining = $pending->all();
        $ordered   = [];

        while (count($remaining)) {
            $closestIndex = null;
            $closestCost  = null;

            foreach ($remaining as $index => $stop) {
                if (!static::isFree($stop, $remaining, $rank)) {
                    continue;
                }
                $closestIndex ??= $index;
                $to = static::coordinatesOf($stop);
                if (!$from || !$to) {
                    continue;
                }

                $cost = static::distanceBetween($from, $to);

                if ($closestCost === null || $cost < $closestCost) {
                    $closestCost  = $cost;
                    $closestIndex = $index;
                }
            }

            $closestIndex ??= array_key_first($remaining);
            $next      = $remaining[$closestIndex];
            $ordered[] = $next;
            $from      = static::coordinatesOf($next) ?? $from;
            unset($remaining[$closestIndex]);
            $remaining = array_values($remaining);
        }

        // Done stops keep the front of the sequence; the rest follow in the new
        // order. Sequence stays dense so nothing downstream has to cope with
        // gaps.
        $before   = $manifest->stops->pluck('public_id')->all();
        $sequence = 1;
        foreach ($done as $stop) {
            $stop->update(['sequence' => $sequence++]);
        }
        foreach ($ordered as $stop) {
            $stop->update(['sequence' => $sequence++]);
        }

        $manifest->update(['optimized_at' => now(), 'optimized_by' => session('user') ?: null]);
        $manifest->bumpRevision();
        ManifestEvents::record($manifest, ManifestEvents::TYPE_SEQUENCED, ManifestEvents::requestSource(), null, ['stops' => $before], ['stops' => collect($done)->concat($ordered)->pluck('public_id')->all()], ['meta' => ['engine' => 'nearest_neighbour']]);

        return $this->show($id);
    }

    /**
     * Each order-point stop's place among its order's points (pickup first, waypoints in
     * their order, drop-off, return last), keyed by stop uuid.
     */
    protected static function pointRanks($stops): array
    {
        $ranks   = [];
        $builder = app(ManifestBuilder::class);
        foreach ($stops->whereNotNull('order_uuid')->groupBy('order_uuid') as $orderUuid => $group) {
            $order = \Fleetbase\FleetOps\Models\Order::where('uuid', $orderUuid)->first();
            $keys  = $order ? array_flip(array_column($builder->pointsFor($order, true), 'key')) : [];
            foreach ($group as $stop) {
                $ranks[$stop->uuid] = $keys[ManifestBuilder::stopKey($stop)] ?? ($stop->role === 'return' ? 1000 : 500);
            }
        }

        return $ranks;
    }

    /** No stop of the same order with an earlier point is still waiting to be placed. */
    protected static function isFree($stop, array $remaining, array $rank): bool
    {
        if (!$stop->order_uuid || !isset($rank[$stop->uuid])) {
            return true;
        }
        foreach ($remaining as $other) {
            if ($other->uuid !== $stop->uuid && $other->order_uuid === $stop->order_uuid && ($rank[$other->uuid] ?? 0) < $rank[$stop->uuid]) {
                return false;
            }
        }

        return true;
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

    /**
     * Straight-line distance between two coordinates, in metres.
     *
     * Deliberately not a routing call. A nearest-neighbour walk compares every
     * remaining stop at every step, so a twenty-stop route asks roughly four
     * hundred distance questions — as road lookups that is four hundred network
     * round trips for one tap, which is not a thing to do on a handset waiting
     * on a driver.
     *
     * Straight-line ordering and road ordering rarely disagree about which of
     * several stops is nearest, and where they do the result is still a valid
     * route, just not the shortest one. Since the method is a heuristic either
     * way, the cheap version is the honest choice.
     */
    protected static function distanceBetween(array $from, array $to): float
    {
        $earthRadius = 6371000.0;

        $lat1 = deg2rad($from['lat']);
        $lat2 = deg2rad($to['lat']);
        $dLat = $lat2 - $lat1;
        $dLon = deg2rad($to['lon'] - $from['lon']);

        $a = sin($dLat / 2) ** 2 + cos($lat1) * cos($lat2) * sin($dLon / 2) ** 2;

        return $earthRadius * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }

    /** Latitude and longitude of a stop's place, when it has one. */
    protected static function coordinatesOf(?ManifestStop $stop): ?array
    {
        $location = data_get($stop, 'place.location');
        if (!$location) {
            return null;
        }

        return ['lat' => (float) $location->getLat(), 'lon' => (float) $location->getLng()];
    }
}
