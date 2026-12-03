<?php

namespace Fleetbase\FleetOps\Http\Controllers\Public;

use Fleetbase\FleetOps\Support\NavigatorAppVersion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * The Navigator app asks, with no credential, whether its version is still accepted:
 * `GET public/navigator/app-version?platform=ios|android&organization={uuid or public id}`.
 * An unknown organization answers the instance's values, never that it does not exist.
 */
class NavigatorAppVersionController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $platform = strtolower(trim((string) $request->input('platform', '')));
        if (!in_array($platform, NavigatorAppVersion::PLATFORMS, true)) {
            return new JsonResponse(['error' => 'platform must be ios or android.'], 422);
        }

        $company = NavigatorAppVersion::findCompany($request->input('organization'));

        return new JsonResponse(NavigatorAppVersion::forApp($platform, $company));
    }
}
