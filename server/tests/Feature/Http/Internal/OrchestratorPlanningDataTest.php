<?php

require_once __DIR__ . '/../../../Coverage/Manifests/covManifestsHarness.php';

use Fleetbase\FleetOps\Http\Controllers\Internal\v1\ManifestController;
use Fleetbase\FleetOps\Http\Controllers\Internal\v1\OrchestrationController;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\ManifestStop;
use Fleetbase\FleetOps\Models\OrchestrationRun;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Orchestration\Engines\GreedyOrchestrationEngine;
use Fleetbase\FleetOps\Orchestration\OrchestrationEngineRegistry;
use Fleetbase\FleetOps\Support\Manifests\ManifestBuilder;
use Fleetbase\FleetOps\Support\Manifests\ManifestStops;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * What the Orchestrator and Routes screens read besides the plan itself: the day's orders
 * with their weight and customer, the vehicles and drivers as the engines see them (capacity,
 * skills, home hub, the day's shift), the routes a committed plan run made, and what taking
 * an order off its route saves when best-fit offers it another.
 *
 * Today is 5 August 2026, in London.
 */
beforeEach(function () {
    covManifests_Db::boot();
    Carbon::setTestNow('2026-08-05 09:00:00');
    session(['company' => 'company-1', 'user' => null]);

    covManifests_Db::$connection->getSchemaBuilder()->create('orchestration_runs', function ($table) {
        $table->increments('id');
        foreach (['uuid', 'public_id', 'company_uuid', 'created_by_uuid', 'mode', 'engine', 'scheduled_date', 'order_ids', 'assignments', 'unassigned', 'unassigned_reasons', 'summary', 'manifest_ids', 'committed_at'] as $column) {
            $table->string($column)->nullable();
        }
        $table->timestamps();
        $table->timestamp('deleted_at')->nullable();
    });

    covManifests_Db::driver(['vehicle_uuid' => 'v-1', 'skills' => json_encode(['cold_chain', 'hazmat'])]);
    covManifests_Db::driver(['uuid' => 'driver-2', 'public_id' => 'driver_two', 'user_uuid' => 'user-2', 'vehicle_uuid' => 'v-2', 'location' => covManifests_Db::wkb(51.60, -0.30)], ['uuid' => 'user-2', 'public_id' => 'user_two', 'name' => 'Sam Second']);
    covManifests_Db::place('hub', 51.49, -0.10, ['name' => 'North Hub']);
    covManifests_Db::insert('vehicles', ['uuid' => 'v-1', 'public_id' => 'vehicle_one', 'company_uuid' => 'company-1', 'location' => covManifests_Db::wkb(51.50, -0.12), 'home_place_uuid' => 'hub', 'skills' => json_encode(['cold_chain']), 'payload_capacity' => 1200, 'payload_capacity_volume' => 8.5, 'payload_capacity_pallets' => 4, 'payload_capacity_parcels' => 60, 'max_tasks' => 20, 'created_at' => covManifests_Db::now()]);
    covManifests_Db::insert('vehicles', ['uuid' => 'v-2', 'public_id' => 'vehicle_two', 'company_uuid' => 'company-1', 'location' => covManifests_Db::wkb(51.60, -0.30), 'created_at' => covManifests_Db::now()]);
});

afterEach(function () {
    covManifests_Db::reset();
});

if (!function_exists('planData_order')) {
    /** A plannable order with a drop-off and a tracking number (as the workbench lists them). */
    function planData_order(string $key, float $lat, ?string $scheduledAt, array $attributes = []): Order
    {
        covManifests_Db::place('drop-' . $key, $lat, -0.12);
        covManifests_Db::insert('tracking_numbers', ['uuid' => 'tn-' . $key, 'public_id' => 'tn_' . $key, 'company_uuid' => 'company-1', 'tracking_number' => 'TN' . strtoupper($key), 'created_at' => covManifests_Db::now()]);
        covManifests_Db::insert('tracking_statuses', ['uuid' => 'ts-' . $key, 'public_id' => 'ts_' . $key, 'company_uuid' => 'company-1', 'tracking_number_uuid' => 'tn-' . $key, 'status' => 'Created', 'code' => 'CREATED', 'created_at' => covManifests_Db::now()]);

        return covManifests_Db::order($key, array_merge([
            'driver_assigned_uuid' => null,
            'status'               => 'created',
            'started'              => 0,
            'dispatched'           => 0,
            'scheduled_at'         => $scheduledAt,
            'tracking_number_uuid' => 'tn-' . $key,
        ], $attributes), ['dropoff_uuid' => 'drop-' . $key]);
    }

    function planData_body($response): array
    {
        return [$response->getStatusCode(), $response->getData(true)];
    }

    function planData_controller(): OrchestrationController
    {
        $registry = new OrchestrationEngineRegistry();
        $registry->register(new GreedyOrchestrationEngine());

        return new OrchestrationController($registry);
    }

    function planData_shift(string $uuid, string $driver, string $start, string $end, string $status = 'scheduled'): void
    {
        covManifests_Db::insert('schedule_items', ['uuid' => $uuid, 'public_id' => 'shift_' . $uuid, 'company_uuid' => 'company-1', 'assignee_uuid' => $driver, 'assignee_type' => Driver::class, 'start_at' => $start, 'end_at' => $end, 'status' => $status, 'created_at' => covManifests_Db::now()]);
    }
}

test('the workbench\'s orders can be narrowed to a day, and carry the weight the engines read and their customer', function () {
    planData_order('today', 51.51, '2026-08-05 10:00:00', ['customer_uuid' => 'contact-1', 'customer_type' => Fleetbase\FleetOps\Models\Contact::class]);
    planData_order('tomorrow', 51.52, '2026-08-06 10:00:00', ['meta' => json_encode(['weight_kg' => 12.5])]);
    planData_order('undated', 51.53, null);
    covManifests_Db::insert('contacts', ['uuid' => 'contact-1', 'public_id' => 'contact_acme', 'company_uuid' => 'company-1', 'name' => 'Acme Stores', 'type' => 'customer', 'created_at' => covManifests_Db::now()]);
    // Two parcels: 10 kg and 22 lb (9.979 kg).
    covManifests_Db::insert('entities', ['uuid' => 'e-1', 'public_id' => 'entity_1', 'company_uuid' => 'company-1', 'payload_uuid' => 'payload-today', 'weight' => '10', 'weight_unit' => 'kg', 'created_at' => covManifests_Db::now()]);
    covManifests_Db::insert('entities', ['uuid' => 'e-2', 'public_id' => 'entity_2', 'company_uuid' => 'company-1', 'payload_uuid' => 'payload-today', 'weight' => '22', 'weight_unit' => 'lb', 'created_at' => covManifests_Db::now()]);

    $controller = planData_controller();
    $ids        = fn (array $body) => array_column($body['orders'], 'public_id');

    [$status, $all] = planData_body($controller->orders(new Request()));
    expect($status)->toBe(200)
        ->and($ids($all))->toEqualCanonicalizing(['order_today', 'order_tomorrow', 'order_undated']);

    [, $today] = planData_body($controller->orders(new Request(['date' => '2026-08-05'])));
    expect($ids($today))->toBe(['order_today'])
        ->and($today['orders'][0]['weight'])->toBe(['value' => 19.979, 'unit' => 'kg', 'source' => 'entities'])
        ->and($today['orders'][0]['customer'])->toBe(['id' => 'contact_acme', 'name' => 'Acme Stores', 'type' => 'contact']);

    [, $withUndated] = planData_body($controller->orders(new Request(['date' => '2026-08-06', 'include_undated' => '1'])));
    $byId            = collect($withUndated['orders'])->keyBy('public_id');
    expect($byId->keys()->all())->toEqualCanonicalizing(['order_tomorrow', 'order_undated'])
        ->and($byId['order_tomorrow']['weight'])->toBe(['value' => 12.5, 'unit' => 'kg', 'source' => 'meta'])
        ->and($byId['order_tomorrow']['customer'])->toBeNull()
        ->and($byId['order_undated']['weight'])->toBe(['value' => 0, 'unit' => 'kg', 'source' => null]);

    expect($controller->orders(new Request(['date' => 'Friday']))->getStatusCode())->toBe(422);
});

test('the day is the organization\'s, not the server\'s: a morning in Singapore is the evening before in UTC', function () {
    covManifests_Db::insert('companies', ['uuid' => 'company-1', 'name' => 'Acme', 'timezone' => 'Asia/Singapore']);
    // In Singapore: 23:59 on the 5th, midnight, 07:30 and 23:59 on the 6th, and midnight on the 7th.
    planData_order('before', 51.51, '2026-08-05 15:59:59');
    planData_order('midnight', 51.52, '2026-08-05 16:00:00');
    planData_order('morning', 51.53, '2026-08-05 23:30:00');
    planData_order('night', 51.54, '2026-08-06 15:59:59');
    planData_order('after', 51.55, '2026-08-06 16:00:00');

    $controller = planData_controller();
    [, $pool]   = planData_body($controller->orders(new Request(['date' => '2026-08-06'])));
    expect(array_column($pool['orders'], 'public_id'))->toEqualCanonicalizing(['order_midnight', 'order_morning', 'order_night']);

    // A run given only the day plans the same orders.
    [$status, $plan] = planData_body($controller->run(Request::create('/run', 'POST', ['mode' => 'allocate', 'scheduled_date' => '2026-08-06', 'vehicle_ids' => ['vehicle_one'], 'options' => ['engine' => 'greedy']])));
    $planned         = [...array_column($plan['assignments'], 'order_id'), ...$plan['unassigned']];
    expect($status)->toBe(200)
        ->and(array_values(array_unique($planned)))->toEqualCanonicalizing(['order_midnight', 'order_morning', 'order_night']);
});

test('the vehicles and drivers come as the engines plan with them: capacity, skills, home hub and the day\'s shift', function () {
    // Driver one works two shifts today; a cancelled one and tomorrow's do not count.
    planData_shift('s1', 'driver-1', '2026-08-05 07:00:00', '2026-08-05 11:00:00');
    planData_shift('s2', 'driver-1', '2026-08-05 12:00:00', '2026-08-05 16:30:00', 'confirmed');
    planData_shift('s3', 'driver-1', '2026-08-05 17:00:00', '2026-08-05 20:00:00', 'cancelled');
    planData_shift('s4', 'driver-1', '2026-08-06 07:00:00', '2026-08-06 15:00:00');

    [$status, $body] = planData_body(planData_controller()->resources(new Request()));
    $vehicles        = collect($body['vehicles'])->keyBy('id');
    $drivers         = collect($body['drivers'])->keyBy('id');

    expect($status)->toBe(200)
        ->and($body['date'])->toBe('2026-08-05')
        ->and($vehicles['vehicle_one'])->toMatchArray([
            'driver_id'  => 'driver_one',
            'capacity'   => ['weight_kg' => 1200, 'volume_m3' => 8.5, 'pallets' => 4, 'parcels' => 60],
            'skills'     => ['cold_chain'],
            'max_tasks'  => 20,
            'location'   => ['latitude' => 51.5, 'longitude' => -0.12],
            'home_place' => ['id' => 'place_hub', 'name' => 'North Hub', 'address' => Fleetbase\FleetOps\Models\Place::where('uuid', 'hub')->first()->address, 'location' => ['latitude' => 51.49, 'longitude' => -0.1]],
        ])
        // No capacity set: what the engines assume (100 parcels), and no hub.
        ->and($vehicles['vehicle_two'])->toMatchArray(['capacity' => ['weight_kg' => 0, 'volume_m3' => 0, 'pallets' => 0, 'parcels' => 100], 'skills' => [], 'home_place' => null])
        ->and($drivers['driver_one'])->toMatchArray([
            'name'       => 'Dana Driver',
            'vehicle_id' => 'vehicle_one',
            'skills'     => ['cold_chain', 'hazmat'],
            'shift'      => ['start' => '2026-08-05T07:00:00+00:00', 'end' => '2026-08-05T16:30:00+00:00'],
        ])
        ->and($drivers['driver_two']['shift'])->toBeNull();

    [, $tomorrow] = planData_body(planData_controller()->resources(new Request(['date' => '2026-08-06'])));
    expect(collect($tomorrow['drivers'])->keyBy('id')['driver_one']['shift'])->toBe(['start' => '2026-08-06T07:00:00+00:00', 'end' => '2026-08-06T15:00:00+00:00'])
        ->and(planData_controller()->resources(new Request(['date' => '2026-13-01']))->getStatusCode())->toBe(422)
        // Not loaded beforehand: the day's items are read.
        ->and(OrchestrationController::shiftOn(Driver::where('uuid', 'driver-1')->first(), '2026-08-06'))->toBe(['start' => '2026-08-06T07:00:00+00:00', 'end' => '2026-08-06T15:00:00+00:00']);
});

test('a committed plan run keeps the routes it made, and the Plans list and the run say which', function () {
    planData_order('o1', 51.51, '2026-08-06 09:00:00');
    $controller = planData_controller();

    [, $plan] = planData_body($controller->run(Request::create('/run', 'POST', ['mode' => 'allocate', 'scheduled_date' => '2026-08-06', 'vehicle_ids' => ['vehicle_one'], 'options' => ['engine' => 'greedy']])));
    [, $runs] = planData_body($controller->runs(new Request(['date' => '2026-08-06'])));
    expect($runs['runs'][0])->toMatchArray(['id' => $plan['plan_run_id'], 'status' => 'draft', 'manifest_ids' => []]);

    [$status, $committed] = planData_body($controller->commit(Request::create('/commit', 'POST', ['assignments' => $plan['assignments'], 'scheduled_date' => '2026-08-06', 'plan_run_id' => $plan['plan_run_id']])));
    expect($status)->toBe(200)
        ->and($committed['manifests'])->toHaveCount(1)
        ->and(OrchestrationRun::where('public_id', $plan['plan_run_id'])->first()->manifest_ids)->toBe($committed['manifests']);

    [, $runs] = planData_body($controller->runs(new Request(['date' => '2026-08-06'])));
    [, $run]  = planData_body($controller->showRun($plan['plan_run_id']));
    expect($runs['runs'][0])->toMatchArray(['status' => 'committed', 'manifest_ids' => $committed['manifests']])
        ->and($run['run']['manifest_ids'])->toBe($committed['manifests']);

    // Committed again: the same route is not listed twice.
    $controller->commit(Request::create('/commit', 'POST', ['assignments' => $plan['assignments'], 'scheduled_date' => '2026-08-06', 'plan_run_id' => $plan['plan_run_id']]));
    expect(OrchestrationRun::where('public_id', $plan['plan_run_id'])->first()->manifest_ids)->toBe($committed['manifests']);
});

test('best-fit says what taking the order off the route it is on saves, priced as the insertion is', function () {
    // Driver two's route goes north: o3, then a detour east (moved), then o4.
    foreach (['o3' => 51.62, 'moved' => 51.64, 'o4' => 51.66] as $key => $lat) {
        planData_order($key, $lat, '2026-08-05 09:00:00');
    }
    Order::withoutEvents(fn () => Order::where('uuid', 'moved')->update(['meta' => null]));
    covManifests_Db::$connection->table('places')->where('uuid', 'drop-moved')->update(['location' => covManifests_Db::wkb(51.64, 0.05)]);
    covManifests_Db::manifest(['uuid' => 'manifest-b', 'public_id' => 'manifest_b', 'driver_uuid' => 'driver-2', 'vehicle_uuid' => 'v-2', 'status' => 'published', 'scheduled_date' => '2026-08-05']);
    foreach (['o3', 'moved', 'o4'] as $key) {
        Order::withoutEvents(fn () => Order::where('uuid', $key)->update(['driver_assigned_uuid' => 'driver-2', 'vehicle_assigned_uuid' => 'v-2']));
        ManifestBuilder::make()->placeOrder(Order::where('uuid', $key)->first());
    }
    // Driver one has a route too, nearer the order's drop-off.
    planData_order('o1', 51.51, '2026-08-05 09:00:00');
    covManifests_Db::manifest(['uuid' => 'manifest-a', 'public_id' => 'manifest_a', 'driver_uuid' => 'driver-1', 'vehicle_uuid' => 'v-1', 'status' => 'published', 'scheduled_date' => '2026-08-05']);
    Order::withoutEvents(fn () => Order::where('uuid', 'o1')->update(['driver_assigned_uuid' => 'driver-1', 'vehicle_assigned_uuid' => 'v-1']));
    ManifestBuilder::make()->placeOrder(Order::where('uuid', 'o1')->first());

    $expected       = ManifestStops::make()->saving(Fleetbase\FleetOps\Models\Manifest::where('uuid', 'manifest-b')->first(), 'moved');
    [$status, $fit] = planData_body((new ManifestController())->bestFit(new Request(['order' => 'order_moved'])));

    expect($status)->toBe(200)
        ->and($fit['candidates'])->not->toBeEmpty()
        ->and($fit['source'])->toMatchArray([
            'manifest_id'      => 'manifest_b',
            'driver_id'        => 'driver_two',
            'saved_duration_s' => $expected['saved_duration_s'],
            'saved_distance_m' => $expected['saved_distance_m'],
            'minutes_saved'    => round($expected['saved_duration_s'] / 60, 1),
            'km_saved'         => round($expected['saved_distance_m'] / 1000, 2),
            'measured'         => 'straight_line',
        ])
        // The detour east is a real one: several km come off the route.
        ->and($fit['source']['km_saved'])->toBeGreaterThan(5)
        ->and($expected['stops'])->toBe(1);

    // An order on no route: no source. An order whose stop is done: nothing to save there.
    [, $loose] = planData_body((new ManifestController())->bestFit(new Request(['order' => 'order_o1', 'scheduled_date' => '2026-08-05'])));
    expect($loose['source']['manifest_id'])->toBe('manifest_a');
    ManifestStop::where('order_uuid', 'o1')->update(['status' => 'completed']);
    [, $done] = planData_body((new ManifestController())->bestFit(new Request(['order' => 'order_o1', 'scheduled_date' => '2026-08-05'])));
    expect($done['source'])->toBeNull()
        ->and(ManifestStops::make()->saving(Fleetbase\FleetOps\Models\Manifest::where('uuid', 'manifest-a')->first(), 'o1'))->toBeNull();
});

test('a plan run that is not there is a 404, a commit naming one keeps no list, and a run\'s routes leave out what no vehicle took', function () {
    planData_order('o1', 51.51, '2026-08-06 09:00:00');
    $controller = planData_controller();

    [$status, $missing] = planData_body($controller->showRun('plan_run_missing'));
    expect($status)->toBe(404)->and($missing)->toBe(['error' => 'Plan run not found.']);

    [, $plan] = planData_body($controller->run(Request::create('/run', 'POST', ['mode' => 'allocate', 'scheduled_date' => '2026-08-06', 'vehicle_ids' => ['vehicle_one'], 'options' => ['engine' => 'greedy']])));
    // A run of another organization is not this one's: the commit still makes its routes
    OrchestrationRun::where('public_id', $plan['plan_run_id'])->update(['company_uuid' => 'company-2']);
    [$status, $committed] = planData_body($controller->commit(Request::create('/commit', 'POST', ['assignments' => $plan['assignments'], 'scheduled_date' => '2026-08-06', 'plan_run_id' => $plan['plan_run_id']])));
    expect($status)->toBe(200)
        ->and($committed['manifests'])->toHaveCount(1)
        ->and(OrchestrationRun::where('public_id', $plan['plan_run_id'])->first()->manifest_ids)->toBeNull();

    covManifests_Db::insert('orchestration_runs', [
        'uuid'           => 'run-mixed',
        'public_id'      => 'plan_run_mixed',
        'company_uuid'   => 'company-1',
        'mode'           => 'allocate',
        'engine'         => 'greedy',
        'scheduled_date' => '2026-08-06',
        'order_ids'      => json_encode(['order_a', 'order_b', 'order_c']),
        'assignments'    => json_encode([
            ['order_id' => 'order_a', 'vehicle_id' => 'vehicle_one', 'driver_id' => null, 'route_distance' => 1200, 'route_duration' => 300],
            ['order_id' => 'order_b', 'vehicle_id' => null],
            ['order_id' => 'order_c', 'vehicle_id' => 'vehicle_one', 'driver_id' => null, 'route_distance' => 1200, 'route_duration' => 300],
        ]),
        'unassigned' => json_encode([]),
        'created_at' => covManifests_Db::now(),
    ]);
    [, $run] = planData_body($controller->showRun('plan_run_mixed'));

    expect($run['run']['routes'])->toHaveCount(1)
        ->and($run['run']['routes'][0])->toMatchArray(['vehicle_id' => 'vehicle_one', 'orders' => 2, 'distance' => 1200, 'duration' => 300])
        ->and($run['run']['distance'])->toBe(1200)
        ->and($run['run']['placed'])->toBe(3);
});
