<?php

namespace Fleetbase\FleetOps\Http\Controllers\Internal\v1;

use Fleetbase\FleetOps\Http\Resources\Internal\v1\DeliveryAttempt as DeliveryAttemptResource;
use Fleetbase\FleetOps\Models\DeliveryAttempt;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Support\DeliveryAttempts;
use Fleetbase\Http\Controllers\Controller;
use Fleetbase\Support\Auth;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Failed deliveries, from the console.
 *
 *   GET  int/v1/delivery-attempts                        attempts across orders, for reporting
 *                                                        (from, to, driver, reason, outcome, status, order, page, limit)
 *   GET  int/v1/orders/{id}/delivery-attempts            the order's attempts, with their evidence
 *   POST int/v1/orders/{id}/delivery-attempts/instruct   dispatch's answer: { outcome, message?, date?, attempt? }
 */
class DeliveryAttemptController extends Controller
{
    protected const WITH = ['proofs.file', 'place', 'driver', 'order.trackingNumber', 'decidedBy'];

    public function query(Request $request)
    {
        $query = DeliveryAttempt::where('company_uuid', session('company'))->with(static::WITH);

        if ($request->filled('order')) {
            $order = $request->input('order');
            $query->whereHas('order', fn ($q) => $q->where('uuid', $order)->orWhere('public_id', $order));
        }
        if ($request->filled('driver')) {
            $driver     = $request->input('driver');
            $driverUuid = Driver::where('company_uuid', session('company'))->where(fn ($q) => $q->where('uuid', $driver)->orWhere('public_id', $driver))->value('uuid');
            $query->where('driver_uuid', $driverUuid ?? '-');
        }
        // `outcome=none`: still waiting for dispatch, no outcome yet.
        if ($request->input('outcome') === 'none') {
            $query->whereNull('outcome');
            $request->request->remove('outcome');
            $request->query->remove('outcome');
        }
        foreach (['reason', 'outcome', 'status', 'decided_by'] as $column) {
            if ($request->filled($column)) {
                $query->whereIn($column, array_filter(explode(',', (string) $request->input($column))));
            }
        }
        if ($request->filled('from')) {
            $query->where('occurred_at', '>=', Carbon::parse($request->input('from'))->startOfDay());
        }
        if ($request->filled('to')) {
            $query->where('occurred_at', '<=', Carbon::parse($request->input('to'))->endOfDay());
        }

        $limit = min(200, max(1, (int) $request->input('limit', 50)));
        $page  = $query->orderByDesc('occurred_at')->orderByDesc('id')->paginate($limit);

        return response()->json([
            'attempts' => DeliveryAttemptResource::collection($page->getCollection())->resolve($request),
            'meta'     => ['total' => $page->total(), 'page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'limit' => $limit],
            'reasons'  => DeliveryAttempts::REASONS,
            'outcomes' => DeliveryAttempts::OUTCOMES,
        ]);
    }

    public function index(string $id, Request $request)
    {
        $order = $this->findOrder($id);
        if (!$order) {
            return response()->json(['errors' => ['Order not found for this organization.']], 404);
        }

        return response()->json($this->present($order, $request));
    }

    public function instruct(string $id, Request $request)
    {
        if (Auth::cannotUnlessAdmin('fleet-ops update order') && Auth::cannotUnlessAdmin('fleet-ops dispatch order')) {
            return response()->json(['errors' => ['You are not allowed to change this order.']], 403);
        }

        $order = $this->findOrder($id);
        if (!$order) {
            return response()->json(['errors' => ['Order not found for this organization.']], 404);
        }

        try {
            DB::transaction(fn () => DeliveryAttempts::make()->instruct(
                $order,
                (string) $request->input('outcome'),
                $request->input('message'),
                $request->input('date'),
                Auth::getUserFromSession(),
                $request->input('attempt')
            ));
        } catch (\InvalidArgumentException $e) {
            return response()->json(['errors' => [$e->getMessage()]], 422);
        }

        return response()->json($this->present($order->refresh(), $request));
    }

    protected function findOrder(string $id): ?Order
    {
        return Order::where('company_uuid', session('company'))
            ->where(fn ($q) => $q->where('uuid', $id)->orWhere('public_id', $id))
            ->with(['payload.pickup', 'payload.dropoff', 'payload.return', 'payload.waypoints', 'payload.waypointMarkers.place', 'driverAssigned', 'trackingNumber'])
            ->first();
    }

    /** The order's attempts, newest first, with what dispatch may still answer on each. */
    protected function present(Order $order, Request $request): array
    {
        $attempts = DeliveryAttempt::where('order_uuid', $order->uuid)->with(static::WITH)->orderByDesc('created_at')->orderByDesc('id')->get();
        $attempts->each(fn ($attempt) => $attempt->setRelation('order', $order));

        return [
            'attempts' => DeliveryAttemptResource::collection($attempts)->resolve($request),
            'reasons'  => DeliveryAttempts::REASONS,
            'outcomes' => DeliveryAttempts::OUTCOMES,
        ];
    }
}
