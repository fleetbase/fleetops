<?php

require_once __DIR__ . '/covManifestsHarness.php';

use Fleetbase\FleetOps\Flow\Activity;
use Fleetbase\FleetOps\Models\Manifest;
use Fleetbase\FleetOps\Models\ManifestStop;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\Payload;
use Fleetbase\FleetOps\Support\Manifests\ManifestBuilder;
use Fleetbase\FleetOps\Support\Manifests\ManifestStopSync;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

beforeEach(function () {
    covManifests_Db::boot();
    Carbon::setTestNow('2026-08-05 09:00:00');
    foreach (['pick' => [51.50, -0.10], 'w1p' => [51.51, -0.11], 'drop' => [51.52, -0.12], 'ret' => [51.53, -0.13]] as $uuid => [$lat, $lng]) {
        covManifests_Db::place($uuid, $lat, $lng);
    }
    covManifests_Db::driver();
});

afterEach(function () {
    covManifests_Db::reset();
});

if (!function_exists('covManifests_syncConfig')) {
    /** An order config of the company: started → completed unless a flow is given. */
    function covManifests_syncConfig(string $uuid = 'cfg-1', ?array $flow = null, array $meta = []): void
    {
        $flow ??= [
            'created'    => ['code' => 'created', 'status' => 'Created', 'activities' => ['dispatched']],
            'dispatched' => ['code' => 'dispatched', 'status' => 'Dispatched', 'activities' => ['started']],
            'started'    => ['code' => 'started', 'status' => 'Started', 'activities' => ['completed']],
            'completed'  => ['code' => 'completed', 'status' => 'Completed', 'complete' => true, 'activities' => []],
        ];
        covManifests_Db::insert('order_configs', [
            'uuid'         => $uuid,
            'public_id'    => 'config_' . $uuid,
            'company_uuid' => 'company-1',
            'name'         => 'Config ' . $uuid,
            'namespace'    => 'company:order-config:' . $uuid,
            'key'          => $uuid,
            'flow'         => json_encode($flow),
            'meta'         => json_encode($meta),
            'created_at'   => covManifests_Db::now(),
        ]);
    }

    /** A plain pickup → drop-off order on manifest-1, with one stop per point. */
    function covManifests_syncPlain(string $uuid = 'o1', array $attributes = []): Order
    {
        $order = covManifests_Db::order($uuid, $attributes, ['pickup_uuid' => 'pick', 'dropoff_uuid' => 'drop', 'return_uuid' => 'ret']);
        $i     = ManifestStop::where('manifest_uuid', 'manifest-1')->count();
        foreach (['pickup' => 'pick', 'dropoff' => 'drop', 'return' => 'ret'] as $role => $place) {
            covManifests_Db::stop($uuid . '-' . $role, ++$i, ['order_uuid' => $uuid, 'kind' => 'order_point', 'role' => $role, 'place_uuid' => $place]);
        }

        return $order;
    }

    /** An order with a waypoint between its pickup and drop-off, each with a stop. */
    function covManifests_syncSeveral(string $uuid = 'o1', array $attributes = [], array $waypoint = []): Order
    {
        $order = covManifests_Db::order($uuid, $attributes, ['pickup_uuid' => 'pick', 'dropoff_uuid' => 'drop'], [
            'w-' . $uuid => array_merge(['place_uuid' => 'w1p'], $waypoint),
        ]);
        covManifests_Db::stop($uuid . '-pickup', 1, ['order_uuid' => $uuid, 'kind' => 'order_point', 'role' => 'pickup', 'place_uuid' => 'pick']);
        covManifests_Db::stop($uuid . '-waypoint', 2, ['order_uuid' => $uuid, 'kind' => 'order_point', 'role' => 'waypoint', 'place_uuid' => 'w1p', 'waypoint_uuid' => 'w-' . $uuid]);
        covManifests_Db::stop($uuid . '-dropoff', 3, ['order_uuid' => $uuid, 'kind' => 'order_point', 'role' => 'dropoff', 'place_uuid' => 'drop']);

        return $order;
    }

    function covManifests_syncStatus(string $trackingNumber, string $code, bool $complete): void
    {
        covManifests_Db::insert('tracking_numbers', ['uuid' => $trackingNumber, 'public_id' => 'tn_' . $trackingNumber, 'company_uuid' => 'company-1', 'status_uuid' => 'ts-' . $trackingNumber, 'created_at' => covManifests_Db::now()]);
        covManifests_Db::insert('tracking_statuses', ['uuid' => 'ts-' . $trackingNumber, 'public_id' => 'ts_' . $trackingNumber, 'company_uuid' => 'company-1', 'tracking_number_uuid' => $trackingNumber, 'code' => $code, 'complete' => $complete ? 1 : 0, 'created_at' => covManifests_Db::now()]);
    }
}

if (!class_exists('covManifests_SyncProbe')) {
    /** The sync with the order flow's own service-stop steps recorded instead of run. */
    class covManifests_SyncProbe extends ManifestStopSync
    {
        public Collection $next;
        public ?array $advance = null;
        public array $calls    = [];

        public function __construct()
        {
            $this->next = collect();
        }

        protected function nextActivitiesForServiceStop(Order $order, Payload $payload, array $stop): Collection
        {
            $this->calls[] = ['next', $stop['type']];

            return $this->next;
        }

        protected function setPayloadCurrentServiceStop(Payload $payload, array $stop): ?Fleetbase\FleetOps\Models\Place
        {
            $this->calls[] = ['current', $stop['type']];

            return null;
        }

        protected function updateCurrentServiceStopActivity(Order $order, Activity $activity, $location = null, $proof = null, bool $skipEndpointOrderActivity = false, bool $updateEndpointOrderStatus = true): ?array
        {
            $this->calls[] = ['activity', $activity->get('code')];

            return null;
        }

        protected function advanceCurrentServiceStopDestination(Order $order, Payload $payload): ?array
        {
            $this->calls[] = ['advance'];

            return $this->advance;
        }

        public function run(Order $order, Collection $activities, bool $proof, callable $run): ?array
        {
            return $this->runCompletingStep($order, $activities, $proof, $run);
        }
    }
}

test('an order is finished when its status, or its config\'s terminal codes, say so', function () {
    $sync = ManifestStopSync::make();
    covManifests_syncConfig('cfg-life', [
        'started' => ['code' => 'started', 'activities' => ['done']],
        'done'    => ['code' => 'done', 'complete' => true],
        'voided'  => ['code' => 'voided'],
    ], ['lifecycle' => ['terminal' => ['delivered'], 'canceled' => 'voided', 'completed' => 'done']]);
    $order = fn (string $status, ?string $config = 'cfg-life') => new Order(['status' => $status, 'order_config_uuid' => $config]);

    expect($sync->finishedState($order('cancelled')))->toBe('canceled')
        ->and($sync->finishedState($order('canceled')))->toBe('canceled')
        ->and($sync->finishedState($order('completed')))->toBe('completed')
        ->and($sync->finishedState($order('delivered')))->toBe('completed')
        ->and($sync->finishedState($order('voided')))->toBe('canceled')
        ->and($sync->finishedState($order('started')))->toBeNull()
        ->and($sync->finishedState($order('expired', null)))->toBe('canceled');

    // A config that cannot be read leaves the plain status rules.
    covManifests_Db::$connection->getSchemaBuilder()->drop('order_configs');
    expect($sync->finishedState($order('delivered')))->toBeNull()
        ->and($sync->finishedState($order('expired')))->toBe('canceled');
});

test('a plain order\'s pickup is done once the order moves past started, and an earlier point once a later one is', function () {
    covManifests_Db::manifest();
    $sync    = ManifestStopSync::make();
    $order   = covManifests_syncPlain('o1', ['status' => 'started']);
    $points  = ManifestBuilder::make()->pointsFor($order, true);

    expect($sync->doneKeys($order, $points))->toBe(['pickup:pick' => false, 'dropoff:drop' => false, 'return:ret' => false]);

    $order->status = 'driver_enroute';
    expect($sync->doneKeys($order, $points))->toBe(['pickup:pick' => true, 'dropoff:drop' => false, 'return:ret' => false]);

    $order->status = 'returned';
    expect($sync->doneKeys($order, $points)['return:ret'])->toBeTrue();

    $order->status = 'completed';
    expect(array_values($sync->doneKeys($order, $points)))->toBe([true, true, true]);

    // No payload: nothing is known to be done.
    $bare = new Order(['status' => 'driver_enroute', 'started' => 1]);
    expect($sync->doneKeys($bare, $points))->toBe(['pickup:pick' => false, 'dropoff:drop' => false, 'return:ret' => false]);
});

test('on an order with several stops each point follows the order flow\'s own stop', function () {
    covManifests_Db::manifest();
    $sync  = ManifestStopSync::make();
    $order = covManifests_syncSeveral('o1', [], ['tracking_number_uuid' => 'tn-w']);
    covManifests_syncStatus('tn-w', 'COMPLETED', true);
    $points = ManifestBuilder::make()->pointsFor($order, true);
    // A point the flow does not have.
    $points[] = ['key' => 'dropoff:nowhere', 'kind' => 'order_point', 'role' => 'dropoff', 'place_uuid' => 'nowhere', 'waypoint_uuid' => null, 'planned_duration_s' => null];

    // The waypoint is done, so the pickup before it is too; the drop-off is not.
    expect($sync->doneKeys($order, $points))->toBe(['pickup:pick' => true, 'w:w-o1' => true, 'dropoff:drop' => false, 'dropoff:nowhere' => false]);

    covManifests_Db::$connection->table('payloads')->where('uuid', 'payload-o1')->update(['dropoff_tracking_number_uuid' => 'tn-d']);
    covManifests_syncStatus('tn-d', 'COMPLETED', true);
    expect($sync->doneKeys(Order::where('uuid', 'o1')->first(), $points)['dropoff:drop'])->toBeTrue();
});

test('the stops of an order follow it, on open routes only, once per request', function () {
    covManifests_Db::manifest();
    $sync  = ManifestStopSync::make();
    $order = covManifests_syncPlain('o1', ['status' => 'driver_enroute']);

    expect($sync->syncOrder(new Order()))->toBe(0)
        ->and($sync->syncOrder(covManifests_Db::order('no-stops')))->toBe(0)
        ->and($sync->syncOrder($order))->toBe(1)
        ->and(ManifestStop::where('uuid', 'o1-pickup')->value('status'))->toBe('completed')
        ->and(covManifests_Db::events('stop_status')[0]->source)->toBe('order_flow')
        // Nothing left to complete.
        ->and($sync->syncOrder($order))->toBe(0);

    (new ReflectionProperty(ManifestStopSync::class, 'syncing'))->setValue(null, ['o1' => true]);
    expect($sync->syncOrder($order))->toBe(0);
    (new ReflectionProperty(ManifestStopSync::class, 'syncing'))->setValue(null, []);

    // A route of a past day is history.
    covManifests_Db::manifest(['uuid' => 'old', 'public_id' => 'old', 'scheduled_date' => '2026-08-01']);
    covManifests_Db::stop('old-stop', 1, ['manifest_uuid' => 'old', 'order_uuid' => 'o1', 'kind' => 'order_point', 'role' => 'pickup', 'place_uuid' => 'pick']);
    expect($sync->syncOrder($order))->toBe(0);

    covManifests_Db::$connection->getSchemaBuilder()->drop('payloads');
    covManifests_Db::$connection->table('orders')->update(['status' => 'started']);
    ManifestStop::where('uuid', 'o1-pickup')->update(['status' => 'pending']);
    expect($sync->syncOrder($order))->toBe(0)
        ->and(covManifests_Db::$log->messages('warning'))->toContain('Manifest stops could not follow their order');
});

test('reading a manifest catches up every order on it and completes the route when all is done', function () {
    $manifest = covManifests_Db::manifest(['status' => 'in_progress', 'started_at' => '2026-08-05 08:00:00']);
    covManifests_syncPlain('o1', ['status' => 'completed']);
    covManifests_Db::stop('ghost', 9, ['order_uuid' => 'gone', 'kind' => 'order_point', 'role' => 'dropoff', 'status' => 'completed']);

    ManifestStopSync::make()->syncManifest($manifest);

    expect(ManifestStop::where('order_uuid', 'o1')->pluck('status')->unique()->all())->toBe(['completed'])
        ->and(Manifest::where('uuid', 'manifest-1')->value('status'))->toBe('completed');

    // History is left as it was.
    $old = covManifests_Db::manifest(['uuid' => 'old', 'public_id' => 'old', 'status' => 'active', 'scheduled_date' => '2026-08-01']);
    covManifests_Db::stop('old-stop', 1, ['manifest_uuid' => 'old', 'order_uuid' => 'o1', 'kind' => 'order_point', 'role' => 'pickup', 'place_uuid' => 'pick']);
    ManifestStopSync::make()->syncManifest($old);
    expect(ManifestStop::where('uuid', 'old-stop')->value('status'))->toBe('pending')
        ->and(ManifestStopSync::isHistory(new Manifest(['status' => 'cancelled'])))->toBeTrue()
        ->and(ManifestStopSync::isHistory(new Manifest(['status' => 'in_progress', 'scheduled_date' => '2026-08-01'])))->toBeFalse();
});

test('marking a stop records its change and the route\'s start or finish', function () {
    covManifests_Db::manifest();
    $sync = ManifestStopSync::make();
    covManifests_Db::stop('a', 1);
    covManifests_Db::stop('b', 2);

    $sync->mark(ManifestStop::where('uuid', 'a')->first(), 'arrived', 'driver');
    expect(ManifestStop::where('uuid', 'a')->value('status'))->toBe('arrived')
        ->and(covManifests_Db::events('status')[0]->after)->toBe(['status' => 'in_progress']);

    // Arriving again still stamps it; the same status otherwise does nothing.
    $sync->mark(ManifestStop::where('uuid', 'a')->first(), 'arrived', 'driver');
    $count = count(covManifests_Db::events());
    $sync->mark(ManifestStop::where('uuid', 'b')->first(), 'pending', 'driver');
    expect(count(covManifests_Db::events()))->toBe($count);

    $sync->mark(ManifestStop::where('uuid', 'b')->first(), 'skipped', 'dispatch');
    $sync->mark(ManifestStop::where('uuid', 'b')->first(), 'pending', 'dispatch');
    expect(ManifestStop::where('uuid', 'b')->value('status'))->toBe('pending');
    $sync->mark(ManifestStop::where('uuid', 'b')->first(), 'skipped', 'dispatch');
    $sync->mark(ManifestStop::where('uuid', 'a')->first(), 'completed', 'driver');

    expect(Manifest::where('uuid', 'manifest-1')->value('status'))->toBe('completed')
        ->and(end(covManifests_Db::events('status'))->after)->toBe(['status' => 'completed'])
        ->and(array_map(fn ($e) => $e->after['status'], covManifests_Db::events('stop_status')))->toBe(['arrived', 'skipped', 'pending', 'skipped', 'completed']);

    $loose = covManifests_Db::stop('loose', 1, ['manifest_uuid' => 'gone']);
    $sync->mark($loose, 'skipped', 'driver');
    expect($loose->status)->toBe('skipped');
});

test('nothing is worked at an order\'s point until dispatch sends it', function () {
    covManifests_Db::manifest();
    $sync = ManifestStopSync::make();
    covManifests_syncPlain('o1', ['status' => 'created', 'started' => 0, 'dispatched' => 0]);
    $stop = ManifestStop::where('uuid', 'o1-pickup')->first();
    covManifests_Db::asDriver(null);

    [$same, $refusal] = $sync->applyStopStatus($stop, 'arrived');
    expect($same->status)->toBe('pending')
        ->and($refusal)->toBe(['code' => 'order_not_dispatched', 'error' => 'Order order_o1 has not been dispatched yet. Its waypoints can be worked once dispatch sends it.', 'order_id' => 'order_o1']);

    // An order that is gone, or no longer held, is not.
    expect($sync->notDispatchedRefusal(covManifests_Db::stop('x', 9, ['order_uuid' => 'gone']), 'arrived'))->toBeNull();

    // A canceled order's point may still be skipped.
    covManifests_Db::order('trashed', ['status' => 'created', 'started' => 0, 'dispatched' => 0], null);
    covManifests_Db::$connection->table('orders')->where('uuid', 'trashed')->update(['deleted_at' => '2026-08-05 08:00:00']);
    expect($sync->notDispatchedRefusal(covManifests_Db::stop('t', 10, ['order_uuid' => 'trashed']), 'skipped'))->toBeNull()
        ->and($sync->notDispatchedRefusal(covManifests_Db::stop('t2', 11, ['order_uuid' => 'trashed']), 'arrived'))->not->toBeNull();

    // A type of order that is never dispatched is not held.
    covManifests_syncConfig('cfg-nodispatch', null, ['lifecycle' => ['dispatch' => false]]);
    covManifests_Db::$connection->table('orders')->where('uuid', 'o1')->update(['order_config_uuid' => 'cfg-nodispatch']);
    expect($sync->notDispatchedRefusal($stop, 'arrived'))->toBeNull();

    covManifests_Db::$connection->table('orders')->where('uuid', 'o1')->update(['dispatched' => 1, 'order_config_uuid' => null]);
    expect($sync->notDispatchedRefusal($stop, 'arrived'))->toBeNull();
});

test('completing a stop the order flow has not finished says why it cannot', function () {
    covManifests_Db::manifest();
    $sync = ManifestStopSync::make();

    // Canceled.
    covManifests_syncPlain('c', ['status' => 'canceled']);
    expect($sync->applyStopStatus(ManifestStop::where('uuid', 'c-dropoff')->first(), 'completed', 'driver')[1]['code'])->toBe('order_canceled');
    covManifests_syncPlain('t');
    covManifests_Db::$connection->table('orders')->where('uuid', 't')->update(['deleted_at' => '2026-08-05 08:00:00']);
    expect($sync->applyStopStatus(ManifestStop::where('uuid', 't-dropoff')->first(), 'completed', 'driver')[1]['code'])->toBe('order_canceled');

    // Not started.
    covManifests_syncPlain('ns', ['status' => 'dispatched', 'started' => 0]);
    expect($sync->applyStopStatus(ManifestStop::where('uuid', 'ns-dropoff')->first(), 'completed', 'driver')[1])
        ->toBe(['code' => 'order_not_started', 'error' => 'Start order order_ns before completing its waypoints.', 'order_id' => 'order_ns']);

    // Several stops: the pickup first.
    covManifests_syncSeveral('sv');
    expect($sync->applyStopStatus(ManifestStop::where('uuid', 'sv-dropoff')->first(), 'completed', 'driver')[1]['code'])->toBe('pickup_first');

    // A plain order with no config of its own and none for the company: the drop-off has no step to run.
    covManifests_syncPlain('nc');
    [$stop, $refusal] = $sync->applyStopStatus(ManifestStop::where('uuid', 'nc-dropoff')->first(), 'completed', 'driver');
    expect($refusal)->toBeNull()->and($stop->status)->toBe('completed');

    // Its pickup carries no step either.
    [$stop, $refusal] = $sync->applyStopStatus(ManifestStop::where('uuid', 'nc-pickup')->first(), 'completed', 'driver');
    expect($refusal)->toBeNull()->and($stop->status)->toBe('completed');
});

test('a point the order already finished, or no longer has, simply completes', function () {
    covManifests_Db::manifest();
    $sync = ManifestStopSync::make();

    covManifests_syncPlain('done', ['status' => 'completed']);
    expect($sync->applyStopStatus(ManifestStop::where('uuid', 'done-dropoff')->first(), 'completed', 'driver')[1])->toBeNull();

    covManifests_syncPlain('moved', ['status' => 'driver_enroute']);
    ManifestStop::where('uuid', 'moved-dropoff')->update(['place_uuid' => 'elsewhere']);
    expect($sync->applyStopStatus(ManifestStop::where('uuid', 'moved-dropoff')->first(), 'completed', 'driver')[1])->toBeNull()
        ->and($sync->applyStopStatus(ManifestStop::where('uuid', 'moved-pickup')->first(), 'completed', 'driver')[1])->toBeNull();

    $gone = covManifests_Db::stop('gone', 20, ['order_uuid' => 'nobody', 'kind' => 'order_point', 'role' => 'dropoff']);
    expect($sync->applyStopStatus($gone, 'completed', 'driver')[0]->status)->toBe('completed');

    // A stop with no order is just marked.
    $fuel = covManifests_Db::stop('fuel', 21, ['kind' => 'fuel']);
    expect($sync->applyStopStatus($fuel, 'skipped', 'driver')[0]->status)->toBe('skipped');
});

test('completing a plain order\'s drop-off runs the order\'s completing step', function () {
    covManifests_Db::manifest();
    covManifests_syncConfig();
    covManifests_syncPlain('o1', ['status' => 'started', 'order_config_uuid' => 'cfg-1', 'tracking_number_uuid' => 'tn-o1']);
    covManifests_Db::insert('entities', ['uuid' => 'parcel', 'public_id' => 'entity_parcel', 'company_uuid' => 'company-1', 'payload_uuid' => 'payload-o1', 'tracking_number_uuid' => 'tn-parcel', 'created_at' => covManifests_Db::now()]);
    covManifests_Db::$connection->table('drivers')->update(['current_job_uuid' => 'o1']);
    $completed = [];
    app('events')->listen(Fleetbase\FleetOps\Events\OrderCompleted::class, function ($event) use (&$completed) {
        $completed[] = $event->modelUuid;
    });

    [$stop, $refusal] = ManifestStopSync::make()->applyStopStatus(ManifestStop::where('uuid', 'o1-dropoff')->first(), 'completed', 'driver');

    expect($refusal)->toBeNull()
        ->and($stop->status)->toBe('completed')
        ->and(Order::where('uuid', 'o1')->value('status'))->toBe('completed')
        ->and(covManifests_Db::$connection->table('tracking_statuses')->pluck('tracking_number_uuid')->sort()->values()->all())->toBe(['tn-o1', 'tn-parcel'])
        ->and(covManifests_Db::$connection->table('drivers')->value('current_job_uuid'))->toBeNull()
        ->and($completed)->toBe(['o1'])
        // The rest of the order's stops followed.
        ->and(ManifestStop::where('uuid', 'o1-pickup')->value('status'))->toBe('completed');
});

test('the order\'s next step decides whether a point can be completed from its stop', function () {
    covManifests_syncConfig();
    covManifests_Db::manifest();
    $order = covManifests_syncPlain('o1', ['order_config_uuid' => 'cfg-1']);
    $probe = new covManifests_SyncProbe();
    $ran   = 0;
    $run   = function () use (&$ran) {
        $ran++;
    };
    $step = fn (array $attributes) => new Activity(array_merge(['code' => 'completed', 'status' => 'Completed', 'complete' => true], $attributes));

    expect($probe->run($order, collect(), false, $run))->toBe(['code' => 'order_flow_required', 'error' => 'Order order_o1 has no step that completes this waypoint.', 'order_id' => 'order_o1'])
        ->and($probe->run($order, collect([new Activity(['code' => 'inspect', 'status' => 'Inspect the load'])]), false, $run))
        ->toBe(['code' => 'order_flow_required', 'error' => 'Order order_o1 has a step to do first: Inspect the load.', 'order_id' => 'order_o1', 'next_activity' => 'inspect'])
        ->and($probe->run($order, collect([new Activity(['code' => 'scan'])]), false, $run)['error'])->toBe('Order order_o1 has a step to do first: scan.')
        ->and($probe->run($order, collect([$step([])]), true, $run)['code'])->toBe('proof_required')
        ->and($probe->run($order, collect([$step(['require_pod' => true])]), false, $run)['code'])->toBe('proof_required')
        ->and($probe->run($order, collect([$step(['pod_required' => 'true'])]), false, $run)['code'])->toBe('proof_required');

    $order->pod_required = 1;
    expect($probe->run($order, collect([$step([])]), false, $run)['next_activity'])->toBe('completed');
    $order->pod_required = 0;

    // The config refuses: the order already finished.
    $order->status = 'completed';
    expect($probe->run($order, collect([$step([])]), false, $run))->toBe(['code' => 'order_flow_refused', 'error' => 'This order has already finished.', 'order_id' => 'order_o1', 'next_activity' => 'completed']);
    $order->status = 'started';

    expect($probe->run($order, collect([$step([])]), false, function () {
        throw new RuntimeException('tracking down');
    }))->toBe(['code' => 'order_flow_failed', 'error' => 'Order order_o1 could not be updated: tracking down', 'order_id' => 'order_o1'])
        ->and(covManifests_Db::$log->messages('warning'))->toContain('Completing an order point from its manifest stop failed')
        ->and($probe->run($order, collect([$step([])]), false, $run))->toBeNull()
        ->and($ran)->toBe(1);

    // An order with no config at all runs the step without asking one.
    $free = covManifests_syncPlain('o2');
    expect($probe->run($free, collect([$step([])]), false, $run))->toBeNull()->and($ran)->toBe(2);
});

test('on an order with several stops completing a point runs the flow\'s step at that stop', function () {
    covManifests_Db::manifest();
    covManifests_syncConfig();
    $probe = new covManifests_SyncProbe();
    app()->instance(ManifestStopSync::class, $probe);
    $order = covManifests_syncSeveral('o1', ['order_config_uuid' => 'cfg-1', 'tracking_number_uuid' => 'tn-o1']);
    covManifests_Db::$connection->table('payloads')->update(['pickup_tracking_number_uuid' => 'tn-p']);
    covManifests_syncStatus('tn-p', 'COMPLETED', true);

    // The next stop is still to go: the order stays open.
    $probe->next      = collect([new Activity(['code' => 'completed', 'status' => 'Completed', 'complete' => true])]);
    $probe->advance   = ['type' => 'dropoff'];
    [$stop, $refusal] = ManifestStopSync::make()->applyStopStatus(ManifestStop::where('uuid', 'o1-waypoint')->first(), 'completed', 'driver');
    expect($refusal)->toBeNull()
        ->and($probe->calls)->toBe([['next', 'waypoint'], ['current', 'waypoint'], ['activity', 'completed'], ['advance']])
        ->and(Order::where('uuid', 'o1')->value('status'))->toBe('started');

    // The last stop: the order completes.
    $probe->calls   = [];
    $probe->advance = null;
    $refusal        = $probe->applyStopStatus(ManifestStop::where('uuid', 'o1-dropoff')->first(), 'completed', 'driver')[1];
    expect($refusal)->toBeNull()
        ->and(array_column($probe->calls, 0))->toBe(['next', 'current', 'activity', 'advance'])
        ->and(Order::where('uuid', 'o1')->value('status'))->toBe('completed');

    // A point the flow has no stop for: nothing to run.
    covManifests_syncSeveral('o2', ['tracking_number_uuid' => 'tn-o2']);
    covManifests_Db::$connection->table('payloads')->where('uuid', 'payload-o2')->update(['pickup_tracking_number_uuid' => 'tn-p']);
    ManifestStop::where('uuid', 'o2-waypoint')->update(['waypoint_uuid' => 'w-elsewhere']);
    covManifests_Db::insert('waypoints', ['uuid' => 'w-elsewhere', 'public_id' => 'waypoint_elsewhere', 'company_uuid' => 'company-1', 'payload_uuid' => 'payload-o2', 'place_uuid' => 'no-such-place', 'order' => 5]);
    $probe->calls = [];
    expect($probe->applyStopStatus(ManifestStop::where('uuid', 'o2-waypoint')->first(), 'completed', 'driver')[1])->toBeNull()
        ->and($probe->calls)->toBe([]);
});
