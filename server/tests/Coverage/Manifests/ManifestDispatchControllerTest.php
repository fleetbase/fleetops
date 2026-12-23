<?php

require_once __DIR__ . '/covManifestsHarness.php';

use Fleetbase\FleetOps\Http\Controllers\Internal\v1\ManifestDispatchController;
use Fleetbase\FleetOps\Models\Manifest;
use Fleetbase\FleetOps\Models\ManifestEvent;
use Fleetbase\FleetOps\Models\ManifestStop;
use Fleetbase\FleetOps\Support\Manifests\ManifestRevert;
use Fleetbase\FleetOps\Support\Manifests\ManifestSequencer;
use Fleetbase\FleetOps\Support\Manifests\ManifestStops;
use Fleetbase\FleetOps\Support\Manifests\ManifestStopSync;
use Fleetbase\LaravelMysqlSpatial\Types\Point;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

// Without illuminate/pagination, Builder::paginate() needs the page resolvers; the page itself is bound below.
if (!class_exists('Illuminate\\Pagination\\Paginator')) {
    eval('namespace Illuminate\\Pagination; class Paginator { public static function resolveCurrentPage($pageName = "page", $default = 1) { return $default; } public static function resolveCurrentPath($default = "/") { return $default; } }');
}
if (!class_exists('covManifests_Page')) {
    /** A page of results, as LengthAwarePaginator answers for it. */
    class covManifests_Page
    {
        public function __construct(public $items, public int $total, public int $perPage, public int $currentPage, public array $options = [])
        {
        }

        public function items(): array
        {
            return $this->items->all();
        }

        public function currentPage(): int
        {
            return $this->currentPage;
        }

        public function lastPage(): int
        {
            return max((int) ceil($this->total / $this->perPage), 1);
        }

        public function perPage(): int
        {
            return $this->perPage;
        }

        public function total(): int
        {
            return $this->total;
        }
    }
}

beforeEach(function () {
    covManifests_Db::boot();
    app()->bind('Illuminate\\Pagination\\LengthAwarePaginator', fn ($app, array $parameters = []) => new covManifests_Page(...array_values($parameters)));
    Carbon::setTestNow('2026-08-05 09:00:00');
    foreach (range(1, 4) as $i) {
        covManifests_Db::place('p' . $i, 51.5, -0.12 + 0.02 * $i);
    }
    covManifests_Db::place('nowhere', null, null);
    covManifests_Db::insert('users', ['uuid' => 'user-dispatch', 'public_id' => 'user_dispatch', 'company_uuid' => 'company-1', 'name' => 'Sam Dispatch']);
    covManifests_Db::driver();
    covManifests_Db::asDispatch();
});

afterEach(function () {
    covManifests_Db::reset();
});

if (!class_exists('covManifests_DispatchSequencer')) {
    /** The sequencer, made to fail where a test says. */
    class covManifests_DispatchSequencer extends ManifestSequencer
    {
        public bool $failApply  = false;
        public bool $failPlan   = false;
        public bool $failWindow = false;

        public function apply(Manifest $manifest, array $ordered, string $by, string $source, ?Point $from = null, array $meta = [], ?array $proposal = null): Manifest
        {
            if ($this->failApply) {
                throw new RuntimeException('disk full');
            }

            return parent::apply($manifest, $ordered, $by, $source, $from, $meta, $proposal);
        }

        public function plan(Manifest $manifest, array $options = []): array
        {
            if ($this->failPlan) {
                throw new RuntimeException('solver down');
            }

            return parent::plan($manifest, $options);
        }

        public function windowOf(ManifestStop $stop): ?array
        {
            if ($this->failWindow) {
                throw new RuntimeException('no window');
            }

            return parent::windowOf($stop);
        }
    }

    class covManifests_DispatchStops extends ManifestStops
    {
        public bool $failFit = false;
        public bool $failAdd = false;

        public function fit(Manifest $manifest, Point $point, int $serviceS = 0, ?Point $from = null, ?array $bounds = null): array
        {
            if ($this->failFit) {
                throw new RuntimeException('no matrix');
            }

            return parent::fit($manifest, $point, $serviceS, $from, $bounds);
        }

        public function add(Manifest $manifest, array $attributes, int $position, string $by, ?Point $from = null, array $meta = []): ManifestStop
        {
            if ($this->failAdd) {
                throw new RuntimeException('disk full');
            }

            return parent::add($manifest, $attributes, $position, $by, $from, $meta);
        }
    }
}

if (!function_exists('covManifests_dispatch')) {
    function covManifests_dispatch(): ManifestDispatchController
    {
        return new ManifestDispatchController();
    }

    function covManifests_dispatchRequest(array $input = [], string $method = 'POST'): Request
    {
        return Request::create('/int/v1/manifests', $method, $input);
    }

    function covManifests_json($response): array
    {
        return $response->getData(true);
    }

    /** A route of three stops of no order, the first one locked by dispatch. */
    function covManifests_dispatchRoute(array $manifest = []): Manifest
    {
        $route = covManifests_Db::manifest($manifest);
        covManifests_Db::stop('a', 1, ['place_uuid' => 'p3']);
        covManifests_Db::stop('b', 2, ['place_uuid' => 'p1']);
        covManifests_Db::stop('c', 3, ['place_uuid' => 'p2']);

        return $route;
    }

    function covManifests_proposal(array $attributes = []): ManifestEvent
    {
        $event = ManifestEvent::create(array_merge([
            'company_uuid'  => 'company-1',
            'manifest_uuid' => 'manifest-1',
            'type'          => 'proposed',
            'source'        => 'driver',
            'driver_uuid'   => 'driver-1',
            'revision'      => 1,
            'before'        => ['stops' => ['stop_a', 'stop_b', 'stop_c']],
            'after'         => ['stops' => ['stop_b', 'stop_c', 'stop_a']],
            'meta'          => ['status' => 'pending', 'source' => 'manual', 'moved' => 3],
            'created_at'    => Carbon::now(),
        ], $attributes));

        return $event;
    }
}

test('the day shows each route with its stops, progress and road, and routes still being driven from earlier', function () {
    covManifests_dispatchRoute();
    ManifestStop::where('uuid', 'a')->update(['status' => 'completed']);
    ManifestStop::where('uuid', 'c')->update(['estimated_arrival' => '2026-08-05 10:00:00', 'planned_duration_s' => 300]);
    covManifests_Db::manifest(['uuid' => 'carried', 'public_id' => 'carried', 'status' => 'in_progress', 'scheduled_date' => '2026-08-04', 'created_at' => '2026-08-04 07:00:00']);
    covManifests_Db::manifest(['uuid' => 'cancelled', 'public_id' => 'cancelled', 'status' => 'cancelled']);
    covManifests_Db::manifest(['uuid' => 'other-co', 'public_id' => 'other_co', 'company_uuid' => 'company-2']);
    covManifests_proposal();
    covManifests_Db::$routes->whole = fn ($manifest) => ['polyline' => 'xyz', 'distance_m' => 4200, 'duration_s' => 600, 'provider' => 'osrm'];

    $day = covManifests_json(covManifests_dispatch()->day(covManifests_dispatchRequest(['date' => '2026-08-05'], 'GET')));

    expect($day['date'])->toBe('2026-08-05')
        ->and($day['pending_proposals'])->toBe(1)
        ->and(array_column($day['manifests'], 'id'))->toBe(['carried', 'manifest_one'])
        ->and($day['manifests'][0]['carried_over'])->toBeTrue()
        ->and($day['manifests'][0]['route'])->toBeNull()
        ->and($day['manifests'][1])->toMatchArray([
            'status'            => 'active',
            'revision'          => 1,
            'total'             => 3,
            'done'              => 1,
            'current_stop_id'   => 'stop_b',
            'finish_at'         => '2026-08-05T10:05:00.000000Z',
            'pending_proposals' => 1,
            'carried_over'      => false,
            'route'             => ['polyline' => 'xyz', 'distance_m' => 4200, 'duration_s' => 600, 'provider' => 'osrm'],
        ])
        ->and($day['manifests'][1]['driver'])->toMatchArray(['id' => 'driver_one', 'name' => 'Dana Driver', 'online' => true])
        ->and($day['manifests'][1]['stops'][0])->toMatchArray(['id' => 'stop_a', 'sequence' => 1, 'status' => 'completed', 'kind' => 'custom', 'role' => null, 'name' => 'Place p3', 'location' => ['latitude' => 51.5, 'longitude' => -0.06]]);

    // Without the road; a road that cannot be drawn is left out; an unreadable date is today.
    expect(covManifests_json(covManifests_dispatch()->day(covManifests_dispatchRequest(['geometry' => '0'], 'GET')))['manifests'][1]['route'])->toBeNull();
    covManifests_Db::$routes->whole = function () {
        throw new RuntimeException('no roads');
    };
    $day = covManifests_json(covManifests_dispatch()->day(covManifests_dispatchRequest(['date' => 'not a date'], 'GET')));
    expect($day['date'])->toBe('2026-08-05')
        ->and($day['manifests'][1]['route'])->toBeNull()
        ->and(covManifests_Db::$log->messages('info'))->toContain('A manifest route could not be drawn for the day view.');

    // A day long gone shows only its own routes.
    expect(covManifests_json(covManifests_dispatch()->day(covManifests_dispatchRequest(['date' => '2026-07-01'], 'GET')))['manifests'])->toBe([]);
});

test('the panel lists the stops with their windows, locks and orders, and the proposals', function () {
    covManifests_Db::insert('vehicles', ['uuid' => 'vehicle-1', 'public_id' => 'vehicle_one', 'company_uuid' => 'company-1', 'name' => 'Van 7', 'plate_number' => 'AB12', 'created_at' => covManifests_Db::now()]);
    covManifests_Db::manifest(['vehicle_uuid' => 'vehicle-1', 'optimized_at' => '2026-08-05 08:30:00']);
    covManifests_Db::insert('tracking_numbers', ['uuid' => 'tn-1', 'public_id' => 'tn_1', 'tracking_number' => 'TRK1', 'company_uuid' => 'company-1']);
    covManifests_Db::order('o1', ['tracking_number_uuid' => 'tn-1', 'time_window_end' => '2026-08-05 12:00:00'], ['pickup_uuid' => 'p1', 'dropoff_uuid' => 'p2']);
    covManifests_Db::stop('pick', 1, ['place_uuid' => 'p1', 'kind' => 'order_point', 'role' => 'pickup', 'order_uuid' => 'o1', 'status' => 'arrived', 'actual_arrival' => '2026-08-05 08:55:00']);
    covManifests_Db::stop('drop', 2, ['place_uuid' => 'p2', 'kind' => 'order_point', 'role' => 'dropoff', 'order_uuid' => 'o1', 'locked' => 1, 'meta' => json_encode(['locked_by' => 'driver']), 'estimated_arrival' => '2026-08-05 09:30:00']);
    covManifests_Db::stop('fuel', 3, ['place_uuid' => 'p3', 'kind' => 'fuel', 'label' => 'Fill up']);
    covManifests_proposal(['after' => ['stops' => ['stop_pick', 'stop_fuel', 'stop_drop']]]);

    $plan = covManifests_json(covManifests_dispatch()->plan('manifest_one'));

    expect($plan['manifest'])->toMatchArray(['id' => 'manifest_one', 'pending_proposals' => 1, 'current_stop_id' => 'stop_pick', 'optimized_at' => '2026-08-05T08:30:00.000000Z'])
        ->and($plan['manifest']['vehicle'])->toBe(['id' => 'vehicle_one', 'name' => 'Van 7', 'plate_number' => 'AB12'])
        ->and($plan['stops'][0])->toMatchArray(['id' => 'stop_pick', 'status' => 'arrived', 'actual_arrival' => '2026-08-05T08:55:00.000000Z', 'order' => ['id' => 'order_o1', 'tracking_number' => 'TRK1'], 'removable' => false, 'window_end' => null])
        ->and($plan['stops'][1])->toMatchArray(['id' => 'stop_drop', 'locked' => true, 'locked_by' => 'driver', 'eta' => '2026-08-05T09:30:00.000000Z', 'window_end' => '2026-08-05T12:00:00.000000Z'])
        ->and($plan['stops'][2])->toMatchArray(['id' => 'stop_fuel', 'label' => 'Fill up', 'removable' => true, 'order' => null])
        ->and($plan['proposals'][0]['detail']['after'][1])->toBe(['id' => 'stop_fuel', 'name' => 'Place p3', 'status' => 'pending'])
        ->and($plan['settings'])->toBe(['driver_changes_need_approval' => false, 'kinds' => ['fuel', 'break', 'depot', 'custom'], 'optimisation_engine' => 'builtin']);

    // What cannot be read is left out, not failed on.
    $sequencer             = new covManifests_DispatchSequencer();
    $sequencer->failWindow = true;
    app()->instance(ManifestSequencer::class, $sequencer);
    app()->instance(ManifestStopSync::class, new class extends ManifestStopSync {
        public function syncManifest(Manifest $manifest, string $source = 'order_flow'): void
        {
            throw new RuntimeException('sync down');
        }
    });
    expect(covManifests_json(covManifests_dispatch()->plan('manifest-1'))['stops'][1]['window_end'])->toBeNull();

    expect(covManifests_dispatch()->plan('nope')->getStatusCode())->toBe(404);
    session(['company' => null]);
    expect(covManifests_dispatch()->plan('manifest_one')->getStatusCode())->toBe(404);
});

test('the history is paged newest first, and the proposals are listed for a route, a day or the company', function () {
    covManifests_dispatchRoute();
    covManifests_Db::manifest(['uuid' => 'later', 'public_id' => 'later', 'scheduled_date' => '2026-08-06', 'driver_uuid' => null]);
    foreach (range(1, 3) as $i) {
        ManifestEvent::create(['company_uuid' => 'company-1', 'manifest_uuid' => 'manifest-1', 'type' => 'status', 'source' => 'system', 'after' => ['status' => 'active'], 'revision' => 1, 'created_at' => Carbon::now()->addMinutes($i)]);
    }
    $mine  = covManifests_proposal(['created_at' => Carbon::now()->subMinute()]);
    $later = covManifests_proposal(['manifest_uuid' => 'later']);

    $page = covManifests_json(covManifests_dispatch()->events(covManifests_dispatchRequest(['limit' => 2, 'page' => 2], 'GET'), 'manifest_one'));
    expect($page['meta'])->toBe(['current_page' => 2, 'last_page' => 2, 'per_page' => 2, 'total' => 4])
        ->and(count($page['events']))->toBe(2)
        ->and(covManifests_dispatch()->events(covManifests_dispatchRequest(), 'nope')->getStatusCode())->toBe(404);

    expect(array_column(covManifests_json(covManifests_dispatch()->manifestProposals('manifest_one'))['proposals'], 'id'))->toBe([$mine->uuid])
        ->and(covManifests_dispatch()->manifestProposals('nope')->getStatusCode())->toBe(404)
        ->and(array_column(covManifests_json(covManifests_dispatch()->proposals(covManifests_dispatchRequest([], 'GET')))['proposals'], 'id'))->toBe([$mine->uuid, $later->uuid])
        ->and(array_column(covManifests_json(covManifests_dispatch()->proposals(covManifests_dispatchRequest(['date' => '2026-08-06'], 'GET')))['proposals'], 'manifest_id'))->toBe(['later']);
});

test('dispatch sends a new order for a route, checked against the route as it stands', function () {
    covManifests_dispatchRoute();
    covManifests_Db::manifest(['uuid' => 'closed', 'public_id' => 'closed', 'status' => 'cancelled']);
    $send = fn (array $input, string $id = 'manifest_one') => covManifests_dispatch()->sequence(covManifests_dispatchRequest($input), $id);

    expect($send([], 'nope')->getStatusCode())->toBe(404)
        ->and(covManifests_json($send([], 'closed')))->toBe(['error' => 'This route was cancelled.', 'code' => 'manifest_closed'])
        ->and(covManifests_json($send(['stop_ids' => []]))['code'])->toBe('stop_ids_required')
        ->and(covManifests_json($send(['stop_ids' => ['stop_a']]))['code'])->toBe('revision_required')
        ->and(covManifests_json($send(['stop_ids' => ['stop_a'], 'revision' => 5])))->toBe(['error' => 'The route changed since you opened it. It has been read again.', 'errors' => ['The route changed since you opened it. It has been read again.'], 'code' => 'revision_changed', 'revision' => 1])
        ->and($send(['stop_ids' => ['stop_a'], 'revision' => 1])->getStatusCode())->toBe(422)
        ->and(covManifests_json($send(['stop_ids' => ['stop_a'], 'revision' => 1]))['code'])->toBe('stops_mismatch');

    // With the proposal it came from: its numbers are used.
    $plan  = ManifestSequencer::make()->plan(Manifest::where('uuid', 'manifest-1')->first());
    $panel = covManifests_json($send(['stop_ids' => $plan['stop_ids'], 'revision' => 1, 'source' => 'optimise', 'proposal_token' => $plan['proposal_token']]));
    expect(array_column($panel['stops'], 'id'))->toBe(['stop_b', 'stop_c', 'stop_a'])
        ->and($panel['manifest']['revision'])->toBe(2)
        ->and(covManifests_Db::events('sequenced')[0]->meta)->toMatchArray(['source' => 'optimise', 'engine' => 'builtin', 'proposal_token_used' => true]);

    // A token for another order is not used.
    $panel = covManifests_json($send(['stop_ids' => ['stop_a', 'stop_b', 'stop_c'], 'revision' => 2, 'proposal_token' => $plan['proposal_token']]));
    expect(array_column($panel['stops'], 'id'))->toBe(['stop_a', 'stop_b', 'stop_c'])
        ->and(covManifests_Db::events('sequenced')[1]->meta)->toBe(['source' => 'manual', 'moved' => 3]);

    $sequencer            = new covManifests_DispatchSequencer();
    $sequencer->failApply = true;
    app()->instance(ManifestSequencer::class, $sequencer);
    $failed = $send(['stop_ids' => ['stop_b', 'stop_a', 'stop_c'], 'revision' => 3]);
    expect($failed->getStatusCode())->toBe(500)
        ->and(covManifests_json($failed)['code'])->toBe('sequence_failed')
        ->and(covManifests_Db::sequenceOf())->toBe(['stop_a', 'stop_b', 'stop_c']);
});

test('dispatch re-optimises a route, as a dry run with names or applied at once', function () {
    covManifests_dispatchRoute();
    covManifests_Db::manifest(['uuid' => 'closed', 'public_id' => 'closed', 'status' => 'cancelled']);
    $optimise = fn (array $input, string $id = 'manifest_one') => covManifests_dispatch()->optimize(covManifests_dispatchRequest($input), $id);

    expect($optimise([], 'nope')->getStatusCode())->toBe(404)
        ->and($optimise([], 'closed')->getStatusCode())->toBe(422);

    $dry = covManifests_json($optimise(['dry_run' => 1, 'objective' => 'distance']));
    expect($dry['objective'])->toBe('distance')
        ->and($dry['stop_ids'])->toBe(['stop_b', 'stop_c', 'stop_a'])
        ->and(array_column($dry['stops'], 'name'))->toBe(['Place p1', 'Place p2', 'Place p3'])
        ->and(covManifests_Db::sequenceOf())->toBe(['stop_a', 'stop_b', 'stop_c']);

    $panel = covManifests_json($optimise([]));
    expect(array_column($panel['stops'], 'id'))->toBe(['stop_b', 'stop_c', 'stop_a'])
        ->and(covManifests_Db::events('sequenced')[0]->meta['source'])->toBe('optimise');

    // Already the best order: nothing is written.
    $panel = covManifests_json($optimise([]));
    expect($panel['manifest']['revision'])->toBe(2)->and(covManifests_Db::events('sequenced'))->toHaveCount(1);

    $sequencer           = new covManifests_DispatchSequencer();
    $sequencer->failPlan = true;
    app()->instance(ManifestSequencer::class, $sequencer);
    $failed = $optimise([]);
    expect($failed->getStatusCode())->toBe(503)
        ->and(covManifests_json($failed)['code'])->toBe('optimise_failed')
        ->and(covManifests_Db::$log->messages('warning'))->toContain('A manifest could not be optimised for dispatch.');
});

test('dispatch adds a stop of its own where it says, or where it fits best', function () {
    covManifests_dispatchRoute();
    covManifests_Db::manifest(['uuid' => 'closed', 'public_id' => 'closed', 'status' => 'cancelled']);
    covManifests_Db::navigator(['hoursOfServiceRules' => 'us_fmcsa']);
    $add = fn (array $input, string $id = 'manifest_one') => covManifests_dispatch()->addStop(covManifests_dispatchRequest($input), $id);

    expect($add([], 'nope')->getStatusCode())->toBe(404)
        ->and($add([], 'closed')->getStatusCode())->toBe(422)
        ->and(covManifests_json($add(['kind' => 'lunch']))['code'])->toBe('invalid_kind')
        ->and(covManifests_json($add(['planned_duration_s' => 'long']))['code'])->toBe('invalid_duration')
        ->and(covManifests_json($add(['planned_duration_s' => 50000]))['code'])->toBe('invalid_duration')
        ->and(covManifests_json($add(['place' => 'place_unknown'])))->toBe(['error' => 'That place is not one of your organisation\'s.', 'code' => 'unknown_place'])
        ->and(covManifests_json($add(['place' => 'place_p4', 'after_stop_id' => 'stop_nope']))['code'])->toBe('unknown_stop');

    // After a stop, with a label trimmed to size and the break's default length.
    $response = $add(['kind' => 'break', 'place' => 'place_p4', 'after_stop_id' => 'stop_a', 'label' => '  ' . str_repeat('L', 130) . ' ']);
    $stop     = ManifestStop::where('kind', 'break')->first();
    expect($response->getStatusCode())->toBe(201)
        ->and(covManifests_Db::sequenceOf())->toBe(['stop_a', $stop->public_id, 'stop_b', 'stop_c'])
        ->and($stop->planned_duration_s)->toBe(1800)
        ->and(mb_strlen($stop->label))->toBe(120)
        ->and($stop->added_by)->toBe('dispatch')
        ->and(end(covManifests_Db::events('stop_added'))->meta)->toMatchArray(['position' => 1, 'placed' => 'given']);

    // At a position, given as coordinates, with a duration.
    $add(['kind' => 'custom', 'latitude' => 51.6, 'longitude' => -0.2, 'name' => 'Gate 4', 'position' => -3, 'planned_duration_s' => '90', 'label' => '   ']);
    $gate = ManifestStop::where('planned_duration_s', 90)->first();
    expect(covManifests_Db::sequenceOf()[0])->toBe($gate->public_id)
        ->and($gate->label)->toBeNull()
        ->and($gate->place->name)->toBe('Gate 4');

    // Where it fits best.
    $add(['kind' => 'fuel', 'place' => 'place_p2']);
    expect(end(covManifests_Db::events('stop_added'))->meta)->toMatchArray(['placed' => 'best', 'measured' => 'straight_line'])
        ->and(ManifestStop::where('kind', 'fuel')->value('planned_duration_s'))->toBe(600);

    // Nowhere to price it: last.
    $stops          = new covManifests_DispatchStops();
    $stops->failFit = true;
    app()->instance(ManifestStops::class, $stops);
    $add(['kind' => 'depot', 'place' => 'place_p1']);
    expect(end(covManifests_Db::sequenceOf()))->toBe(ManifestStop::where('kind', 'depot')->value('public_id'));

    $stops->failAdd = true;
    $failed         = $add(['kind' => 'depot', 'place' => 'place_p1', 'position' => 0]);
    expect($failed->getStatusCode())->toBe(500)
        ->and(covManifests_json($failed)['code'])->toBe('add_stop_failed')
        ->and(covManifests_Db::$log->messages('warning'))->toContain('Dispatch could not add a stop to a manifest.');
});

test('dispatch takes its own stops off, and only those still to do', function () {
    covManifests_dispatchRoute();
    covManifests_Db::order('o1', [], ['pickup_uuid' => 'p1']);
    covManifests_Db::stop('order', 4, ['place_uuid' => 'p1', 'kind' => 'order_point', 'role' => 'pickup', 'order_uuid' => 'o1']);
    ManifestStop::where('uuid', 'a')->update(['status' => 'arrived']);
    ManifestStop::where('uuid', 'b')->update(['status' => 'completed']);
    $remove = fn (string $stop, string $id = 'manifest_one') => covManifests_json(covManifests_dispatch()->removeStop($id, $stop));

    expect($remove('stop_a', 'nope'))->toBe(['error' => 'Waypoint not found.'])
        ->and($remove('stop_nope'))->toBe(['error' => 'Waypoint not found.'])
        ->and($remove('stop_order')['code'])->toBe('order_stop')
        ->and($remove('stop_a')['error'])->toBe('The driver is at this waypoint: it can be marked done or skipped, not removed.')
        ->and($remove('stop_b')['error'])->toBe('This waypoint is done already.')
        ->and(array_column($remove('c')['stops'], 'id'))->toBe(['stop_a', 'stop_b', 'stop_order']);

    // The last stop of a route the builder made and nobody started: the route goes with it.
    covManifests_Db::manifest(['uuid' => 'auto', 'public_id' => 'auto', 'status' => 'draft', 'meta' => json_encode(['origin' => 'auto'])]);
    covManifests_Db::stop('only', 1, ['manifest_uuid' => 'auto', 'place_uuid' => 'p1']);
    expect($remove('stop_only', 'auto'))->toBe(['id' => 'auto', 'deleted' => true]);
});

test('dispatch locks a stop still to do in place, against the route it read', function () {
    covManifests_dispatchRoute();
    ManifestStop::where('uuid', 'c')->update(['status' => 'skipped']);
    $lock = fn (array $input, string $stop, string $id = 'manifest_one') => covManifests_dispatch()->lockStop(covManifests_dispatchRequest($input), $id, $stop);

    expect(covManifests_json($lock([], 'stop_a', 'nope')))->toBe(['error' => 'Waypoint not found.'])
        ->and(covManifests_json($lock([], 'stop_c'))['code'])->toBe('stop_not_pending')
        ->and($lock(['revision' => 9, 'locked' => true], 'stop_a')->getStatusCode())->toBe(409);

    $panel = covManifests_json($lock(['revision' => 1, 'locked' => true], 'stop_b'));
    expect($panel['stops'][1])->toMatchArray(['id' => 'stop_b', 'locked' => true, 'locked_by' => 'dispatch'])
        ->and($panel['manifest']['revision'])->toBe(2);
});

test('dispatch approves, declines and reverts through the panel', function () {
    covManifests_dispatchRoute(['meta' => json_encode(['origin' => 'auto'])]);
    $first  = covManifests_proposal();
    $second = covManifests_proposal(['after' => ['stops' => ['stop_c', 'stop_b', 'stop_a']]]);
    ManifestEvent::where('uuid', $second->uuid)->update(['meta' => json_encode(['status' => 'pending', 'source' => 'manual'])]);
    $other = covManifests_proposal(['company_uuid' => 'company-2']);

    expect(covManifests_json(covManifests_dispatch()->approve('nope')))->toBe(['error' => 'Proposal not found.'])
        ->and(covManifests_json(covManifests_dispatch()->approve($other->uuid)))->toBe(['error' => 'Proposal not found.'])
        ->and(covManifests_json(covManifests_dispatch()->decline(covManifests_dispatchRequest(), 'nope')))->toBe(['error' => 'Proposal not found.'])
        ->and(covManifests_json(covManifests_dispatch()->revert('nope')))->toBe(['error' => 'Change not found.']);

    $panel = covManifests_json(covManifests_dispatch()->approve($first->uuid));
    expect(array_column($panel['stops'], 'id'))->toBe(['stop_b', 'stop_c', 'stop_a'])
        ->and(covManifests_json(covManifests_dispatch()->approve($first->uuid)))->toBe(['error' => 'This proposal was approved already.', 'errors' => ['This proposal was approved already.'], 'code' => 'already_decided']);

    // Declined with a reason; a reason too long, or not text, is refused.
    expect(covManifests_json(covManifests_dispatch()->decline(covManifests_dispatchRequest(['reason' => str_repeat('x', 501)]), $second->uuid))['code'])->toBe('invalid_reason')
        ->and(covManifests_json(covManifests_dispatch()->decline(covManifests_dispatchRequest(['reason' => ['x']]), $second->uuid))['code'])->toBe('invalid_reason');
    $panel = covManifests_json(covManifests_dispatch()->decline(covManifests_dispatchRequest(['reason' => '  Not today  ']), $second->uuid));
    expect($panel['manifest']['id'])->toBe('manifest_one')
        ->and(ManifestEvent::where('uuid', $second->uuid)->first()->meta)->toMatchArray(['status' => 'declined', 'decline_reason' => 'Not today', 'decided_by_name' => 'Sam Dispatch'])
        ->and(covManifests_json(covManifests_dispatch()->decline(covManifests_dispatchRequest(), $second->uuid))['code'])->toBe('already_decided');

    // On a route that is gone, the decline is all there is to say.
    $gone = covManifests_proposal();
    Manifest::where('uuid', 'manifest-1')->delete();
    expect(covManifests_json(covManifests_dispatch()->decline(covManifests_dispatchRequest(['reason' => ' ']), $gone->uuid)))->toBe(['declined' => true]);
    Manifest::withTrashed()->where('uuid', 'manifest-1')->restore();

    // The approved change put back.
    $sequenced = covManifests_Db::events('sequenced')[0];
    $panel     = covManifests_json(covManifests_dispatch()->revert($sequenced->uuid));
    expect(array_column($panel['stops'], 'id'))->toBe(['stop_a', 'stop_b', 'stop_c'])
        ->and(covManifests_json(covManifests_dispatch()->revert($sequenced->uuid))['code'])->toBe('not_revertable');

    app()->instance(ManifestRevert::class, new class extends ManifestRevert {
        public function revert(ManifestEvent $event): array
        {
            throw new RuntimeException('locked');
        }
    });
    $failed = covManifests_dispatch()->revert($sequenced->uuid);
    expect($failed->getStatusCode())->toBe(500)
        ->and(covManifests_json($failed)['code'])->toBe('revert_failed');

    session(['company' => null]);
    expect(covManifests_dispatch()->revert($sequenced->uuid)->getStatusCode())->toBe(404);
});
