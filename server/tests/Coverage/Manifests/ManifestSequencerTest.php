<?php

require_once __DIR__ . '/covManifestsHarness.php';

use Fleetbase\FleetOps\Models\Manifest;
use Fleetbase\FleetOps\Models\ManifestStop;
use Fleetbase\FleetOps\Support\Manifests\ManifestSequencer;
use Fleetbase\FleetOps\Support\Routing\MatrixProvider;
use Fleetbase\FleetOps\Support\Routing\RoutingProviderPolicy;
use Fleetbase\FleetOps\Tracking\ManifestRouteService;
use Fleetbase\LaravelMysqlSpatial\Types\Point;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    covManifests_Db::boot();
    Carbon::setTestNow('2026-08-05 09:00:00');
    // A line of places east of the driver (51.5, -0.12), about 1.4 km apart.
    foreach (range(1, 6) as $i) {
        covManifests_Db::place('p' . $i, 51.5, -0.12 + 0.02 * $i);
    }
    covManifests_Db::place('nowhere', null, null);
});

afterEach(function () {
    covManifests_Db::reset();
});

if (!function_exists('covManifests_seqStop')) {
    function covManifests_seqStop(string $uuid, int $sequence, ?string $place, array $attributes = []): ManifestStop
    {
        return covManifests_Db::stop($uuid, $sequence, array_merge(['place_uuid' => $place], $attributes));
    }

    function covManifests_seqOrder(string $uuid, array $roles, array $attributes = [], array $waypoint = []): void
    {
        $payload   = ['pickup_uuid' => $roles['pickup'] ?? null, 'dropoff_uuid' => $roles['dropoff'] ?? null];
        $waypoints = isset($roles['waypoint']) ? ['w-' . $uuid => array_merge(['place_uuid' => $roles['waypoint']], $waypoint)] : [];
        covManifests_Db::order($uuid, $attributes, $payload, $waypoints);
    }

    /** VROOM switched on for the organisation, answering with the given bodies in turn. */
    function covManifests_seqVroom(array $responses): HttpFactory
    {
        RoutingProviderPolicy::resolveVroomInstalledUsing(fn () => true);
        covManifests_Db::setting('vroom', ['api_host' => 'https://vroom.example.test', 'endpoint_mode' => 'saas']);
        $http     = new HttpFactory();
        $sequence = $http->sequence();
        foreach ($responses as $response) {
            is_int($response) ? $sequence->push('', $response) : $sequence->push($response);
        }
        $http->fake(['vroom.example.test/*' => $sequence]);
        app()->instance(HttpFactory::class, $http);
        Http::clearResolvedInstance(HttpFactory::class);

        return $http;
    }

    function covManifests_seqSteps(array $ids): array
    {
        return ['code' => 0, 'unassigned' => [], 'routes' => [['steps' => [['type' => 'start'], ...array_map(fn ($id) => ['type' => 'job', 'id' => $id], $ids), ['type' => 'end']]]]];
    }

    /** A road matrix for the manifest's current state, as a routing engine would have answered. */
    function covManifests_seqMatrix(Manifest $manifest, string $engine, ?string $reason, array $options = []): void
    {
        $points = ManifestSequencer::make()->state($manifest, null, $options)['points'];
        $key    = 'fleetops:matrix:' . md5(json_encode([
            'manifest:' . $manifest->uuid . ':' . (int) $manifest->revision,
            $manifest->company_uuid,
            array_map(fn (Point $point) => [round((float) $point->getLat(), 5), round((float) $point->getLng(), 5)], $points),
        ]));
        Cache::put($key, ['engine' => $engine, 'fallback_reason' => $reason] + MatrixProvider::straightLine($points, null), 600);
    }

    function covManifests_seqRoad(string $provider): callable
    {
        return function ($manifest, array $stops) use ($provider) {
            $legs   = array_map(fn ($stop) => ['to_stop' => $stop->public_id, 'distance_m' => 1000.0, 'duration_s' => 100.0], $stops);
            $legs[] = ['to_stop' => null, 'distance_m' => 1.0, 'duration_s' => 1.0];
            array_pop($legs);

            return ['polyline' => 'abc', 'distance_m' => 1000.0 * count($stops), 'duration_s' => 100.0 * count($stops), 'provider' => $provider, 'leg_geometry' => [], 'legs' => $legs, 'remaining' => true];
        };
    }
}

test('a route the driver would drive out of order is proposed in the order that drives least', function () {
    covManifests_Db::driver();
    $manifest = covManifests_Db::manifest();
    covManifests_seqStop('done', 1, 'p2', ['status' => 'completed']);
    covManifests_seqStop('a', 2, 'p4');
    covManifests_seqStop('b', 3, 'p1');
    covManifests_seqStop('c', 4, 'p3');
    covManifests_seqStop('e', 5, 'p2');
    $seen = [];

    $plan = ManifestSequencer::make()->plan($manifest, [
        'objective'      => 'bogus',
        'include_matrix' => true,
        'progress'       => function (array $step) use (&$seen) {
            $seen[] = $step['phase'];
            throw new RuntimeException('a client that went away');
        },
    ]);

    expect($plan['engine'])->toBe('builtin')
        ->and($plan['matrix'])->toBe('haversine')
        ->and($plan['fallback_reason'])->toBe('no_road_engine')
        ->and($plan['objective'])->toBe('time')
        ->and($plan['stop_ids'])->toBe(['stop_done', 'stop_b', 'stop_e', 'stop_c', 'stop_a'])
        ->and($plan['unchanged'])->toBeFalse()
        ->and($plan['moved'])->toBe(3)
        ->and($plan['after']['distance_m'])->toBeLessThan($plan['before']['distance_m'])
        ->and($plan['after']['measured'])->toBe('straight_line')
        ->and($plan['stops'][1])->toMatchArray(['id' => 'stop_b', 'from_sequence' => 3, 'to_sequence' => 2, 'locked' => false, 'held_by' => null, 'window_ok' => null])
        ->and($plan['matrix_ids'])->toBe(['start', 'stop_a', 'stop_b', 'stop_c', 'stop_e'])
        ->and($plan['durations'][0][0])->toBe(0)
        ->and($plan['start_at'])->toBe('2026-08-05T09:00:00.000000Z')
        ->and(array_column($plan['phases'], 'key'))->toBe(['matrix', 'solve', 'measure'])
        ->and($seen)->toBe(['matrix', 'solve', 'measure', 'done'])
        ->and($plan['violations'])->toBe([]);

    $sequencer = ManifestSequencer::make();
    expect($sequencer->proposal($plan['proposal_token'], $manifest))->toMatchArray(['manifest' => 'manifest-1', 'revision' => 1, 'stop_ids' => $plan['stop_ids'], 'engine' => 'builtin', 'violations' => 0])
        ->and($sequencer->proposal(null, $manifest))->toBeNull()
        ->and($sequencer->proposal('unknown', $manifest))->toBeNull()
        ->and($sequencer->proposal($plan['proposal_token'], new Manifest(['uuid' => 'other'])))->toBeNull();

    // Planned on distance, the same.
    expect(ManifestSequencer::make()->plan($manifest, ['objective' => 'distance', 'measure' => false])['stop_ids'])->toBe($plan['stop_ids']);
});

test('an order\'s points keep their order, and what cannot be placed is listed and kept last', function () {
    covManifests_Db::driver();
    $manifest = covManifests_Db::manifest();
    covManifests_seqOrder('o1', ['pickup' => 'p4', 'dropoff' => 'p1']);
    covManifests_seqOrder('o2', ['pickup' => 'nowhere', 'dropoff' => 'p2']);
    covManifests_seqStop('o1-drop', 1, 'p1', ['kind' => 'order_point', 'role' => 'dropoff', 'order_uuid' => 'o1']);
    covManifests_seqStop('o2-drop', 2, 'p2', ['kind' => 'order_point', 'role' => 'dropoff', 'order_uuid' => 'o2']);
    covManifests_seqStop('o1-pick', 3, 'p4', ['kind' => 'order_point', 'role' => 'pickup', 'order_uuid' => 'o1']);
    covManifests_seqStop('o2-pick', 4, 'nowhere', ['kind' => 'order_point', 'role' => 'pickup', 'order_uuid' => 'o2']);
    covManifests_seqStop('free', 5, 'p3');

    $plan = ManifestSequencer::make()->plan($manifest);
    $at   = array_flip($plan['stop_ids']);

    expect($at['stop_o1-pick'])->toBeLessThan($at['stop_o1-drop'])
        // The pickup with no place goes last; its drop-off follows it there.
        ->and(array_slice($plan['stop_ids'], -2))->toBe(['stop_o2-pick', 'stop_o2-drop'])
        ->and($plan['unassignable'])->toBe([['stop_id' => 'stop_o2-pick', 'reason' => 'no_location']])
        ->and($plan['violations'])->toBe([]);
});

test('a route with one stop to go has nothing to sequence, and ends back at the start when the vehicle returns', function () {
    covManifests_Db::insert('vehicles', ['uuid' => 'vehicle-1', 'public_id' => 'vehicle_one', 'company_uuid' => 'company-1', 'return_to_depot' => 1, 'created_at' => covManifests_Db::now()]);
    covManifests_Db::driver();
    $manifest = covManifests_Db::manifest(['vehicle_uuid' => 'vehicle-1']);
    covManifests_seqStop('only', 1, 'p1', ['planned_duration_s' => 60]);

    $plan = ManifestSequencer::make()->plan($manifest);

    expect($plan['matrix'])->toBeNull()
        ->and($plan['unchanged'])->toBeTrue()
        ->and($plan['proposal_token'])->toBeNull()
        ->and($plan['end_at'])->toBe(['kind' => 'start'])
        ->and($plan['return_to_start'])->toBeTrue()
        ->and($plan['after']['measured'])->toBe('straight_line')
        ->and($plan['stops'][0]['service_s'])->toBe(60)
        // There and back, plus a minute there.
        ->and(Carbon::parse($plan['after']['finish_at'])->timestamp - Carbon::now()->timestamp)->toBe((int) round($plan['after']['duration_s'] * 2 + 60))
        ->and(array_column($plan['phases'], 'key'))->toBe(['measure']);
});

test('the solver\'s view of a route: what is fixed, what moves, where it starts and ends', function () {
    covManifests_Db::insert('vehicles', ['uuid' => 'vehicle-1', 'public_id' => 'vehicle_one', 'company_uuid' => 'company-1', 'return_to_depot' => 1, 'created_at' => covManifests_Db::now()]);
    covManifests_Db::driver();
    $manifest = covManifests_Db::manifest(['vehicle_uuid' => 'vehicle-1']);
    covManifests_seqStop('done', 1, 'p1', ['status' => 'skipped']);
    covManifests_seqStop('here', 2, 'p2', ['status' => 'arrived', 'planned_duration_s' => 120]);
    covManifests_seqStop('lost', 3, 'nowhere');
    covManifests_seqStop('a', 4, 'p3', ['locked' => 1]);
    covManifests_seqStop('depot', 5, 'p4', ['kind' => 'depot', 'label' => 'Home yard']);
    covManifests_seqStop('b', 6, 'p5');
    $sequencer = ManifestSequencer::make();

    $state = $sequencer->state($manifest, new Point(51.0, 0.0), ['end_at_depot' => true, 'scope' => 'from', 'from_stop' => 'stop_b']);
    expect(array_map(fn ($s) => $s->public_id, $state['fixed']))->toBe(['stop_done', 'stop_here'])
        ->and(array_map(fn ($s) => $s->public_id, $state['optimise']))->toBe(['stop_a', 'stop_b', 'stop_depot'])
        ->and(array_map(fn ($s) => $s->public_id, $state['tail']))->toBe(['stop_lost'])
        ->and(array_map(fn ($s) => $s->public_id, $state['free']))->toBe(['stop_b'])
        ->and($state['realLockedCount'])->toBe(1)
        ->and(array_keys($state['scoped']))->toBe(['depot'])
        ->and($state['endAt'])->toBe(['kind' => 'depot', 'stop_id' => 'stop_depot', 'name' => 'Home yard'])
        ->and($state['returnToStart'])->toBeFalse()
        // The route starts at the stop the driver is at, after its service time.
        ->and($state['origin']->getLng())->toEqualWithDelta(-0.08, 0.000001)
        ->and($state['startTs'])->toBe(Carbon::now()->timestamp + 120)
        ->and($state['scope'])->toBe(['type' => 'from', 'from_stop' => 'stop_b', 'count' => null, 'keep_next' => false]);

    expect(fn () => $sequencer->state($manifest, null, ['scope' => 'from', 'from_stop' => 'stop_done']))->toThrow(InvalidArgumentException::class, 'from_stop_not_found');

    // Not ending at the depot; only the next stop moves.
    ManifestStop::where('uuid', 'here')->update(['status' => 'completed']);
    $state = $sequencer->state($manifest, new Point(51.0, 0.0), ['end_at_depot' => false, 'scope' => 'next', 'count' => 0]);
    expect($state['returnToStart'])->toBeFalse()
        ->and($state['endAt'])->toBeNull()
        ->and($state['scope']['count'])->toBe(1)
        ->and(array_keys($state['scoped']))->toBe(['depot', 'b'])
        ->and($state['origin']->getLat())->toBe(51.0);

    // Keep the next stop; a scope it does not know is the whole route; ending as the vehicle says.
    ManifestStop::where('uuid', 'a')->update(['locked' => 0]);
    $state = $sequencer->state($manifest, new Point(0.0, 0.0), ['keep_next' => true, 'scope' => 'sideways']);
    expect($state['scope']['type'])->toBe('all')
        ->and(array_keys($state['scoped']))->toBe(['a'])
        ->and($state['endAt'])->toBe(['kind' => 'start'])
        // An unusable position is ignored: the driver's own is used.
        ->and($state['origin']->getLng())->toEqualWithDelta(-0.12, 0.000001);

    // Nowhere known to start from: the first stop.
    covManifests_Db::$connection->table('drivers')->update(['location' => null]);
    $state = $sequencer->state(Manifest::where('uuid', 'manifest-1')->first());
    expect($state['warnings'])->toBe(['missing_driver_location'])
        ->and($state['origin']->getLng())->toEqualWithDelta(-0.06, 0.000001);
});

test('past the stop cap the rest keep their order, ahead of the stops with no place', function () {
    covManifests_Db::driver();
    $manifest = covManifests_Db::manifest();
    covManifests_seqStop('lost', 1, 'nowhere');
    foreach (range(1, ManifestSequencer::MAX_STOPS + 2) as $i) {
        covManifests_seqStop('s' . $i, $i + 1, 'p' . (($i % 6) + 1));
    }

    $state = ManifestSequencer::make()->state($manifest);

    expect($state['optimise'])->toHaveCount(ManifestSequencer::MAX_STOPS)
        ->and(array_map(fn ($s) => $s->public_id, $state['tail']))->toBe(['stop_s51', 'stop_s52', 'stop_lost'])
        ->and(array_column($state['unassignable'], 'reason'))->toBe(['no_location', 'over_limit', 'over_limit']);
});

test('a stop\'s window, service time and place among its order\'s points', function () {
    covManifests_Db::driver();
    covManifests_Db::manifest();
    covManifests_seqOrder('o1', ['pickup' => 'p1', 'waypoint' => 'p2', 'dropoff' => 'p3'], ['time_window_start' => '2026-08-05 10:00:00', 'time_window_end' => '2026-08-05 12:00:00'], ['service_time' => 90]);
    $sequencer = ManifestSequencer::make();
    $ts        = fn ($time) => Carbon::parse('2026-08-05 ' . $time)->timestamp;

    $drop     = covManifests_seqStop('drop', 3, 'p3', ['kind' => 'order_point', 'role' => 'dropoff', 'order_uuid' => 'o1']);
    $waypoint = covManifests_seqStop('wp', 2, 'p2', ['kind' => 'order_point', 'role' => 'waypoint', 'order_uuid' => 'o1', 'waypoint_uuid' => 'w-o1']);
    $pick     = covManifests_seqStop('pick', 1, 'p1', ['kind' => 'order_point', 'role' => 'pickup', 'order_uuid' => 'o1']);
    $custom   = covManifests_seqStop('fuel', 4, 'p4', ['kind' => 'fuel', 'planned_duration_s' => 300]);

    expect($sequencer->windowOf($drop))->toBe([$ts('10:00:00'), $ts('12:00:00')])
        // A waypoint with no window of its own takes the order's.
        ->and($sequencer->windowOf($waypoint))->toBe([$ts('10:00:00'), $ts('12:00:00')])
        ->and($sequencer->windowOf($pick))->toBeNull()
        ->and($sequencer->windowOf($custom))->toBeNull()
        ->and($sequencer->serviceOf($waypoint))->toBe(90)
        ->and($sequencer->serviceOf($custom))->toBe(300)
        ->and($sequencer->serviceOf($pick))->toBe(0);

    covManifests_Db::$connection->table('waypoints')->update(['time_window_end' => '2026-08-05 09:30:00']);
    Fleetbase\FleetOps\Support\ManifestStopRole::flush();
    expect($sequencer->windowOf(ManifestStop::where('uuid', 'wp')->first()))->toBe([null, $ts('09:30:00')]);

    // Points the order does not have, or of an order that is gone, still rank pickup first and return last.
    $ghostPick = covManifests_seqStop('gp', 5, 'p5', ['kind' => 'order_point', 'role' => 'pickup', 'order_uuid' => 'gone']);
    $ghostDrop = covManifests_seqStop('gd', 6, 'p6', ['kind' => 'order_point', 'role' => 'dropoff', 'order_uuid' => 'gone']);
    $ghostBack = covManifests_seqStop('gr', 7, 'p1', ['kind' => 'order_point', 'role' => 'return', 'order_uuid' => 'gone']);
    expect($sequencer->ranks([$pick, $waypoint, $drop, $custom, $ghostPick, $ghostDrop, $ghostBack]))->toBe(['pick' => 0, 'wp' => 1, 'drop' => 2, 'gp' => -1, 'gd' => 500, 'gr' => 1000])
        ->and(ManifestSequencer::pointOf(null))->toBeNull()
        ->and(ManifestSequencer::pointOf(new Point(0.0, 0.0)))->toBeNull()
        ->and(ManifestSequencer::pointOf(new class {
            public function __get($name)
            {
                throw new RuntimeException('no place');
            }
        }))->toBeNull();
});

test('VROOM sequences the route when the organisation runs it, and the built-in solver steps in when it cannot', function () {
    covManifests_Db::insert('vehicles', ['uuid' => 'vehicle-1', 'public_id' => 'vehicle_one', 'company_uuid' => 'company-1', 'return_to_depot' => 1, 'created_at' => covManifests_Db::now()]);
    covManifests_Db::driver();
    covManifests_Db::insert('schedule_items', ['uuid' => 'shift-1', 'public_id' => 'shift_one', 'company_uuid' => 'company-1', 'assignee_uuid' => 'driver-1', 'start_at' => '2026-08-05 08:00:00', 'end_at' => '2026-08-05 17:00:00', 'status' => 'scheduled', 'created_at' => covManifests_Db::now()]);
    $manifest = covManifests_Db::manifest(['vehicle_uuid' => 'vehicle-1']);
    covManifests_seqStop('a', 1, 'p3');
    covManifests_seqStop('b', 2, 'p1');
    covManifests_seqStop('c', 3, 'p2');
    $http = covManifests_seqVroom([
        covManifests_seqSteps([2, 3, 1]),
        ['code' => 0, 'unassigned' => [['id' => 1]], 'routes' => []],
        covManifests_seqSteps([2, 3]),
        500,
        // Worse than what the driver has: the driver's order stays.
        covManifests_seqSteps([1, 3, 2]),
    ]);
    $sequencer = ManifestSequencer::make();

    $plan = $sequencer->plan($manifest, ['objective' => 'distance']);
    expect($plan['engine'])->toBe('vroom')
        ->and($plan['stop_ids'])->toBe(['stop_b', 'stop_c', 'stop_a'])
        ->and($plan['shift_end'])->toBe('2026-08-05T17:00:00.000000Z');
    $http->assertSent(fn ($request) => $request['vehicles'][0] === ['id' => 1, 'start_index' => 0, 'profile' => 'car', 'end_index' => 0, 'time_window' => [0, 8 * 3600], 'costs' => ['per_hour' => 0, 'per_km' => 1000]]
        && count($request['jobs']) === 3 && !isset($request['shipments']));

    expect($sequencer->plan($manifest)['fallback_reason'])->toBe('vroom_unassigned')
        ->and($sequencer->plan($manifest)['fallback_reason'])->toBe('vroom_incomplete')
        ->and($sequencer->plan($manifest)['fallback_reason'])->toBe('vroom_failed')
        ->and(covManifests_Db::$log->messages('warning'))->toContain('VROOM could not sequence a manifest; the built-in solver is used.');

    ManifestStop::where('uuid', 'b')->update(['sequence' => 0]);
    ManifestStop::where('uuid', 'a')->update(['sequence' => 3]);
    ManifestStop::where('uuid', 'c')->update(['sequence' => 1]);
    $plan = $sequencer->plan(Manifest::where('uuid', 'manifest-1')->first());
    expect($plan['engine'])->toBe('vroom')->and($plan['unchanged'])->toBeTrue();

    // Held in place: by a lock, or by the run's own scope.
    expect($sequencer->plan($manifest, ['keep_next' => true])['fallback_reason'])->toBe('scoped');
    ManifestStop::where('uuid', 'b')->update(['locked' => 1]);
    $plan = $sequencer->plan($manifest);
    expect($plan['fallback_reason'])->toBe('locked_waypoints')
        ->and($plan['stops'][0])->toMatchArray(['id' => 'stop_b', 'locked' => true, 'held_by' => 'dispatch']);
});

test('VROOM is given an order as a shipment with its windows, and a waypoint it puts out of order is not taken', function () {
    covManifests_Db::driver();
    $manifest = covManifests_Db::manifest();
    covManifests_seqOrder('o1', ['pickup' => 'p1', 'waypoint' => 'p2', 'dropoff' => 'p3'], ['time_window_start' => '2026-08-05 10:00:00', 'time_window_end' => '2026-08-05 12:00:00'], ['time_window_end' => '2026-08-05 08:00:00']);
    covManifests_seqStop('pick', 1, 'p1', ['kind' => 'order_point', 'role' => 'pickup', 'order_uuid' => 'o1']);
    covManifests_seqStop('wp', 2, 'p2', ['kind' => 'order_point', 'role' => 'waypoint', 'order_uuid' => 'o1', 'waypoint_uuid' => 'w-o1']);
    covManifests_seqStop('drop', 3, 'p3', ['kind' => 'order_point', 'role' => 'dropoff', 'order_uuid' => 'o1']);
    covManifests_seqStop('loose', 4, 'p4');
    $http = covManifests_seqVroom([[
        'code'   => 0,
        'routes' => [['steps' => [['type' => 'pickup', 'id' => 1], ['type' => 'delivery', 'id' => 2], ['type' => 'job', 'id' => 3], ['type' => 'job', 'id' => 4], ['type' => 'break', 'id' => 9]]]],
    ]]);

    $plan = ManifestSequencer::make()->plan($manifest);

    expect($plan['engine'])->toBe('builtin')
        ->and($plan['fallback_reason'])->toBe('vroom_precedence')
        ->and($plan['stop_ids'])->toBe(['stop_pick', 'stop_wp', 'stop_loose', 'stop_drop'])
        // The waypoint's window was over before the day started.
        ->and(array_column($plan['violations'], 'type'))->toBe(['time_window'])
        ->and($plan['violations'][0]['stop_id'])->toBe('stop_wp');
    $http->assertSent(fn ($request) => $request['shipments'][0]['pickup'] === ['id' => 1, 'location_index' => 1, 'service' => 0]
        && $request['shipments'][0]['delivery']['time_windows'] === [[3600, 3 * 3600]]
        && $request['jobs'][0] === ['id' => 3, 'location_index' => 2, 'service' => 0]
        && $request['jobs'][1]['id'] === 4);
});

test('whether VROOM sequences the route is the organisation\'s and the platform\'s choice', function () {
    $manifest  = new Manifest(['company_uuid' => 'company-1']);
    $sequencer = ManifestSequencer::make();

    expect($sequencer->usesVroom($manifest))->toBeFalse();

    RoutingProviderPolicy::resolveVroomInstalledUsing(fn () => true);
    expect($sequencer->usesVroom($manifest))->toBeTrue();

    covManifests_Db::setting('company.company-1.routing', ['optimization_engine' => 'valhalla']);
    expect($sequencer->usesVroom($manifest))->toBeFalse();

    covManifests_Db::setting('company.company-1.fleet-ops.allocation-settings', ['allocation_engine' => 'vroom']);
    expect($sequencer->usesVroom($manifest))->toBeTrue();

    covManifests_Db::setting(RoutingProviderPolicy::SETTING_KEY, ['providers' => ['vroom' => false]]);
    Cache::forget(RoutingProviderPolicy::CACHE_KEY);
    expect($sequencer->usesVroom($manifest))->toBeFalse();

    Cache::forget(RoutingProviderPolicy::CACHE_KEY);
    covManifests_Db::$connection->getSchemaBuilder()->drop('settings');
    expect($sequencer->usesVroom($manifest))->toBeFalse();
});

test('a road matrix and a road answer are used and said as such', function () {
    covManifests_Db::driver();
    $manifest = covManifests_Db::manifest();
    covManifests_seqStop('a', 1, 'p3');
    covManifests_seqStop('b', 2, 'p1');
    covManifests_seqMatrix($manifest, 'osrm', 'engine_failed:valhalla');
    $routes = covManifests_Db::$routes;

    $routes->through = covManifests_seqRoad('osrm');
    $plan            = ManifestSequencer::make()->plan($manifest);
    expect($plan['matrix'])->toBe('osrm')
        ->and($plan['fallback_reason'])->toBeNull()
        ->and($plan['warnings'])->toBe(['engine_failed:valhalla'])
        ->and($plan['after'])->toMatchArray(['distance_m' => 2000, 'duration_s' => 200, 'measured' => 'road', 'provider' => 'osrm'])
        ->and($plan['after_route']['polyline'])->toBe('abc')
        ->and($plan['after_route'])->not->toHaveKey('remaining');

    $routes->through = covManifests_seqRoad('calculated');
    expect(ManifestSequencer::make()->plan($manifest)['after']['measured'])->toBe('straight_line');

    // The roads answered for the route as it is but not for the proposal: both come from the matrix.
    $calls           = 0;
    $routes->through = function ($manifest, array $stops, $from) use (&$calls) {
        return $calls++ % 2 === 0 ? covManifests_seqRoad('osrm')($manifest, $stops) : ManifestRouteService::unavailable(['down']);
    };
    $plan = ManifestSequencer::make()->plan($manifest);
    expect($plan['before']['measured'])->toBe('matrix')
        ->and($plan['after']['measured'])->toBe('matrix')
        ->and($plan['after_route'])->toBeNull();

    $routes->through = function () {
        throw new RuntimeException('roads closed');
    };
    expect(ManifestSequencer::make()->plan($manifest)['after']['measured'])->toBe('matrix')
        ->and(covManifests_Db::$log->messages('warning'))->toContain('A proposed manifest route could not be measured on the roads.');
});

test('a late arrival, the shift running over and points out of order are reported, not hidden', function () {
    covManifests_Db::driver();
    covManifests_Db::insert('schedule_items', ['uuid' => 'shift-1', 'public_id' => 'shift_one', 'company_uuid' => 'company-1', 'assignee_uuid' => 'driver-1', 'start_at' => '2026-08-05 08:00:00', 'end_at' => '2026-08-05 09:05:00', 'status' => 'scheduled', 'created_at' => covManifests_Db::now()]);
    $manifest = covManifests_Db::manifest();
    covManifests_seqOrder('o1', ['pickup' => 'p6', 'dropoff' => 'p5'], ['time_window_start' => '2026-08-05 09:20:00', 'time_window_end' => '2026-08-05 09:21:00']);
    // The drop-off is locked ahead of its pickup.
    covManifests_seqStop('drop', 1, 'p5', ['kind' => 'order_point', 'role' => 'dropoff', 'order_uuid' => 'o1', 'locked' => 1, 'meta' => json_encode(['locked_by' => 'driver'])]);
    covManifests_seqStop('pick', 2, 'p6', ['kind' => 'order_point', 'role' => 'pickup', 'order_uuid' => 'o1']);
    covManifests_seqStop('x', 3, 'p1');

    $plan = ManifestSequencer::make()->plan($manifest);

    expect($plan['warnings'])->toBe(['proposal_refused:precedence'])
        ->and($plan['unchanged'])->toBeTrue()
        ->and($plan['stops'][0]['held_by'])->toBe('driver')
        // Waited for its window, then late against nothing: the drop-off is reached after the window opens.
        ->and($plan['stops'][0]['eta'])->toBe('2026-08-05T09:20:00.000000Z')
        ->and(array_column($plan['violations'], 'type'))->toBe(['shift_end', 'precedence'])
        ->and($plan['violations'][1]['stop_id'])->toBe('stop_drop');

    // A window that ends before the driver can get there.
    covManifests_Db::$connection->table('orders')->update(['time_window_start' => null, 'time_window_end' => '2026-08-05 09:01:00']);
    $plan = ManifestSequencer::make()->plan(Manifest::where('uuid', 'manifest-1')->first());
    expect(array_column($plan['violations'], 'type'))->toBe(['time_window', 'shift_end', 'precedence'])
        ->and($plan['violations'][0]['late_s'])->toBeGreaterThan(0)
        ->and($plan['after']['windows_missed'])->toBe(1);
});

test('a proposal that would move a locked stop is not offered', function () {
    covManifests_Db::driver();
    $manifest = covManifests_Db::manifest();
    covManifests_seqStop('lost', 1, 'nowhere');
    covManifests_seqStop('held', 2, 'p1', ['locked' => 1]);

    $plan = ManifestSequencer::make()->plan($manifest);

    expect($plan['warnings'])->toBe(['proposal_refused:locked_moved'])
        ->and($plan['stop_ids'])->toBe(['stop_lost', 'stop_held'])
        ->and(covManifests_Db::$log->messages('warning'))->toContain('An optimised manifest sequence failed its own checks; the current order is kept.');
});

test('a sequence sent for a route must hold every stop still to do, once, with what cannot move where it is', function () {
    covManifests_Db::driver();
    $manifest = covManifests_Db::manifest();
    covManifests_seqOrder('o1', ['pickup' => 'p1', 'dropoff' => 'p2']);
    covManifests_seqStop('done', 1, 'p1', ['status' => 'completed']);
    covManifests_seqStop('here', 2, 'p2', ['status' => 'arrived']);
    covManifests_seqStop('pick', 3, 'p1', ['kind' => 'order_point', 'role' => 'pickup', 'order_uuid' => 'o1']);
    covManifests_seqStop('held', 4, 'p3', ['locked' => 1]);
    covManifests_seqStop('drop', 5, 'p2', ['kind' => 'order_point', 'role' => 'dropoff', 'order_uuid' => 'o1']);
    $sequencer = ManifestSequencer::make();
    $refusal   = fn (array $ids, array $options = []) => $sequencer->validate($manifest, $ids, $options)[1];

    expect($refusal(['stop_here', 'nope']))->toBe(['unknown_stop', 'A waypoint in the sequence is not on this route: nope.'])
        ->and($refusal([42])[1])->toBe('A waypoint in the sequence is not on this route: ?.')
        ->and($refusal(['stop_here', 'here'])[0])->toBe('duplicate_stop')
        ->and($refusal(['stop_here', 'stop_pick'])[0])->toBe('stops_mismatch')
        ->and($refusal(['stop_pick', 'stop_here', 'stop_held', 'stop_drop']))->toBe(['arrived_moved', 'Waypoint stop_here cannot move: you are at it.'])
        ->and($refusal(['stop_pick', 'stop_here', 'stop_held', 'stop_drop'], ['dispatch' => true])[1])->toBe('Waypoint stop_here cannot move: the driver is at it. Move it anyway to change that.')
        ->and($refusal(['stop_here', 'stop_held', 'stop_pick', 'stop_drop']))->toBe(['locked_moved', 'Waypoint stop_held cannot move: it is locked in place.'])
        ->and($refusal(['stop_here', 'stop_drop', 'stop_held', 'stop_pick'], ['dispatch' => true]))->toBe(['precedence', 'An order\'s waypoints must keep their order (pickup before drop-off): stop_drop.']);

    [$ordered, $none] = $sequencer->validate($manifest, ['stop_pick', 'stop_here', 'stop_drop', 'stop_held'], ['dispatch' => true, 'allow_arrived' => true]);
    expect($none)->toBeNull()
        ->and(array_map(fn ($s) => $s->public_id, $ordered))->toBe(['stop_done', 'stop_pick', 'stop_here', 'stop_drop', 'stop_held']);
});

test('applying a sequence renumbers the stops, works out their legs and totals, and says what changed', function () {
    covManifests_Db::driver();
    $manifest = covManifests_Db::manifest(['meta' => json_encode(['pending_proposal' => ['event' => 'x'], 'origin' => 'auto'])]);
    covManifests_seqStop('a', 1, 'p3');
    covManifests_seqStop('b', 2, 'p1');
    covManifests_seqStop('c', 3, 'p2');
    session(['user' => 'user-dispatch']);
    $sequencer = ManifestSequencer::make();

    [$ordered] = $sequencer->validate($manifest, ['stop_b', 'stop_c', 'stop_a']);
    $sequencer->apply($manifest, $ordered, 'dispatch', ManifestSequencer::SOURCE_OPTIMISE, null, ['note' => 'by hand'], ['engine' => 'builtin', 'matrix' => 'haversine']);

    $fresh = Manifest::where('uuid', 'manifest-1')->first();
    $event = covManifests_Db::events('sequenced')[0];
    expect(covManifests_Db::sequenceOf())->toBe(['stop_b', 'stop_c', 'stop_a'])
        ->and($fresh->revision)->toBe(2)
        ->and($fresh->optimized_by)->toBe('user-dispatch')
        ->and($fresh->meta)->toBe(['origin' => 'auto'])
        ->and($fresh->total_distance_m)->toBeGreaterThan(0)
        ->and(ManifestStop::where('uuid', 'b')->value('estimated_arrival'))->not->toBeNull()
        ->and($event->before['stops'])->toBe(['stop_a', 'stop_b', 'stop_c'])
        ->and($event->distance_delta_m)->toBeLessThan(0)
        ->and($event->meta)->toBe(['source' => 'optimise', 'engine' => 'builtin', 'matrix' => 'haversine', 'moved' => 3, 'note' => 'by hand']);

    // The totals before, from the proposal; nothing comparable after a manual change with no measure.
    [$ordered] = $sequencer->validate($fresh, ['stop_a', 'stop_b', 'stop_c']);
    $sequencer->apply($fresh, $ordered, 'driver', ManifestSequencer::SOURCE_MANUAL, new Point(51.5, -0.12), [], ['before' => ['distance_m' => 1, 'duration_s' => 1, 'measured' => 'road']]);
    $event = covManifests_Db::events('sequenced')[1];
    expect($event->distance_delta_m)->toBeNull()
        ->and($event->before['totals'])->toBe(['distance_m' => 1, 'duration_s' => 1, 'measured' => 'road'])
        ->and($event->meta)->toBe(['source' => 'manual', 'moved' => 3])
        ->and(Manifest::where('uuid', 'manifest-1')->value('optimized_by'))->toBe('user-dispatch');
});

test('a driver\'s sequence waiting for approval is held, and the route left as it is', function () {
    covManifests_Db::driver();
    $manifest = covManifests_Db::manifest(['meta' => json_encode(['origin' => 'auto'])]);
    covManifests_seqStop('a', 1, 'p3');
    covManifests_seqStop('b', 2, 'p1');
    $sequencer = ManifestSequencer::make();
    [$ordered] = $sequencer->validate($manifest, ['stop_b', 'stop_a']);

    $held  = $sequencer->propose($manifest, $ordered, 'driver', ManifestSequencer::SOURCE_MANUAL, ['note' => 'shorter'], ['before' => ['distance_m' => 900, 'duration_s' => 90], 'after' => ['distance_m' => 700, 'duration_s' => 80], 'engine' => 'builtin']);
    $event = covManifests_Db::events('proposed')[0];

    expect($held)->toBe(['pending' => true, 'proposal_id' => $event->uuid, 'revision' => 1])
        ->and(covManifests_Db::sequenceOf())->toBe(['stop_a', 'stop_b'])
        ->and($event->distance_delta_m)->toBe(-200)
        ->and($event->duration_delta_s)->toBe(-10)
        ->and($event->meta)->toBe(['status' => 'pending', 'source' => 'manual', 'engine' => 'builtin', 'moved' => 2, 'note' => 'shorter'])
        ->and(Manifest::where('uuid', 'manifest-1')->first()->meta['pending_proposal'])->toMatchArray(['event' => $event->uuid, 'revision' => 1, 'stop_ids' => ['stop_b', 'stop_a'], 'source' => 'manual', 'by' => 'driver']);

    $sequencer->propose($manifest, $ordered, 'driver', ManifestSequencer::SOURCE_MANUAL);
    expect(covManifests_Db::events('proposed')[1]->distance_delta_m)->toBeNull();
});

test('legs are worked out again as the stops stand, and a failure keeps what they had', function () {
    covManifests_Db::driver();
    $manifest = covManifests_Db::manifest();
    covManifests_seqStop('done', 1, 'p1', ['status' => 'completed']);
    covManifests_seqStop('a', 2, 'p2');
    covManifests_seqStop('b', 3, 'p3');
    covManifests_seqStop('lost', 4, 'nowhere');
    $sequencer = ManifestSequencer::make();

    $totals = $sequencer->recompute($manifest);
    expect($totals['measured'])->toBe('straight_line')
        ->and(Manifest::where('uuid', 'manifest-1')->value('total_distance_m'))->toBe($totals['distance_m'])
        ->and(ManifestStop::where('uuid', 'a')->value('distance_from_prev_m'))->toBeGreaterThan(0)
        ->and(ManifestStop::where('uuid', 'lost')->value('distance_from_prev_m'))->toBeNull();

    // A road answer gives each leg its own figures.
    covManifests_Db::$routes->through = covManifests_seqRoad('osrm');
    expect($sequencer->recompute($manifest)['measured'])->toBe('road')
        ->and(ManifestStop::where('uuid', 'b')->value('distance_from_prev_m'))->toBe(1000)
        ->and(ManifestStop::where('uuid', 'b')->value('duration_from_prev_s'))->toBe(100);
    covManifests_Db::$routes->through = null;

    // A matrix the solver cannot read: the legs are left as they were.
    $points = $sequencer->state($manifest)['points'];
    $key    = 'fleetops:matrix:' . md5(json_encode(['manifest:manifest-1:1', 'company-1', array_map(fn (Point $point) => [round((float) $point->getLat(), 5), round((float) $point->getLng(), 5)], $points)]));
    Cache::put($key, ['engine' => 'osrm', 'fallback_reason' => null, 'durations' => [new stdClass(), new stdClass(), new stdClass()], 'distances' => [new stdClass(), new stdClass(), new stdClass()]], 600);
    expect($sequencer->recompute($manifest))->toBeNull()
        ->and(covManifests_Db::$log->messages('warning'))->toContain('Legs of a manifest could not be worked out again.');

    [$ordered] = $sequencer->validate($manifest, ['stop_b', 'stop_a', 'stop_lost']);
    $sequencer->apply($manifest, $ordered, 'dispatch', ManifestSequencer::SOURCE_MANUAL);
    expect(covManifests_Db::sequenceOf())->toBe(['stop_done', 'stop_b', 'stop_a', 'stop_lost'])
        ->and(covManifests_Db::events('sequenced')[0]->after['totals'])->toBeNull()
        ->and(covManifests_Db::events('sequenced')[0]->before['totals'])->toBeNull()
        ->and(covManifests_Db::$log->messages('warning'))->toContain('Legs of a re-sequenced manifest could not be worked out.');
});

if (!class_exists('covManifests_SequencerProbe')) {
    /** The solver's inner steps, callable one at a time; each cost past the first few can be made slow. */
    class covManifests_SequencerProbe extends ManifestSequencer
    {
        public ?array $cycle = null;
        public int $slowFrom = PHP_INT_MAX;
        public int $costs    = 0;

        public function modelFor(array $state, array $matrix): array
        {
            return $this->model($state, $matrix, 'time');
        }

        public function search(array $model, array $order, float $deadline): array
        {
            return $this->localSearch($model, $order, $deadline);
        }

        public function solve(array $model, float $deadline): array
        {
            return $this->solveBuiltIn($model, $deadline);
        }

        public function insertion(array $model): array
        {
            return $this->cheapestInsertion($model);
        }

        protected function predecessors(array $model): array
        {
            return $this->cycle ?? parent::predecessors($model);
        }

        protected function cost(array $model, array $freeOrder): float
        {
            if (++$this->costs >= $this->slowFrom) {
                usleep(60000);
            }

            return parent::cost($model, $freeOrder);
        }
    }
}

test('the built-in solver stops when its time is up, and never loops on ranks it cannot order', function () {
    covManifests_Db::driver();
    $manifest = covManifests_Db::manifest();
    covManifests_seqStop('a', 1, 'p1');
    covManifests_seqStop('b', 2, 'p2');
    covManifests_seqStop('c', 3, 'p3');
    $probe = new covManifests_SequencerProbe();
    $state = $probe->state($manifest);
    $model = $probe->modelFor($state, MatrixProvider::straightLine($state['points'], null));

    expect($probe->search($model, [1], microtime(true) + 5))->toBe([1]);

    // Out of time in the middle of moving stretches, and in the middle of reversing them.
    $probe->costs    = 0;
    $probe->slowFrom = 2;
    expect($probe->search($model, [0, 1, 2], microtime(true) + 0.03))->toBe([0, 1, 2]);
    $twoStops           = $model;
    $twoStops['free']   = [0, 1];
    $twoStops['locked'] = [2 => 2];
    $probe->costs       = 0;
    $probe->slowFrom    = 4;
    expect($probe->search($twoStops, [0, 1], microtime(true) + 0.03))->toBe([0, 1]);

    // Out of time before the second start.
    $probe->costs    = 0;
    $probe->slowFrom = 1;
    expect($probe->solve($model, microtime(true) - 1))->toBe([0, 1, 2]);

    // Points that each say the other comes first are placed as they are.
    $probe->slowFrom = PHP_INT_MAX;
    $probe->cycle    = [0 => [1], 1 => [0], 2 => []];
    expect($probe->insertion($model))->toBe([2, 0, 1]);
});

test('a matrix that cannot be had, or a stop whose window cannot be read, does not stop the route being measured', function () {
    covManifests_Db::driver();
    $manifest = covManifests_Db::manifest();
    covManifests_seqOrder('o1', ['pickup' => 'p1', 'waypoint' => 'p2', 'dropoff' => 'p3']);
    covManifests_seqStop('a', 1, 'p1');
    covManifests_seqStop('b', 2, 'p2', ['kind' => 'order_point', 'role' => 'waypoint', 'order_uuid' => 'o1']);
    $sequencer = ManifestSequencer::make();

    Cache::swap(new Illuminate\Cache\Repository(new class extends Illuminate\Cache\ArrayStore {
        public function get($key)
        {
            if (str_starts_with($key, 'fleetops:matrix:')) {
                throw new RuntimeException('cache down');
            }

            return parent::get($key);
        }
    }));
    expect($sequencer->recompute($manifest)['measured'])->toBe('straight_line');

    [$ordered] = $sequencer->validate($manifest, ['stop_b', 'stop_a']);
    $sequencer->apply($manifest, $ordered, 'dispatch', ManifestSequencer::SOURCE_MANUAL);
    expect(covManifests_Db::sequenceOf())->toBe(['stop_b', 'stop_a'])
        ->and(covManifests_Db::events('sequenced')[0]->after['totals']['measured'])->toBe('straight_line');

    Fleetbase\FleetOps\Support\ManifestStopRole::flush();
    covManifests_Db::$connection->getSchemaBuilder()->drop('waypoints');
    expect($sequencer->windowOf(ManifestStop::where('uuid', 'b')->first()))->toBeNull();
});

test('a shift that cannot be looked up leaves the route without a shift end', function () {
    covManifests_Db::driver();
    $manifest = covManifests_Db::manifest();
    covManifests_seqStop('a', 1, 'p3');
    covManifests_seqStop('b', 2, 'p1');
    covManifests_Db::$connection->getSchemaBuilder()->drop('schedule_items');

    $state = ManifestSequencer::make()->state($manifest, null);

    expect($state['shiftEnd'])->toBeNull()
        ->and(array_map(fn ($stop) => $stop->public_id, $state['optimise']))->toBe(['stop_a', 'stop_b']);
});
