<?php

require_once __DIR__ . '/covOrdersHarness.php';

use Fleetbase\FleetOps\Events\OrderDeliveryAttemptFailed;
use Fleetbase\FleetOps\Events\OrderReturned;
use Fleetbase\FleetOps\Events\OrderReturning;
use Fleetbase\FleetOps\Flow\Activity;
use Fleetbase\FleetOps\Jobs\ApplyDeliveryAttemptFallback;
use Fleetbase\FleetOps\Models\DeliveryAttempt;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Entity;
use Fleetbase\FleetOps\Models\ManifestStop;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\OrderConfig;
use Fleetbase\FleetOps\Models\Payload;
use Fleetbase\FleetOps\Models\Place;
use Fleetbase\FleetOps\Models\Proof;
use Fleetbase\FleetOps\Models\Waypoint;
use Fleetbase\FleetOps\Notifications\OrderChanged;
use Fleetbase\FleetOps\Support\DeliveryAttempts;
use Fleetbase\FleetOps\Support\Manifests\ManifestBuilder;
use Fleetbase\FleetOps\Support\Manifests\ManifestStopSync;
use Fleetbase\FleetOps\Support\NavigatorSettings;
use Fleetbase\LaravelMysqlSpatial\Types\Point;
use Fleetbase\Models\ChatMessage;
use Fleetbase\Models\Setting;
use Fleetbase\Models\User;
use Fleetbase\TestSupport\DispatchRecorder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;

/** An order whose flow steps are recorded instead of written to tracking statuses. */
if (!class_exists('covOrders_DAOrder', false)) {
    class covOrders_DAOrder extends Order
    {
        public ?OrderConfig $fakeConfig = null;
        public array $log               = [];

        public function config(): ?OrderConfig
        {
            return $this->fakeConfig;
        }

        public function getConfigFlow(): array
        {
            return (array) ($this->fakeConfig?->flow ?? []);
        }

        public function insertActivity(Activity $activity, $location = [], $proof = null): string
        {
            $this->log[] = ['insert', $activity->code, $activity->get('status'), $activity->get('details'), $proof instanceof Proof ? $proof->public_id : null];

            return 'activity-' . count($this->log);
        }

        public function setStatus(?string $status, $andSave = true)
        {
            $this->attributes['status'] = $status;
            $this->log[]                = ['status', $status];

            return $this;
        }

        public function getLastLocation()
        {
            return new Point(1.5, 103.5);
        }

        public function updateActivity(?Activity $activity = null, $proof = null): Order
        {
            $this->log[] = ['update', $activity?->code, $activity?->get('details')];

            return $this;
        }

        public function complete(?Proof $proof = null): Order
        {
            $this->attributes['status'] = 'completed';
            $this->log[]                = ['complete', $proof?->public_id];

            return $this;
        }

        public function refresh()
        {
            return $this;
        }

        public function invalidateApiCache(): void
        {
            $this->log[] = ['cache'];
        }

        public function entries(string $kind): array
        {
            return array_values(array_filter($this->log, fn ($entry) => $entry[0] === $kind));
        }
    }
}

/** A waypoint whose status is set by the test, and whose activities are recorded. */
if (!class_exists('covOrders_DAWaypoint', false)) {
    class covOrders_DAWaypoint extends Waypoint
    {
        public ?string $fakeStatus = null;
        public array $log          = [];

        public function getStatusCodeAttribute()
        {
            return $this->fakeStatus;
        }

        public function insertActivity(Activity $activity, $location = [], $proof = null): string
        {
            $this->log[] = [$activity->code, $activity->get('details')];

            return 'wp-activity';
        }
    }
}

/** The service-stop seams of the trait, scripted by the test. */
if (!class_exists('covOrders_DAProbe', false)) {
    class covOrders_DAProbe extends DeliveryAttempts
    {
        public bool $several        = false;
        public array $stops         = [];
        public ?array $current      = null;
        public array $serviceStops  = [];
        public array $completeStops = [];
        public ?array $next         = null;
        public array $log           = [];

        protected function payloadUsesServiceStopActivity(?Payload $payload): bool
        {
            return $this->several;
        }

        protected function resolveServiceStopFromKey(?Payload $payload, ?string $key = null): ?array
        {
            return $this->stops[$key] ?? null;
        }

        protected function payloadCurrentServiceStop(?Payload $payload): ?array
        {
            return $this->current;
        }

        protected function payloadServiceStops(?Payload $payload): Collection
        {
            return collect($this->serviceStops);
        }

        protected function serviceStopIsComplete(Order $order, Payload $payload, array $stop): bool
        {
            return in_array($stop['place']->uuid, $this->completeStops, true);
        }

        protected function setPayloadCurrentServiceStop(Payload $payload, array $stop): ?Place
        {
            $this->log[] = ['current', $stop['place']?->uuid];

            return $stop['place'];
        }

        protected function updateCurrentServiceStopActivity(Order $order, Activity $activity, $location = null, $proof = null, bool $skipEndpointOrderActivity = false, bool $updateEndpointOrderStatus = true): ?array
        {
            $this->log[] = ['stop-activity', $activity->code, $proof?->public_id];

            return null;
        }

        protected function advanceCurrentServiceStopDestination(Order $order, Payload $payload): ?array
        {
            $this->log[] = ['advance'];

            return $this->next;
        }
    }
}

/** The manifest builder and stop sync, recorded; either can be made to fail. */
if (!class_exists('covOrders_DABuilder', false)) {
    class covOrders_DABuilder extends ManifestBuilder
    {
        public array $log  = [];
        public bool $fails = false;

        public function moveToEnd(ManifestStop $stop, string $source = 'order_flow', array $meta = []): ManifestStop
        {
            if ($this->fails) {
                throw new RuntimeException('builder down');
            }
            $this->log[] = ['moveToEnd', $stop->uuid, $meta];

            return $stop;
        }

        public function removeStop(ManifestStop $stop, string $source, string $reason, bool $settle = true): void
        {
            $this->log[] = ['removeStop', $stop->uuid, $reason];
        }

        public function addReturnStop(Order $order, string $source = 'order_flow'): ?ManifestStop
        {
            if ($this->fails) {
                throw new RuntimeException('builder down');
            }
            $this->log[] = ['addReturnStop', $order->uuid];

            return null;
        }
    }
}

if (!class_exists('covOrders_DASync', false)) {
    class covOrders_DASync extends ManifestStopSync
    {
        public array $log  = [];
        public bool $fails = false;

        public function mark(ManifestStop $stop, string $status, string $source): void
        {
            if ($this->fails) {
                throw new RuntimeException('sync down');
            }
            $this->log[] = ['mark', $stop->uuid, $status];
        }

        public function syncOrder(Order $order, string $source = 'order_flow'): int
        {
            $this->log[] = ['syncOrder', $order->uuid];

            return 0;
        }
    }
}

if (!function_exists('covOrders_daFlow')) {
    function covOrders_daFlow(array $extra = []): array
    {
        return array_merge([
            'created'    => ['key' => 'order_created', 'code' => 'created', 'status' => 'Order created', 'activities' => ['dispatched'], 'events' => [], 'complete' => false],
            'dispatched' => ['key' => 'order_dispatched', 'code' => 'dispatched', 'status' => 'Order dispatched', 'activities' => ['started'], 'events' => [], 'complete' => false],
            'started'    => ['key' => 'order_started', 'code' => 'started', 'status' => 'Order started', 'activities' => ['completed'], 'events' => [], 'complete' => false],
            'completed'  => ['key' => 'order_completed', 'code' => 'completed', 'status' => 'Order completed', 'activities' => [], 'events' => [], 'complete' => true],
        ], $extra);
    }
}

if (!function_exists('covOrders_daPlace')) {
    function covOrders_daPlace(string $id, ?Point $location = null, array $attributes = []): Place
    {
        covOrders_insert('places', array_merge(['uuid' => $id, 'public_id' => 'place_' . $id, 'company_uuid' => 'company-1', 'name' => ucfirst($id), 'street1' => $id . ' street'], $attributes));
        $place = Place::where('uuid', $id)->first();
        if ($location) {
            $place->setAttribute('location', $location);
        }

        return $place;
    }
}

if (!function_exists('covOrders_daWorld')) {
    /**
     * An order with a pickup and a drop-off (and optionally a return place), a driver who is a
     * user, and the builder, sync and probe ready.
     */
    function covOrders_daWorld(array $options = []): object
    {
        covOrders_db();
        $builder = new covOrders_DABuilder();
        $sync    = new covOrders_DASync();
        app()->instance(ManifestBuilder::class, $builder);
        app()->instance(covOrders_DABuilder::class, $builder);
        app()->instance(ManifestStopSync::class, $sync);
        app()->instance(covOrders_DASync::class, $sync);

        $pickup  = covOrders_daPlace('pickup', new Point(1.0, 103.0));
        $dropoff = covOrders_daPlace('dropoff', new Point(1.001, 103.001));
        $return  = ($options['return'] ?? false) ? covOrders_daPlace('depot', null, ['name' => '']) : null;

        covOrders_insert('payloads', ['uuid' => 'payload-1', 'public_id' => 'payload_one', 'company_uuid' => 'company-1', 'pickup_uuid' => 'pickup', 'dropoff_uuid' => 'dropoff', 'return_uuid' => $return?->uuid, 'dropoff_tracking_number_uuid' => 'tn-dropoff']);
        $payload = Payload::where('uuid', 'payload-1')->first();
        $payload->setRelation('pickup', ($options['noPickup'] ?? false) ? null : $pickup);
        $payload->setRelation('dropoff', ($options['noDropoff'] ?? false) ? null : $dropoff);
        $payload->setRelation('return', $return);
        $payload->setRelation('entities', collect());

        covOrders_insert('users', ['uuid' => 'user-driver', 'public_id' => 'user_driver', 'company_uuid' => 'company-1', 'name' => 'Dee Driver', 'type' => 'driver']);
        covOrders_insert('users', ['uuid' => 'user-1', 'public_id' => 'user_one', 'company_uuid' => 'company-1', 'name' => 'Dana Dispatch', 'type' => 'user']);
        covOrders_insert('drivers', ['uuid' => 'driver-1', 'public_id' => 'driver_one', 'company_uuid' => 'company-1', 'user_uuid' => ($options['driverUser'] ?? true) ? 'user-driver' : null, 'vehicle_uuid' => 'vehicle-1', 'current_job_uuid' => 'order-1']);
        $driver = Driver::where('uuid', 'driver-1')->first();

        $order = new covOrders_DAOrder();
        $order->forceFill(array_merge([
            'uuid'                 => 'order-1',
            'public_id'            => 'order_one',
            'company_uuid'         => 'company-1',
            'payload_uuid'         => 'payload-1',
            'driver_assigned_uuid' => 'driver-1',
            'status'               => 'started',
            'dispatched'           => true,
        ], $options['order'] ?? []));
        $order->exists     = true;
        $order->fakeConfig = new OrderConfig(['flow' => $options['flow'] ?? covOrders_daFlow()]);
        $order->setRelation('payload', ($options['noPayload'] ?? false) ? null : $payload);
        $order->setRelation('driverAssigned', ($options['noDriver'] ?? false) ? null : $driver);
        $order->setRelation('trackingNumber', null);

        if (isset($options['settings'])) {
            Setting::withoutEvents(fn () => NavigatorSettings::save('company-1', $options['settings']));
        }

        $probe = new covOrders_DAProbe();

        return (object) compact('builder', 'sync', 'pickup', 'dropoff', 'return', 'payload', 'driver', 'order', 'probe');
    }
}

if (!function_exists('covOrders_daAttempt')) {
    function covOrders_daAttempt(array $attributes = []): DeliveryAttempt
    {
        static $n = 0;
        $n++;

        return DeliveryAttempt::create(array_merge([
            'company_uuid' => 'company-1',
            'order_uuid'   => 'order-1',
            'place_uuid'   => 'dropoff',
            'number'       => 1,
            'reason'       => 'not_home',
            'status'       => 'awaiting_dispatch',
            'meta'         => ['resume_status' => 'started'],
        ], $attributes));
    }
}

if (!function_exists('covOrders_daPng')) {
    function covOrders_daPng(): string
    {
        return 'data:image/png;base64,' . base64_encode("\x89PNG\r\n\x1a\nfake");
    }
}

if (!function_exists('covOrders_changed')) {
    /** The order-changed notifications the driver was sent. */
    function covOrders_changed(): array
    {
        return array_values(array_map(fn ($sent) => $sent['notification'], array_filter(covOrders_Recorder::$notifications, fn ($sent) => $sent['notification'] instanceof OrderChanged)));
    }
}

// ── Reading ──────────────────────────────────────────────────────────────

test('attempts are read oldest first, found by id, and the waiting and latest ones picked out', function () {
    $w      = covOrders_daWorld();
    $first  = covOrders_daAttempt(['status' => 'applied', 'outcome' => 'try_later']);
    $second = covOrders_daAttempt(['number' => 2]);

    expect(DeliveryAttempts::make())->toBeInstanceOf(DeliveryAttempts::class)
        ->and(DeliveryAttempts::all($w->order)->pluck('uuid')->all())->toBe([$first->uuid, $second->uuid])
        ->and(DeliveryAttempts::find($w->order, null))->toBeNull()
        ->and(DeliveryAttempts::find($w->order, $first->public_id)->uuid)->toBe($first->uuid)
        ->and(DeliveryAttempts::find($w->order, $second->uuid)->uuid)->toBe($second->uuid)
        ->and(DeliveryAttempts::awaiting($w->order)->uuid)->toBe($second->uuid)
        ->and(DeliveryAttempts::latest($w->order)->uuid)->toBe($second->uuid);
});

test('the step to resume from is the order\'s, or the waypoint\'s own before its latest attempt', function () {
    $w = covOrders_daWorld();
    covOrders_daAttempt(['waypoint_uuid' => 'wp-1', 'meta' => ['resume_status' => 'started', 'resume_waypoint_status' => 'arrived']]);
    covOrders_daAttempt(['waypoint_uuid' => 'wp-2', 'meta' => ['resume_status' => 'dispatched']]);

    $wp1 = (new Waypoint())->forceFill(['uuid' => 'wp-1']);
    $wp2 = (new Waypoint())->forceFill(['uuid' => 'wp-2']);

    expect(DeliveryAttempts::resumeCode($wp1))->toBe('arrived')
        ->and(DeliveryAttempts::resumeCode($wp2))->toBe('dispatched')
        ->and(DeliveryAttempts::resumeCode(new Waypoint()))->toBeNull()
        ->and(DeliveryAttempts::resumeCode(null))->toBeNull()
        ->and(DeliveryAttempts::resumeCode($w->order))->toBe('dispatched');
});

test('what a driver may do depends on the reason, cash on delivery and the organisation', function () {
    $w = covOrders_daWorld();

    expect(DeliveryAttempts::allowedOutcomes($w->order, 'not_home'))->toBe(['try_later', 'neighbour', 'safe_place', 'depot', 'reschedule'])
        ->and(DeliveryAttempts::allowedOutcomes($w->order, 'refused'))->toBe(['try_later', 'depot', 'reschedule'])
        ->and(DeliveryAttempts::allowedOutcomes($w->order, 'unsafe'))->toBe(['try_later', 'depot']);

    $w->payload->setAttribute('cod_amount', 1500);
    expect(DeliveryAttempts::allowedOutcomes($w->order, 'not_home'))->toBe(['try_later', 'depot', 'reschedule']);

    $w->payload->setAttribute('cod_amount', 0);
    Setting::withoutEvents(fn () => NavigatorSettings::save('company-1', ['failedDeliveryAllowNeighbour' => false, 'failedDeliveryAllowSafePlace' => false]));
    expect(DeliveryAttempts::allowedOutcomes($w->order, 'not_home'))->toBe(['try_later', 'depot', 'reschedule']);
});

test('dispatch may answer a waiting attempt with anything, a settled one only with an override', function () {
    $w = covOrders_daWorld();

    $waiting = new DeliveryAttempt(['status' => 'awaiting_dispatch', 'reason' => 'refused']);
    expect(DeliveryAttempts::answerable($w->order, $waiting))->toBe(['try_later', 'depot', 'reschedule']);

    expect(DeliveryAttempts::answerable($w->order, new DeliveryAttempt(['status' => 'applied', 'outcome' => 'neighbour'])))->toBe([])
        ->and(DeliveryAttempts::answerable($w->order, new DeliveryAttempt(['status' => 'returned', 'outcome' => 'depot'])))->toBe([])
        ->and(DeliveryAttempts::answerable($w->order, new DeliveryAttempt(['status' => 'applied', 'outcome' => 'try_later'])))->toBe(DeliveryAttempts::OVERRIDABLE);

    $w->order->setAttribute('status', 'completed');
    expect(DeliveryAttempts::answerable($w->order, new DeliveryAttempt(['status' => 'applied', 'outcome' => 'try_later'])))->toBe([]);
});

// ── Recording ────────────────────────────────────────────────────────────

test('recording stores the attempt with its evidence, and puts the order at attempt_failed', function () {
    $w = covOrders_daWorld();
    covOrders_insert('work_orders', ['uuid' => 'wo-1', 'public_id' => 'work_order_one', 'company_uuid' => 'company-1']);
    $wp                               = (new covOrders_DAWaypoint())->forceFill(['uuid' => 'wp-1', 'tracking_number_uuid' => 'tn-wp']);
    $wp->fakeStatus                   = 'ARRIVED';
    $w->probe->stops['place_dropoff'] = ['type' => 'waypoint', 'place' => $w->dropoff, 'waypoint' => $wp];

    $tmp = tempnam(sys_get_temp_dir(), 'covorders');
    file_put_contents($tmp, 'jpeg-bytes');
    $upload = new UploadedFile($tmp, 'door.jpeg', 'image/jpeg', null, true);

    $attempt = $w->probe->record($w->order, [
        'reason'      => 'not_home',
        'note'        => '  Nobody answered  ',
        'calls'       => ['2026-12-01T10:00:00Z', ['at' => '2026-12-01T10:05:00Z', 'duration_s' => '12'], ['at' => ''], 'not a date at all ###'],
        'photos'      => [covOrders_daPng(), '', 42, '!!!not base64!!!', $upload],
        'latitude'    => 1.0005,
        'longitude'   => 103.0005,
        'occurred_at' => '2026-12-01T10:10:00Z',
        'waypoint'    => 'place_dropoff',
        'work_order'  => 'work_order_one',
    ], $w->driver);

    $attempt->refresh();
    expect($attempt->status)->toBe('awaiting_dispatch')
        ->and($attempt->number)->toBe(1)
        ->and($attempt->note)->toBe('Nobody answered')
        ->and($attempt->work_order_uuid)->toBe('wo-1')
        ->and($attempt->waypoint_uuid)->toBe('wp-1')
        ->and($attempt->driver_uuid)->toBe('driver-1')
        ->and($attempt->vehicle_uuid)->toBe('vehicle-1')
        ->and($attempt->calls)->toHaveCount(2)
        ->and($attempt->calls[1]['duration_s'])->toBe(12)
        ->and($attempt->distance_m)->toBeGreaterThan(50)
        ->and($attempt->metaValue('resume_status'))->toBe('started')
        ->and($attempt->metaValue('resume_waypoint_status'))->toBe('arrived')
        ->and($attempt->proofs()->count())->toBe(2);

    $proofs = $attempt->proofs()->get();
    expect($proofs[0]->data['attempt_role'])->toBe('evidence')
        ->and(array_keys(covOrders_Recorder::$files))->toHaveCount(2)
        ->and(collect(array_keys(covOrders_Recorder::$files))->contains(fn ($path) => str_ends_with($path, '.png')))->toBeTrue()
        ->and(collect(array_keys(covOrders_Recorder::$files))->contains(fn ($path) => str_ends_with($path, '.jpeg')))->toBeTrue();

    $insert = $w->order->entries('insert')[0];
    expect($insert[1])->toBe('attempt_failed')
        ->and($insert[2])->toBe('Attempt 1 failed')
        ->and($insert[3])->toBe('Attempt 1 failed · Customer not there · Nobody answered')
        ->and($insert[4])->toBe($proofs[0]->public_id)
        ->and($w->order->status)->toBe('attempt_failed')
        ->and($wp->log[0][0])->toBe('attempt_failed');
});

test('a second attempt resumes from where the first left off, with the organisation\'s own failed step', function () {
    $w = covOrders_daWorld([
        'order' => ['status' => 'attempt_failed', 'driver_assigned_uuid' => 'driver-9', 'vehicle_assigned_uuid' => 'vehicle-9'],
        'flow'  => covOrders_daFlow(['attempt_failed' => ['key' => 'own_failed', 'code' => 'attempt_failed', 'status' => 'Could not deliver', 'activities' => [], 'events' => []]]),
    ]);
    covOrders_daAttempt(['meta' => ['resume_status' => 'dispatched', 'resume_waypoint_status' => 'enroute']]);
    $wp                               = (new covOrders_DAWaypoint())->forceFill(['uuid' => 'wp-1']);
    $wp->fakeStatus                   = 'attempt_failed';
    $w->probe->stops['place_dropoff'] = ['type' => 'waypoint', 'place' => $w->dropoff, 'waypoint' => $wp];

    $attempt = $w->probe->record($w->order, ['waypoint' => 'place_dropoff', 'photos' => covOrders_daPng(), 'calls' => 'nope', 'note' => '   '], null);

    expect($attempt->number)->toBe(2)
        ->and($attempt->reason)->toBe('other')
        ->and($attempt->note)->toBeNull()
        ->and($attempt->calls)->toBe([])
        ->and($attempt->driver_uuid)->toBe('driver-9')
        ->and($attempt->vehicle_uuid)->toBe('vehicle-9')
        ->and($attempt->metaValue('resume_status'))->toBe('dispatched')
        ->and($attempt->metaValue('resume_waypoint_status'))->toBe('enroute')
        ->and($w->order->entries('insert')[0][2])->toBe('Could not deliver')
        // A waypoint with no tracking number of its own gets no activity.
        ->and($wp->log)->toBe([]);
});

test('without a payload there is no stop; without a location, no distance', function () {
    $w = covOrders_daWorld(['noPayload' => true]);

    $attempt = $w->probe->record($w->order, ['reason' => 'refused', 'location' => ['latitude' => 'x', 'longitude' => 2]], $w->driver);

    expect($attempt->place_uuid)->toBeNull()
        ->and($attempt->distance_m)->toBeNull()
        ->and(covOrders_call($w->probe, 'depotFor', $w->order))->toBeNull()
        ->and(covOrders_call($w->probe, 'failedStop', $w->order, null))->toBeNull();
});

test('the failed stop is the order\'s current one on a route of stops, else its drop-off', function () {
    $w                 = covOrders_daWorld(['noDropoff' => true]);
    $w->probe->current = ['type' => 'waypoint', 'place' => $w->pickup];

    expect(covOrders_call($w->probe, 'failedStop', $w->order, null))->toBeNull();
    $w->probe->several = true;
    expect(covOrders_call($w->probe, 'failedStop', $w->order, 'unknown')['place']->uuid)->toBe('pickup');
});

test('announcing raises the failed attempt event, and survives an event that cannot be built', function () {
    $w       = covOrders_daWorld();
    $attempt = covOrders_daAttempt(['waypoint_uuid' => 'wp-1', 'calls' => [['at' => 'x'], ['at' => 'y']]]);

    $w->probe->announce($w->order, $attempt);
    if (covOrders_ownsEvents()) {
        $event = collect(covOrders_Recorder::$events)->first(fn ($e) => $e instanceof OrderDeliveryAttemptFailed);
        expect($event)->not->toBeNull()
            ->and($event->attempt->uuid)->toBe($attempt->uuid)
            ->and($event->waypoint)->toBeNull();
    }
    expect($w->probe->summary($attempt))->toBe('Attempt 1 failed · Customer not there · 2 calls · waiting for dispatch');

    covOrders_Recorder::$failEvents = true;
    $w->probe->announce($w->order, $attempt);
    expect(true)->toBeTrue();
});

test('waiting leaves the attempt to dispatch, moves the stop and queues the fallback', function () {
    $w = covOrders_daWorld(['settings' => ['failedDeliveryDecideMinutes' => 7]]);
    covOrders_insert('manifest_stops', ['uuid' => 'ms-drop', 'order_uuid' => 'order-1', 'place_uuid' => 'dropoff', 'role' => 'dropoff', 'status' => 'pending']);
    covOrders_insert('manifest_stops', ['uuid' => 'ms-done', 'order_uuid' => 'order-1', 'place_uuid' => 'dropoff', 'role' => 'dropoff', 'status' => 'completed']);
    $attempt = covOrders_daAttempt(['calls' => [['at' => 'x']], 'note' => 'Gate locked']);
    $w->driver->setAttribute('user_uuid', null);

    $w->probe->wait($w->order, $attempt);

    $attempt->refresh();
    expect($attempt->decide_by)->not->toBeNull()
        ->and($attempt->metaValue('moved'))->toBe(['waypoint' => false, 'manifest_stops' => 1])
        ->and($w->builder->log[0][0])->toBe('moveToEnd')
        ->and($w->builder->log[0][1])->toBe('ms-drop')
        ->and(DispatchRecorder::$dispatched[0]['job'])->toBe(ApplyDeliveryAttemptFallback::class)
        ->and(DispatchRecorder::$dispatched[0]['arguments'])->toBe(['order-1', $attempt->public_id])
        ->and(covOrders_call($w->probe, 'waitingText', $attempt, 7))->toBe("Can't deliver: Customer not there · 1 call. Gate locked\nWhat should I do with it? If there's no answer in 7 min it moves to the end of my route.");

    DispatchRecorder::$failure = new RuntimeException('queue down');
    $w->builder->fails         = true;
    $w->probe->wait($w->order, $attempt);
    expect($attempt->fresh()->metaValue('moved'))->toBe(['waypoint' => false, 'manifest_stops' => 0]);
});

// ── Deciding ─────────────────────────────────────────────────────────────

test('left with a neighbour: the signature is the proof and the order is completed', function () {
    $w       = covOrders_daWorld();
    $attempt = covOrders_daAttempt(['decide_by' => now()->addMinutes(5)]);

    $w->probe->decide($w->order, $attempt, 'neighbour', ['neighbour_name' => 'Mrs Lee', 'neighbour_house' => '12', 'signature' => covOrders_daPng()], 'driver');

    $attempt->refresh();
    $proof = Proof::where('subject_uuid', $attempt->uuid)->first();
    expect($attempt->status)->toBe('applied')
        ->and($attempt->outcome)->toBe('neighbour')
        ->and($attempt->decided_by)->toBe('driver')
        ->and($attempt->neighbour_name)->toBe('Mrs Lee')
        ->and($attempt->metaValue('proof'))->toBe($proof->public_id)
        ->and($proof->data['attempt_role'])->toBe('signature')
        ->and($w->order->entries('update')[0])->toBe(['update', 'completed', 'Left with neighbour Mrs Lee at No. 12'])
        ->and($w->order->entries('complete')[0][1])->toBe($proof->public_id)
        ->and($w->driver->fresh()->current_job_uuid)->toBeNull()
        ->and($w->sync->log[0][0])->toBe('syncOrder');
});

test('a neighbour without a readable signature falls back to the attempt\'s photo, and each entity is marked', function () {
    $w      = covOrders_daWorld();
    $entity = new class extends Entity {
        public array $log = [];

        public function insertActivity(Activity $activity, $location = [], $proof = null): string
        {
            $this->log[] = $activity->code;

            return 'x';
        }
    };
    $w->payload->setRelation('entities', collect([$entity]));
    $attempt = covOrders_daAttempt();
    $photo   = Proof::create(['company_uuid' => 'company-1', 'order_uuid' => 'order-1', 'subject_uuid' => $attempt->uuid, 'remarks' => 'photo']);

    $w->probe->decide($w->order, $attempt, 'neighbour', ['signature' => '%%%'], 'dispatch', null);

    expect($attempt->metaValue('proof'))->toBe($photo->public_id)
        ->and($entity->log)->toBe(['completed']);
});

test('left in a safe place: its photos are proofs, on a route of several stops the order goes on', function () {
    $w                                = covOrders_daWorld(['order' => ['status' => 'attempt_failed']]);
    $w->probe->several                = true;
    $w->probe->stops['place_dropoff'] = ['type' => 'waypoint', 'place' => $w->dropoff, 'waypoint' => null];
    $w->probe->next                   = ['type' => 'waypoint', 'place' => $w->pickup];
    $attempt                          = covOrders_daAttempt(['instruction' => ['outcome' => 'safe_place']]);

    $w->probe->decide($w->order, $attempt, 'safe_place', ['safe_place' => 'Behind the bins', 'safe_place_photos' => [covOrders_daPng(), 'bad!!']], 'driver');

    $proof = Proof::where('subject_uuid', $attempt->uuid)->first();
    expect($attempt->safe_place)->toBe('Behind the bins')
        ->and($proof->data['attempt_role'])->toBe('safe_place')
        ->and($w->probe->log)->toContain(['current', 'dropoff'])
        ->and($w->probe->log)->toContain(['stop-activity', 'completed', $proof->public_id])
        // The order resumed (back to started) rather than completing.
        ->and($w->order->status)->toBe('started')
        ->and($w->order->entries('complete'))->toBe([]);
});

test('a safe place on the last of several stops completes the order', function () {
    $w                 = covOrders_daWorld();
    $w->probe->several = true;
    $w->probe->current = ['type' => 'waypoint', 'place' => 'not a place'];
    $attempt           = covOrders_daAttempt(['status' => 'applied', 'outcome' => 'try_later', 'place_uuid' => null]);

    $w->probe->decide($w->order, $attempt, 'safe_place', [], 'dispatch', null);

    expect($attempt->metaValue('overridden.from'))->toBe('try_later')
        ->and($w->order->entries('complete'))->toHaveCount(1)
        ->and(collect($w->probe->log)->where(0, 'current')->all())->toBe([]);

    // Several stops still to go, but the order was not waiting: nothing to resume.
    $w2                 = covOrders_daWorld();
    $w2->probe->several = true;
    $w2->probe->current = ['type' => 'waypoint', 'place' => $w2->dropoff];
    $w2->probe->next    = ['type' => 'waypoint', 'place' => $w2->pickup];
    $w2->probe->decide($w2->order, covOrders_daAttempt(), 'safe_place', [], 'fallback');
    expect($w2->order->entries('insert'))->toBe([]);
});

test('back to the depot: the return place is set, the drop-off skipped and a return stop added', function () {
    $w = covOrders_daWorld(['flow' => covOrders_daFlow(['returning' => ['key' => 'r', 'code' => 'returning', 'status' => 'Returning', 'activities' => [], 'events' => ['order.returning']]])]);
    covOrders_insert('manifests', ['uuid' => 'manifest-1', 'company_uuid' => 'company-1']);
    covOrders_insert('manifest_stops', ['uuid' => 'ms-drop', 'manifest_uuid' => 'manifest-1', 'order_uuid' => 'order-1', 'place_uuid' => 'dropoff', 'role' => 'dropoff', 'status' => 'pending']);
    covOrders_insert('manifest_stops', ['uuid' => 'ms-done', 'order_uuid' => 'order-1', 'place_uuid' => 'dropoff', 'role' => 'dropoff', 'status' => 'skipped']);
    covOrders_insert('manifest_stops', ['uuid' => 'ms-pick', 'order_uuid' => 'order-1', 'place_uuid' => 'pickup', 'role' => 'pickup', 'status' => 'pending']);
    $attempt = covOrders_daAttempt();

    $w->probe->decide($w->order, $attempt, 'depot', [], 'dispatch', null);

    $attempt->refresh();
    expect($attempt->metaValue('depot'))->toBe(['id' => 'place_pickup', 'name' => 'Pickup'])
        ->and($attempt->metaValue('manifest_skipped'))->toBe(1)
        ->and($attempt->metaValue('moved'))->toBe(['waypoint' => false, 'manifest_stops' => 0])
        ->and($w->payload->fresh()->return_uuid)->toBe('pickup')
        ->and($w->payload->fresh()->current_waypoint_uuid)->toBe('pickup')
        ->and($w->sync->log[0])->toBe(['mark', 'ms-drop', 'skipped'])
        ->and(data_get(ManifestStop::where('uuid', 'ms-drop')->first()->meta, 'reason'))->toBe('returning_to_depot')
        ->and($w->builder->log)->toContain(['addReturnStop', 'order-1'])
        ->and($w->order->status)->toBe('returning')
        ->and(covOrders_changed()[0])->toBeInstanceOf(OrderChanged::class)
        ->and(covOrders_changed()[0]->message)->toBe('Dispatch: back to depot');
});

test('back to a depot that is already the return place, and to no depot at all', function () {
    $w                 = covOrders_daWorld(['return' => true]);
    $attempt           = covOrders_daAttempt(['meta' => ['moved' => ['waypoint' => true, 'manifest_stops' => 0]]]);
    $w->builder->fails = true;
    $w->sync->fails    = true;
    covOrders_insert('manifest_stops', ['uuid' => 'ms-drop', 'order_uuid' => 'order-1', 'place_uuid' => 'dropoff', 'role' => 'dropoff', 'status' => 'pending']);

    $w->probe->decide($w->order, $attempt, 'depot', [], 'driver');

    expect($attempt->metaValue('depot'))->toBe(['id' => 'place_depot', 'name' => 'depot street'])
        ->and($attempt->metaValue('manifest_skipped'))->toBe(0)
        ->and($attempt->metaValue('moved'))->toBe(['waypoint' => true, 'manifest_stops' => 0])
        ->and($w->order->entries('insert')[0][3])->toBe('Attempt 1 failed · Customer not there · going back to depot street');
    if (covOrders_ownsEvents()) {
        expect(covOrders_Recorder::eventClasses())->toContain(OrderReturning::class);
    }

    $w2 = covOrders_daWorld(['noPickup' => true]);
    $a2 = covOrders_daAttempt();
    $w2->probe->decide($w2->order, $a2, 'depot', [], 'fallback');
    expect($a2->metaValue('depot'))->toBeNull()
        ->and($w2->order->entries('insert')[0][3])->toEndWith('going back to the depot');
});

test('dispatch gives the day: the order is dispatched again for it', function () {
    $w       = covOrders_daWorld(['order' => ['scheduled_at' => '2026-12-01 14:30:00']]);
    $attempt = covOrders_daAttempt(['meta' => ['reschedule_asked' => true, 'resume_status' => 'started']]);

    $w->probe->decide($w->order, $attempt, 'reschedule', ['date' => '2026-12-09'], 'dispatch', null);

    expect($attempt->rescheduled_for->toDateString())->toBe('2026-12-09')
        ->and($attempt->metaValue('reschedule_asked'))->toBeNull()
        ->and($w->order->scheduled_at->format('Y-m-d H:i'))->toBe('2026-12-09 14:30')
        ->and($w->order->started)->toBeFalse()
        ->and($w->order->entries('insert')[0])->toBe(['insert', 'dispatched', 'Rescheduled', 'Delivery moved to Wed 9 Dec', null])
        ->and(covOrders_call($w->probe, 'outcomeText', $attempt))->toBe('Rescheduled to 2026-12-09');

    // Not dispatched, with no created step in its flow: a created activity stands in.
    $w2 = covOrders_daWorld(['order' => ['dispatched' => false], 'flow' => ['started' => covOrders_daFlow()['started']]]);
    $a2 = covOrders_daAttempt();
    $w2->probe->decide($w2->order, $a2, 'reschedule', ['date' => '2026-12-10'], 'dispatch', null);
    expect($w2->order->scheduled_at->format('H:i'))->toBe('09:00')
        ->and($w2->order->entries('insert')[0][1])->toBe('created');

    // Not dispatched, with a created step.
    $w3 = covOrders_daWorld(['order' => ['dispatched' => false]]);
    $w3->probe->decide($w3->order, covOrders_daAttempt(), 'reschedule', ['date' => '2026-12-11'], 'dispatch', null);
    expect($w3->order->entries('insert')[0][1])->toBe('created');
});

test('a driver asking for another day waits for dispatch to confirm it', function () {
    $w       = covOrders_daWorld(['order' => ['status' => 'started']]);
    $attempt = covOrders_daAttempt(['status' => 'applied', 'outcome' => 'try_later', 'meta' => ['moved' => ['waypoint' => false, 'manifest_stops' => 0]]]);

    $w->probe->decide($w->order, $attempt, 'reschedule', [], 'driver');

    expect($attempt->status)->toBe('awaiting_dispatch')
        ->and($attempt->metaValue('reschedule_asked'))->toBeTrue()
        ->and($w->order->entries('insert')[0][1])->toBe('reschedule_requested')
        ->and($w->order->status)->toBe('attempt_failed')
        ->and(covOrders_call($w->probe, 'outcomeText', $attempt))->toBe('Another day, waiting for dispatch');

    $w2      = covOrders_daWorld(['order' => ['status' => 'attempt_failed']]);
    $a2      = covOrders_daAttempt();
    $w2->probe->decide($w2->order, $a2, 'reschedule', ['date' => '2026-12-09'], 'driver');
    expect($a2->metaValue('moved'))->toBe(['waypoint' => false, 'manifest_stops' => 0])
        ->and($w2->order->entries('status'))->toBe([]);
});

test('trying again later goes back to the step before, and the waypoint to its own', function () {
    $w                                = covOrders_daWorld(['flow' => covOrders_daFlow(['arrived' => ['key' => 'arrived', 'code' => 'arrived', 'status' => 'Arrived', 'activities' => [], 'events' => []]])]);
    $wp                               = (new covOrders_DAWaypoint())->forceFill(['uuid' => 'wp-1', 'tracking_number_uuid' => 'tn-wp']);
    $w->probe->stops['place_dropoff'] = ['type' => 'waypoint', 'place' => $w->dropoff, 'waypoint' => $wp];
    $attempt                          = covOrders_daAttempt(['meta' => ['resume_status' => 'dispatched', 'resume_waypoint_status' => 'arrived']]);

    $w->probe->decide($w->order, $attempt, 'try_later', [], 'fallback');

    expect($w->order->status)->toBe('dispatched')
        ->and($w->order->entries('insert')[0][3])->toBe('Attempt 1 failed · Customer not there · trying again later')
        ->and($wp->log[0][0])->toBe('arrived')
        ->and(covOrders_changed()[0]->message)->toBe('No answer from dispatch: waypoint moved to the end of your route.');

    // An unknown step to go back to, and one the flow does not define, are made up on the spot.
    $w2                                = covOrders_daWorld();
    $w2->probe->stops['place_dropoff'] = ['type' => 'waypoint', 'place' => $w2->dropoff, 'waypoint' => $wp];
    $a2                                = covOrders_daAttempt(['meta' => ['resume_status' => 'at_gate', 'resume_waypoint_status' => 'knocking']]);
    $w2->probe->decide($w2->order, $a2, 'unknown-outcome', [], 'fallback');
    expect($w2->order->entries('insert')[0][2])->toBe('At Gate')
        ->and(end($wp->log)[0])->toBe('knocking');

    // No step at all: started, from the config.
    $w3 = covOrders_daWorld(['flow' => ['created' => covOrders_daFlow()['created']]]);
    $a3 = covOrders_daAttempt(['meta' => []]);
    $w3->probe->decide($w3->order, $a3, 'try_later', [], 'fallback');
    expect($w3->order->status)->toBe('started');
});

test('taking the depot back puts the drop-off on the route again and the return stop off it', function () {
    $w = covOrders_daWorld();
    covOrders_insert('manifest_stops', ['uuid' => 'ms-drop', 'order_uuid' => 'order-1', 'place_uuid' => 'dropoff', 'role' => 'dropoff', 'status' => 'skipped', 'meta' => json_encode(['reason' => 'returning_to_depot', 'attempt' => 'placeholder'])]);
    covOrders_insert('manifest_stops', ['uuid' => 'ms-return', 'order_uuid' => 'order-1', 'place_uuid' => 'pickup', 'role' => 'return', 'status' => 'pending']);
    covOrders_insert('manifest_stops', ['uuid' => 'ms-return-done', 'order_uuid' => 'order-1', 'place_uuid' => 'pickup', 'role' => 'return', 'status' => 'completed']);
    $attempt = covOrders_daAttempt(['status' => 'applied', 'outcome' => 'depot', 'meta' => ['resume_status' => 'started', 'moved' => ['waypoint' => false, 'manifest_stops' => 0]]]);
    ManifestStop::where('uuid', 'ms-drop')->update(['meta' => json_encode(['reason' => 'returning_to_depot', 'attempt' => $attempt->public_id])]);
    $w->probe->stops['place_dropoff'] = ['type' => 'dropoff', 'place' => $w->dropoff, 'waypoint' => null];
    $user                             = User::where('uuid', 'user-1')->first();

    $w->probe->decide($w->order, $attempt, 'try_later', [], 'dispatch', $user);

    expect($w->payload->fresh()->current_waypoint_uuid)->toBe('dropoff')
        ->and($w->builder->log[0][0])->toBe('moveToEnd')
        ->and($w->builder->log[0][1])->toBe('ms-drop')
        ->and($w->builder->log[1])->toBe(['removeStop', 'ms-return', 'delivery_attempt_overridden'])
        ->and($attempt->metaValue('overridden.by'))->toBe('user_one')
        ->and($attempt->decided_by_user_uuid)->toBe('user-1')
        ->and(covOrders_changed()[0]->message)->toStartWith('Dispatch changed it: ');

    // The builder failing on the way back is logged, not raised.
    $w2                 = covOrders_daWorld();
    $w2->builder->fails = true;
    $a2                 = covOrders_daAttempt(['status' => 'applied', 'outcome' => 'depot']);
    app()->instance(ManifestBuilder::class, new class extends ManifestBuilder {
        public function moveToEnd(ManifestStop $stop, string $source = 'order_flow', array $meta = []): ManifestStop
        {
            throw new RuntimeException('down');
        }

        public function removeStop(ManifestStop $stop, string $source, string $reason, bool $settle = true): void
        {
            throw new RuntimeException('down');
        }
    });
    covOrders_insert('manifest_stops', ['uuid' => 'ms-r', 'order_uuid' => 'order-1', 'role' => 'return', 'status' => 'pending']);
    covOrders_insert('manifest_stops', ['uuid' => 'ms-x', 'order_uuid' => 'order-1', 'role' => 'dropoff', 'status' => 'skipped', 'meta' => json_encode(['reason' => 'returning_to_depot', 'attempt' => $a2->public_id])]);
    $w2->probe->decide($w2->order, $a2, 'try_later', [], 'fallback');
    expect($w2->order->status)->toBe('started');
});

test('the manifest stops of the failed point skip pickups and returns, and match by waypoint or place', function () {
    $w = covOrders_daWorld();
    covOrders_insert('manifest_stops', ['uuid' => 'a', 'order_uuid' => 'order-1', 'role' => 'pickup']);
    covOrders_insert('manifest_stops', ['uuid' => 'b', 'order_uuid' => 'order-1', 'role' => 'waypoint', 'waypoint_uuid' => 'wp-1']);
    covOrders_insert('manifest_stops', ['uuid' => 'c', 'order_uuid' => 'order-1', 'role' => 'waypoint', 'waypoint_uuid' => 'wp-2']);
    covOrders_insert('manifest_stops', ['uuid' => 'd', 'order_uuid' => 'order-1', 'role' => 'dropoff', 'place_uuid' => 'dropoff']);
    covOrders_insert('manifest_stops', ['uuid' => 'e', 'order_uuid' => 'order-1', 'role' => 'dropoff', 'place_uuid' => 'elsewhere']);
    covOrders_insert('manifest_stops', ['uuid' => 'f', 'order_uuid' => 'order-1', 'role' => 'dropoff']);
    $wp = (new Waypoint())->forceFill(['uuid' => 'wp-1']);

    $byWaypoint = covOrders_call($w->probe, 'failedManifestStops', $w->order, ['place' => $w->dropoff, 'waypoint' => $wp])->pluck('uuid')->all();
    $byPlace    = covOrders_call($w->probe, 'failedManifestStops', $w->order, ['place' => $w->dropoff, 'waypoint' => null])->pluck('uuid')->all();
    $anything   = covOrders_call($w->probe, 'failedManifestStops', $w->order, null)->pluck('uuid')->all();

    expect($byWaypoint)->toBe(['b', 'd', 'f'])
        ->and($byPlace)->toBe(['b', 'c', 'd', 'f'])
        ->and($anything)->toBe(['b', 'c', 'd', 'e', 'f']);
});

test('on a route of several stops the failed waypoint goes last and the next stop to do comes up', function () {
    $w = covOrders_daWorld();
    covOrders_insert('waypoints', ['uuid' => 'wp-1', 'payload_uuid' => 'payload-1', 'place_uuid' => 'dropoff', 'order' => 1]);
    covOrders_insert('waypoints', ['uuid' => 'wp-2', 'payload_uuid' => 'payload-1', 'place_uuid' => 'pickup', 'order' => 2]);
    $other                            = covOrders_daPlace('other');
    $done                             = covOrders_daPlace('done');
    $wp                               = Waypoint::where('uuid', 'wp-1')->first();
    $w->probe->several                = true;
    $w->probe->stops['place_dropoff'] = ['type' => 'waypoint', 'place' => $w->dropoff, 'waypoint' => $wp];
    $w->probe->serviceStops           = [
        ['type' => 'pickup', 'place' => $w->pickup],
        ['type' => 'waypoint', 'place' => $w->dropoff],
        ['type' => 'waypoint', 'place' => 'none'],
        ['type' => 'waypoint', 'place' => $done],
        ['type' => 'waypoint', 'place' => $other],
    ];
    $w->probe->completeStops = ['done'];
    $attempt                 = covOrders_daAttempt();

    $moved = covOrders_call($w->probe, 'moveToEnd', $w->order, $attempt, false);

    expect($moved)->toBe(['waypoint' => true, 'manifest_stops' => 0])
        ->and((int) $wp->fresh()->order)->toBe(3)
        ->and($w->probe->log)->toBe([['current', 'other']]);

    // Already last: it stays; nothing else to do: no next stop.
    $w->probe->log          = [];
    $w->probe->serviceStops = [];
    $again                  = covOrders_call($w->probe, 'moveToEnd', $w->order, $attempt, false);
    expect($again['waypoint'])->toBeFalse()
        ->and($w->probe->log)->toBe([]);

    // A payload with no waypoints at all still moves it to after the last (none).
    Waypoint::query()->delete();
    $fresh                            = (new Waypoint())->forceFill(['uuid' => 'wp-9', 'order' => 0]);
    $w->probe->stops['place_dropoff'] = ['type' => 'waypoint', 'place' => 'x', 'waypoint' => $fresh];
    expect(covOrders_call($w->probe, 'moveToEnd', $w->order, $attempt, false)['waypoint'])->toBeTrue();

    // A stop that is not a waypoint moves nothing on the route.
    $w->probe->stops['place_dropoff'] = ['type' => 'dropoff', 'place' => $w->dropoff, 'waypoint' => null];
    expect(covOrders_call($w->probe, 'moveToEnd', $w->order, $attempt, false)['waypoint'])->toBeFalse();
});

test('the driver hears what was decided; dispatch hears what the driver chose', function () {
    $w = covOrders_daWorld();
    covOrders_insert('companies', ['uuid' => 'company-1', 'public_id' => 'company_one', 'name' => 'Co', 'owner_uuid' => 'user-1']);
    $attempt = covOrders_daAttempt(['decide_by' => now()]);

    $w->probe->decide($w->order, $attempt, 'try_later', [], 'driver');

    $message = ChatMessage::query()->latest('id')->first();
    expect($message)->not->toBeNull()
        ->and($message->content)->toBe('Decided myself: Will try again later today');

    $a2 = covOrders_daAttempt(['decide_by' => now(), 'instruction' => ['outcome' => 'try_later']]);
    $w->probe->decide($w->order, $a2, 'try_later', [], 'driver');
    expect(ChatMessage::query()->latest('id')->first()->content)->toBe('Done: Will try again later today');

    $a3 = covOrders_daAttempt();
    $w->probe->decide($w->order, $a3, 'reschedule', [], 'driver');
    expect(ChatMessage::query()->latest('id')->first()->content)->toBe("Can't deliver: Customer not there. Can it go another day? Please choose the day.");

    // A driver who decided on their own, and was not asked, says nothing.
    $count = ChatMessage::query()->count();
    $w->probe->decide($w->order, covOrders_daAttempt(), 'try_later', [], 'driver');
    expect(ChatMessage::query()->count())->toBe($count);
});

test('telling people survives a missing driver, a driver with no user, and a chat that cannot open', function () {
    $w       = covOrders_daWorld(['noDriver' => true]);
    $attempt = covOrders_daAttempt(['decide_by' => now()]);
    $w->probe->decide($w->order, $attempt, 'try_later', [], 'dispatch');
    $w->probe->decide($w->order, covOrders_daAttempt(['decide_by' => now()]), 'try_later', [], 'driver');
    expect(covOrders_Recorder::$notifications)->toBe([]);

    $w2 = covOrders_daWorld();
    $w2->order->setRelation('trackingNumber', null);
    Illuminate\Database\Eloquent\Model::resolveConnection()->getSchemaBuilder()->drop('chat_channels');
    covOrders_call($w2->probe, 'postToDispatch', $w2->order, 'hello');
    covOrders_call($w2->probe, 'postAsDispatch', $w2->order, User::where('uuid', 'user-1')->first(), 'hello');
    covOrders_call($w2->probe, 'postAsDispatch', $w2->order, null, 'hello');
    expect(ChatMessage::query()->count())->toBe(0);

    // A notification that cannot be sent is logged.
    app()->instance(Illuminate\Contracts\Notifications\Dispatcher::class, new class implements Illuminate\Contracts\Notifications\Dispatcher {
        public function send($notifiables, $notification)
        {
            throw new RuntimeException('push down');
        }

        public function sendNow($notifiables, $notification, ?array $channels = null)
        {
            throw new RuntimeException('push down');
        }
    });
    covOrders_call($w2->probe, 'notifyDriver', $w2->order, covOrders_daAttempt(), 'dispatch');
    expect(covOrders_Recorder::$notifications)->toBe([]);
});

// ── Instructing ──────────────────────────────────────────────────────────

test('dispatch\'s answer is checked before it is given', function () {
    $w = covOrders_daWorld();

    expect(fn () => $w->probe->instruct($w->order, 'try_later', null, null, null))->toThrow(InvalidArgumentException::class, 'no failed delivery attempt');

    $attempt = covOrders_daAttempt();
    expect(fn () => $w->probe->instruct($w->order, 'fly', null, null, null))->toThrow(InvalidArgumentException::class, 'Unknown outcome.')
        ->and(fn () => $w->probe->instruct($w->order, 'reschedule', null, null, null))->toThrow(InvalidArgumentException::class, 'Choose the day');

    $attempt->update(['status' => 'applied', 'outcome' => 'try_later']);
    expect(fn () => $w->probe->instruct($w->order, 'neighbour', null, null, null, $attempt->public_id))->toThrow(InvalidArgumentException::class, 'already settled');

    $attempt->update(['outcome' => 'safe_place']);
    expect(fn () => $w->probe->instruct($w->order, 'depot', null, null, null, $attempt->public_id))->toThrow(InvalidArgumentException::class, 'already left');

    $attempt->update(['status' => 'returned', 'outcome' => 'depot']);
    expect(fn () => $w->probe->instruct($w->order, 'depot', null, null, null, $attempt->public_id))->toThrow(InvalidArgumentException::class, 'already back');

    $attempt->update(['status' => 'applied']);
    $w->order->setAttribute('status', 'canceled');
    expect(fn () => $w->probe->instruct($w->order, 'depot', null, null, null, $attempt->public_id))->toThrow(InvalidArgumentException::class, 'already finished');
});

test('a neighbour or safe place is sent to the driver as an instruction; the rest are applied at once', function () {
    $w       = covOrders_daWorld();
    $user    = User::where('uuid', 'user-1')->first();
    $attempt = covOrders_daAttempt(['decide_by' => now()]);

    $result = $w->probe->instruct($w->order, 'neighbour', '  Number 14 has it  ', null, $user);

    expect($result->status)->toBe('awaiting_dispatch')
        ->and($result->instruction['outcome'])->toBe('neighbour')
        ->and($result->instruction['message'])->toBe('Number 14 has it')
        ->and($result->instruction['by_name'])->toBe('Dana Dispatch')
        ->and($result->decide_by)->toBeNull()
        ->and(ChatMessage::query()->latest('id')->first()->content)->toBe('Leave it with a neighbour. Number 14 has it')
        ->and(covOrders_changed()[0]->message)->toBe('Dispatch: leave it with a neighbour "Number 14 has it"');

    $rescheduled = $w->probe->instruct($w->order, 'reschedule', null, '2026-12-09', $user, $attempt->uuid);
    expect($rescheduled->status)->toBe('applied')
        ->and($rescheduled->rescheduled_for->toDateString())->toBe('2026-12-09')
        ->and(covOrders_call($w->probe, 'instructionText', $rescheduled))->toBe('Another day, Wed 9 Dec');

    // With no attempt waiting, the latest one is answered.
    $w->order->setAttribute('status', 'attempt_failed');
    expect($w->probe->instruct($w->order, 'depot', null, null, null)->outcome)->toBe('depot');
});

test('the fallback applies only to an attempt still waiting on nobody', function () {
    $w = covOrders_daWorld();

    expect($w->probe->fallback($w->order, 'missing'))->toBeNull();
    $asked = covOrders_daAttempt(['meta' => ['reschedule_asked' => true]]);
    expect($w->probe->fallback($w->order, $asked->public_id))->toBeNull();
    $instructed = covOrders_daAttempt(['instruction' => ['outcome' => 'neighbour']]);
    expect($w->probe->fallback($w->order, $instructed->public_id))->toBeNull();

    $attempt = covOrders_daAttempt();
    $w->order->setAttribute('status', 'completed');
    expect($w->probe->fallback($w->order, $attempt->public_id))->toBeNull();

    $w->order->setAttribute('status', 'attempt_failed');
    $result = $w->probe->fallback($w->order, $attempt->public_id);
    expect($result->outcome)->toBe('try_later')
        ->and($result->decided_by)->toBe('fallback');
});

test('a returned parcel puts the order at returned and clears the driver\'s job', function () {
    $w = covOrders_daWorld();
    expect($w->probe->returned($w->order))->toBeNull();

    $attempt = covOrders_daAttempt(['status' => 'applied', 'outcome' => 'depot', 'meta' => ['depot' => ['id' => 'place_pickup', 'name' => 'North depot']]]);
    $result  = $w->probe->returned($w->order, ['latitude' => 1, 'longitude' => 2]);

    expect($result->uuid)->toBe($attempt->uuid)
        ->and($result->status)->toBe('returned')
        ->and($result->returned_at)->not->toBeNull()
        ->and($w->order->status)->toBe('returned')
        ->and($w->order->entries('insert')[0][3])->toBe('Attempt 1 failed · Customer not there · handed in at North depot')
        ->and($w->driver->fresh()->current_job_uuid)->toBeNull();
    if (covOrders_ownsEvents()) {
        expect(covOrders_Recorder::eventClasses())->toContain(OrderReturned::class);
    }
});

test('a dedicated event that cannot be raised is logged', function () {
    $w                              = covOrders_daWorld();
    covOrders_Recorder::$failEvents = true;

    covOrders_call($w->probe, 'transition', $w->order, new Activity(['code' => 'returned', 'events' => []], []), null, null, null, OrderReturned::class);

    expect($w->order->status)->toBe('returned');
});

// ── Words ────────────────────────────────────────────────────────────────

test('the summary and the lines dispatch and the driver read', function () {
    $w       = covOrders_daWorld();
    $attempt = covOrders_daAttempt(['calls' => [['at' => 'x']], 'reason' => 'custom_reason', 'status' => 'applied', 'outcome' => 'depot', 'meta' => []]);
    Proof::create(['company_uuid' => 'company-1', 'subject_uuid' => $attempt->uuid]);
    Proof::create(['company_uuid' => 'company-1', 'subject_uuid' => $attempt->uuid]);

    expect($w->probe->summary($attempt))->toBe('Attempt 1 failed · Custom Reason · 1 call · 2 photos · Back to the depot')
        ->and(covOrders_call($w->probe, 'waitingText', $attempt, 5))->toStartWith("Can't deliver: Custom Reason · 1 call · 2 photos\n");

    $one = covOrders_daAttempt(['calls' => [['at' => 'x'], ['at' => 'y']]]);
    Proof::create(['company_uuid' => 'company-1', 'subject_uuid' => $one->uuid]);
    expect($w->probe->summary($one))->toBe('Attempt 1 failed · Customer not there · 2 calls · 1 photo · waiting for dispatch')
        ->and(covOrders_call($w->probe, 'waitingText', $one, 5))->toStartWith("Can't deliver: Customer not there · 2 calls · 1 photo\n")
        ->and($w->probe->summary(covOrders_daAttempt(['status' => 'applied'])))->toBe('Attempt 1 failed · Customer not there');

    $words = fn (array $attributes) => covOrders_call($w->probe, 'outcomeText', new DeliveryAttempt($attributes));
    expect($words(['outcome' => 'neighbour']))->toBe('Left with neighbour at No.')
        ->and($words(['outcome' => 'safe_place']))->toBe('Left in a safe place')
        ->and($words(['outcome' => 'safe_place', 'safe_place' => 'Porch']))->toBe('Left in a safe place: Porch')
        ->and($words(['outcome' => 'depot', 'meta' => ['depot' => ['name' => 'Hub']]]))->toBe('Back to Hub')
        ->and($words(['outcome' => 'try_later']))->toBe('Will try again later today')
        ->and($words(['outcome' => 'odd']))->toBe('');

    $line = fn (?string $outcome, array $instruction = []) => covOrders_call($w->probe, 'instructionLine', $outcome, new DeliveryAttempt(['instruction' => $instruction]));
    expect($line('safe_place'))->toBe('Leave it in a safe place')
        ->and($line('depot'))->toBe('Back to depot')
        ->and($line('reschedule'))->toBe('Another day')
        ->and($line(null))->toBe('Try again later today')
        ->and(covOrders_call($w->probe, 'instructionText', new DeliveryAttempt(['instruction' => ['outcome' => 'depot']])))->toBe('Back to depot');
});

test('inputs are read defensively', function () {
    $w = covOrders_daWorld();

    expect(covOrders_call($w->probe, 'pointFrom', ['location' => ['latitude' => '1.5', 'longitude' => '2.5']])->getLat())->toBe(1.5)
        ->and(covOrders_call($w->probe, 'distance', new Point(1, 1), new Place()))->toBeNull()
        ->and(covOrders_call($w->probe, 'time', 'never ever o\'clock'))->toBeNull()
        ->and(covOrders_call($w->probe, 'time', 5))->toBeNull()
        ->and(covOrders_call($w->probe, 'text', ['x'], 5))->toBeNull()
        ->and(covOrders_call($w->probe, 'text', 'abcdefgh', 3))->toBe('abc')
        ->and(covOrders_call($w->probe, 'imageExtension', 'jpeg'))->toBe('jpg')
        ->and(covOrders_call($w->probe, 'stopKey', new DeliveryAttempt()))->toBeNull()
        ->and(covOrders_call($w->probe, 'stopKey', new DeliveryAttempt(['place_uuid' => 'dropoff'])))->toBe('place_dropoff');

    $tmp = tempnam(sys_get_temp_dir(), 'covorders');
    file_put_contents($tmp, 'bytes');
    $upload  = new UploadedFile($tmp, 'noext', null, null, true);
    $attempt = covOrders_daAttempt();
    $proof   = covOrders_call($w->probe, 'storePhoto', $w->order, $attempt, $upload, 'Photo', 'evidence');
    expect($proof->file_uuid)->not->toBeNull()
        ->and(collect(array_keys(covOrders_Recorder::$files))->last())->toEndWith('.jpg')
        ->and(covOrders_call($w->probe, 'storeSignature', $w->order, $attempt, '***', 'Signature'))->toBeNull();
});
