<?php

namespace Fleetbase\FleetOps\Support;

use Fleetbase\Support\Http;
use Illuminate\Http\Request;

/**
 * Lists and the live map can ask for `compact=1`: a driver then carries a short
 * vehicle and no user (its role, policies and permissions were most of what a driver weighed),
 * and a vehicle's devices come without their provider's last readings.
 *
 * Only the console's own endpoints answer it, and only when asked: every other client, and
 * every public response, keeps the shape it has.
 */
class CompactRequest
{
    public static function wants(?Request $request): bool
    {
        return $request !== null && $request->isMethod('GET') && $request->boolean('compact') && Http::isInternalRequest($request);
    }
}
