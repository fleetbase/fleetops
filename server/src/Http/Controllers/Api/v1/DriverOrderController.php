<?php

namespace Fleetbase\FleetOps\Http\Controllers\Api\v1;

use Fleetbase\FleetOps\Support\DriverOrders;
use Fleetbase\Http\Controllers\Controller;
use Illuminate\Http\Request;

/**
 * The Waypoints step of a new order a driver creates in the Navigator app (s222).
 *
 *   POST /v1/navigator/order-preview  {points: [{latitude, longitude}, ...], optimise?: bool}
 *
 * Answers the road distance and time through the points in the order sent, from the
 * organisation's routing engine (straight-line estimates when it cannot be reached, and it
 * says so), and with `optimise` the quickest order with the first point (the pickup) kept
 * first: `{order: [indexes], distance_m, duration_s, measured: road|straight_line}`.
 * Nothing is stored. Open to a driver's own token when the organisation lets drivers create
 * orders (RestrictDriverToken: `driver-creates-orders`), and to API keys.
 */
class DriverOrderController extends Controller
{
    public const MAX_POINTS = 25;

    public function preview(Request $request)
    {
        $points = $request->input('points');
        if (!is_array($points) || count($points) < 2) {
            return response()->apiError('Send at least two points.', 422);
        }
        if (count($points) > static::MAX_POINTS) {
            return response()->apiError('Send at most ' . static::MAX_POINTS . ' points.', 422);
        }

        $result = DriverOrders::preview(array_values($points), $request->boolean('optimise'), session('company'));
        if (isset($result['error'])) {
            return response()->apiError($result['error'], 422);
        }

        return response()->json($result);
    }
}
