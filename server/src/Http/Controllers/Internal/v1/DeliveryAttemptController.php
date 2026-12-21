<?php

namespace Fleetbase\FleetOps\Http\Controllers\Internal\v1;

use Fleetbase\FleetOps\Http\Resources\Internal\v1\DeliveryAttempt as DeliveryAttemptResource;
use Fleetbase\FleetOps\Models\DeliveryAttempt;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\TrackingStatus;
use Fleetbase\FleetOps\Support\ActivitySteps;
use Fleetbase\FleetOps\Support\DeliveryAttemptReport;
use Fleetbase\FleetOps\Support\DeliveryAttempts;
use Fleetbase\Http\Controllers\Controller;
use Fleetbase\Support\Auth;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Failed deliveries, from the console.
 *
 *   GET  int/v1/delivery-attempts                        attempts across orders, for reporting
 *                                                        (from, to, driver, reason, outcome, status, order, page, limit)
 *   GET  int/v1/delivery-attempts/summary                figures and breakdowns over the same filters
 *   GET  int/v1/delivery-attempts/export                 the same attempts as CSV
 *   GET  int/v1/orders/{id}/delivery-attempts            the order's attempts, with their evidence
 *   POST int/v1/orders/{id}/delivery-attempts            a failed delivery the driver told dispatch of:
 *                                                        { reason, waypoint?, note?, occurred_at? }
 *   POST int/v1/orders/{id}/delivery-attempts/instruct   dispatch's answer: { outcome, message?, date?, attempt? }
 */
class DeliveryAttemptController extends Controller
{
    protected const WITH = ['proofs.file', 'place', 'driver', 'order.trackingNumber', 'decidedBy'];

    public function query(Request $request)
    {
        $query = DeliveryAttemptReport::make($request)->query()->with(static::WITH);

        $limit = min(200, max(1, (int) $request->input('limit', 50)));
        $page  = $query->orderByDesc('occurred_at')->orderByDesc('id')->paginate($limit);

        return response()->json([
            'attempts' => DeliveryAttemptResource::collection($page->getCollection())->resolve($request),
            'meta'     => ['total' => $page->total(), 'page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'limit' => $limit],
            'reasons'  => DeliveryAttempts::REASONS,
            'outcomes' => DeliveryAttempts::OUTCOMES,
        ]);
    }

    /** The figures and breakdowns over the same filters as `query`. */
    public function summary(Request $request)
    {
        return response()->json(DeliveryAttemptReport::make($request)->summary());
    }

    /** The filtered attempts as CSV, newest first. */
    public function export(Request $request)
    {
        $query    = DeliveryAttemptReport::make($request)->query()->with(['place', 'driver', 'order.trackingNumber', 'decidedBy'])->orderByDesc('occurred_at')->orderByDesc('id');
        $fileName = 'delivery-attempts-' . now()->format('Y-m-d') . '.csv';
        $decided  = ['driver' => 'Driver', 'dispatch' => 'Dispatch', 'fallback' => 'No answer in time'];

        return response()->streamDownload(function () use ($query, $decided) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['When', 'Order', 'Tracking number', 'Waypoint', 'Attempt', 'Driver', 'Reason', 'Outcome', 'Status', 'Decided by', 'Decided by user', 'Note']);
            $query->chunk(500, function ($attempts) use ($out, $decided) {
                foreach ($attempts as $attempt) {
                    fputcsv($out, [
                        $attempt->occurred_at?->toDateTimeString(),
                        $attempt->order?->public_id,
                        $attempt->order?->trackingNumber?->tracking_number,
                        $attempt->place ? ($attempt->place->name ?: $attempt->place->street1) : null,
                        $attempt->number,
                        $attempt->driver?->name,
                        DeliveryAttempts::REASONS[$attempt->reason] ?? $attempt->reason,
                        $attempt->outcome ? (DeliveryAttempts::OUTCOMES[$attempt->outcome] ?? $attempt->outcome) : 'Waiting for dispatch',
                        $attempt->status,
                        $attempt->decided_by ? ($decided[$attempt->decided_by] ?? $attempt->decided_by) : null,
                        $attempt->decided_by === 'dispatch' ? $attempt->decidedBy?->name : null,
                        $attempt->note,
                    ]);
                }
            });
            fclose($out);
        }, $fileName, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function index(string $id, Request $request)
    {
        $order = $this->findOrder($id);
        if (!$order) {
            return response()->json(['errors' => ['Order not found for this organization.']], 404);
        }

        return response()->json($this->present($order, $request));
    }

    /**
     * A failed delivery written down for the driver, who called it in. It then waits for dispatch's
     * answer as one sent from the app does.
     */
    public function record(string $id, Request $request)
    {
        if (Auth::cannotUnlessAdmin('fleet-ops update order') && Auth::cannotUnlessAdmin('fleet-ops dispatch order')) {
            return response()->json(['errors' => ['You are not allowed to change this order.']], 403);
        }

        $order = $this->findOrder($id);
        if (!$order) {
            return response()->json(['errors' => ['Order not found for this organization.']], 404);
        }

        $steps = ActivitySteps::for($order);
        if (in_array($order->status, DeliveryAttempts::FINISHED_STATUSES, true) || $steps->isFinished()) {
            return response()->json(['errors' => ['This order has already finished.']], 422);
        }
        if (!array_key_exists((string) $request->input('reason'), DeliveryAttempts::REASONS)) {
            return response()->json(['errors' => ['Say why it could not be delivered.']], 422);
        }
        try {
            $at = $steps->timeFrom($request->input('occurred_at'), $steps->stop($request->input('waypoint')));
        } catch (\InvalidArgumentException $e) {
            return response()->json(['errors' => [$e->getMessage()]], 422);
        }

        $attempts = DeliveryAttempts::make();
        $input    = $request->only(['reason', 'note', 'waypoint', 'occurred_at']);
        $attempt  = TrackingStatus::happenedAt($at, fn () => DB::transaction(fn () => $attempts->wait($order, $attempts->record($order, $input, $order->driverAssigned))));
        $attempts->announce($order, $attempt);

        return response()->json($this->present($order->refresh(), $request));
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
