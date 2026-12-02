<?php

namespace Fleetbase\FleetOps\Http\Controllers\Api\v1;

use Fleetbase\FleetOps\Http\Controllers\Api\v1\Concerns\ResolvesOwnDriver;
use Fleetbase\FleetOps\Support\VehicleDocuments;
use Fleetbase\Http\Controllers\Controller;

/**
 * A vehicle's papers, read from the Navigator app.
 *
 *   GET /v1/vehicles/{id}/documents — each paper, with its number, issuer, end date and file,
 *   and the papers the vehicle needs that are not on file
 *
 * Only the papers the driver carries: office-only papers, replaced papers and
 * renewals that have not started are left out.
 *
 * The organization keeps the papers (the vehicle's Papers tab in the console);
 * nothing is written here. A driver signed in with their own token reads only
 * the papers of the vehicle they are assigned to; an organization's API key
 * reads any of its vehicles'.
 */
class VehicleDocumentController extends Controller
{
    use ResolvesOwnDriver;

    public function index(string $id)
    {
        $vehicle = static::companyVehicle($id);
        if (!$vehicle || !static::callerMayUseVehicle($vehicle)) {
            return response()->apiError('Vehicle resource not found.', 404);
        }

        return response()->json(VehicleDocuments::forDriver($vehicle));
    }
}
