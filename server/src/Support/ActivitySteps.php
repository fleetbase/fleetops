<?php

namespace Fleetbase\FleetOps\Support;

use Fleetbase\FleetOps\Flow\Activity;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\OrderConfig;
use Fleetbase\FleetOps\Models\Place;
use Fleetbase\FleetOps\Models\TrackingStatus;
use Fleetbase\FleetOps\Models\Waypoint;
use Fleetbase\FleetOps\Notifications\OrderCanceled;
use Fleetbase\FleetOps\Notifications\OrderChanged;
use Fleetbase\FleetOps\Notifications\OrderCompleted;
use Fleetbase\FleetOps\Notifications\OrderDispatched;
use Fleetbase\FleetOps\Notifications\OrderFailed;
use Fleetbase\Models\Comment;
use Fleetbase\Models\Setting;
use Fleetbase\Support\ApiModelCache;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * What an operator may say happened to an order, before they say it: the line of steps with where
 * the order (or one of its stops) stands on it, what each next step would do and who is told of
 * it, and, for a finished order, the steps it can be put back to.
 */
class ActivitySteps
{
    use ResolvesOrderServiceStops;

    /** The notification an order's step sends, as the organisation set them up. */
    protected const NOTIFICATIONS = ['dispatched' => OrderDispatched::class, 'canceled' => OrderCanceled::class];

    /** Who a notification can be set to reach, besides users. */
    protected const PEOPLE = ['customer' => 'the customer', 'driver' => 'the driver', 'driverAssigned' => 'the driver', 'facilitator' => 'the facilitator'];

    protected ?array $notificationSettings = null;

    public function __construct(protected Order $order)
    {
    }

    public static function for(Order $order): static
    {
        return new static($order);
    }

    /** The stop a key names, if steps are taken stop by stop now. */
    public function stop(?string $key): ?array
    {
        $payload = $this->order->payload;
        if (!$this->payloadUsesServiceStopActivity($payload) || !$this->isUnderWay()) {
            return null;
        }

        return $key ? $this->resolveServiceStopFromKey($payload, $key) : $this->payloadCurrentServiceStop($payload);
    }

    public function isUnderWay(): bool
    {
        return $this->order->started || $this->order->started_at || !in_array($this->order->status, ['created', 'dispatched'], true);
    }

    public function isFinished(): bool
    {
        return OrderEditPolicy::for($this->order)->isTerminal();
    }

    /**
     * The order's steps from created to finished, as its flow has them, and where it stands. An
     * order's first possible way is taken: what may go wrong (canceled, failed) is not on the line.
     *
     * @return array<int, array{code: string, label: string, state: string}>
     */
    public function line(OrderConfig $config, ?array $stop = null): array
    {
        $byCode = $config->activities()->keyBy(fn (Activity $activity) => $activity->get('code'));
        $step   = $byCode->get('created') ?? $config->getInitialActivity();
        $steps  = collect();
        while ($step && !$steps->has($step->get('code')) && $steps->count() < 30) {
            $steps->put($step->get('code'), $step);
            $step = collect((array) $step->get('activities'))
                ->map(fn ($code) => $byCode->get($code) ?? $config->activities()->first(fn (Activity $activity) => $activity->get('key') === $code))
                ->filter()
                ->first(fn (Activity $activity) => !in_array($activity->get('code'), ['canceled', 'failed'], true));
        }

        $current = $this->order->status;
        if ($stop) {
            $code    = $this->serviceStopSummary($this->order->payload, $stop)['status_code'];
            $current = $steps->has($code) && $code !== 'created' ? $code : $current;
        }
        $at = $steps->keys()->search($current);
        if ($at === false) {
            $at = $this->isFinished() ? $steps->count() - 1 : ($this->order->started ? $steps->keys()->search('started') : 0);
        }
        $isOver = $steps->isNotEmpty() && $steps->values()->get((int) $at)?->complete();

        return $steps->values()->map(fn (Activity $activity, int $index) => [
            'code'  => $activity->get('code'),
            'label' => $this->label($activity->get('code'), $activity->get('status')),
            'state' => $index < $at || ($index === $at && $isOver) ? 'done' : ($index === $at ? 'now' : 'ahead'),
        ])->all();
    }

    /**
     * What a step does besides being written down, most important first.
     *
     * @return array<int, array{icon: string, text: string}>
     */
    public function effects(Activity $activity, ?array $stop = null): array
    {
        $lines    = [];
        $payload  = $this->order->payload;
        $driver   = $this->order->driverAssigned?->name;
        $next     = null;
        $finishes = $activity->complete();
        if ($stop && $finishes) {
            $next     = $this->openStopAfter($stop);
            $finishes = !$next;
        }

        foreach ($this->told($activity, $finishes) as $who) {
            $lines[] = ['icon' => 'bell', 'text' => ucfirst($who) . ' is told.'];
        }

        if ($stop && $activity->complete()) {
            $waypoint = $stop['waypoint'] ?? null;
            $items    = $waypoint instanceof Waypoint ? $payload->entities->where('destination_uuid', $waypoint->place_uuid)->count() : 0;
            if ($items) {
                $lines[] = ['icon' => 'box', 'text' => $items . ($items === 1 ? ' item becomes ' : ' items become ') . Str::lower((string) $activity->get('status')) . '.'];
            }
            if ($next) {
                $lines[] = ['icon' => 'route', 'text' => ($driver ?? 'The driver') . ' is sent on to ' . $this->placeName($next) . '.'];
            }
        }

        if ($finishes) {
            $lines[] = ['icon' => 'flag-checkered', 'text' => 'The order is finished' . ($driver ? ", and {$driver} is free for the next one." : '.')];
        } elseif ($activity->is('dispatched')) {
            $lines[] = ['icon' => 'paper-plane', 'text' => $driver ? "{$driver} gets the order in the app." : 'The order goes out to drivers.'];
        } elseif ($activity->is('canceled')) {
            $lines[] = ['icon' => 'ban', 'text' => 'The order stops here' . ($driver ? ", and it leaves {$driver}’s list." : '.')];
        } elseif (!$next) {
            $lines[] = ['icon' => 'clock', 'text' => 'Arrival times are worked out again.'];
        }

        return $lines;
    }

    /** The same for a failed attempt: the organisation's "order failed" notification, and the wait. */
    public function attemptEffects(): array
    {
        $lines = array_map(fn ($who) => ['icon' => 'bell', 'text' => ucfirst($who) . ' is told, with the reason.'], $this->notified(OrderFailed::class));
        $name  = $this->order->driverAssigned?->name;

        return [
            ['icon' => 'triangle-exclamation', 'text' => 'The order shows a failed attempt, waiting for what you decide.'],
            ['icon' => 'box', 'text' => ($name ?? 'The driver') . ' keeps the parcel until then.'],
            ...$lines,
        ];
    }

    /** When the last thing happened here: what is written down later cannot have happened before it. */
    public function notBefore(?array $stop = null): ?Carbon
    {
        $numbers = array_filter([
            $this->order->tracking_number_uuid,
            $stop ? $this->serviceStopTrackingNumberUuid($this->order->payload, $stop) : null,
        ]);
        $last = $numbers ? TrackingStatus::whereIn('tracking_number_uuid', $numbers)->max('created_at') : null;

        return $last ? Carbon::parse($last) : null;
    }

    /**
     * The time an operator gives for a step, or null for now. Not in the future, nor before the
     * last thing that happened there.
     *
     * @throws \InvalidArgumentException
     */
    public function timeFrom(mixed $value, ?array $stop = null): ?Carbon
    {
        if (!$value) {
            return null;
        }
        try {
            $at = Carbon::parse($value)->setTimezone(config('app.timezone') ?: 'UTC');
        } catch (\Throwable) {
            throw new \InvalidArgumentException('That is not a time.');
        }
        if ($at->isFuture()) {
            throw new \InvalidArgumentException('It cannot have happened yet.');
        }
        $last = $this->notBefore($stop);
        if ($last && $at->lessThan($last->startOfMinute())) {
            throw new \InvalidArgumentException('It must be after the last update.');
        }

        return $at;
    }

    /** The stop to go to once this one is done: the one after it, else one left open before it. */
    public function openStopAfter(array $done): ?array
    {
        $open = $this->payloadServiceStops($this->order->payload)
            ->filter(fn (array $stop) => $stop['sequence'] !== $done['sequence'] && !$this->serviceStopIsComplete($this->order, $this->order->payload, $stop));

        return $open->first(fn (array $stop) => $stop['sequence'] > $done['sequence']) ?? $open->first();
    }

    /**
     * What a finished order can be put back to: the steps of its line before the last, latest
     * first, or canceled when it should not have been delivered.
     *
     * @return array<int, array{code: string, label: string}>
     */
    public function corrections(OrderConfig $config): array
    {
        if (!$this->isFinished() || $this->order->status === 'canceled') {
            return [];
        }
        $steps = collect($this->line($config))->pluck('label', 'code')->except(['created', 'dispatched', $this->order->status]);
        $open  = $steps->filter(fn ($label, $code) => !$config->isTerminalActivityCode($code) && !$config->getActivityByCode($code)?->complete());

        return $open->map(fn ($label, $code) => compact('code', 'label'))->reverse()->values()->push(['code' => 'canceled', 'label' => 'Canceled'])->all();
    }

    /**
     * Puts a finished order back to an earlier step, or cancels it. It adds to the history and
     * takes nothing away; the reason is kept as a comment only the team reads.
     */
    public function correct(OrderConfig $config, string $code, string $reason): Order
    {
        $order    = $this->order;
        $name     = session('user') ? \Fleetbase\Models\User::where('uuid', session('user'))->value('name') : null;
        $activity = $code === 'canceled' ? $config->getCanceledActivity() : $config->getActivityByCode($code);
        $written  = (clone $activity)->set('details', 'Corrected' . ($name ? " by {$name}" : '') . ', it was ' . Str::lower($this->label($order->status)) . '.');

        // Quietly, and not through `updateActivity`: the step's events and messages went out when
        // the order got there the first time.
        $order->insertActivity($written, $order->getLastLocation());
        $order->status = $code;
        $order->saveQuietly();
        ApiModelCache::invalidateModelCache($order, $order->company_uuid);

        if ($code !== 'canceled') {
            // The last stop is open again, and the driver is on the way to it.
            $payload = $order->payload;
            $last    = $this->payloadUsesServiceStopActivity($payload) ? $this->payloadServiceStops($payload)->last() : null;
            if ($last) {
                $this->setPayloadCurrentServiceStop($payload, $last);
                $this->updateCurrentServiceStopActivity($order, (clone $written)->set('events', []), $order->getLastLocation());
            }
        }

        static::note($order, $reason);
        try {
            $order->driverAssigned?->notify(new OrderChanged($order, ['status'], $code === 'canceled' ? 'The order was canceled.' : 'The order is open again.'));
        } catch (\Throwable $exception) {
            Log::warning('Unable to tell the driver of a corrected order', ['order' => $order->public_id, 'error' => $exception->getMessage()]);
        }

        return $order->refresh();
    }

    /** What the team wrote with a step, as one of the order's comments. */
    public static function note(Order $order, ?string $note): ?Comment
    {
        $note = trim((string) $note);

        return $note === '' ? null : Comment::publish([
            'subject_uuid' => $order->uuid,
            'subject_type' => Order::class,
            'content'      => $note,
            'visibility'   => Comment::VISIBILITY_INTERNAL,
        ]);
    }

    /** Who hears of a step: through its own actions, or the organisation's notification settings. */
    protected function told(Activity $activity, bool $finishes): array
    {
        $byAction = collect((array) $activity->get('actions'))
            ->map(fn ($action) => match (is_array($action) ? ($action['action'] ?? null) : null) {
                'notify_customer' => 'customer',
                'notify_driver'   => 'driver',
                default           => null,
            })
            ->filter()
            ->map(fn ($who) => $this->person($who));

        $notification = $finishes ? OrderCompleted::class : (static::NOTIFICATIONS[$activity->get('code')] ?? null);

        return $byAction->merge($notification ? $this->notified($notification) : [])->filter()->unique()->values()->all();
    }

    /** Who the organisation has a notification sent to, by name where the order knows it. */
    protected function notified(string $notification): array
    {
        $this->notificationSettings ??= (array) Setting::lookupForCompany($this->order->company_uuid, 'notification_settings', []);
        $key = Str::camel(str_replace('\\', '', $notification)) . '__' . Str::camel($notification::$name);

        return collect((array) data_get($this->notificationSettings, "{$key}.notifiables", []))
            ->map(function ($notifiable) {
                $definition = (string) data_get($notifiable, 'definition');

                return Str::startsWith($definition, 'dynamic:') ? $this->person(Str::after($definition, 'dynamic:')) : (string) (data_get($notifiable, 'label') ?? '');
            })
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    protected function person(string $who): ?string
    {
        $record = $who === 'driver' ? $this->order->driverAssigned : ($who === 'customer' ? $this->order->resolveDynamicNotifiable('customer') : data_get($this->order, $who));

        return $record ? ($record->name ?: (static::PEOPLE[$who] ?? null)) : null;
    }

    protected function placeName(array $stop): string
    {
        $place = $stop['place'] ?? null;

        return $place instanceof Place ? (string) ($place->name ?: $place->street1 ?: 'the next stop') : 'the next stop';
    }

    /** "Order Started" is "Started" on the line, where every step is the order's. */
    protected function label(?string $code, ?string $status = null): string
    {
        $label = $status && !Str::contains($status, '{') ? preg_replace('/^order\s+/i', '', $status) : Str::headline((string) $code);

        return ucfirst((string) $label);
    }
}
