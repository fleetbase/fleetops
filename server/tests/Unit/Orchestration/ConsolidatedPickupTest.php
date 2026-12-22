<?php

if (!function_exists('Fleetbase\Traits\config')) {
    eval('namespace Fleetbase\Traits; function config($key = null, $default = null) { return $key === "api.cache.enabled" ? false : $default; }');
}

if (!function_exists('Fleetbase\Models\config')) {
    eval('namespace Fleetbase\Models; function config($key = null, $default = null) { return $key === "fleetbase.connection.db" ? "mysql" : $default; }');
}

use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\Vehicle;
use Fleetbase\FleetOps\Orchestration\Engines\RouteSequencingEngine;
use Fleetbase\FleetOps\Orchestration\Engines\VroomOrchestrationEngine;
use Fleetbase\FleetOps\Orchestration\Support\ConsolidatedPickup;
use Fleetbase\FleetOps\Orchestration\Support\OrchestrationPayloadBuilder;
use Fleetbase\FleetOps\Orchestration\Support\RouteMetrics;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/*
 * Consolidated pickup: `pickups_first` (load everything, then deliver) and
 * `start_at = home_hub` (routes start at the vehicle's home place).
 */

class FleetOpsConsolidatedVroomProbe extends VroomOrchestrationEngine
{
    public array $payloads = [];

    /** Echo every job and shipment delivery back on the first vehicle's route, in payload order. */
    protected function callVroom(array $vroomPayload): array
    {
        $this->payloads[] = $vroomPayload;
        $vehicle          = $vroomPayload['vehicles'][0];
        $steps            = [['type' => 'start', 'arrival' => 1778900000]];
        foreach ($vroomPayload['jobs'] ?? [] as $index => $job) {
            $steps[] = ['type' => 'job', 'id' => $job['id'], 'arrival' => 1778900600 + $index * 600, 'duration' => 600 * ($index + 1), 'distance' => 5000 * ($index + 1)];
        }
        $steps[] = ['type' => 'end'];

        return [
            'routes'     => [['description' => $vehicle['description'], 'steps' => $steps, 'distance' => 5000 * count($vroomPayload['jobs'] ?? []), 'duration' => 600 * count($vroomPayload['jobs'] ?? [])]],
            'unassigned' => [],
            'summary'    => ['routes' => 1, 'distance' => 1, 'duration' => 1],
        ];
    }
}

class FleetOpsConsolidatedVehicleFake extends Vehicle
{
    public ?object $locationFake = null;

    public function getAttribute($key)
    {
        if ($key === 'location') {
            return $this->locationFake;
        }
        if ($key === 'skills' || $key === 'custom_fields') {
            return [];
        }

        return parent::getAttribute($key);
    }
}

function consolidatedPoint(float $lat, float $lng): object
{
    return new class($lat, $lng) {
        public function __construct(private float $lat, private float $lng)
        {
        }

        public function getLat(): float
        {
            return $this->lat;
        }

        public function getLng(): float
        {
            return $this->lng;
        }
    };
}

function consolidatedPlace(string $id, float $lat, float $lng): object
{
    return (object) ['public_id' => $id, 'uuid' => $id . '-uuid', 'location' => consolidatedPoint($lat, $lng)];
}

function consolidatedOrder(string $publicId, ?object $pickup, ?object $dropoff, ?string $vehicleUuid = null, $vehicle = null): Order
{
    $payload = new class($pickup, $dropoff) {
        public Collection $entities;
        public Collection $waypoints;

        public function __construct(public ?object $pickup, public ?object $dropoff)
        {
            $this->entities  = collect([(object) ['weight' => 100, 'weight_unit' => 'kg', 'length' => 1, 'width' => 1, 'height' => 1, 'dimensions_unit' => 'm']]);
            $this->waypoints = collect();
        }

        public function relationLoaded(string $relation): bool
        {
            return false;
        }
    };

    $order = new Order();
    $order->setRawAttributes(['uuid' => $publicId . '-uuid', 'public_id' => $publicId, 'required_skills' => [], 'custom_fields' => [], 'vehicle_assigned_uuid' => $vehicleUuid], true);
    $order->setAppends([]);
    $order->setRelation('payload', $payload);
    if ($vehicle) {
        $order->setRelation('vehicle', $vehicle);
    }

    return $order;
}

function consolidatedVehicle(string $publicId, ?object $location, ?object $home = null, array $attributes = []): FleetOpsConsolidatedVehicleFake
{
    $vehicle = new FleetOpsConsolidatedVehicleFake();
    $vehicle->setRawAttributes(array_merge([
        'uuid'             => $publicId . '-uuid',
        'public_id'        => $publicId,
        'payload_capacity' => 1000,
        'return_to_depot'  => true,
        'home_place_uuid'  => $home ? $home->uuid : null,
    ], $attributes), true);
    $vehicle->setAppends([]);
    $vehicle->locationFake = $location;
    $vehicle->setRelation('driver', null);
    $vehicle->setRelation('homePlace', $home);

    return $vehicle;
}

test('options are read leniently and default to today\'s behaviour', function () {
    expect(ConsolidatedPickup::enabled([]))->toBeFalse()
        ->and(ConsolidatedPickup::enabled(['pickups_first' => 'true']))->toBeTrue()
        ->and(ConsolidatedPickup::enabled(['pickups_first' => '0']))->toBeFalse()
        ->and(ConsolidatedPickup::startAt([]))->toBe('current_location')
        ->and(ConsolidatedPickup::startAt(['start_at' => 'somewhere']))->toBe('current_location')
        ->and(ConsolidatedPickup::startAt(['start_at' => 'home_hub']))->toBe('home_hub');
});

test('a route starts at the home hub when asked and the vehicle has one, else at its current location', function () {
    $hub        = consolidatedPlace('place_hub', 1.30, 103.80);
    $withHome   = consolidatedVehicle('vehicle_home', consolidatedPoint(1.20, 103.70), $hub);
    $noHome     = consolidatedVehicle('vehicle_bare', consolidatedPoint(1.20, 103.70));
    $nullIsland = consolidatedVehicle('vehicle_zero', consolidatedPoint(1.20, 103.70), consolidatedPlace('place_zero', 0, 0));

    $home = ConsolidatedPickup::resolveStart($withHome, ['start_at' => 'home_hub']);
    expect($home['source'])->toBe('home_hub')
        ->and($home['place_id'])->toBe('place_hub')
        ->and($home['fallback'])->toBeFalse()
        ->and($home['location']->getLat())->toBe(1.30);

    // without the option the home hub is ignored
    expect(ConsolidatedPickup::resolveStart($withHome, [])['source'])->toBe('current_location')
        ->and(ConsolidatedPickup::resolveStart($withHome, [])['location']->getLat())->toBe(1.20);

    $fallback = ConsolidatedPickup::resolveStart($noHome, ['start_at' => 'home_hub']);
    expect($fallback)->toMatchArray(['source' => 'current_location', 'fallback' => true, 'place_id' => null]);

    // a home place without real coordinates counts as none
    expect(ConsolidatedPickup::resolveStart($nullIsland, ['start_at' => 'home_hub'])['fallback'])->toBeTrue();
});

test('vehicle entries start and end at the home hub and say so', function () {
    $hub     = consolidatedPlace('place_hub', 1.30, 103.80);
    $entries = OrchestrationPayloadBuilder::buildVehicles(collect([
        consolidatedVehicle('vehicle_home', consolidatedPoint(1.20, 103.70), $hub),
        consolidatedVehicle('vehicle_bare', consolidatedPoint(1.25, 103.75)),
    ]), ['start_at' => 'home_hub']);

    expect($entries[0])->toMatchArray([
        'start'         => [103.80, 1.30],
        'end'           => [103.80, 1.30],
        'start_source'  => 'home_hub',
        'home_place_id' => 'place_hub',
    ])
        ->and($entries[1])->toMatchArray([
            'start'         => [103.75, 1.25],
            'start_source'  => 'current_location',
            'home_place_id' => null,
        ]);

    // the default keeps the old entry shape
    $plain = OrchestrationPayloadBuilder::buildVehicles(collect([consolidatedVehicle('vehicle_home', consolidatedPoint(1.20, 103.70), $hub)]));
    expect($plain[0]['start'])->toBe([103.70, 1.20])
        ->and($plain[0])->not->toHaveKeys(['start_source', 'home_place_id']);
});

test('pickups are ordered by nearest place from the start and a place\'s pickups stay together', function () {
    $pickups = [
        ['order_id' => 'order_a', 'place_id' => 'place_far', 'place_uuid' => 'far-uuid', 'lat' => 1.50, 'lng' => 103.90],
        ['order_id' => 'order_b', 'place_id' => 'place_near', 'place_uuid' => 'near-uuid', 'lat' => 1.21, 'lng' => 103.71],
        ['order_id' => 'order_c', 'place_id' => 'place_far', 'place_uuid' => 'far-uuid', 'lat' => 1.50, 'lng' => 103.90],
        ['order_id' => 'order_d', 'place_id' => 'place_near', 'place_uuid' => 'near-uuid', 'lat' => 1.21, 'lng' => 103.71],
    ];

    $ordered = ConsolidatedPickup::orderPickups([1.20, 103.70], $pickups);

    expect(array_column($ordered, 'order_id'))->toBe(['order_b', 'order_d', 'order_a', 'order_c'])
        ->and(array_column($ordered, 'position'))->toBe([1, 2, 3, 4])
        ->and(ConsolidatedPickup::allAtStart([1.21, 103.71], array_slice($pickups, 1, 1)))->toBeTrue()
        ->and(ConsolidatedPickup::allAtStart([1.20, 103.70], $pickups))->toBeFalse();
});

test('vroom plans one-hub pickups first from the hub with loaded jobs and the drive there added', function () {
    $engine  = new FleetOpsConsolidatedVroomProbe();
    $hub     = consolidatedPlace('place_hub', 1.30, 103.80);
    $vehicle = consolidatedVehicle('vehicle_one', consolidatedPoint(1.20, 103.70), null, [
        'time_window_start' => Carbon::createFromTimestamp(1778900000),
        'time_window_end'   => Carbon::createFromTimestamp(1778940000),
    ]);
    $orders = collect([
        consolidatedOrder('order_a', $hub, consolidatedPlace('drop_a', 1.35, 103.85)),
        consolidatedOrder('order_b', $hub, consolidatedPlace('drop_b', 1.40, 103.90)),
    ]);

    $result  = $engine->allocate($orders, collect([$vehicle]), ['pickups_first' => true, 'profile' => 'driving']);
    $payload = $engine->payloads[0];
    $leg     = RouteMetrics::measure([1.20, 103.70], [['order_id' => 'hub', 'lat' => 1.30, 'lng' => 103.80]], 0);

    // every order is a job at its drop-off whose load is on board from the start
    expect($payload)->not->toHaveKey('shipments')
        ->and($payload['jobs'])->toHaveCount(2)
        ->and($payload['jobs'][0]['location'])->toBe([103.85, 1.35])
        ->and($payload['jobs'][0]['delivery'])->toBe([100, 1000, 0, 1])
        ->and($payload['jobs'][0])->not->toHaveKey('amount')
        // the vehicle starts at the hub, available once it can be there, and returns home
        ->and($payload['vehicles'][0]['start'])->toBe([103.80, 1.30])
        ->and($payload['vehicles'][0]['end'])->toBe([103.70, 1.20])
        ->and($payload['vehicles'][0]['time_window'][0])->toBe(1778900000 + $leg['duration'])
        ->and($leg['duration'])->toBeGreaterThan(0);

    expect($result['assignments'][0])->toMatchArray([
        'order_id'          => 'order_a',
        'sequence'          => 1,
        'pickup_sequence'   => 1,
        'pickup_position'   => 1,
        'pickup_place_id'   => 'place_hub',
        'pickup_place_uuid' => 'place_hub-uuid',
        'pickup_arrival'    => 1778900000,
        'distance'          => 5000 + $leg['distance'],
        'duration'          => 600 + $leg['duration'],
    ])
        ->and($result['assignments'][1])->toMatchArray(['sequence' => 2, 'pickup_sequence' => 1, 'pickup_position' => 2, 'pickup_place_id' => 'place_hub'])
        ->and($result['summary']['pickups_first'])->toBe([
            'enabled'          => true,
            'honoured'         => true,
            'loading'          => 'single_hub',
            'estimated_routes' => [],
        ])
        // totals are added up again with the drive to the hub
        ->and($result['summary'])->not->toHaveKeys(['distance', 'duration', 'warnings']);
});

test('vroom plans several hubs as a loading tour ahead of its deliveries and warns the times are estimates', function () {
    $engine  = new FleetOpsConsolidatedVroomProbe();
    $vehicle = consolidatedVehicle('vehicle_one', consolidatedPoint(1.20, 103.70));
    $orders  = collect([
        consolidatedOrder('order_far', consolidatedPlace('hub_far', 1.45, 103.95), consolidatedPlace('drop_a', 1.35, 103.85)),
        consolidatedOrder('order_near', consolidatedPlace('hub_near', 1.22, 103.72), consolidatedPlace('drop_b', 1.40, 103.90)),
    ]);

    $result  = $engine->allocate($orders, collect([$vehicle]), ['pickups_first' => true, 'profile' => 'driving']);
    $payload = $engine->payloads[0];

    expect($payload['vehicles'][0]['start'])->toBe([103.70, 1.20])
        ->and(array_column($payload['jobs'], 'location'))->toBe([[103.85, 1.35], [103.90, 1.40]])
        ->and(collect($result['assignments'])->keyBy('order_id')->map(fn ($a) => $a['pickup_position'])->all())->toBe(['order_far' => 2, 'order_near' => 1])
        ->and(array_column($result['assignments'], 'arrival'))->toBe([null, null])
        ->and(array_column($result['assignments'], 'route_distance'))->toBe([null, null])
        ->and($result['summary']['pickups_first'])->toMatchArray(['honoured' => true, 'loading' => 'per_route', 'estimated_routes' => ['vehicle_one']])
        ->and($result['summary']['warnings'][0])->toMatchArray(['code' => 'pickups_first_loading_estimated', 'vehicle_ids' => ['vehicle_one']]);

    // RouteMetrics then estimates the whole route: the loading tour, then the deliveries
    $annotated = RouteMetrics::annotate($result, $orders, collect([$vehicle]), 1778900000);
    $expected  = RouteMetrics::measure([1.20, 103.70], [
        ['order_id' => 'p1', 'lat' => 1.22, 'lng' => 103.72],
        ['order_id' => 'p2', 'lat' => 1.45, 'lng' => 103.95],
        ['order_id' => 'order_far', 'lat' => 1.35, 'lng' => 103.85],
        ['order_id' => 'order_near', 'lat' => 1.40, 'lng' => 103.90],
    ], 1778900000);

    expect($annotated['assignments'][0]['route_distance'])->toBe($expected['distance'])
        ->and($annotated['assignments'][1]['arrival'])->toBe($expected['orders']['order_near']['arrival'])
        ->and($annotated['summary']['metrics'])->toBe('estimated');
});

test('without pickups first vroom still sends shipments', function () {
    $engine = new FleetOpsConsolidatedVroomProbe();
    $hub    = consolidatedPlace('place_hub', 1.30, 103.80);

    $engine->allocate(collect([consolidatedOrder('order_a', $hub, consolidatedPlace('drop_a', 1.35, 103.85))]), collect([consolidatedVehicle('vehicle_one', consolidatedPoint(1.20, 103.70))]), ['profile' => 'driving']);

    expect($engine->payloads[0])->toHaveKey('shipments')
        ->and($engine->payloads[0])->not->toHaveKey('jobs');
});

test('the route sequencer loads every pickup first, a place at a time, then delivers', function () {
    $engine  = new RouteSequencingEngine();
    $hubNear = consolidatedPlace('hub_near', 1.21, 103.71);
    $hubFar  = consolidatedPlace('hub_far', 1.30, 103.80);
    $vehicle = consolidatedVehicle('vehicle_one', consolidatedPoint(1.20, 103.70));

    $orders = collect([
        consolidatedOrder('order_a', $hubFar, consolidatedPlace('drop_a', 1.50, 104.00), 'vehicle_one-uuid', $vehicle),
        consolidatedOrder('order_b', $hubNear, consolidatedPlace('drop_b', 1.31, 103.81), 'vehicle_one-uuid', $vehicle),
        consolidatedOrder('order_c', $hubFar, consolidatedPlace('drop_c', 1.40, 103.90), 'vehicle_one-uuid', $vehicle),
    ]);

    $result = $engine->sequence($orders, ['pickups_first' => true]);
    $byId   = collect($result['assignments'])->keyBy('order_id');

    // loads: hub_near (b), then hub_far (a, c together); deliveries by nearest from hub_far
    expect($byId->map(fn ($a) => $a['pickup_position'])->all())->toBe(['order_a' => 2, 'order_b' => 1, 'order_c' => 3])
        ->and($byId->map(fn ($a) => $a['sequence'])->all())->toBe(['order_a' => 3, 'order_b' => 1, 'order_c' => 2])
        ->and($byId->pluck('pickup_sequence')->unique()->all())->toBe([1])
        ->and($byId['order_a']['pickup_place_id'])->toBe('hub_far')
        ->and($byId['order_c']['pickup_place_id'])->toBe('hub_far')
        // every pickup comes before the first delivery
        ->and($byId->max('pickup_arrival'))->toBeLessThan($byId->min('arrival'))
        ->and($result['summary']['pickups_first'])->toBe(['enabled' => true, 'honoured' => true]);
});

test('finalize puts pickups first on an engine\'s routes that ignored it and describes the loads', function () {
    $hub     = consolidatedPlace('place_hub', 1.30, 103.80);
    $home    = consolidatedPlace('place_home', 1.10, 103.60);
    $vehicle = consolidatedVehicle('vehicle_one', consolidatedPoint(1.20, 103.70), $home);
    $bare    = consolidatedVehicle('vehicle_two', consolidatedPoint(1.25, 103.75));
    $orders  = collect([
        consolidatedOrder('order_a', $hub, consolidatedPlace('drop_a', 1.35, 103.85)),
        consolidatedOrder('order_b', consolidatedPlace('hub_two', 1.12, 103.62), consolidatedPlace('drop_b', 1.40, 103.90)),
        consolidatedOrder('order_c', $hub, consolidatedPlace('drop_c', 1.45, 103.95)),
        consolidatedOrder('order_d', null, consolidatedPlace('drop_d', 1.45, 103.95)),
    ]);

    $result = ConsolidatedPickup::finalize([
        'assignments' => [
            ['order_id' => 'order_a', 'vehicle_id' => 'vehicle_one', 'sequence' => 1, 'arrival' => 10, 'route_distance' => 99],
            ['order_id' => 'order_b', 'vehicle_id' => 'vehicle_one', 'sequence' => 2, 'arrival' => 20, 'route_distance' => 99],
            ['order_id' => 'order_c', 'vehicle_id' => 'vehicle_one', 'sequence' => 3, 'arrival' => 30, 'route_distance' => 99],
            ['order_id' => 'order_d', 'vehicle_id' => 'vehicle_two', 'sequence' => 1, 'arrival' => 40],
        ],
        'unassigned' => [],
        'summary'    => ['engine' => 'greedy', 'distance' => 99],
    ], $orders, collect([$vehicle, $bare]), ['pickups_first' => true, 'start_at' => 'home_hub']);

    $byId = collect($result['assignments'])->keyBy('order_id');

    // from the home hub, hub_two is nearest; the two hub orders load together
    expect($byId->map(fn ($a) => $a['pickup_position'] ?? null)->all())->toBe(['order_a' => 2, 'order_b' => 1, 'order_c' => 3, 'order_d' => null])
        ->and($byId['order_a']['pickup_sequence'])->toBe(1)
        ->and($byId['order_a']['arrival'])->toBeNull()
        ->and($byId['order_a']['route_distance'])->toBeNull()
        // a route with no pickups is left as it was
        ->and($byId['order_d']['arrival'])->toBe(40)
        ->and($result['summary'])->not->toHaveKey('distance')
        ->and($result['summary']['metrics'])->toBe('estimated')
        ->and($result['summary']['pickups_first'])->toBe([
            'enabled'  => true,
            'honoured' => false,
            'routes'   => [
                'vehicle_one' => ['loads' => [
                    ['position' => 1, 'place_id' => 'hub_two', 'place_uuid' => 'hub_two-uuid', 'order_ids' => ['order_b']],
                    ['position' => 2, 'place_id' => 'place_hub', 'place_uuid' => 'place_hub-uuid', 'order_ids' => ['order_a', 'order_c']],
                ]],
            ],
        ])
        ->and($result['summary']['start_at'])->toBe([
            'mode'     => 'home_hub',
            'vehicles' => [
                ['vehicle_id' => 'vehicle_one', 'start' => 'home_hub', 'place_id' => 'place_home', 'fallback' => false],
                ['vehicle_id' => 'vehicle_two', 'start' => 'current_location', 'place_id' => null, 'fallback' => true],
            ],
        ])
        ->and(array_column($result['summary']['warnings'], 'code'))->toBe(['pickups_first_reordered', 'home_hub_missing'])
        ->and($result['summary']['warnings'][1]['vehicle_id'])->toBe('vehicle_two');
});

test('finalize leaves a result alone without the options and keeps an engine\'s own pickups first', function () {
    $plain = ['assignments' => [['order_id' => 'order_a', 'vehicle_id' => 'vehicle_one', 'sequence' => 1]], 'unassigned' => [], 'summary' => ['engine' => 'vroom']];
    expect(ConsolidatedPickup::finalize($plain, collect(), collect(), []))->toBe($plain);

    $honoured = [
        'assignments' => [['order_id' => 'order_a', 'vehicle_id' => 'vehicle_one', 'sequence' => 1, 'pickup_sequence' => 1, 'pickup_position' => 1, 'pickup_place_id' => 'place_hub', 'pickup_place_uuid' => 'hub-uuid', 'arrival' => 10]],
        'unassigned'  => [],
        'summary'     => ['engine' => 'vroom', 'pickups_first' => ['enabled' => true, 'honoured' => true, 'loading' => 'single_hub']],
    ];
    $result = ConsolidatedPickup::finalize($honoured, collect(), collect(), ['pickups_first' => true]);

    expect($result['assignments'][0]['arrival'])->toBe(10)
        ->and($result['summary'])->not->toHaveKey('warnings')
        ->and($result['summary']['pickups_first']['loading'])->toBe('single_hub')
        ->and($result['summary']['pickups_first']['routes']['vehicle_one']['loads'][0]['order_ids'])->toBe(['order_a']);
});
