<?php

namespace Fleetbase\FleetOps\Http\Controllers\Api\v1;

use Fleetbase\FleetOps\Http\Resources\v1\DeliveryAttempt as DeliveryAttemptResource;
use Fleetbase\FleetOps\Http\Resources\v1\Order as OrderResource;
use Fleetbase\FleetOps\Models\DeliveryAttempt;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Support\DeliveryAttempts;
use Fleetbase\FleetOps\Support\DriverToken;
use Fleetbase\FleetOps\Support\NavigatorSettings;
use Fleetbase\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Failed deliveries.
 *
 *   POST /v1/orders/{id}/fail      the driver could not deliver: why, what they did to show they
 *                                  tried, and what happens to the parcel (or "dispatch decides")
 *   POST /v1/orders/{id}/returned  the parcel of a "back to the depot" outcome was handed in
 *   GET  /v1/delivery-attempts     attempts across orders: order, driver, reason, outcome, status, from/to
 *   GET  /v1/delivery-attempts/{id}
 *
 * Each attempt is a DeliveryAttempt; the order's resource lists its own as `delivery_attempts`.
 * See {@see DeliveryAttempts} for how an attempt moves the order.
 */
class DeliveryAttemptController extends Controller
{
    protected const RELATIONS = ['driverAssigned', 'trackingNumber', 'payload.pickup', 'payload.dropoff', 'payload.return', 'payload.waypoints', 'payload.waypointMarkers.place', 'payload.entities'];

    /** What an attempt resource reads, loaded with it. */
    public const WITH = ['proofs.file', 'place', 'driver', 'order'];

    /**
     * POST /v1/orders/{id}/fail.
     *
     * A new attempt: `reason` (not_home, refused, damaged, wrong_address, no_access, unsafe,
     * other), with `note`, `calls` ([{ at, duration_s? }]), `photos` (base64 or files),
     * `latitude`/`longitude`, `occurred_at`, `work_order` and, on an order with several stops,
     * `waypoint`.
     *
     * Then either `outcome` (try_later, neighbour, safe_place, depot, reschedule) with what it
     * needs (`neighbour_name` and `neighbour_house`, and a `signature`; `safe_place` and
     * `safe_place_photos`), or `ask_dispatch` when the organisation lets dispatch decide.
     *
     * With `attempt`, an attempt waiting for dispatch is settled with `outcome` instead: the
     * driver decided themselves, or carried out dispatch's instruction.
     *
     * Answers `{ attempt, order }`: the attempt resource and the order as it now is.
     */
    public function fail(string $id, Request $request)
    {
        try {
            $order = Order::findRecordOrFail($id, static::RELATIONS);
        } catch (ModelNotFoundException $e) {
            return response()->apiError('Order resource not found.', 404);
        }

        $driver = DriverToken::driver();
        if (DriverToken::isPersonToken() && (!$driver || $order->driver_assigned_uuid !== $driver->uuid)) {
            return response()->apiError('This order is not assigned to you.', 403);
        }
        if (in_array($order->status, DeliveryAttempts::FINISHED_STATUSES, true)) {
            return response()->apiError('This order has already finished.', 422);
        }

        $attempts = DeliveryAttempts::make();
        $settings = NavigatorSettings::get($order->company_uuid);
        $outcome  = $request->input('outcome');

        // Settling an attempt that was left to dispatch.
        if ($request->filled('attempt')) {
            $attempt = DeliveryAttempts::find($order, $request->input('attempt'));
            if (!$attempt) {
                return response()->apiError('Delivery attempt not found on this order.', 404);
            }
            if ($attempt->status !== 'awaiting_dispatch') {
                // Already settled (the fallback, or dispatch): said as it stands.
                return $this->answer($order, $attempt);
            }
            $refusal = $this->outcomeRefusal($order, $attempt->reason ?? 'other', $outcome, $request, $attempt);
            if ($refusal) {
                return response()->apiError($refusal, 422);
            }

            $attempt = DB::transaction(fn () => $attempts->decide($order, $attempt, $outcome, $request->all(), 'driver'));

            return $this->answer($order, $attempt);
        }

        $reason = $request->input('reason');
        if (!array_key_exists((string) $reason, DeliveryAttempts::REASONS)) {
            return response()->apiError('Say why it could not be delivered: reason must be one of ' . implode(', ', array_keys(DeliveryAttempts::REASONS)) . '.', 422);
        }

        // The organisation asks for a call first (not when the place is unsafe).
        $calls = $request->input('calls', []);
        if ($settings['failedDeliveryCallFirst'] && $reason !== 'unsafe' && (!is_array($calls) || count($calls) === 0)) {
            return response()->apiError('Call the customer before leaving.', 422);
        }

        $askDispatch = !$outcome && ($request->boolean('ask_dispatch') || $settings['failedDeliveryDispatchDecides']);
        if (!$outcome && !$askDispatch) {
            return response()->apiError('Choose what happens to the parcel: outcome must be one of ' . implode(', ', array_keys(DeliveryAttempts::OUTCOMES)) . '.', 422);
        }
        if ($askDispatch && !$settings['failedDeliveryDispatchDecides']) {
            return response()->apiError('Your organisation does not have dispatch decide failed deliveries.', 422);
        }
        if ($outcome) {
            $refusal = $this->outcomeRefusal($order, $reason, $outcome, $request, null);
            if ($refusal) {
                return response()->apiError($refusal, 422);
            }
        }

        $attempt = DB::transaction(function () use ($attempts, $order, $request, $driver, $outcome) {
            $attempt = $attempts->record($order, $request->all(), $driver);

            return $outcome ? $attempts->decide($order, $attempt, $outcome, $request->all(), 'driver') : $attempts->wait($order, $attempt);
        });
        $attempts->announce($order, $attempt);

        return $this->answer($order, $attempt);
    }

    /**
     * POST /v1/orders/{id}/returned — the parcel of a "back to the depot" attempt was handed in.
     * The order ends `returned` (or at the organisation's own `returned` step).
     */
    public function returned(string $id, Request $request)
    {
        try {
            $order = Order::findRecordOrFail($id, static::RELATIONS);
        } catch (ModelNotFoundException $e) {
            return response()->apiError('Order resource not found.', 404);
        }

        $driver = DriverToken::driver();
        if (DriverToken::isPersonToken() && (!$driver || $order->driver_assigned_uuid !== $driver->uuid)) {
            return response()->apiError('This order is not assigned to you.', 403);
        }

        $attempt = DB::transaction(fn () => DeliveryAttempts::make()->returned($order, $request->all()));
        if (!$attempt) {
            return response()->apiError('This order has no parcel on its way back to the depot.', 422);
        }

        return $this->answer($order, $attempt);
    }

    /**
     * GET /v1/delivery-attempts — attempts across the organisation's orders, newest first.
     *
     * `order` (id), `driver` (id), `reason`, `outcome`, `status`, `from` / `to` (dates, on when
     * the attempt happened), `limit` (default 25, at most 100), `page`. A driver's token lists
     * only that driver's attempts.
     */
    public function query(Request $request)
    {
        $query = DeliveryAttempt::where('company_uuid', session('company'))->with(static::WITH);

        if ($request->filled('order')) {
            $orderUuid = Order::where('company_uuid', session('company'))->where(fn ($q) => $q->where('public_id', $request->input('order'))->orWhere('uuid', $request->input('order')))->value('uuid');
            $query->where('order_uuid', $orderUuid ?? '-');
        }
        if ($request->filled('driver')) {
            $driverUuid = Driver::where('company_uuid', session('company'))->where(fn ($q) => $q->where('public_id', $request->input('driver'))->orWhere('uuid', $request->input('driver')))->value('uuid');
            $query->where('driver_uuid', $driverUuid ?? '-');
        }
        foreach (['reason', 'outcome', 'status'] as $column) {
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

        $limit = min(100, max(1, (int) $request->input('limit', 25)));

        return DeliveryAttemptResource::collection($query->orderByDesc('occurred_at')->orderByDesc('id')->paginate($limit));
    }

    /** GET /v1/delivery-attempts/{id}. */
    public function find(string $id)
    {
        $attempt = DeliveryAttempt::where('company_uuid', session('company'))->where(fn ($q) => $q->where('public_id', $id)->orWhere('uuid', $id))->with(static::WITH)->first();
        if (!$attempt) {
            return response()->apiError('Delivery attempt resource not found.', 404);
        }

        return new DeliveryAttemptResource($attempt);
    }

    /** `{ attempt, order }`, as the app reads them. */
    protected function answer(Order $order, DeliveryAttempt $attempt)
    {
        $order = $order->refresh();

        return response()->json([
            'attempt' => new DeliveryAttemptResource($attempt->refresh()->load(static::WITH)),
            'order'   => new OrderResource($order),
        ]);
    }

    /** Why this outcome is not allowed here, or null when it is. */
    protected function outcomeRefusal(Order $order, string $reason, mixed $outcome, Request $request, ?DeliveryAttempt $attempt): ?string
    {
        if (!array_key_exists((string) $outcome, DeliveryAttempts::OUTCOMES)) {
            return 'outcome must be one of ' . implode(', ', array_keys(DeliveryAttempts::OUTCOMES)) . '.';
        }

        // Dispatch's own instruction is the driver's to carry out, whatever the defaults allow.
        $instructed = $attempt && data_get($attempt->instruction, 'outcome') === $outcome;
        if (!$instructed && !in_array($outcome, DeliveryAttempts::allowedOutcomes($order, $reason), true)) {
            return 'This parcel cannot be ' . strtolower(DeliveryAttempts::OUTCOMES[$outcome]) . ' here.';
        }

        if ($outcome === 'neighbour' && (!$request->filled('neighbour_name') || !$request->filled('neighbour_house'))) {
            return "Give the neighbour's name and house number.";
        }

        if ($outcome === 'safe_place') {
            $photos = $request->input('safe_place_photos', []);
            $hasOwn = (is_array($photos) && count($photos) > 0) || $request->hasFile('safe_place_photos');
            $hasAny = $hasOwn || !empty($request->input('photos')) || $request->hasFile('photos') || ($attempt && $attempt->proofs()->exists());
            if (!$hasAny) {
                return 'Take a photo of where you left it.';
            }
        }

        return null;
    }
}
