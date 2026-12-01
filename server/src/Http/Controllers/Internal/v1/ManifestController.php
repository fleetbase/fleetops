<?php

namespace Fleetbase\FleetOps\Http\Controllers\Internal\v1;

use Fleetbase\FleetOps\Models\Manifest;
use Fleetbase\FleetOps\Models\ManifestStop;
use Fleetbase\FleetOps\Support\Manifests\ManifestPins;
use Fleetbase\FleetOps\Traits\AuthorizesMethods;
use Fleetbase\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * ManifestController.
 *
 * Provides CRUD and status-transition endpoints for Manifests and their stops.
 *
 * Endpoints:
 *   GET    /int/v1/fleet-ops/manifests              — list manifests for company
 *   GET    /int/v1/fleet-ops/manifests/{id}         — get a single manifest with stops
 *   DELETE /int/v1/fleet-ops/manifests/{id}         — cancel/delete a manifest
 *   POST   /int/v1/fleet-ops/manifests/{id}/cancel  — cancel a manifest
 *   GET    /int/v1/fleet-ops/manifest-stops/{id}    — get a single stop
 *   PATCH  /int/v1/fleet-ops/manifest-stops/{id}    — update a stop (status, sequence)
 */
class ManifestController extends Controller
{
    use AuthorizesMethods;

    public function __construct()
    {
        $this->authorizeMethods([
            'index'      => 'list order',
            'show'       => 'view order',
            'cancel'     => 'cancel order',
            'destroy'    => 'delete order',
            'showStop'   => 'view order',
            'updateStop' => 'update order',
        ]);
    }

    /**
     * List manifests for the current company.
     * Supports filtering by status, driver_id, vehicle_id, and scheduled_date.
     *
     * GET /int/v1/fleet-ops/manifests
     */
    public function index(Request $request): JsonResponse
    {
        $companyUuid = session('company');
        $query       = $this->manifestQueryForCompany($companyUuid);

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }
        if ($request->filled('driver_id')) {
            $query->whereHas('driver', fn ($q) => $q->where('public_id', $request->input('driver_id')));
        }
        if ($request->filled('vehicle_id')) {
            $query->whereHas('vehicle', fn ($q) => $q->where('public_id', $request->input('vehicle_id')));
        }
        if ($request->filled('scheduled_date')) {
            $query->whereDate('scheduled_date', $request->input('scheduled_date'));
        }

        $manifests = $query->orderByDesc('created_at')->paginate($request->input('limit', 30));

        return response()->json($manifests);
    }

    /**
     * Get a single manifest with its full stop list.
     *
     * GET /int/v1/fleet-ops/manifests/{id}
     */
    public function show(string $id): JsonResponse
    {
        $manifest = $this->manifestQueryByPublicId($id)
            ->with($this->manifestShowRelations())
            ->firstOrFail();

        return response()->json(['manifest' => $manifest]);
    }

    /**
     * Cancel a manifest (soft delete + status update).
     *
     * POST /int/v1/fleet-ops/manifests/{id}/cancel
     */
    public function cancel(string $id): JsonResponse
    {
        $manifest = $this->manifestQueryByPublicId($id)->firstOrFail();
        $manifest->cancel();

        return response()->json(['status' => 'cancelled', 'manifest' => $manifest]);
    }

    /**
     * Delete (soft-delete) a manifest.
     *
     * DELETE /int/v1/fleet-ops/manifests/{id}
     */
    public function destroy(string $id): JsonResponse
    {
        $manifest = $this->manifestQueryByPublicId($id)->firstOrFail();
        $manifest->delete();

        return response()->json(['deleted' => true]);
    }

    /**
     * Get a single manifest stop.
     *
     * GET /int/v1/fleet-ops/manifest-stops/{id}
     */
    public function showStop(string $id): JsonResponse
    {
        $stop = $this->manifestStopQueryByPublicId($id)
            ->with(['place', 'order.trackingNumber', 'order.payload.dropoff', 'waypoint'])
            ->firstOrFail();

        return response()->json(['stop' => $stop]);
    }

    /**
     * Update a manifest stop (status, sequence, notes, locked).
     * Used by the dispatcher for manual reordering and by the Navigator app
     * for arrived/completed/skipped status transitions.
     *
     * PATCH /int/v1/fleet-ops/manifest-stops/{id}
     */
    public function updateStop(Request $request, string $id): JsonResponse
    {
        $stop = $this->manifestStopQueryByPublicId($id)->firstOrFail();

        $allowed = ['status', 'sequence', 'actual_arrival', 'meta'];
        $data    = $request->only($allowed);

        // Handle status transitions via dedicated methods for side-effect logic
        if (isset($data['status'])) {
            match ($data['status']) {
                'arrived'   => $stop->markArrived(),
                'completed' => $stop->markCompleted(),
                'skipped'   => $stop->markSkipped(),
                default     => $stop->update($data),
            };
        } elseif ($data) {
            $stop->update($data);
        }

        // Dispatch locks any stop where it stands (`meta.locked_by: dispatch`); a driver can neither move nor unlock it.
        if ($request->has('locked')) {
            $manifest = Manifest::where('uuid', $stop->manifest_uuid)->first();
            if ($manifest) {
                ManifestPins::make()->dispatchSetLocked($manifest, $stop->fresh(), $request->boolean('locked'));
            }
        }

        return response()->json(['stop' => $stop->fresh(['place', 'order.trackingNumber'])]);
    }

    protected function manifestQueryForCompany(?string $companyUuid)
    {
        return Manifest::forCompany($companyUuid)
            ->with(['driver', 'vehicle', 'stops.place', 'stops.order.trackingNumber']);
    }

    protected function manifestQueryByPublicId(string $id)
    {
        return $this->scopedToCompany(Manifest::where('public_id', $id));
    }

    /**
     * A stop carries no company of its own, so it belongs to the caller only
     * through its manifest.
     */
    protected function manifestStopQueryByPublicId(string $id)
    {
        return ManifestStop::where('public_id', $id)
            ->whereHas('manifest', fn (Builder $query) => $this->scopedToCompany($query));
    }

    /**
     * Constrain a query to the caller's company.
     *
     * The record arrives as a route identifier, and nothing upstream narrows
     * which tenant it may resolve to: there is no global company scope, and
     * `fleetbase.protected` only checks that the caller holds the named
     * capability. A missing company session fails closed instead of letting
     * the query run across every tenant.
     */
    protected function scopedToCompany(Builder $query): Builder
    {
        $companyUuid = session('company');
        if (!$companyUuid) {
            $query->whereRaw('1 = 0');

            return $query;
        }

        return $query->where($query->getModel()->qualifyColumn('company_uuid'), $companyUuid);
    }

    protected function manifestShowRelations(): array
    {
        return ['driver', 'vehicle', 'stops' => fn ($q) => $q->orderBy('sequence')->with(['place', 'order.trackingNumber', 'order.payload.dropoff'])];
    }
}
