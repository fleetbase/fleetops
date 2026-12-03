<?php

namespace Fleetbase\FleetOps\Support;

use Fleetbase\FleetOps\Events\OrderDeliveryAttemptFailed;
use Fleetbase\FleetOps\Events\OrderReturned;
use Fleetbase\FleetOps\Events\OrderReturning;
use Fleetbase\FleetOps\Flow\Activity;
use Fleetbase\FleetOps\Jobs\ApplyDeliveryAttemptFallback;
use Fleetbase\FleetOps\Models\DeliveryAttempt;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\ManifestStop;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\Place;
use Fleetbase\FleetOps\Models\Proof;
use Fleetbase\FleetOps\Models\Waypoint;
use Fleetbase\FleetOps\Models\WorkOrder;
use Fleetbase\FleetOps\Support\Manifests\ManifestBuilder;
use Fleetbase\FleetOps\Support\Manifests\ManifestEvents;
use Fleetbase\FleetOps\Support\Manifests\ManifestStopSync;
use Fleetbase\FleetOps\Notifications\OrderChanged;
use Fleetbase\LaravelMysqlSpatial\Types\Point;
use Fleetbase\Models\ChatMessage;
use Fleetbase\Models\ChatParticipant;
use Fleetbase\Models\File;
use Fleetbase\Models\User;
use Fleetbase\Support\ApiModelCache;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Failed delivery attempts: why a driver could not deliver, what they did to show they tried,
 * and what happens to the parcel. Each attempt is a {@see DeliveryAttempt} row (see its
 * migration for the columns), and moves the order through real flow activities, whether or not
 * the organisation's order config defines them ({@see \Fleetbase\FleetOps\Models\OrderConfig::systemActivity()}):
 *
 *   attempt_failed  the attempt is recorded; the order stays here while dispatch decides, or
 *                   while another day waits for dispatch's date
 *   try_later       back to the step the order (and its waypoint) was at before the attempt, so
 *                   the driver's next step is what it was; the waypoint goes to the end of the route
 *   neighbour, safe_place
 *                   delivered: the config's completing activity, with the signature or photo as proof
 *   depot           `returning`, then `returned` once the parcel is handed in (an order status of
 *                   its own, so a returned parcel is told apart from an order that failed)
 *   reschedule      once dispatch gives the day, back to dispatched (or created), for that day
 *
 * An organisation's own activity with one of these codes is used in place of the system one.
 * Every attempt raises `order.delivery_attempt_failed`; the parcel going back raises
 * `order.returning` and `order.returned`.
 *
 * Photos and the neighbour's signature are proofs whose subject is the attempt (with the order's
 * `order_uuid`, so the order's proofs list them too); `data.attempt_role` says which they are.
 */
class DeliveryAttempts
{
    use ResolvesOrderServiceStops;

    public const REASONS = [
        'not_home'      => 'Customer not there',
        'refused'       => 'Refused',
        'damaged'       => 'Damaged',
        'wrong_address' => 'Wrong address',
        'no_access'     => "Can't get in",
        'unsafe'        => 'Unsafe',
        'other'         => 'Other',
    ];

    public const OUTCOMES = [
        'try_later'  => 'Try again later today',
        'neighbour'  => 'Left with a neighbour',
        'safe_place' => 'Left in a safe place',
        'depot'      => 'Back to the depot',
        'reschedule' => 'Reschedule',
    ];

    /** Outcomes that deliver the parcel: the waypoint is completed rather than moved. */
    public const DELIVERED = ['neighbour', 'safe_place'];

    /** Outcomes dispatch may set on an attempt the driver already settled. */
    public const OVERRIDABLE = ['try_later', 'depot', 'reschedule'];

    /** Order statuses a failed delivery puts an order in. */
    public const SYSTEM_STATUSES = ['attempt_failed', 'returning', 'returned'];

    /** Order statuses after which no attempt can be made. */
    public const FINISHED_STATUSES = ['completed', 'canceled', 'failed', 'returned'];

    public static function make(): static
    {
        return new static();
    }

    // ── Reading ──────────────────────────────────────────────────────────────

    /** The order's attempts, oldest first. */
    public static function all(Order $order): Collection
    {
        return DeliveryAttempt::where('order_uuid', $order->uuid)->orderBy('created_at')->orderBy('id')->get();
    }

    /** One of the order's attempts, by its public id or uuid. */
    public static function find(Order $order, ?string $id): ?DeliveryAttempt
    {
        if (!$id) {
            return null;
        }

        return DeliveryAttempt::where('order_uuid', $order->uuid)->where(fn ($q) => $q->where('public_id', $id)->orWhere('uuid', $id))->first();
    }

    /** The newest attempt still waiting for dispatch, if any. */
    public static function awaiting(Order $order): ?DeliveryAttempt
    {
        return DeliveryAttempt::where('order_uuid', $order->uuid)->where('status', 'awaiting_dispatch')->latest('created_at')->orderByDesc('id')->first();
    }

    public static function latest(Order $order): ?DeliveryAttempt
    {
        return DeliveryAttempt::where('order_uuid', $order->uuid)->latest('created_at')->orderByDesc('id')->first();
    }

    /**
     * The step to go on from while an attempt waits: the order's (or, for a waypoint, the
     * waypoint's) step before its latest attempt. Read by OrderConfig for `attempt_failed`.
     */
    public static function resumeCode(Order|Waypoint|null $context): ?string
    {
        if ($context instanceof Waypoint) {
            $attempt = $context->uuid ? DeliveryAttempt::where('waypoint_uuid', $context->uuid)->latest('created_at')->orderByDesc('id')->first() : null;

            return $attempt?->metaValue('resume_waypoint_status') ?? $attempt?->metaValue('resume_status');
        }
        if (!$context instanceof Order) {
            return null;
        }

        return static::latest($context)?->metaValue('resume_status');
    }

    /**
     * What a driver may do with the parcel, for this order and reason. Refused and damaged
     * parcels are not left anywhere; an unsafe place offers only coming back later or the depot;
     * cash on delivery is never left; the organisation can turn neighbours and safe places off.
     */
    public static function allowedOutcomes(Order $order, string $reason): array
    {
        $settings = NavigatorSettings::get($order->company_uuid);
        $outcomes = array_keys(static::OUTCOMES);

        if (in_array($reason, ['refused', 'damaged'], true)) {
            $outcomes = array_diff($outcomes, static::DELIVERED);
        }
        if ($reason === 'unsafe') {
            $outcomes = ['try_later', 'depot'];
        }
        if ((int) data_get($order, 'payload.cod_amount', 0) > 0) {
            $outcomes = array_diff($outcomes, static::DELIVERED);
        }
        if (!$settings['failedDeliveryAllowNeighbour']) {
            $outcomes = array_diff($outcomes, ['neighbour']);
        }
        if (!$settings['failedDeliveryAllowSafePlace']) {
            $outcomes = array_diff($outcomes, ['safe_place']);
        }

        return array_values($outcomes);
    }

    /** What dispatch may still answer on an attempt: anything while it waits, else an override. */
    public static function answerable(Order $order, DeliveryAttempt $attempt): array
    {
        if ($attempt->status === 'awaiting_dispatch') {
            return array_values(array_unique(array_merge(static::allowedOutcomes($order, $attempt->reason ?? 'other'), static::OVERRIDABLE)));
        }
        if (in_array($attempt->outcome, static::DELIVERED, true) || $attempt->status === 'returned' || in_array($order->status, ['completed', 'canceled', 'returned'], true)) {
            return [];
        }

        return static::OVERRIDABLE;
    }

    // ── Recording ────────────────────────────────────────────────────────────

    /**
     * The attempt as the driver reported it: reason and evidence, stored, and the order moved to
     * `attempt_failed`. {@see decide()} or {@see wait()} follows, then {@see announce()}.
     *
     * @param array $input reason, note, calls, photos, latitude/longitude, occurred_at, waypoint, work_order
     */
    public function record(Order $order, array $input, ?Driver $driver): DeliveryAttempt
    {
        $order->loadMissing(['payload.pickup', 'payload.dropoff', 'payload.return', 'payload.waypoints', 'payload.waypointMarkers.place']);

        $reason   = (string) ($input['reason'] ?? 'other');
        $stop     = $this->failedStop($order, $input['waypoint'] ?? null);
        $place    = ($stop['place'] ?? null) instanceof Place ? $stop['place'] : null;
        $waypoint = ($stop['waypoint'] ?? null) instanceof Waypoint ? $stop['waypoint'] : null;
        $location = $this->pointFrom($input);
        $previous = DeliveryAttempt::where('order_uuid', $order->uuid)->where('place_uuid', $place?->uuid)->count();
        $latest   = static::latest($order);

        // Where the order (and the waypoint) stood, to go back to once the parcel stays with the driver.
        $resume         = in_array($order->status, static::SYSTEM_STATUSES, true) ? ($latest?->metaValue('resume_status') ?? 'started') : $order->status;
        $waypointStatus = $waypoint ? strtolower((string) $waypoint->status_code) : null;
        if ($waypointStatus && in_array($waypointStatus, static::SYSTEM_STATUSES, true)) {
            $waypointStatus = $latest?->metaValue('resume_waypoint_status');
        }

        $workOrder = $this->text($input['work_order'] ?? null, 64);
        $workOrder = $workOrder ? WorkOrder::where('company_uuid', $order->company_uuid)->where(fn ($q) => $q->where('public_id', $workOrder)->orWhere('uuid', $workOrder))->value('uuid') : null;

        $attempt = DeliveryAttempt::create([
            'company_uuid'    => $order->company_uuid,
            'order_uuid'      => $order->uuid,
            'waypoint_uuid'   => $waypoint?->uuid,
            'place_uuid'      => $place?->uuid,
            'driver_uuid'     => $driver?->uuid ?? $order->driver_assigned_uuid,
            'vehicle_uuid'    => $driver?->vehicle_uuid ?? $order->vehicle_assigned_uuid,
            'work_order_uuid' => $workOrder,
            'number'          => $previous + 1,
            'reason'          => $reason,
            'note'            => $this->text($input['note'] ?? null, 2000),
            'calls'           => $this->calls($input['calls'] ?? []),
            'location'        => $location,
            'distance_m'      => $location && $place ? $this->distance($location, $place) : null,
            'status'          => 'awaiting_dispatch',
            'occurred_at'     => $this->time($input['occurred_at'] ?? null) ?? now(),
            'meta'            => array_filter(['resume_status' => $resume, 'resume_waypoint_status' => $waypointStatus]),
        ]);

        // Photos of the attempt are proofs of the attempt.
        $photos = $input['photos'] ?? [];
        $first  = null;
        foreach (is_array($photos) ? $photos : [$photos] as $photo) {
            $proof = $this->storePhoto($order, $attempt, $photo, 'Attempt ' . $attempt->number . ' · Photo', 'evidence');
            $first ??= $proof;
        }

        // The attempt on the order's history (and the waypoint's), and the order at `attempt_failed`.
        $activity = (clone $order->config()->getAttemptFailedActivity())->set('details', $this->failedDetails($attempt));
        if ($activity->get('system')) {
            $activity->set('status', 'Attempt ' . $attempt->number . ' failed');
        }
        $this->transition($order, $activity, $location, $first, $stop, null);

        return $attempt;
    }

    /**
     * Raises `order.delivery_attempt_failed` for a new attempt, once its outcome (or "dispatch
     * decides") is known: webhooks, and the organisation's "order failed" notification with the
     * attempt as its reason.
     */
    public function announce(Order $order, DeliveryAttempt $attempt): void
    {
        try {
            $event           = new OrderDeliveryAttemptFailed($order->refresh());
            $event->activity = new Activity(['code' => 'attempt_failed', 'details' => $this->summary($attempt)], []);
            $event->waypoint = $attempt->waypoint_uuid ? Waypoint::where('uuid', $attempt->waypoint_uuid)->first() : null;
            $event->attempt  = $attempt;
            event($event);
        } catch (\Throwable $e) {
            Log::warning('Unable to announce a failed delivery', ['order' => $order->public_id, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Leaves the attempt to dispatch: it waits until the organisation's timer runs out, then
     * falls back to trying again later. The waypoint goes to the end of the route straight away,
     * so the driver can drive on; dispatch's answer can still change that.
     */
    public function wait(Order $order, DeliveryAttempt $attempt): DeliveryAttempt
    {
        $minutes             = max(1, (int) NavigatorSettings::get($order->company_uuid)['failedDeliveryDecideMinutes']);
        $attempt->status     = 'awaiting_dispatch';
        $attempt->decide_by  = now()->addMinutes($minutes);
        $attempt->setMetaValues(['moved' => $this->moveToEnd($order, $attempt)]);
        $this->save($order, $attempt);
        $this->postToDispatch($order, $this->waitingText($attempt, $minutes));

        try {
            ApplyDeliveryAttemptFallback::dispatch($order->uuid, $attempt->public_id)->delay($attempt->decide_by);
        } catch (\Throwable $e) {
            Log::warning('Unable to queue the delivery attempt fallback', ['order' => $order->public_id, 'error' => $e->getMessage()]);
        }

        return $attempt;
    }

    /**
     * Applies an outcome to the attempt and saves it.
     *
     * @param array  $details neighbour_name, neighbour_house, signature, safe_place, safe_place_photos, date (reschedule)
     * @param string $by      driver | dispatch | fallback
     */
    public function decide(Order $order, DeliveryAttempt $attempt, string $outcome, array $details = [], string $by = 'driver', ?User $user = null): DeliveryAttempt
    {
        $wasWaiting = $attempt->status === 'awaiting_dispatch';
        // Dispatch was already asked (and told) when the attempt was left to them.
        $dispatchAsked = $wasWaiting && ($attempt->decide_by || $attempt->instruction || $attempt->metaValue('reschedule_asked'));
        $previous      = $attempt->status === 'applied' ? $attempt->outcome : null;
        $stop          = $this->failedStop($order, $this->stopKey($attempt));
        $location      = $this->pointFrom($details) ?? ($attempt->location instanceof Point ? $attempt->location : null);

        $attempt->outcome              = $outcome;
        $attempt->status               = 'applied';
        $attempt->decided_by           = $by;
        $attempt->decided_by_user_uuid = $by === 'dispatch' ? $user?->uuid : null;
        $attempt->applied_at           = now();
        if ($previous && $previous !== $outcome) {
            $attempt->setMetaValues(['overridden' => ['from' => $previous, 'at' => now()->toISOString(), 'by' => $user?->public_id, 'by_name' => $user?->name]]);
        }

        switch ($outcome) {
            case 'neighbour':
                $attempt->neighbour_name  = $this->text($details['neighbour_name'] ?? null, 120);
                $attempt->neighbour_house = $this->text($details['neighbour_house'] ?? null, 60);
                $proof                    = !empty($details['signature']) ? $this->storeSignature($order, $attempt, (string) $details['signature'], 'Neighbour · Signature') : null;
                $proof ??= $attempt->proofs()->first();
                $attempt->setMetaValues(['proof' => $proof?->public_id]);
                $this->save($order, $attempt);
                $this->deliver($order, $attempt, $stop, $location, $proof, 'Left with neighbour ' . trim(($attempt->neighbour_name ?? '') . ' at No. ' . ($attempt->neighbour_house ?? '')));
                break;

            case 'safe_place':
                $attempt->safe_place = $this->text($details['safe_place'] ?? null, 200);
                $proof               = null;
                foreach ((array) ($details['safe_place_photos'] ?? []) as $photo) {
                    $proof = $this->storePhoto($order, $attempt, $photo, 'Safe place · Photo', 'safe_place') ?? $proof;
                }
                $proof ??= $attempt->proofs()->first();
                $attempt->setMetaValues(['proof' => $proof?->public_id]);
                $this->save($order, $attempt);
                $this->deliver($order, $attempt, $stop, $location, $proof, 'Left in a safe place' . ($attempt->safe_place ? ': ' . $attempt->safe_place : ''));
                break;

            case 'depot':
                $depot = $this->depotFor($order);
                $attempt->setMetaValues(['depot' => $depot ? ['id' => $depot->public_id, 'name' => $depot->name ?: $depot->street1] : null]);
                if ($depot) {
                    $payload = $order->payload;
                    if ($payload->return_uuid !== $depot->uuid) {
                        $payload->setReturn($depot);
                    }
                    $payload->current_waypoint_uuid = $depot->uuid;
                    $payload->saveQuietly();
                    ApiModelCache::invalidateModelCache($payload, $payload->company_uuid);
                }
                if (!$attempt->metaValue('moved')) {
                    $attempt->setMetaValues(['moved' => $this->moveToEnd($order, $attempt, false)]);
                }
                // The parcel is not going there any more: its drop-off leaves the driver's route.
                $attempt->setMetaValues(['manifest_skipped' => $this->skipForReturn($order, $attempt)]);
                $this->save($order, $attempt);
                $activity = (clone $order->config()->getReturningActivity())->set('details', 'Attempt ' . $attempt->number . ' failed · ' . $this->reasonLabel($attempt) . ' · going back to ' . ($attempt->metaValue('depot.name') ?? 'the depot'));
                $this->transition($order, $activity, $location, null, null, OrderReturning::class);
                // A return stop at the end of the driver's route; it completes once the order is `returned`.
                try {
                    ManifestBuilder::make()->addReturnStop($order, ManifestEvents::SOURCE_ORDER_FLOW);
                } catch (\Throwable $e) {
                    Log::warning('Unable to add the return stop to the manifest', ['order' => $order->public_id, 'error' => $e->getMessage()]);
                }
                break;

            case 'reschedule':
                $date = $details['date'] ?? null;
                if ($date && $by !== 'driver') {
                    // Dispatch gave the day: the order leaves today's route for it, dispatched again for that day.
                    $attempt->rescheduled_for = Carbon::parse($date)->toDateString();
                    $attempt->setMetaValues(['reschedule_asked' => null]);
                    $this->save($order, $attempt);
                    $existing            = $order->scheduled_at ? Carbon::parse($order->scheduled_at) : null;
                    $order->scheduled_at = Carbon::parse($date)->setTime($existing?->hour ?? 9, $existing?->minute ?? 0);
                    $order->started      = false;
                    $order->saveQuietly();
                    $config   = $order->config();
                    $activity = ($order->dispatched || $order->dispatched_at) ? ($config->getDispatchActivity() ?? $config->getCreatedActivity()) : $config->getCreatedActivity();
                    $activity = $activity ? (clone $activity) : new Activity(['key' => 'order_created', 'code' => 'created', 'status' => 'Order created', 'complete' => false], $order->getConfigFlow());
                    $activity->set('status', 'Rescheduled')->set('details', 'Delivery moved to ' . Carbon::parse($date)->format('D j M'));
                    $this->transition($order, $activity, $location, null, null, null, false);
                } else {
                    // The driver asks; dispatch confirms the day. Until then it waits at the end of the route, `attempt_failed`.
                    $attempt->status    = 'awaiting_dispatch';
                    $attempt->decide_by = null;
                    $attempt->setMetaValues(['reschedule_asked' => true]);
                    if (!$attempt->metaValue('moved')) {
                        $attempt->setMetaValues(['moved' => $this->moveToEnd($order, $attempt)]);
                    }
                    $this->save($order, $attempt);
                    $this->insert($order, $this->statusActivity($order, 'reschedule_requested', 'Reschedule requested', 'Attempt ' . $attempt->number . ' failed · ' . $this->reasonLabel($attempt) . ' · another day, dispatch confirms'), $location, null, null);
                    if ($order->status !== 'attempt_failed') {
                        // An override from another outcome: the order waits again.
                        $order->setStatus($order->config()->getAttemptFailedActivity()->code, true);
                    }
                }
                break;

            case 'try_later':
            default:
                if ($previous === 'depot') {
                    // Back from the depot outcome: the failed stop is the destination again.
                    $place = $stop['place'] ?? null;
                    if ($place instanceof Place) {
                        $order->payload->current_waypoint_uuid = $place->uuid;
                        $order->payload->saveQuietly();
                    }
                    // Not going back after all: the drop-off is back on the route, at its end.
                    $this->restoreFromReturn($order, $attempt);
                    // And the return stop leaves it.
                    try {
                        $builder = ManifestBuilder::make();
                        ManifestStop::where('order_uuid', $order->uuid)->where('role', ManifestStopRole::RETURN)->whereNotIn('status', ManifestStop::DONE_STATUSES)->get()
                            ->each(fn ($returnStop) => $builder->removeStop($returnStop, ManifestEvents::SOURCE_ORDER_FLOW, 'delivery_attempt_overridden'));
                    } catch (\Throwable $e) {
                        Log::warning('Unable to remove the return stop from the manifest', ['order' => $order->public_id, 'error' => $e->getMessage()]);
                    }
                }
                if (!$attempt->metaValue('moved')) {
                    $attempt->setMetaValues(['moved' => $this->moveToEnd($order, $attempt)]);
                }
                $this->save($order, $attempt);
                $this->resume($order, $attempt, $location, $stop);
                break;
        }

        // Dispatch hears what the driver chose; the driver hears what dispatch decided.
        if ($by === 'driver') {
            if ($dispatchAsked) {
                $this->postToDispatch($order, ($attempt->instruction ? 'Done: ' : 'Decided myself: ') . $this->outcomeText($attempt));
            } elseif ($outcome === 'reschedule') {
                $this->postToDispatch($order, "Can't deliver: " . $this->reasonLabel($attempt) . '. Can it go another day? Please choose the day.');
            }
        } else {
            $this->notifyDriver($order, $attempt, $by);
        }

        return $attempt;
    }

    /**
     * Dispatch answers an attempt: the one waiting for an answer, or the one the driver settled
     * (an override). Coming back, the depot and another day are applied at once, so a driver who
     * drove on is told; a neighbour or a safe place needs the driver there, so it is sent as an
     * instruction the driver carries out from the app.
     */
    public function instruct(Order $order, string $outcome, ?string $message, ?string $date, ?User $user, ?string $attemptId = null): DeliveryAttempt
    {
        $attempt = $attemptId ? static::find($order, $attemptId) : (static::awaiting($order) ?? static::latest($order));
        if (!$attempt) {
            throw new \InvalidArgumentException('This order has no failed delivery attempt to answer.');
        }
        if (!array_key_exists($outcome, static::OUTCOMES)) {
            throw new \InvalidArgumentException('Unknown outcome.');
        }

        $settled = $attempt->status !== 'awaiting_dispatch';
        if ($settled && !in_array($outcome, static::OVERRIDABLE, true)) {
            throw new \InvalidArgumentException('This attempt was already settled; it can only be changed to try again later, the depot or another day.');
        }
        if ($settled && in_array($attempt->outcome, static::DELIVERED, true)) {
            throw new \InvalidArgumentException('The parcel was already left, so this attempt cannot be changed.');
        }
        if ($attempt->status === 'returned' || $order->status === 'returned') {
            throw new \InvalidArgumentException('The parcel is already back at the depot.');
        }
        if (in_array($order->status, ['completed', 'canceled'], true)) {
            throw new \InvalidArgumentException('This order has already finished.');
        }
        if ($outcome === 'reschedule' && !$date) {
            throw new \InvalidArgumentException('Choose the day to deliver it on.');
        }

        $attempt->instruction = [
            'outcome' => $outcome,
            'message' => $this->text($message, 1000),
            'date'    => $date ? Carbon::parse($date)->toDateString() : null,
            'by'      => $user?->public_id,
            'by_name' => $user?->name,
            'at'      => now()->toISOString(),
        ];
        $attempt->decide_by            = null;
        $attempt->decided_by_user_uuid = $user?->uuid;

        $this->postAsDispatch($order, $user, $this->instructionText($attempt));

        if (in_array($outcome, static::DELIVERED, true)) {
            // Waits for the driver: the app shows it as one big button.
            $this->save($order, $attempt);
            $this->notifyDriver($order, $attempt, 'dispatch');

            return $attempt;
        }

        return $this->decide($order, $attempt, $outcome, ['date' => $date], 'dispatch', $user);
    }

    /** The organisation's fallback, when dispatch did not answer in time. */
    public function fallback(Order $order, string $attemptId): ?DeliveryAttempt
    {
        $attempt = static::find($order, $attemptId);
        if (!$attempt || $attempt->status !== 'awaiting_dispatch' || $attempt->instruction || $attempt->metaValue('reschedule_asked')) {
            return null;
        }
        // The driver delivered it (or the order ended) before the time was up.
        if (in_array($order->status, ['completed', 'canceled', 'returned'], true)) {
            return null;
        }

        return $this->decide($order, $attempt, 'try_later', [], 'fallback');
    }

    /**
     * The parcel of a depot outcome is back at the depot. The order is `returned` (the
     * organisation's own `returned` activity when it has one), and the driver's current job is
     * cleared.
     */
    public function returned(Order $order, array $input = []): ?DeliveryAttempt
    {
        $attempt = DeliveryAttempt::where('order_uuid', $order->uuid)->where('outcome', 'depot')->where('status', 'applied')->latest('created_at')->orderByDesc('id')->first();
        if (!$attempt) {
            return null;
        }

        $attempt->status      = 'returned';
        $attempt->returned_at = now();
        $this->save($order, $attempt);

        $activity = (clone $order->config()->getReturnedActivity())->set('details', 'Attempt ' . $attempt->number . ' failed · ' . $this->reasonLabel($attempt) . ' · handed in at ' . ($attempt->metaValue('depot.name') ?? 'the depot'));
        $this->transition($order, $activity, $this->pointFrom($input), null, null, OrderReturned::class);
        $order->driverAssigned?->unassignCurrentJob();

        return $attempt;
    }

    // ── Applying ─────────────────────────────────────────────────────────────

    public function save(Order $order, DeliveryAttempt $attempt): void
    {
        $attempt->save();
        if (method_exists($order, 'invalidateApiCache')) {
            $order->invalidateApiCache();
        }
    }

    /**
     * Moves the order to an activity: on its history (and the waypoint's), its status, the
     * activity's own events, and the dedicated event (once, if the activity does not raise it).
     */
    protected function transition(Order $order, Activity $activity, ?Point $location, mixed $proof, ?array $stop, ?string $eventClass, bool $fireEvents = true): void
    {
        $this->insert($order, $activity, $location, $proof, $stop);
        $order->setStatus($activity->code, true);

        $waypoint = ($stop['waypoint'] ?? null) instanceof Waypoint ? $stop['waypoint'] : null;
        if ($fireEvents) {
            $activity->fireEvents($order, $waypoint);
        }

        if ($eventClass) {
            $named = collect($activity->get('events', []))->contains(fn ($name) => is_string($name) && str_ends_with($eventClass, '\\' . Str::studly(preg_replace('/[^a-zA-Z0-9]/', ' ', $name))));
            if (!$named) {
                try {
                    $event           = new $eventClass($order);
                    $event->activity = $activity;
                    $event->waypoint = $waypoint;
                    event($event);
                } catch (\Throwable $e) {
                    Log::warning('Unable to raise ' . class_basename($eventClass), ['order' => $order->public_id, 'error' => $e->getMessage()]);
                }
            }
        }
    }

    /**
     * The parcel stays with the driver: the order (and the waypoint) go back to the step they
     * were at before the attempt, so the driver's next step is what it was.
     */
    protected function resume(Order $order, DeliveryAttempt $attempt, ?Point $location, ?array $stop): void
    {
        $config  = $order->config();
        $details = 'Attempt ' . $attempt->number . ' failed · ' . $this->reasonLabel($attempt) . ' · trying again later';
        $code    = $attempt->metaValue('resume_status') ?: 'started';
        $back    = $config->getActivityByCode($code) ?? ($code === 'started' ? $config->getStartedActivity() : null);
        $back    = $back ? (clone $back) : new Activity(['key' => $code, 'code' => $code, 'status' => Str::headline($code), 'complete' => false], $order->getConfigFlow());
        $back->set('details', $details);

        $location = $location ?? $order->getLastLocation();
        $order->insertActivity($back, $location, null);
        $order->setStatus($back->code, true);

        $waypoint = ($stop['waypoint'] ?? null) instanceof Waypoint ? $stop['waypoint'] : null;
        $wpCode   = $attempt->metaValue('resume_waypoint_status');
        if ($waypoint && $waypoint->tracking_number_uuid && $wpCode) {
            $wpBack = $config->getActivityByCode($wpCode);
            $wpBack = $wpBack ? (clone $wpBack) : new Activity(['key' => $wpCode, 'code' => $wpCode, 'status' => Str::headline($wpCode), 'complete' => false], $order->getConfigFlow());
            $waypoint->insertActivity($wpBack->set('details', $details), $location, null);
        }

        if (method_exists($order, 'invalidateApiCache')) {
            $order->invalidateApiCache();
        }
    }

    /**
     * The failed stop goes to the end of the driver's route: after the order's other waypoints
     * (on an order with several), and after the other stops of the driver's manifest. The order's
     * destination becomes its next stop still to do. Returns what moved.
     */
    protected function moveToEnd(Order $order, DeliveryAttempt $attempt, bool $manifest = true): array
    {
        $moved   = ['waypoint' => false, 'manifest_stops' => 0];
        $payload = $order->payload;
        $stop    = $this->failedStop($order, $this->stopKey($attempt));
        $several = $payload && $this->payloadUsesServiceStopActivity($payload);

        if ($several) {
            $waypoint = $stop['waypoint'] ?? null;
            if ($waypoint instanceof Waypoint) {
                $last = (int) Waypoint::where('payload_uuid', $payload->uuid)->max('order');
                if ((int) $waypoint->order < $last || $last === 0) {
                    $waypoint->order = $last + 1;
                    $waypoint->saveQuietly();
                    $moved['waypoint'] = true;
                }
                $payload->unsetRelation('waypointMarkers');
                $payload->load('waypointMarkers.place');
            }

            // Head for the next stop still to do; the failed one comes round again at the end.
            $failedPlace = ($stop['place'] ?? null) instanceof Place ? $stop['place']->uuid : null;
            $next        = $this->payloadServiceStops($payload)
                ->filter(fn (array $s) => $s['type'] !== 'pickup' && ($s['place'] ?? null) instanceof Place && $s['place']->uuid !== $failedPlace)
                ->first(fn (array $s) => !$this->serviceStopIsComplete($order, $payload, $s));
            if ($next) {
                $this->setPayloadCurrentServiceStop($payload, $next);
            }
        }

        if (!$manifest) {
            return $moved;
        }

        // The driver's manifest: the failed point goes last (never the order's pickup or return
        // stop), through the builder so the sequence stays dense, the manifest's revision moves
        // and the move is recorded.
        try {
            $stops   = $this->failedManifestStops($order, $stop)->filter(fn (ManifestStop $s) => !in_array($s->status, ManifestStop::DONE_STATUSES, true));
            $builder = ManifestBuilder::make();
            foreach ($stops as $manifestStop) {
                $builder->moveToEnd($manifestStop, ManifestEvents::SOURCE_ORDER_FLOW, ['attempt' => $attempt->public_id, 'attempt_number' => $attempt->number]);
                $moved['manifest_stops']++;
            }
        } catch (\Throwable $e) {
            Log::warning('Unable to move the failed stop to the end of the manifest', ['order' => $order->public_id, 'error' => $e->getMessage()]);
        }

        return $moved;
    }

    /**
     * The order's manifest stops for the point that failed: never its pickup or return stop,
     * matched by waypoint when both have one, else by place.
     */
    protected function failedManifestStops(Order $order, ?array $stop): Collection
    {
        $failedPlace    = ($stop['place'] ?? null) instanceof Place ? $stop['place']->uuid : null;
        $failedWaypoint = ($stop['waypoint'] ?? null) instanceof Waypoint ? $stop['waypoint']->uuid : null;

        return ManifestStop::where('order_uuid', $order->uuid)
            ->get()
            ->filter(function (ManifestStop $manifestStop) use ($failedPlace, $failedWaypoint) {
                if (in_array($manifestStop->role, [ManifestStopRole::PICKUP, ManifestStopRole::RETURN], true)) {
                    return false;
                }
                if ($failedWaypoint && $manifestStop->waypoint_uuid) {
                    return $manifestStop->waypoint_uuid === $failedWaypoint;
                }

                return !$failedPlace || !$manifestStop->place_uuid || $manifestStop->place_uuid === $failedPlace;
            })
            ->values();
    }

    /**
     * Going back to the depot: the failed point's stop is skipped (it counts as done, so the
     * route can still complete), with the reason and the attempt, and only the return stop
     * stays to do. Returns how many stops were skipped.
     */
    protected function skipForReturn(Order $order, DeliveryAttempt $attempt): int
    {
        $count = 0;
        try {
            $sync = ManifestStopSync::make();
            $stop = $this->failedStop($order, $this->stopKey($attempt));
            foreach ($this->failedManifestStops($order, $stop) as $manifestStop) {
                if (in_array($manifestStop->status, ManifestStop::DONE_STATUSES, true)) {
                    continue;
                }
                $manifestStop->meta = array_merge((array) ($manifestStop->meta ?? []), ['reason' => 'returning_to_depot', 'attempt' => $attempt->public_id, 'attempt_number' => $attempt->number]);
                $manifestStop->save();
                $sync->mark($manifestStop, 'skipped', ManifestEvents::SOURCE_ORDER_FLOW);
                $manifestStop->manifest?->bumpRevision();
                $count++;
            }
        } catch (\Throwable $e) {
            Log::warning('Unable to skip the failed stop on the manifest', ['order' => $order->public_id, 'error' => $e->getMessage()]);
        }

        return $count;
    }

    /**
     * Dispatch took the depot back: the stops this attempt skipped are to do again, at the end
     * of the route. Returns how many came back.
     */
    protected function restoreFromReturn(Order $order, DeliveryAttempt $attempt): int
    {
        $count = 0;
        try {
            $builder = ManifestBuilder::make();
            $stops   = ManifestStop::where('order_uuid', $order->uuid)->where('status', 'skipped')->get()
                ->filter(fn (ManifestStop $s) => data_get($s->meta, 'reason') === 'returning_to_depot' && data_get($s->meta, 'attempt') === $attempt->public_id);
            foreach ($stops as $manifestStop) {
                $builder->moveToEnd($manifestStop, ManifestEvents::SOURCE_ORDER_FLOW, ['reason' => 'delivery_attempt_overridden', 'attempt' => $attempt->public_id, 'attempt_number' => $attempt->number]);
                $count++;
            }
        } catch (\Throwable $e) {
            Log::warning('Unable to put the failed stop back on the manifest', ['order' => $order->public_id, 'error' => $e->getMessage()]);
        }

        return $count;
    }

    /**
     * The parcel was left: the stop (or the order, when it has one drop-off) takes the config's
     * completing activity with the signature or photo as its proof. This is the sanctioned way
     * out of a failed attempt, so it does not wait on the steps in between.
     */
    protected function deliver(Order $order, DeliveryAttempt $attempt, ?array $stop, ?Point $location, ?Proof $proof, string $details): void
    {
        $config   = $order->config();
        $activity = clone $config->getCompletedActivity();
        $activity->set('details', $details);
        $location = $location ?? $order->getLastLocation();

        if ($this->payloadUsesServiceStopActivity($order->payload) && $stop) {
            $place = $stop['place'] ?? null;
            if ($place instanceof Place) {
                $this->setPayloadCurrentServiceStop($order->payload, $stop);
            }
            $this->updateCurrentServiceStopActivity($order, $activity, $location, $proof);
            $next = $this->advanceCurrentServiceStopDestination($order, $order->payload);
            if (!$next) {
                $order->driverAssigned?->unassignCurrentJob();
                $order->complete($proof);
            } elseif ($order->status === 'attempt_failed') {
                // Other stops remain: the order goes on from where it was.
                $this->resume($order, $attempt, $location, null);
            }
            ManifestStopSync::make()->syncOrder($order->refresh(), ManifestEvents::SOURCE_ORDER_FLOW);

            return;
        }

        $order->updateActivity($activity, $proof);
        foreach ($order->payload?->entities ?? [] as $entity) {
            $entity->insertActivity($activity, $location, $proof);
        }
        $order->driverAssigned?->unassignCurrentJob();
        $order->complete($proof);

        // The manifest's stops for the points the order has now finished are done too.
        ManifestStopSync::make()->syncOrder($order->refresh(), ManifestEvents::SOURCE_ORDER_FLOW);
    }

    /** Where a parcel goes back to: the order's return place, else where it was picked up. */
    protected function depotFor(Order $order): ?Place
    {
        $payload = $order->payload;
        if (!$payload) {
            return null;
        }
        $payload->loadMissing(['return', 'pickup']);

        return $payload->return ?? $payload->pickup;
    }

    /** The key {@see failedStop()} finds the attempt's stop by: its place's public id. */
    protected function stopKey(DeliveryAttempt $attempt): ?string
    {
        return $attempt->place_uuid ? Place::withTrashed()->where('uuid', $attempt->place_uuid)->value('public_id') : null;
    }

    /** The stop that failed: the one named, else the order's current stop, else its drop-off. */
    protected function failedStop(Order $order, ?string $key): ?array
    {
        $payload = $order->payload;
        if (!$payload) {
            return null;
        }

        if ($key && ($stop = $this->resolveServiceStopFromKey($payload, $key))) {
            return $stop;
        }
        if ($this->payloadUsesServiceStopActivity($payload)) {
            return $this->payloadCurrentServiceStop($payload);
        }

        return $payload->dropoff ? ['type' => 'dropoff', 'place' => $payload->dropoff, 'waypoint' => null, 'tracking_number_uuid' => $payload->dropoff_tracking_number_uuid, 'sequence' => 2] : null;
    }

    /** "Attempt 1 failed · Customer not there · …". */
    protected function failedDetails(DeliveryAttempt $attempt): string
    {
        return 'Attempt ' . $attempt->number . ' failed · ' . $this->reasonLabel($attempt) . ($attempt->note ? ' · ' . $attempt->note : '');
    }

    protected function reasonLabel(DeliveryAttempt $attempt): string
    {
        return static::REASONS[$attempt->reason] ?? Str::headline((string) $attempt->reason);
    }

    /** A tracking status only: on the order's history, without moving its status. */
    protected function statusActivity(Order $order, string $code, string $status, string $details): Activity
    {
        return new Activity(['key' => $code, 'code' => $code, 'status' => $status, 'details' => $details, 'complete' => false], $order->getConfigFlow());
    }

    /** A tracking status on the order, and on the stop when it has one of its own. */
    protected function insert(Order $order, Activity $activity, ?Point $location, mixed $proof, ?array $stop): void
    {
        $location = $location ?? $order->getLastLocation();
        $proof    = $this->resolveProof($proof);
        $order->insertActivity($activity, $location, $proof);

        $waypoint = $stop['waypoint'] ?? null;
        if ($waypoint instanceof Waypoint && $waypoint->tracking_number_uuid) {
            $waypoint->insertActivity($activity, $location, $proof);
        }

        if (method_exists($order, 'invalidateApiCache')) {
            $order->invalidateApiCache();
        }
    }

    // ── Telling people ───────────────────────────────────────────────────────

    /** The driver hears dispatch's answer (or the fallback) as an order change: a banner and a push. */
    protected function notifyDriver(Order $order, DeliveryAttempt $attempt, string $by): void
    {
        $order->loadMissing(['driverAssigned', 'trackingNumber']);
        $driver = $order->driverAssigned;
        if (!$driver) {
            return;
        }

        $outcome = data_get($attempt->instruction, 'outcome') ?? $attempt->outcome;
        $message = data_get($attempt->instruction, 'message');
        $summary = $by === 'fallback'
            ? 'No answer from dispatch: waypoint moved to the end of your route.'
            : ($attempt->metaValue('overridden') ? 'Dispatch changed it: ' : 'Dispatch: ') . Str::lcfirst($this->instructionLine($outcome, $attempt)) . ($message ? ' "' . $message . '"' : '');

        try {
            $driver->notify(new OrderChanged($order, ['delivery_attempt'], $summary));
        } catch (\Throwable $e) {
            Log::warning('Unable to tell the driver about a delivery instruction', ['order' => $order->public_id, 'error' => $e->getMessage()]);
        }
    }

    /** A line in the order's chat with dispatch, written as the driver. */
    protected function postToDispatch(Order $order, string $text): void
    {
        $order->loadMissing(['driverAssigned', 'trackingNumber']);
        $driverUser = data_get($order, 'driverAssigned.user_uuid');
        if (!$driverUser) {
            return;
        }

        try {
            $channel = OrderChat::openDispatch($order, $driverUser);
            $this->postMessage($channel, $driverUser, 'driver', $text);
        } catch (\Throwable $e) {
            Log::warning('Unable to post the failed attempt to the order chat', ['order' => $order->public_id, 'error' => $e->getMessage()]);
        }
    }

    /** Dispatch's answer in the order's chat, written as the person who gave it. */
    protected function postAsDispatch(Order $order, ?User $user, string $text): void
    {
        $order->loadMissing(['driverAssigned', 'trackingNumber']);
        $driverUser = data_get($order, 'driverAssigned.user_uuid');
        if (!$driverUser || !$user) {
            return;
        }

        try {
            $channel = OrderChat::openDispatch($order, $driverUser);
            $this->postMessage($channel, $user->uuid, 'store', $text);
        } catch (\Throwable $e) {
            Log::warning('Unable to post the delivery instruction to the order chat', ['order' => $order->public_id, 'error' => $e->getMessage()]);
        }
    }

    protected function postMessage($channel, string $userUuid, string $role, string $text): void
    {
        $previous = session('user');
        session(['user' => $userUuid]);
        try {
            $sender  = ChatParticipant::firstOrCreate(
                ['chat_channel_uuid' => $channel->uuid, 'user_uuid' => $userUuid],
                ['company_uuid' => $channel->company_uuid, 'meta' => ['role' => $role]]
            );
            $message = ChatMessage::create([
                'company_uuid'      => $channel->company_uuid,
                'chat_channel_uuid' => $channel->uuid,
                'sender_uuid'       => $sender->uuid,
                'content'           => $text,
            ]);
            $message->notifyParticipants();
        } finally {
            session(['user' => $previous]);
        }
    }

    public function summary(DeliveryAttempt $attempt): string
    {
        $calls  = count((array) ($attempt->calls ?? []));
        $photos = $attempt->proofs()->count();
        $parts  = ['Attempt ' . $attempt->number . ' failed', $this->reasonLabel($attempt)];
        if ($calls) {
            $parts[] = $calls . ' call' . ($calls === 1 ? '' : 's');
        }
        if ($photos) {
            $parts[] = $photos . ' photo' . ($photos === 1 ? '' : 's');
        }
        if ($attempt->outcome) {
            $parts[] = $this->outcomeText($attempt);
        } elseif ($attempt->status === 'awaiting_dispatch') {
            $parts[] = 'waiting for dispatch';
        }

        return implode(' · ', array_filter($parts));
    }

    protected function waitingText(DeliveryAttempt $attempt, int $minutes): string
    {
        $calls  = count((array) ($attempt->calls ?? []));
        $photos = $attempt->proofs()->count();

        return "Can't deliver: " . $this->reasonLabel($attempt)
            . ($calls ? ' · ' . $calls . ' call' . ($calls === 1 ? '' : 's') : '')
            . ($photos ? ' · ' . $photos . ' photo' . ($photos === 1 ? '' : 's') : '')
            . ($attempt->note ? '. ' . $attempt->note : '')
            . "\nWhat should I do with it? If there's no answer in {$minutes} min it moves to the end of my route.";
    }

    protected function outcomeText(DeliveryAttempt $attempt): string
    {
        return match ($attempt->outcome) {
            'neighbour'  => 'Left with neighbour ' . trim(($attempt->neighbour_name ?? '') . ' at No. ' . ($attempt->neighbour_house ?? '')),
            'safe_place' => 'Left in a safe place' . ($attempt->safe_place ? ': ' . $attempt->safe_place : ''),
            'depot'      => 'Back to ' . ($attempt->metaValue('depot.name') ?? 'the depot'),
            'reschedule' => $attempt->rescheduled_for ? 'Rescheduled to ' . $attempt->rescheduled_for->toDateString() : 'Another day, waiting for dispatch',
            'try_later'  => 'Will try again later today',
            default      => '',
        };
    }

    protected function instructionLine(?string $outcome, DeliveryAttempt $attempt): string
    {
        $date = data_get($attempt->instruction, 'date');

        return match ($outcome) {
            'neighbour'  => 'Leave it with a neighbour',
            'safe_place' => 'Leave it in a safe place',
            'depot'      => 'Back to depot',
            'reschedule' => 'Another day' . ($date ? ', ' . Carbon::parse($date)->format('D j M') : ''),
            default      => 'Try again later today',
        };
    }

    protected function instructionText(DeliveryAttempt $attempt): string
    {
        $line    = $this->instructionLine(data_get($attempt->instruction, 'outcome'), $attempt);
        $message = data_get($attempt->instruction, 'message');

        return $line . ($message ? '. ' . $message : '');
    }

    // ── Evidence ─────────────────────────────────────────────────────────────

    /** A photo, as a proof of the attempt. `$role`: evidence | safe_place. */
    protected function storePhoto(Order $order, DeliveryAttempt $attempt, mixed $photo, string $remarks, string $role): ?Proof
    {
        $isFile = $photo instanceof UploadedFile;
        if (!$isFile) {
            if (!is_string($photo) || $photo === '') {
                return null;
            }
            $photo = preg_replace('/^data:[^,]*,/', '', $photo);
            if (base64_decode($photo, true) === false) {
                return null;
            }
        }

        $proof = $this->newProof($order, $attempt, $remarks, null, $role);

        $contents  = $isFile ? file_get_contents($photo->getRealPath()) : base64_decode($photo);
        $extension = $isFile ? ($photo->getClientOriginalExtension() ?: 'jpg') : $this->imageExtension($contents);
        $path      = 'uploads/' . $order->company_uuid . '/photos/' . $proof->public_id . '.' . $extension;

        return $this->attachFile($order, $proof, $path, $contents, $extension, $extension === 'png' ? 'image/png' : 'image/jpeg', 'photo');
    }

    protected function storeSignature(Order $order, DeliveryAttempt $attempt, string $signature, string $remarks): ?Proof
    {
        $bare = preg_replace('/^data:[^,]*,/', '', $signature);
        if (base64_decode($bare, true) === false) {
            return null;
        }

        $proof = $this->newProof($order, $attempt, $remarks, $bare, 'signature');
        $path  = 'uploads/' . $order->company_uuid . '/signatures/' . $proof->public_id . '.png';

        return $this->attachFile($order, $proof, $path, base64_decode($bare), 'png', 'image/png', 'signature');
    }

    protected function newProof(Order $order, DeliveryAttempt $attempt, string $remarks, ?string $raw, string $role): Proof
    {
        return Proof::create([
            'company_uuid' => $order->company_uuid,
            'order_uuid'   => $order->uuid,
            'subject_uuid' => $attempt->uuid,
            'subject_type' => Utils::getModelClassName($attempt),
            'remarks'      => $remarks,
            'raw_data'     => $raw,
            'data'         => ['attempt_role' => $role, 'attempt' => $attempt->public_id],
        ]);
    }

    protected function attachFile(Order $order, Proof $proof, string $path, string $contents, string $extension, string $contentType, string $type): Proof
    {
        $disk = config('filesystems.default');
        Storage::disk($disk)->put($path, $contents);

        $file = File::create([
            'company_uuid'      => $order->company_uuid,
            'uploader_uuid'     => session('user'),
            'name'              => basename($path),
            'original_filename' => basename($path),
            'extension'         => $extension,
            'content_type'      => $contentType,
            'path'              => $path,
            'bucket'            => config('filesystems.disks.' . $disk . '.bucket', config('filesystems.disks.s3.bucket')),
            'type'              => $type,
            'size'              => strlen($contents),
        ])->setKey($proof);

        $proof->update(['file_uuid' => $file->uuid]);
        $proof->setRelation('file', $file);

        return $proof->refresh();
    }

    protected function imageExtension(string $contents): string
    {
        return str_starts_with($contents, "\x89PNG") ? 'png' : 'jpg';
    }

    // ── Input ────────────────────────────────────────────────────────────────

    protected function pointFrom(array $input): ?Point
    {
        $lat = data_get($input, 'latitude', data_get($input, 'location.latitude'));
        $lng = data_get($input, 'longitude', data_get($input, 'location.longitude'));
        if (!is_numeric($lat) || !is_numeric($lng)) {
            return null;
        }

        return new Point((float) $lat, (float) $lng);
    }

    protected function distance(Point $from, Place $place): ?int
    {
        $to = $place->location;
        if (!$to instanceof Point) {
            return null;
        }

        $earth = 6371000;
        $dLat  = deg2rad($to->getLat() - $from->getLat());
        $dLng  = deg2rad($to->getLng() - $from->getLng());
        $a     = sin($dLat / 2) ** 2 + cos(deg2rad($from->getLat())) * cos(deg2rad($to->getLat())) * sin($dLng / 2) ** 2;

        return (int) round($earth * 2 * atan2(sqrt($a), sqrt(1 - $a)));
    }

    protected function calls(mixed $calls): array
    {
        if (!is_array($calls)) {
            return [];
        }

        return array_values(array_filter(array_map(function ($call) {
            $at = $this->time(is_array($call) ? ($call['at'] ?? null) : $call);
            if (!$at) {
                return null;
            }
            $duration = is_array($call) && is_numeric($call['duration_s'] ?? null) ? (int) $call['duration_s'] : null;

            return ['at' => $at->toISOString(), 'duration_s' => $duration];
        }, array_slice($calls, 0, 10))));
    }

    protected function time(mixed $value): ?Carbon
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        try {
            return Carbon::parse($value);
        } catch (\Throwable $e) {
            return null;
        }
    }

    protected function text(mixed $value, int $max): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $value = trim($value);

        return $value === '' ? null : Str::limit($value, $max, '');
    }
}
