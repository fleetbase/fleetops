<?php

namespace Fleetbase\FleetOps\Http\Controllers\Api\v1;

use Fleetbase\FleetOps\Exceptions\TrackingLinkRefusal;
use Fleetbase\FleetOps\Http\Controllers\Api\v1\Concerns\ResolvesFleetOpsApiResources;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Support\TrackingLinks;
use Fleetbase\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;

/**
 * The customer's live tracking link, as Navigator's "Share live tracking" sheet uses it.
 *
 *   GET  /v1/orders/{id}/tracking-link   the link, the message sent with it, what the app may
 *                                        offer (text, email), and whether the customer opened it
 *   POST /v1/orders/{id}/tracking-link   { channel: sms|email|text|whatsapp|share }: sms and email
 *                                        are sent by the server; the others record that the
 *                                        driver shared it from their own phone
 *
 * Both answer the same payload. A driver's own token reaches only the orders assigned to
 * them (RestrictDriverToken); the customer's phone and email are never in the answer.
 */
class OrderTrackingLinkController extends Controller
{
    use ResolvesFleetOpsApiResources;

    public function show(string $id)
    {
        $order = $this->findOrder($id);
        if (!$order) {
            return response()->apiError('Order resource not found.', 404);
        }

        return response()->json(TrackingLinks::payload($order));
    }

    public function send(string $id, Request $request)
    {
        $order = $this->findOrder($id);
        if (!$order) {
            return response()->apiError('Order resource not found.', 404);
        }

        $channel = $request->input('channel');
        if (!is_string($channel) || !in_array($channel, TrackingLinks::CHANNELS, true)) {
            return response()->apiError('channel must be one of ' . implode(', ', TrackingLinks::CHANNELS) . '.', 422);
        }

        try {
            TrackingLinks::send($order, $channel, TrackingLinks::BY_DRIVER);
        } catch (TrackingLinkRefusal $refusal) {
            return response()->apiError($refusal->getMessage(), $refusal->status());
        }

        return response()->json(TrackingLinks::payload($order));
    }

    protected function findOrder(string $id): ?Order
    {
        try {
            $order = $this->resolveModel(Order::class, $id);
        } catch (ModelNotFoundException $exception) {
            return null;
        }

        return $order instanceof Order ? $order : null;
    }
}
