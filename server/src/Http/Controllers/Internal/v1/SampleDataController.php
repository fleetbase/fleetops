<?php

namespace Fleetbase\FleetOps\Http\Controllers\Internal\v1;

use Fleetbase\FleetOps\Support\SampleData;
use Fleetbase\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Sample data for the signed-in organization: what is there, add it, remove it.
 * See Support/SampleData.
 */
class SampleDataController extends Controller
{
    /**
     * GET fleet-ops/sample-data.
     */
    public function status(Request $request): JsonResponse
    {
        return response()->json(SampleData::forCompany($request->user()->company)->status());
    }

    /**
     * POST fleet-ops/sample-data {latitude?, longitude?}: around the map's centre when given.
     */
    public function add(Request $request): JsonResponse
    {
        if ($denied = $this->deny($request)) {
            return $denied;
        }

        $request->validate([
            'latitude'  => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
        ]);

        $latitude  = $request->filled('latitude') ? (float) $request->input('latitude') : null;
        $longitude = $request->filled('longitude') ? (float) $request->input('longitude') : null;

        try {
            return response()->json(SampleData::forCompany($request->user()->company)->add($latitude, $longitude));
        } catch (\Throwable $e) {
            SampleData::report($e, 'adding');

            return response()->json(['errors' => ['The sample data did not load. Nothing was added.']], 500);
        }
    }

    /**
     * DELETE fleet-ops/sample-data.
     */
    public function remove(Request $request): JsonResponse
    {
        if ($denied = $this->deny($request)) {
            return $denied;
        }

        return response()->json(SampleData::forCompany($request->user()->company)->remove());
    }

    /**
     * Only the organization's administrators add or remove it: it changes what everyone sees.
     */
    protected function deny(Request $request): ?JsonResponse
    {
        $user = $request->user();
        if ($user && ($user->isAdmin() || $user->hasRole('Administrator') || $user->company?->owner_uuid === $user->uuid)) {
            return null;
        }

        return response()->json(['errors' => ['Ask an administrator of your organization to change the sample data.']], 403);
    }
}
