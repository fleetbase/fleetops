<?php

require_once __DIR__ . '/../Manifests/covManifestsHarness.php';

use Fleetbase\FleetOps\Http\Controllers\Internal\v1\OrderController;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Support\AssignCandidates;
use Fleetbase\FleetOps\Support\Routing\MatrixProvider;
use Fleetbase\LaravelMysqlSpatial\Types\Point;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Who could take an order, and with what: the drivers and vehicles of the company, nearest to
 * the order's first open stop first, with their drive there, what they carry, their job, their
 * shift and their skills; for an order still being written; and the drivers an offer reaches.
 */
beforeEach(function () {
    covManifests_Db::boot();
    Carbon::setTestNow('2026-08-05 09:00:00');
    covAssign_world();
});

afterEach(function () {
    covManifests_Db::reset();
    Carbon::setTestNow();
});

if (!function_exists('covAssign_world')) {
    /** Adds the columns the candidates read that the harness's tables leave out. */
    function covAssign_columns(string $table, array $columns): void
    {
        $schema = covManifests_Db::$connection->getSchemaBuilder();
        foreach ($columns as $column) {
            if (!$schema->hasColumn($table, $column)) {
                $schema->table($table, fn ($blueprint) => $blueprint->text($column)->nullable());
            }
        }
    }

    /**
     * Dana is online by the pickup with a van and a job under way; Omar is offline further off
     * and carries an order of his own; Nell has no position; fourteen more stand in a line to
     * the north, so the last of them are beyond what the road engine is asked about.
     */
    function covAssign_world(): void
    {
        covAssign_columns('vehicles', ['vendor_uuid', 'photo_uuid', 'avatar_url', 'name', 'internal_id', 'location', 'online', 'speed', 'heading', 'altitude', 'year', 'make', 'model', 'class', 'color', 'call_sign', 'status', 'specs', 'vin_data', 'telematics', 'meta', 'trim', 'plate_number', 'type', 'skills', 'payload_capacity']);
        covAssign_columns('drivers', ['skills', 'break_started_at', 'current_job_uuid', 'vehicle_uuid']);
        covAssign_columns('orders', ['required_skills', 'required_vehicle_type', 'adhoc_distance', 'adhoc_strategy', 'time', 'vehicle_assigned_uuid', 'tracking_number_uuid']);
        covAssign_columns('entities', ['weight', 'weight_unit']);

        $pdo     = covManifests_Db::$connection->getPdo();
        $unpack  = fn ($wkb) => is_string($wkb) && strlen($wkb) === 25 ? unpack('lsrid/Corder/Ltype/dx/dy', $wkb) : null;
        $pdo->sqliteCreateFunction('ST_X', fn ($wkb) => $unpack($wkb)['x'] ?? null);
        $pdo->sqliteCreateFunction('ST_Y', fn ($wkb) => $unpack($wkb)['y'] ?? null);
        $pdo->sqliteCreateFunction('st_distance_sphere', function ($a, $b) use ($unpack) {
            [$a, $b] = [$unpack($a), $unpack($b)];

            return $a && $b ? MatrixProvider::metres(new Point($a['y'], $a['x']), new Point($b['y'], $b['x'])) : null;
        });

        // The platform's permission directives narrow nothing here.
        if (!Builder::hasGlobalMacro('applyDirectivesForPermissions')) {
            Builder::macro('applyDirectivesForPermissions', function (string|array $names = []) {
                return $this;
            });
        }

        covManifests_Db::insert('companies', ['uuid' => 'company-1', 'public_id' => 'company_one', 'name' => 'Purbeck Couriers', 'timezone' => 'Europe/London']);
        covManifests_Db::place('p', 51.50, -0.12, ['name' => 'Depot']);
        covManifests_Db::place('q', 51.60, -0.12, ['name' => 'Kitchen']);

        // Dana: online at the depot, a van with room and skills, a job under way for an hour.
        covManifests_Db::insert('vehicles', ['uuid' => 'v-1', 'public_id' => 'vehicle_one', 'company_uuid' => 'company-1', 'name' => 'Van One', 'plate_number' => 'LX-1', 'type' => 'van', 'status' => 'active', 'payload_capacity' => 1200, 'skills' => json_encode(['adr', ['value' => 'chilled']]), 'location' => covManifests_Db::wkb(51.5005, -0.12), 'created_at' => covManifests_Db::now()]);
        covManifests_Db::driver(['vehicle_uuid' => 'v-1', 'status' => 'available', 'current_job_uuid' => 'job-1', 'skills' => json_encode([['label' => 'tail-lift'], 'chilled', ['other' => 'x'], '']), 'location' => covManifests_Db::wkb(51.501, -0.12)], ['phone' => '+447700900001']);
        covManifests_Db::order('job-1', ['status' => 'started', 'started' => 1, 'dispatched' => 1, 'vehicle_assigned_uuid' => 'v-1', 'started_at' => '2026-08-05 08:50:00', 'time' => 3600], null);
        covManifests_Db::insert('schedule_items', ['uuid' => 'shift-1', 'public_id' => 'shift_one', 'company_uuid' => 'company-1', 'assignee_uuid' => 'driver-1', 'assignee_type' => 'driver', 'start_at' => '2026-08-05 06:00:00', 'end_at' => '2026-08-05 14:00:00', 'status' => 'scheduled', 'created_at' => covManifests_Db::now()]);

        // Omar: offline further off, no vehicle, carrying an order already on its way.
        covManifests_Db::driver(['uuid' => 'driver-2', 'public_id' => 'driver_two', 'user_uuid' => 'user-2', 'online' => 0, 'status' => 'available', 'location' => covManifests_Db::wkb(51.52, -0.12)], ['uuid' => 'user-2', 'public_id' => 'user_two', 'name' => 'Omar Offline']);
        covManifests_Db::order('job-2', ['driver_assigned_uuid' => 'driver-2', 'status' => 'started', 'started' => 1, 'dispatched' => 1], []);
        covManifests_Db::insert('entities', ['uuid' => 'e-1', 'public_id' => 'entity_one', 'company_uuid' => 'company-1', 'payload_uuid' => 'payload-job-2', 'name' => 'Crate', 'weight' => '250', 'weight_unit' => 'kg', 'created_at' => covManifests_Db::now()]);
        covManifests_Db::insert('entities', ['uuid' => 'e-2', 'public_id' => 'entity_two', 'company_uuid' => 'company-1', 'payload_uuid' => 'payload-job-2', 'name' => 'Box', 'weight' => '500', 'weight_unit' => 'g', 'created_at' => covManifests_Db::now()]);

        // Nell: nowhere known, and on a break.
        covManifests_Db::driver(['uuid' => 'driver-3', 'public_id' => 'driver_three', 'user_uuid' => 'user-3', 'location' => null, 'break_started_at' => '2026-08-05 08:45:00'], ['uuid' => 'user-3', 'public_id' => 'user_three', 'name' => 'Nell Nowhere']);

        // Fourteen more in a line north, each a kilometre and more further off.
        foreach (range(1, 14) as $i) {
            covManifests_Db::driver(['uuid' => 'driver-x' . $i, 'public_id' => 'driver_x' . $i, 'user_uuid' => 'user-x' . $i, 'online' => 1, 'status' => 'busy', 'location' => covManifests_Db::wkb(51.53 + $i * 0.01, -0.12)], ['uuid' => 'user-x' . $i, 'public_id' => 'user_x' . $i, 'name' => 'Extra ' . $i]);
        }
    }

    /** The order to assign: two stops, the first with its window, asking for skills and a vehicle type. */
    function covAssign_order(array $attributes = []): Order
    {
        covManifests_Db::order('o', array_merge([
            'driver_assigned_uuid'  => null,
            'status'                => 'created',
            'started'               => 0,
            'dispatched'            => 0,
            'required_skills'       => json_encode([['value' => 'chilled'], 'adr']),
            'required_vehicle_type' => 'van, truck',
            'adhoc_distance'        => 5000,
            'meta'                  => json_encode(['weight_kg' => 80]),
        ], $attributes), [], [
            'w-1' => ['place_uuid' => 'p', 'type' => 'pickup', 'time_window_start' => '2026-08-05 10:00:00', 'time_window_end' => '2026-08-05 11:00:00'],
            'w-2' => ['place_uuid' => 'q', 'type' => 'dropoff', 'order' => 1],
        ]);

        return Order::where('uuid', 'o')->first();
    }

    function covAssign_json($response): array
    {
        return $response->getData(true);
    }
}

test('the drivers of the company are listed on duty first, nearest first, with what a dispatcher weighs up', function () {
    $candidates = AssignCandidates::for(covAssign_order());

    $needs = $candidates->needs();
    expect($needs['weight_kg'])->toBe(80.0)
        ->and($needs['vehicle_types'])->toBe(['van', 'truck'])
        ->and($needs['skills'])->toBe(['chilled', 'adr'])
        ->and($needs['strategy'])->toBeString()
        ->and($needs['start'])->toBe(['latitude' => 51.5, 'longitude' => -0.12])
        ->and(Carbon::parse($needs['window_start'])->toDateTimeString())->toBe('2026-08-05 10:00:00')
        ->and(Carbon::parse($needs['window_end'])->toDateTimeString())->toBe('2026-08-05 11:00:00');

    $drivers = $candidates->drivers()->keyBy('id');

    // Online drivers first, nearest first; then the offline one; the one nowhere last of all.
    expect($drivers->keys()->first())->toBe('driver-1')
        ->and($drivers->keys()->take(15)->all())->not->toContain('driver-2')
        ->and($drivers->keys()->all())->toHaveCount(17);

    $dana = $drivers['driver-1'];
    expect($dana['name'])->toBe('Dana Driver')
        ->and($dana['phone'])->toBe('+447700900001')
        ->and($dana['online'])->toBeTrue()
        ->and($dana['on_break'])->toBeFalse()
        ->and($dana['location'])->toBe(['latitude' => 51.501, 'longitude' => -0.12])
        ->and($dana['vehicle'])->toBe(['id' => 'v-1', 'public_id' => 'vehicle_one', 'name' => 'Van One', 'plate' => 'LX-1', 'type' => 'van', 'capacity_kg' => 1200.0])
        // The job under way is free an hour after it set off, ten minutes ago.
        ->and($dana['job'])->toBe(['id' => 'order_job-1', 'tracking' => 'order_job-1', 'free_at' => Carbon::parse('2026-08-05 09:50:00')->toIso8601String()])
        ->and($dana['open_orders'])->toBe(1)
        ->and($dana['carrying_kg'])->toBe(0.0)
        ->and($dana['drive']['is_estimate'])->toBeTrue()
        ->and($dana['drive']['metres'])->toBeGreaterThan(100)->toBeLessThan(200)
        ->and($dana['shift_ends_at'])->toBe(Carbon::parse('2026-08-05 14:00:00')->toIso8601String())
        ->and($dana['skills'])->toBe(['tail-lift', 'chilled', 'adr']);

    // Omar's own order is his job and his load: 250 kg and half a kilo.
    $omar = $drivers['driver-2'];
    expect($omar['online'])->toBeFalse()
        ->and($omar['vehicle'])->toBeNull()
        ->and($omar['job'])->toBe(['id' => 'order_job-2', 'tracking' => 'order_job-2', 'free_at' => null])
        ->and($omar['open_orders'])->toBe(1)
        ->and($omar['carrying_kg'])->toBe(250.5)
        ->and($omar['shift_ends_at'])->toBeNull();

    // Nell is nowhere: no position, no drive; on a break.
    $nell = $drivers['driver-3'];
    expect($nell['location'])->toBeNull()
        ->and($nell['drive'])->toBeNull()
        ->and($nell['on_break'])->toBeTrue();

    // The furthest are beyond what the road engine was asked about: a straight line, longer by the detour.
    $furthest = $drivers['driver-x14'];
    $metres   = MatrixProvider::metres(new Point(51.53 + 14 * 0.01, -0.12), new Point(51.5, -0.12)) * MatrixProvider::DETOUR_FACTOR;
    expect($furthest['drive'])->toBe(['seconds' => (int) round($metres / MatrixProvider::STRAIGHT_LINE_SPEED), 'metres' => (int) round($metres), 'is_estimate' => true]);
});

test('a search finds drivers by their name, phone or vehicle, and the one chosen already is listed first', function () {
    $candidates = AssignCandidates::for(covAssign_order());

    expect($candidates->drivers('Omar')->pluck('id')->all())->toBe(['driver-2'])
        ->and($candidates->drivers('LX-1')->pluck('id')->all())->toBe(['driver-1'])
        ->and($candidates->drivers('900001')->pluck('id')->all())->toBe(['driver-1'])
        ->and($candidates->drivers('nobody at all')->all())->toBe([])
        ->and($candidates->drivers(null, 'driver-3', 2)->pluck('id')->all())->toBe(['driver-3', 'driver-1']);
});

test('the vehicles of the company are listed nearest first, where their driver is when they have no position', function () {
    covManifests_Db::insert('vehicles', ['uuid' => 'v-2', 'public_id' => 'vehicle_two', 'company_uuid' => 'company-1', 'year' => '2020', 'make' => 'Ford', 'model' => 'Transit', 'plate_number' => 'LX-2', 'type' => 'van', 'status' => 'active', 'payload_capacity' => 0, 'created_at' => covManifests_Db::now()]);
    covManifests_Db::$connection->table('drivers')->where('uuid', 'driver-2')->update(['vehicle_uuid' => 'v-2']);

    $candidates = AssignCandidates::for(covAssign_order());
    $vehicles   = $candidates->vehicles()->keyBy('id');

    expect($vehicles->keys()->all())->toBe(['v-1', 'v-2'])
        ->and($vehicles['v-1'])->toMatchArray(['name' => 'Van One', 'capacity_kg' => 1200.0, 'status' => 'active', 'open_orders' => 1, 'location' => ['latitude' => 51.5005, 'longitude' => -0.12]])
        ->and($vehicles['v-1']['driver'])->toBe(['id' => 'driver-1', 'name' => 'Dana Driver', 'online' => true])
        ->and($vehicles['v-1']['drive']['is_estimate'])->toBeTrue()
        // No capacity of its own, and placed where Omar is.
        ->and($vehicles['v-2'])->toMatchArray(['capacity_kg' => null, 'plate' => 'LX-2', 'location' => ['latitude' => 51.52, 'longitude' => -0.12], 'open_orders' => 0, 'carrying_kg' => 0.0])
        ->and($vehicles['v-2']['driver'])->toBe(['id' => 'driver-2', 'name' => 'Omar Offline', 'online' => false]);

    expect($candidates->vehicles('Transit')->pluck('id')->all())->toBe(['v-2'])
        ->and($candidates->vehicles('nothing like it')->all())->toBe([]);
});

test('an order under way starts where it goes next, and one with nowhere to start has no drive to it', function () {
    covManifests_Db::order('moving', ['driver_assigned_uuid' => null, 'status' => 'started', 'started' => 1, 'dispatched' => 1], ['pickup_uuid' => 'q']);
    $moving = AssignCandidates::for(Order::where('uuid', 'moving')->first());
    expect($moving->needs()['start'])->toBe(['latitude' => 51.6, 'longitude' => -0.12])
        // No stops with windows: no window.
        ->and($moving->needs()['window_start'])->toBeNull();

    covManifests_Db::order('bare', ['driver_assigned_uuid' => null, 'status' => 'created', 'started' => 0, 'dispatched' => 0], null);
    $bare    = AssignCandidates::for(Order::where('uuid', 'bare')->first());
    $drivers = $bare->drivers();
    expect($bare->needs()['start'])->toBeNull()
        ->and($bare->needs()['window_end'])->toBeNull()
        ->and($drivers->pluck('drive')->filter()->all())->toBe([])
        // Without a start nobody is nearer than another: on duty first, as they were found.
        ->and($drivers->first()['id'])->toBe('driver-1')
        // An order with no pickup reaches nobody with an offer.
        ->and($bare->nearby(5000)->all())->toBe([]);
});

test('an offer reaches the available drivers online within its distance of the pickup', function () {
    $candidates = AssignCandidates::for(covAssign_order(['required_vehicle_type' => null]));

    // Dana is available, online and at the depot; Omar is offline; the others are busy.
    expect($candidates->nearby(5000)->pluck('id')->all())->toBe(['driver-1'])
        ->and($candidates->nearby(1)->all())->toBe([]);
});

test('an order still being written is weighed from its form', function () {
    $draft = AssignCandidates::forDraft('company-1', new Point(51.5, -0.12), ['weight_kg' => 42.5, 'vehicle_types' => 'truck', 'skills' => [['value' => 'adr']], 'window_start' => '2026-08-05T10:00:00Z', 'window_end' => 'not a time']);

    $needs = $draft->needs();
    expect($needs)->toMatchArray(['weight_kg' => 42.5, 'vehicle_types' => ['truck'], 'skills' => ['adr'], 'start' => ['latitude' => 51.5, 'longitude' => -0.12], 'window_end' => null])
        ->and(Carbon::parse($needs['window_start'])->toDateTimeString())->toBe('2026-08-05 10:00:00')
        // A draft is nobody's order: Dana's job under way is still hers.
        ->and($draft->drivers(null, null, 1)->first()['job']['id'])->toBe('order_job-1');

    $empty = AssignCandidates::forDraft('company-1', null);
    expect($empty->needs())->toMatchArray(['weight_kg' => 0.0, 'vehicle_types' => [], 'skills' => [], 'start' => null, 'window_start' => null, 'window_end' => null]);
});

test('skills are words or options with a value or a label', function () {
    expect(AssignCandidates::skills([['value' => 'adr'], ['label' => 'chilled'], 'tail-lift', ['x' => 1], '', 7]))->toBe(['adr', 'chilled', 'tail-lift'])
        ->and(AssignCandidates::skills('adr'))->toBe([])
        ->and(AssignCandidates::skills(null))->toBe([]);
});

test('the console asks for the candidates of an order, of its vehicles, and of an offer', function () {
    covAssign_order();
    $controller = new OrderController();

    $drivers = covAssign_json($controller->candidates('order_o', new Request(['query' => '  Omar '])));
    expect($drivers['needs']['skills'])->toBe(['chilled', 'adr'])
        ->and(array_column($drivers['candidates'], 'id'))->toBe(['driver-2']);

    $vehicles = covAssign_json($controller->candidates('order_o', new Request(['for' => 'vehicles'])));
    expect(array_column($vehicles['candidates'], 'id'))->toBe(['v-1']);

    covManifests_Db::$connection->table('orders')->where('uuid', 'o')->update(['required_vehicle_type' => null]);
    expect(array_column(covAssign_json($controller->candidates('order_o', new Request(['for' => 'offer'])))['candidates'], 'id'))->toBe(['driver-1'])
        ->and(array_column(covAssign_json($controller->candidates('order_o', new Request(['for' => 'offer', 'distance' => 1])))['candidates'], 'id'))->toBe([]);

    $missing = $controller->candidates('order_nowhere', new Request());
    expect($missing->getStatusCode())->toBe(404)
        ->and(json_encode($missing->getData(true)))->toContain('Order not found.');
});

test('the console asks for the drivers of an order it is still writing', function () {
    $controller = new OrderController();

    $body = covAssign_json($controller->draftCandidates(new Request(['latitude' => '51.5', 'longitude' => '-0.12', 'weight_kg' => '12', 'vehicle_types' => 'van', 'skills' => 'adr,,chilled', 'window_start' => '2026-08-05T10:00:00Z', 'include' => 'driver-3', 'limit' => 2])));

    expect($body['needs'])->toMatchArray(['weight_kg' => 12.0, 'vehicle_types' => ['van'], 'skills' => ['adr', 'chilled'], 'start' => ['latitude' => 51.5, 'longitude' => -0.12], 'window_end' => null])
        ->and(array_column($body['candidates'], 'id'))->toBe(['driver-3', 'driver-1']);

    // With no limit asked, ten; with nowhere to start, no drive.
    $body = covAssign_json($controller->draftCandidates(new Request()));
    expect($body['needs']['start'])->toBeNull()
        ->and($body['candidates'])->toHaveCount(10)
        ->and(array_filter(array_column($body['candidates'], 'drive')))->toBe([]);
});
