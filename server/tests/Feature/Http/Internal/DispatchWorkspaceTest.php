<?php

require_once __DIR__ . '/../../../Coverage/Manifests/covManifestsHarness.php';

use Fleetbase\FleetOps\Http\Controllers\Api\v1\ManifestController as DriverManifestController;
use Fleetbase\FleetOps\Http\Controllers\Internal\v1\ManifestController;
use Fleetbase\FleetOps\Http\Controllers\Internal\v1\OrchestrationController;
use Fleetbase\FleetOps\Http\Controllers\Internal\v1\OrderController;
use Fleetbase\FleetOps\Http\Controllers\Internal\v1\OrderManifestController;
use Fleetbase\FleetOps\Jobs\NotifyBulkAssignedDriver;
use Fleetbase\FleetOps\Jobs\PublishScheduledManifest;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Manifest;
use Fleetbase\FleetOps\Models\ManifestStop;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Notifications\ManifestPublished;
use Fleetbase\FleetOps\Observers\ManifestOrderObserver;
use Fleetbase\FleetOps\Orchestration\Engines\GreedyOrchestrationEngine;
use Fleetbase\FleetOps\Orchestration\OrchestrationEngineRegistry;
use Fleetbase\FleetOps\Support\Dispatch\ManifestPublisher;
use Fleetbase\FleetOps\Support\Dispatch\RouteReassignment;
use Fleetbase\FleetOps\Support\Manifests\ManifestBuilder;
use Fleetbase\TestSupport\DispatchRecorder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * The Dispatch workspace's server flow on the manifests harness: plan tomorrow's orders,
 * commit the plan as a draft dated tomorrow, publish it to the driver (now or later), move
 * orders between drivers' routes from the console's entry points, and put a late order on
 * a route that is under way where it fits best.
 *
 * Today is 5 August 2026. Driver one (van one) and driver two (van two) work in London.
 */
beforeEach(function () {
    covManifests_Db::boot();
    Carbon::setTestNow('2026-08-05 09:00:00');
    session(['company' => 'company-1', 'user' => 'user-dispatch']);
    DispatchRecorder::$dispatched = [];

    // As the service provider wires it (ManifestHooks): stops follow their orders on save.
    Order::observe(ManifestOrderObserver::class);

    covManifests_Db::$connection->getSchemaBuilder()->create('orchestration_runs', function ($table) {
        $table->increments('id');
        foreach (['uuid', 'public_id', 'company_uuid', 'created_by_uuid', 'mode', 'engine', 'scheduled_date', 'order_ids', 'assignments', 'unassigned', 'unassigned_reasons', 'summary', 'manifest_ids', 'committed_at'] as $column) {
            $table->string($column)->nullable();
        }
        $table->timestamps();
        $table->timestamp('deleted_at')->nullable();
    });

    covManifests_Db::driver(['vehicle_uuid' => 'v-1']);
    covManifests_Db::driver(['uuid' => 'driver-2', 'public_id' => 'driver_two', 'user_uuid' => 'user-2', 'vehicle_uuid' => 'v-2', 'location' => covManifests_Db::wkb(51.60, -0.30)], ['uuid' => 'user-2', 'public_id' => 'user_two', 'name' => 'Sam Second']);
    covManifests_Db::insert('vehicles', ['uuid' => 'v-1', 'public_id' => 'vehicle_one', 'company_uuid' => 'company-1', 'location' => covManifests_Db::wkb(51.50, -0.12), 'created_at' => covManifests_Db::now()]);
    covManifests_Db::insert('vehicles', ['uuid' => 'v-2', 'public_id' => 'vehicle_two', 'company_uuid' => 'company-1', 'location' => covManifests_Db::wkb(51.60, -0.30), 'created_at' => covManifests_Db::now()]);
});

afterEach(function () {
    covManifests_Db::reset();
});

if (!function_exists('dispatchWs_order')) {
    /** An order with a drop-off (and a pickup when asked), held by nobody unless said. */
    function dispatchWs_order(string $key, float $lat, float $lng, ?string $scheduledAt, array $attributes = [], bool $pickup = false): Order
    {
        covManifests_Db::place('drop-' . $key, $lat, $lng);
        $payload = ['dropoff_uuid' => 'drop-' . $key];
        if ($pickup) {
            covManifests_Db::place('pick-' . $key, $lat - 0.005, $lng);
            $payload['pickup_uuid'] = 'pick-' . $key;
        }

        return covManifests_Db::order($key, array_merge([
            'driver_assigned_uuid' => null,
            'status'               => 'created',
            'started'              => 0,
            'dispatched'           => 0,
            'scheduled_at'         => $scheduledAt,
        ], $attributes), $payload);
    }

    /** A route for a driver on a day, its stops built from the orders the driver holds. */
    function dispatchWs_route(string $uuid, string $driver, array $orders, string $status = 'published', string $day = '2026-08-05'): Manifest
    {
        covManifests_Db::manifest(['uuid' => $uuid, 'public_id' => str_replace('-', '_', $uuid), 'driver_uuid' => $driver, 'vehicle_uuid' => $driver === 'driver-1' ? 'v-1' : 'v-2', 'status' => $status, 'scheduled_date' => $day, 'published_at' => $status === 'draft' ? null : '2026-08-05 06:00:00']);
        foreach ($orders as $key) {
            Order::withoutEvents(fn () => Order::where('uuid', $key)->update(['driver_assigned_uuid' => $driver, 'vehicle_assigned_uuid' => $driver === 'driver-1' ? 'v-1' : 'v-2']));
            ManifestBuilder::make()->placeOrder(Order::where('uuid', $key)->first());
        }

        return Manifest::where('uuid', $uuid)->first();
    }

    /** Order keys of a route's stops in sequence (one per stop). */
    function dispatchWs_stops(string $manifestUuid): array
    {
        return ManifestStop::where('manifest_uuid', $manifestUuid)->orderBy('sequence')->get()->map(fn ($stop) => ($stop->order_uuid ?? $stop->kind) . ($stop->role === 'pickup' ? ':pickup' : ''))->all();
    }

    function dispatchWs_orchestrator(): OrchestrationController
    {
        $registry = new OrchestrationEngineRegistry();
        $registry->register(new GreedyOrchestrationEngine());

        return new class($registry) extends OrchestrationController {
            protected function orchestratorEngineSetting(): string
            {
                return 'greedy';
            }
        };
    }

    function dispatchWs_body($response): array
    {
        return [$response->getStatusCode(), $response->getData(true)];
    }

    function dispatchWs_jobs(string $class): array
    {
        return array_values(array_map(fn ($entry) => $entry['arguments'], array_filter(DispatchRecorder::$dispatched, fn ($entry) => $entry['job'] === $class)));
    }
}

test('a dispatcher plans tomorrow, commits it as a draft dated tomorrow, and the driver sees it once published', function () {
    dispatchWs_order('o1', 51.51, -0.12, '2026-08-06 09:00:00');
    dispatchWs_order('o2', 51.52, -0.12, '2026-08-06 10:30:00');
    // Another day, and a canceled order: neither is in tomorrow's plan.
    dispatchWs_order('o3', 51.53, -0.12, '2026-08-07 09:00:00');
    dispatchWs_order('o4', 51.54, -0.12, '2026-08-06 09:00:00', ['status' => 'canceled']);

    $controller = dispatchWs_orchestrator();

    // Without a scope nothing is planned.
    [$status, $body] = dispatchWs_body($controller->run(Request::create('/run', 'POST', ['mode' => 'allocate'])));
    expect($status)->toBe(422)->and($body['error'])->toContain('order_ids or a scheduled_date');

    [$status, $plan] = dispatchWs_body($controller->run(Request::create('/run', 'POST', [
        'mode'           => 'allocate',
        'scheduled_date' => '2026-08-06',
        'vehicle_ids'    => ['vehicle_one'],
        'options'        => ['engine' => 'greedy', 'allow_multi_order' => false],
    ])));

    // One van, greedy single-order allocation: one order is placed, the other comes back with why, van by van.
    $reason = [
        'reason'  => 'no_available_vehicle',
        'message' => 'The only vehicle doesn\'t fit: vehicle_one already has its one order.',
        'details' => [[
            'vehicle_id'    => 'vehicle_one',
            'driver_id'     => 'driver_one',
            'vehicle_label' => 'vehicle_one',
            'driver_name'   => 'Dana Driver',
            'reason'        => 'single_order_limit',
            'message'       => 'vehicle_one (Dana Driver): already has its one order (one order per vehicle)',
        ]],
    ];
    expect($status)->toBe(200)
        ->and(array_column($plan['assignments'], 'order_id'))->toBe(['order_o1'])
        ->and($plan['unassigned_reasons'])->toBe(['order_o2' => $reason])
        ->and($plan['scheduled_date'])->toBe('2026-08-06')
        ->and($plan['plan_run_id'])->toStartWith('plan_');

    $run = covManifests_Db::$connection->table('orchestration_runs')->first();
    expect($run->public_id)->toBe($plan['plan_run_id'])
        ->and($run->engine)->toBe('greedy')
        ->and(json_decode($run->order_ids, true))->toEqualCanonicalizing(['order_o1', 'order_o2'])
        ->and(json_decode($run->unassigned_reasons, true))->toBe(['order_o2' => $reason])
        ->and($run->created_by_uuid)->toBe('user-dispatch');

    // order_statuses narrows the scope; an unplannable status and a day that does not exist are refused.
    expect(dispatchWs_body($controller->run(Request::create('/run', 'POST', ['mode' => 'allocate', 'scheduled_date' => '2026-08-06', 'order_statuses' => ['dispatched']])))[1]['message'])->toBe('No orders found for the given criteria.')
        ->and($controller->run(Request::create('/run', 'POST', ['mode' => 'allocate', 'scheduled_date' => '2026-08-06', 'order_statuses' => ['canceled']]))->getStatusCode())->toBe(422)
        ->and($controller->run(Request::create('/run', 'POST', ['mode' => 'allocate', 'scheduled_date' => '2026-02-30']))->getStatusCode())->toBe(422);

    [$status, $committed] = dispatchWs_body($controller->commit(Request::create('/commit', 'POST', [
        'assignments'    => $plan['assignments'],
        'scheduled_date' => '2026-08-06',
        'plan_run_id'    => $plan['plan_run_id'],
    ])));

    $manifest = Manifest::where('public_id', $committed['manifests'][0])->first();
    expect($status)->toBe(200)
        ->and($committed['scheduled_date'])->toBe('2026-08-06')
        ->and($committed['published'])->toBe([])
        ->and($manifest->status)->toBe('draft')
        ->and($manifest->scheduled_date->toDateString())->toBe('2026-08-06')
        ->and(dispatchWs_stops($manifest->uuid))->toBe(['o1'])
        ->and(Order::where('uuid', 'o1')->first()->scheduled_at?->format('Y-m-d H:i'))->toBe('2026-08-06 09:00')
        ->and(covManifests_Db::$connection->table('orchestration_runs')->value('committed_at'))->not->toBeNull();

    // The organisation's key (the API that committed it) reads the draft; the driver's app does not see it.
    $driverApi = new DriverManifestController();
    expect($driverApi->forDriver(new Request(), 'driver_one')->collection)->toHaveCount(1);
    covManifests_Db::asDriver(Driver::where('uuid', 'driver-1')->first());
    expect($driverApi->forDriver(new Request(), 'driver_one')->collection)->toHaveCount(0)
        ->and($driverApi->show($manifest->public_id)->getStatusCode())->toBe(404);
    covManifests_Db::asDispatch();

    // Publishing releases it, once, and tells the driver.
    [$status, $published] = dispatchWs_body((new ManifestController())->publish(new Request(), $manifest->public_id));
    expect($status)->toBe(200)
        ->and($published['manifest']['status'])->toBe('published')
        ->and((new ManifestController())->publish(new Request(), $manifest->public_id)->getStatusCode())->toBe(422);
    covManifests_Db::asDriver(Driver::where('uuid', 'driver-1')->first());
    expect($driverApi->forDriver(new Request(), 'driver_one')->collection)->toHaveCount(1)
        ->and(covManifests_Db::$notified[0]['notification'])->toBeInstanceOf(ManifestPublished::class)
        ->and(covManifests_Db::$notified[0]['notifiable']->uuid)->toBe('driver-1')
        ->and(end(covManifests_Db::events('status'))->after)->toBe(['status' => 'published'])
        ->and(dispatchWs_jobs(NotifyBulkAssignedDriver::class))->toBe([[['o1'], 'driver-1']]);
    covManifests_Db::asDispatch();

    // The driver working a stop starts the route.
    ManifestStop::where('manifest_uuid', $manifest->uuid)->first()->markArrived();
    expect(Manifest::where('uuid', $manifest->uuid)->value('status'))->toBe('in_progress');
});

test('a commit can publish now or book a publish; dates and times that cannot be read are refused', function () {
    dispatchWs_order('o1', 51.51, -0.12, null);
    dispatchWs_order('o2', 51.52, -0.12, null);
    $controller = dispatchWs_orchestrator();

    [, $now] = dispatchWs_body($controller->commit(Request::create('/commit', 'POST', [
        'assignments'    => [['order_id' => 'order_o1', 'vehicle_id' => 'vehicle_one', 'driver_id' => 'driver_one', 'sequence' => 1, 'arrival' => Carbon::parse('2026-08-06 08:15:00')->timestamp]],
        'scheduled_date' => '2026-08-06',
        'publish'        => true,
    ])));
    expect($now['published'])->toBe($now['manifests'])
        ->and(Manifest::where('public_id', $now['manifests'][0])->value('status'))->toBe('published')
        // An order with no time takes its planned arrival on the plan's day.
        ->and(Order::where('uuid', 'o1')->first()->scheduled_at?->format('Y-m-d H:i'))->toBe('2026-08-06 08:15');

    [, $later] = dispatchWs_body($controller->commit(Request::create('/commit', 'POST', [
        'assignments'    => [['order_id' => 'order_o2', 'vehicle_id' => 'vehicle_two', 'driver_id' => 'driver_two', 'sequence' => 1]],
        'scheduled_date' => '2026-08-07',
        'publish_at'     => '2026-08-07T05:00:00+00:00',
    ])));
    $booked = Manifest::where('public_id', $later['manifests'][0])->first();
    expect($later['scheduled'])->toBe([$booked->public_id])
        ->and($booked->status)->toBe('draft')
        ->and($booked->publish_at->toIso8601String())->toBe('2026-08-07T05:00:00+00:00')
        ->and(Order::where('uuid', 'o2')->first()->scheduled_at?->format('Y-m-d H:i'))->toBe('2026-08-07 00:00')
        ->and(dispatchWs_jobs(PublishScheduledManifest::class))->toBe([[$booked->uuid, '2026-08-07T05:00:00+00:00']]);

    expect($controller->commit(Request::create('/commit', 'POST', ['assignments' => [['order_id' => 'order_o2']], 'scheduled_date' => 'tomorrow']))->getStatusCode())->toBe(422)
        ->and($controller->commit(Request::create('/commit', 'POST', ['assignments' => [['order_id' => 'order_o2']], 'publish_at' => 'not a time']))->getStatusCode())->toBe(422);
});

test('a booked publish runs at its time and a stale booking does nothing', function () {
    dispatchWs_order('o1', 51.51, -0.12, '2026-08-06 09:00:00');
    dispatchWs_route('manifest-m', 'driver-1', ['o1'], 'draft', '2026-08-06');
    $controller = new ManifestController();

    [$status, $booked] = dispatchWs_body($controller->publish(new Request(['publish_at' => '2026-08-06 05:00:00']), 'manifest_m'));
    $job               = new PublishScheduledManifest('manifest-m', Manifest::where('uuid', 'manifest-m')->first()->publish_at->toIso8601String());
    expect($status)->toBe(200)->and($booked['manifest']['status'])->toBe('draft');

    // Too early: nothing happens.
    $job->handle(app(ManifestPublisher::class));
    expect(Manifest::where('uuid', 'manifest-m')->value('status'))->toBe('draft');

    // Booked again for later: the first job is stale.
    Carbon::setTestNow('2026-08-06 05:30:00');
    $controller->publish(new Request(['publish_at' => '2026-08-06 06:00:00']), 'manifest_m');
    $job->handle(app(ManifestPublisher::class));
    expect(Manifest::where('uuid', 'manifest-m')->value('status'))->toBe('draft');

    // The current booking, once due, publishes; a manifest that is gone is nothing to do.
    Carbon::setTestNow('2026-08-06 06:00:01');
    (new PublishScheduledManifest('manifest-m', Manifest::where('uuid', 'manifest-m')->first()->publish_at->toIso8601String()))->handle(app(ManifestPublisher::class));
    (new PublishScheduledManifest('manifest-gone', '2026-08-06T06:00:00+00:00'))->handle(app(ManifestPublisher::class));
    $manifest = Manifest::where('uuid', 'manifest-m')->first();
    expect($manifest->status)->toBe('published')
        ->and($manifest->publish_at)->toBeNull()
        ->and(end(covManifests_Db::events('status'))->source)->toBe('system');

    expect($controller->publish(new Request(['publish_at' => 'soon']), 'manifest_m')->getStatusCode())->toBe(422)
        ->and(dispatchWs_body($controller->publish(new Request(['publish_at' => '2026-08-07 06:00:00']), 'manifest_m'))[1]['error'])->toContain('this route is published');
});

test('publishing a day publishes its drafts and says what it skipped; a push that fails does not undo it', function () {
    foreach (['o1', 'o2', 'o3'] as $i => $key) {
        dispatchWs_order($key, 51.51 + $i / 100, -0.12, '2026-08-06 09:00:00');
    }
    dispatchWs_route('manifest-a', 'driver-1', ['o1'], 'draft', '2026-08-06');
    dispatchWs_route('manifest-b', 'driver-2', ['o2'], 'draft', '2026-08-06');
    dispatchWs_route('manifest-c', 'driver-2', ['o3'], 'active', '2026-08-07');
    // A driverless draft publishes without telling anyone.
    covManifests_Db::manifest(['uuid' => 'manifest-x', 'public_id' => 'manifest_x', 'driver_uuid' => null, 'status' => 'draft', 'scheduled_date' => '2026-08-06']);

    $controller = new ManifestController();
    expect(dispatchWs_body($controller->publishMany(new Request(['scheduled_date' => '2026-08-06'])))[1])->toBe(['published' => ['manifest_a', 'manifest_b', 'manifest_x'], 'scheduled' => [], 'skipped' => []])
        ->and(dispatchWs_body($controller->publishMany(new Request(['ids' => ['manifest_c'], 'publish_at' => '2026-08-05 08:00:00'])))[1])->toBe(['published' => [], 'scheduled' => [], 'skipped' => [['id' => 'manifest_c', 'status' => 'active']]])
        ->and(count(covManifests_Db::$notified))->toBe(2);

    covManifests_Db::manifest(['uuid' => 'manifest-d', 'public_id' => 'manifest_d', 'status' => 'draft', 'scheduled_date' => '2026-08-08']);
    covManifests_Db::manifest(['uuid' => 'manifest-e', 'public_id' => 'manifest_e', 'status' => 'draft', 'scheduled_date' => '2026-08-09']);
    covManifests_Db::manifest(['uuid' => 'manifest-f', 'public_id' => 'manifest_f', 'status' => 'draft', 'scheduled_date' => '2026-08-10']);
    expect(dispatchWs_body($controller->publishMany(new Request(['ids' => ['manifest_d'], 'publish_at' => '2026-08-08 05:00:00'])))[1]['scheduled'])->toBe(['manifest_d'])
        // A booking for a time already past publishes at once.
        ->and(dispatchWs_body($controller->publishMany(new Request(['ids' => ['manifest_e'], 'publish_at' => '2026-08-05 08:00:00'])))[1]['published'])->toBe(['manifest_e']);

    covManifests_Db::fakeNotifications(new RuntimeException('push down'));
    expect(dispatchWs_body($controller->publishMany(new Request(['ids' => ['manifest_f']])))[1]['published'])->toBe(['manifest_f'])
        ->and(covManifests_Db::$log->messages('warning'))->toContain('Unable to notify driver of published route');

    expect($controller->publishMany(new Request())->getStatusCode())->toBe(422)
        ->and($controller->publishMany(new Request(['scheduled_date' => '06/08/2026']))->getStatusCode())->toBe(422)
        ->and($controller->publishMany(new Request(['ids' => ['manifest_a'], 'publish_at' => 'later']))->getStatusCode())->toBe(422);
});

test('moving an order to another driver moves its stops between their routes, from every console entry point', function () {
    foreach (['o1', 'o2', 'o3', 'o4'] as $i => $key) {
        dispatchWs_order($key, 51.51 + $i / 100, -0.12, '2026-08-05 09:00:00', [], $key === 'o2');
    }
    dispatchWs_route('manifest-a', 'driver-1', ['o1', 'o2', 'o3']);
    dispatchWs_route('manifest-b', 'driver-2', ['o4']);
    expect(dispatchWs_stops('manifest-a'))->toBe(['o1', 'o2:pickup', 'o2', 'o3']);

    // Bulk assign: o2's pickup and drop-off go to driver two's route for the day.
    $orders = new OrderController();
    expect($orders->bulkAssignDriver(Request::create('/x', 'PATCH', ['ids' => ['o2'], 'driver' => 'driver-2']))->getData(true)['count'])->toBe(1)
        ->and(dispatchWs_stops('manifest-a'))->toBe(['o1', 'o3'])
        ->and(dispatchWs_stops('manifest-b'))->toBe(['o4', 'o2:pickup', 'o2'])
        ->and(Order::where('uuid', 'o2')->first()->only(['driver_assigned_uuid', 'vehicle_assigned_uuid', 'manifest_uuid']))->toBe(['driver_assigned_uuid' => 'driver-2', 'vehicle_assigned_uuid' => 'v-2', 'manifest_uuid' => 'manifest-b'])
        ->and(Manifest::where('uuid', 'manifest-a')->value('stop_count'))->toBe(2)
        ->and(array_map(fn ($event) => [$event->manifest_uuid, $event->type], array_slice(covManifests_Db::events(), -3)))->toBe([
            ['manifest-a', 'stop_removed'], ['manifest-b', 'stop_added'], ['manifest-b', 'stop_added'],
        ]);

    // Assigning an order to the driver it already has changes nothing.
    $before = count(covManifests_Db::events());
    $orders->bulkAssignDriver(Request::create('/x', 'PATCH', ['ids' => ['o1'], 'driver' => 'driver-1', 'silent' => true]));
    expect(count(covManifests_Db::events()))->toBe($before);

    // The Scheduler: o3 dragged to driver two.
    $orders->scheduleOrder(Request::create('/x', 'PATCH', ['order' => 'o3', 'driver_id' => 'driver_two', 'scheduled_at' => '2026-08-05 13:00:00']));
    expect(dispatchWs_stops('manifest-a'))->toBe(['o1'])
        ->and(dispatchWs_stops('manifest-b'))->toBe(['o4', 'o2:pickup', 'o2', 'o3']);

    // Dragged to another day: it goes to the driver's route for that day, made when there is none.
    $orders->scheduleOrder(Request::create('/x', 'PATCH', ['order' => 'o3', 'scheduled_at' => '2026-08-07 13:00:00']));
    $later = Manifest::where('driver_uuid', 'driver-2')->whereDate('scheduled_date', '2026-08-07')->first();
    expect(dispatchWs_stops('manifest-b'))->toBe(['o4', 'o2:pickup', 'o2'])
        ->and($later->status)->toBe('published')
        ->and(dispatchWs_stops($later->uuid))->toBe(['o3']);

    // The order form saves the driver itself; the manifest observer moves the stops.
    $order                       = Order::where('uuid', 'o4')->first();
    $order->driver_assigned_uuid = 'driver-1';
    $order->save();
    expect(dispatchWs_stops('manifest-a'))->toBe(['o1', 'o4'])
        ->and(dispatchWs_stops('manifest-b'))->toBe(['o2:pickup', 'o2']);

    // Unassigned: the order leaves every route.
    app(RouteReassignment::class)->reassign(Order::where('uuid', 'o4')->first(), null);
    expect(dispatchWs_stops('manifest-a'))->toBe(['o1'])
        ->and(app(RouteReassignment::class)->routeOf(Order::where('uuid', 'o4')->first()))->toBeNull();
});

test('a late order goes onto a route under way where it adds least, never ahead of what is done or locked', function () {
    // Driver one drives north along a line; the first stop is done.
    foreach (['o1' => 51.51, 'o2' => 51.53, 'o3' => 51.55] as $key => $lat) {
        dispatchWs_order($key, $lat, -0.12, '2026-08-05 09:00:00');
    }
    dispatchWs_route('manifest-a', 'driver-1', ['o1', 'o2', 'o3'], 'in_progress');
    ManifestStop::where('order_uuid', 'o1')->update(['status' => 'completed']);
    // Driver two is far away.
    dispatchWs_order('o4', 51.70, -0.40, '2026-08-05 09:00:00');
    dispatchWs_route('manifest-b', 'driver-2', ['o4']);
    // The late order sits between o2 and o3; another, held by driver two, is moved over.
    dispatchWs_order('late', 51.54, -0.12, '2026-08-05 12:00:00');

    $controller     = new ManifestController();
    [$status, $fit] = dispatchWs_body($controller->bestFit(new Request(['order' => 'order_late'])));

    expect($status)->toBe(200)
        ->and($fit['scheduled_date'])->toBe('2026-08-05')
        ->and(array_column($fit['candidates'], 'driver_id'))->toBe(['driver_one', 'driver_two'])
        ->and($fit['candidates'][0])->toMatchArray(['manifest_id' => 'manifest_a', 'position' => 1, 'after_stop_id' => ManifestStop::where('order_uuid', 'o2')->value('public_id'), 'status' => 'in_progress', 'vehicle_id' => 'vehicle_one', 'driver_name' => 'Dana Driver'])
        ->and($fit['candidates'][0]['added_distance_m'])->toBeLessThan($fit['candidates'][1]['added_distance_m']);

    // Without a position the order goes to its best fit, and takes the route's driver and vehicle.
    [$status, $inserted] = dispatchWs_body($controller->insertOrder(new Request(['order' => 'order_late']), 'manifest_a'));
    expect($status)->toBe(200)
        ->and($inserted['position'])->toBe(1)
        ->and(dispatchWs_stops('manifest-a'))->toBe(['o1', 'o2', 'late', 'o3'])
        ->and(Order::where('uuid', 'late')->first()->only(['driver_assigned_uuid', 'vehicle_assigned_uuid']))->toBe(['driver_assigned_uuid' => 'driver-1', 'vehicle_assigned_uuid' => 'v-1'])
        ->and(end(covManifests_Db::events('stop_moved'))->manifest_uuid)->toBe('manifest-a');

    // A position ahead of a stop locked at the head of the route lands just after it.
    ManifestStop::where('order_uuid', 'o2')->update(['locked' => 1]);
    [, $moved] = dispatchWs_body($controller->insertOrder(new Request(['order' => 'order_o4', 'position' => 0]), 'manifest_a'));
    expect($moved['position'])->toBe(1)
        ->and(dispatchWs_stops('manifest-a'))->toBe(['o1', 'o2', 'o4', 'late', 'o3'])
        ->and(dispatchWs_stops('manifest-b'))->toBe([]);

    // After a named stop.
    [, $after] = dispatchWs_body($controller->insertOrder(new Request(['order' => 'order_o4', 'after_stop_id' => ManifestStop::where('order_uuid', 'late')->value('public_id')]), 'manifest_a'));
    expect($after['position'])->toBe(2)
        ->and(dispatchWs_stops('manifest-a'))->toBe(['o1', 'o2', 'late', 'o4', 'o3']);

    // Put where it already is: nothing moves and the route keeps its revision.
    $revision = (int) Manifest::where('uuid', 'manifest-a')->value('revision');
    expect(dispatchWs_body($controller->insertOrder(new Request(['order' => 'order_o4', 'position' => 2]), 'manifest_a'))[1]['position'])->toBe(2)
        ->and((int) Manifest::where('uuid', 'manifest-a')->value('revision'))->toBe($revision);

    // After a stop already done: as early as it may go, after the locked stop.
    expect(dispatchWs_body($controller->insertOrder(new Request(['order' => 'order_o4', 'after_stop_id' => ManifestStop::where('order_uuid', 'o1')->value('public_id')]), 'manifest_a'))[1]['position'])->toBe(1)
        ->and(dispatchWs_stops('manifest-a'))->toBe(['o1', 'o2', 'o4', 'late', 'o3']);

    // An order with no coordinates and no time goes at the end, on the route's day; moving it
    // still works when the routing engine fails to work the legs out again.
    app()->instance(Fleetbase\FleetOps\Support\Manifests\ManifestSequencer::class, new class extends Fleetbase\FleetOps\Support\Manifests\ManifestSequencer {
        public function recompute(Manifest $manifest, ?Fleetbase\LaravelMysqlSpatial\Types\Point $from = null): ?array
        {
            throw new RuntimeException('engine down');
        }
    });
    covManifests_Db::order('nowhere', ['driver_assigned_uuid' => null, 'status' => 'created', 'scheduled_at' => null], ['dropoff_uuid' => 'p-none']);
    covManifests_Db::place('p-none', null, null);
    expect(dispatchWs_body($controller->insertOrder(new Request(['order' => 'order_nowhere']), 'manifest_a'))[1]['position'])->toBe(4)
        ->and(dispatchWs_body($controller->insertOrder(new Request(['order' => 'order_nowhere', 'position' => 0]), 'manifest_a'))[1]['position'])->toBe(1)
        ->and(Order::where('uuid', 'nowhere')->first()->scheduled_at?->format('Y-m-d H:i'))->toBe('2026-08-05 00:00');

    covManifests_Db::manifest(['uuid' => 'manifest-done', 'public_id' => 'manifest_done', 'status' => 'completed']);
    Order::withoutEvents(fn () => Order::where('uuid', 'o1')->update(['status' => 'completed']));
    expect($controller->insertOrder(new Request(['order' => 'order_late']), 'manifest_done')->getStatusCode())->toBe(422)
        ->and($controller->insertOrder(new Request(['order' => 'order_missing']), 'manifest_a')->getStatusCode())->toBe(422)
        ->and($controller->insertOrder(new Request(), 'manifest_a')->getStatusCode())->toBe(422)
        ->and($controller->insertOrder(new Request(['order' => 'order_o1']), 'manifest_a')->getStatusCode())->toBe(422)
        ->and($controller->insertOrder(new Request(['order' => 'order_late', 'position' => -1]), 'manifest_a')->getStatusCode())->toBe(422)
        ->and($controller->insertOrder(new Request(['order' => 'order_late', 'after_stop_id' => 'stop_elsewhere']), 'manifest_a')->getStatusCode())->toBe(422)
        ->and($controller->bestFit(new Request(['order' => 'order_missing']))->getStatusCode())->toBe(422)
        ->and($controller->bestFit(new Request(['order' => 'order_late', 'scheduled_date' => 'Friday']))->getStatusCode())->toBe(422)
        ->and($controller->bestFit(new Request(['order' => 'order_nowhere']))->getStatusCode())->toBe(422)
        ->and(dispatchWs_body($controller->bestFit(new Request(['order' => 'order_late', 'scheduled_date' => '2026-09-01'])))[1]['candidates'])->toBe([]);
});

test('an order put on one of the driver\'s routes that the builder did not pick is moved onto it', function () {
    dispatchWs_order('o1', 51.51, -0.12, '2026-08-06 09:00:00');
    dispatchWs_order('o2', 51.52, -0.12, '2026-08-06 09:00:00');
    // Driver one has a live route and an unpublished plan for the same day; the builder prefers the live one.
    dispatchWs_route('manifest-live', 'driver-1', ['o1'], 'published', '2026-08-06');
    covManifests_Db::manifest(['uuid' => 'manifest-plan', 'public_id' => 'manifest_plan', 'status' => 'draft', 'scheduled_date' => '2026-08-06']);

    $result = app(RouteReassignment::class)->reassign(Order::where('uuid', 'o2')->first(), null, ['manifest' => Manifest::where('uuid', 'manifest-plan')->first()]);

    expect($result['to']?->uuid)->toBe('manifest-plan')
        ->and(dispatchWs_stops('manifest-plan'))->toBe(['o2'])
        ->and(dispatchWs_stops('manifest-live'))->toBe(['o1'])
        ->and(Order::where('uuid', 'o2')->value('manifest_uuid'))->toBe('manifest-plan')
        // The draft's driver is not told about it through the driver's channels.
        ->and(Fleetbase\FleetOps\Events\ManifestChanged::channelNamesFor(Manifest::where('uuid', 'manifest-plan')->first()))->toBe(['company.company-1']);

    // Positioning an order that has nothing left to do on the route changes nothing.
    ManifestStop::where('order_uuid', 'o2')->update(['status' => 'completed']);
    $revision = (int) Manifest::where('uuid', 'manifest-plan')->value('revision');
    app(RouteReassignment::class)->position(Order::where('uuid', 'o2')->first(), Manifest::where('uuid', 'manifest-plan')->first(), 0);
    expect((int) Manifest::where('uuid', 'manifest-plan')->value('revision'))->toBe($revision);
});

test('from its own sheet an order is put on a driver\'s manifest at a chosen place, and taken back', function () {
    dispatchWs_order('o1', 51.51, -0.12, '2026-08-05 09:00:00');
    dispatchWs_order('o2', 51.53, -0.12, '2026-08-05 09:00:00');
    dispatchWs_route('manifest-a', 'driver-1', ['o1', 'o2']);
    dispatchWs_order('late', 51.52, -0.12, '2026-08-05 12:00:00', [], true);

    $controller = new OrderManifestController();
    [, $shown]  = dispatchWs_body($controller->show('order_late', new Request(['suggest' => 1])));
    expect($shown['manifest'])->toBeNull()
        ->and($shown['suggestion'])->toMatchArray(['manifest_id' => 'manifest_a', 'driver_name' => 'Dana Driver'])
        ->and(dispatchWs_body($controller->show('order_late', new Request()))[1]['suggestion'])->toBeNull();

    // Its pickup and drop-off as one block, at every place.
    [, $fit] = dispatchWs_body($controller->fit('order_late', 'manifest_a'));
    expect(array_column($fit['own'], 'role'))->toBe(['pickup', 'dropoff'])
        ->and($fit['stops'])->toHaveCount(2)
        ->and(array_column($fit['runs'], 'position'))->toBe([0, 1, 2])
        ->and($fit['position'])->toBe(1)
        ->and($fit['runs'][1]['own_arrives'])->toHaveCount(2)
        ->and($fit['runs'][2]['added_distance_m'])->toBeGreaterThan($fit['runs'][1]['added_distance_m']);

    [$status, $added] = dispatchWs_body($controller->add('order_late', new Request(['manifest' => 'manifest_a', 'position' => 1])));
    expect($status)->toBe(200)
        ->and($added['stops'])->toBe([2, 3])
        ->and($added['manifest']['stop_count'])->toBe(4)
        ->and($added['before'])->toMatchArray(['driver' => null, 'manifest' => null, 'made' => null])
        ->and(dispatchWs_stops('manifest-a'))->toBe(['o1', 'late:pickup', 'late', 'o2'])
        ->and(Order::where('uuid', 'late')->value('driver_assigned_uuid'))->toBe('driver-1');

    // Its own stops are not among the ones it is measured against.
    expect(dispatchWs_body($controller->fit('order_late', 'manifest_a'))[1]['stops'])->toHaveCount(2);

    [, $undone] = dispatchWs_body($controller->undo('order_late', new Request(['before' => $added['before']])));
    expect($undone['manifest'])->toBeNull()
        ->and(dispatchWs_stops('manifest-a'))->toBe(['o1', 'o2'])
        ->and(Order::where('uuid', 'late')->first()->only(['driver_assigned_uuid', 'vehicle_assigned_uuid']))->toBe(['driver_assigned_uuid' => null, 'vehicle_assigned_uuid' => null]);
});

test('an order moved between manifests goes back to the place it had', function () {
    foreach (['o1' => 51.51, 'o2' => 51.52, 'o3' => 51.53, 'o4' => 51.60] as $key => $lat) {
        dispatchWs_order($key, $lat, -0.12, '2026-08-05 09:00:00');
    }
    dispatchWs_route('manifest-a', 'driver-1', ['o1', 'o2', 'o3']);
    dispatchWs_route('manifest-b', 'driver-2', ['o4']);

    $controller = new OrderManifestController();
    [, $moved]  = dispatchWs_body($controller->add('order_o2', new Request(['manifest' => 'manifest_b', 'position' => 0])));
    expect($moved['before'])->toMatchArray(['manifest' => 'manifest_a', 'position' => 1, 'driver' => 'driver-1'])
        ->and(dispatchWs_stops('manifest-b'))->toBe(['o2', 'o4'])
        ->and(dispatchWs_stops('manifest-a'))->toBe(['o1', 'o3']);

    $controller->undo('order_o2', new Request(['before' => $moved['before']]));
    expect(dispatchWs_stops('manifest-a'))->toBe(['o1', 'o2', 'o3'])
        ->and(dispatchWs_stops('manifest-b'))->toBe(['o4'])
        ->and(Order::where('uuid', 'o2')->value('driver_assigned_uuid'))->toBe('driver-1');
});

test('a new manifest is a draft with the order on it, gone again when it is taken back', function () {
    dispatchWs_order('late', 51.52, -0.12, '2026-08-05 12:00:00');
    $controller = new OrderManifestController();
    $new        = ['driver' => 'driver_two', 'date' => '2026-08-06', 'starts_at' => '08:30'];

    [$status, $made] = dispatchWs_body($controller->add('order_late', new Request($new)));
    $manifest        = Manifest::where('public_id', $made['manifest']['id'])->first();
    expect($status)->toBe(200)
        ->and($made['manifest'])->toMatchArray(['status' => 'draft', 'date' => '2026-08-06', 'driver_id' => 'driver_two'])
        ->and($made['before']['made'])->toBe($manifest->public_id)
        ->and($manifest->vehicle_uuid)->toBe('v-2')
        ->and($manifest->getMeta('starts_at'))->toBe('08:30')
        ->and(dispatchWs_stops($manifest->uuid))->toBe(['late']);

    $controller->undo('order_late', new Request(['before' => $made['before']]));
    expect(Manifest::where('uuid', $manifest->uuid)->value('status'))->toBe('cancelled')
        ->and(Order::where('uuid', 'late')->first()->only(['driver_assigned_uuid', 'manifest_uuid']))->toBe(['driver_assigned_uuid' => null, 'manifest_uuid' => null]);
});

test('an order that is over, a manifest that is finished and a day that is taken are refused', function () {
    dispatchWs_order('o1', 51.51, -0.12, '2026-08-05 09:00:00');
    dispatchWs_route('manifest-a', 'driver-1', ['o1']);
    dispatchWs_order('late', 51.52, -0.12, '2026-08-05 12:00:00');
    dispatchWs_order('over', 51.52, -0.12, '2026-08-05 12:00:00', ['status' => 'completed']);
    covManifests_Db::manifest(['uuid' => 'manifest-done', 'public_id' => 'manifest_done', 'status' => 'completed']);

    $controller = new OrderManifestController();
    $refused    = fn (string $order, array $input) => $controller->add($order, new Request($input))->getStatusCode();
    expect($refused('order_over', ['manifest' => 'manifest_a']))->toBe(422)
        ->and($refused('order_late', ['manifest' => 'manifest_done']))->toBe(422)
        ->and($refused('order_late', ['manifest' => 'manifest_nope']))->toBe(422)
        ->and($refused('order_late', ['date' => '2026-08-06']))->toBe(422)
        ->and($refused('order_late', ['driver' => 'driver_two', 'date' => '2026-08-01']))->toBe(422)
        ->and($refused('order_late', ['driver' => 'driver_one', 'date' => '2026-08-05']))->toBe(422)
        ->and($controller->fit('order_late', 'manifest_nope')->getStatusCode())->toBe(404)
        ->and(dispatchWs_stops('manifest-a'))->toBe(['o1']);
});
