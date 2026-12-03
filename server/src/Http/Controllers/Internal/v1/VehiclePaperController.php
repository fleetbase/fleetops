<?php

namespace Fleetbase\FleetOps\Http\Controllers\Internal\v1;

use Fleetbase\FleetOps\Support\VehicleDocuments;
use Fleetbase\FleetOps\Support\VehiclePaperKinds;
use Fleetbase\FleetOps\Traits\AuthorizesMethods;
use Fleetbase\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Vehicle papers across the organisation, for the console:
 *
 *   GET  fleet-ops/settings/vehicle-papers-settings   the kinds of paper, who is told, a starter set
 *   POST fleet-ops/settings/vehicle-papers-settings   saves the kinds and who is told
 *   GET  vehicle-documents/overview                   every vehicle against the kinds, worst first
 *   GET  vehicle-documents/count                      ended and missing papers, for the sidebar
 *
 * One vehicle's papers are on VehicleController (`vehicles/{id}/documents`).
 */
class VehiclePaperController extends Controller
{
    use AuthorizesMethods;

    public function __construct()
    {
        $this->authorizeMethods([
            'getSettings'  => 'view vehicle',
            'saveSettings' => 'update vehicle',
            'overview'     => 'view vehicle',
            'count'        => 'view vehicle',
        ]);
    }

    /**
     * `{ kinds, notify, configured, starter, country, vehicle_types }`. `?country=KE`
     * shows another country's starter set.
     */
    public function getSettings(Request $request): JsonResponse
    {
        return response()->json(VehiclePaperKinds::forConsole(session('company'), $request->input('country')));
    }

    /**
     * Body `{ kinds, notify }`. Answers as the GET does.
     */
    public function saveSettings(Request $request): JsonResponse
    {
        try {
            VehiclePaperKinds::save(session('company'), $request->input('kinds'), $request->input('notify'));
        } catch (\InvalidArgumentException $e) {
            return response()->error($e->getMessage(), 422);
        }

        return $this->getSettings($request);
    }

    /**
     * `?filter=ended|missing|ending|attention|valid|all&query=&page=&limit=`.
     */
    public function overview(Request $request): JsonResponse
    {
        return response()->json(VehicleDocuments::overview(
            session('company'),
            (string) $request->input('filter', 'all'),
            (string) $request->input('query', ''),
            (int) $request->input('page', 1),
            (int) $request->input('limit', 25)
        ));
    }

    public function count(): JsonResponse
    {
        return response()->json(['count' => VehicleDocuments::attentionCount(session('company'))]);
    }
}
