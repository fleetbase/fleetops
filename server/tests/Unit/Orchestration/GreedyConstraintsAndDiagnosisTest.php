<?php

use Carbon\Carbon;
use Fleetbase\FleetOps\Orchestration\Engines\CapacityAllocationEngine;
use Fleetbase\FleetOps\Orchestration\Engines\GreedyOrchestrationEngine;
use Fleetbase\FleetOps\Orchestration\Support\OrchestrationPayloadBuilder;
use Fleetbase\FleetOps\Orchestration\Support\UnassignedReasons;
use Fleetbase\FleetOps\Orchestration\Support\UnplacedDiagnosis;

/*
 * The greedy engine places several orders per vehicle, skips the vehicles an
 * order does not fit (capacity, skills, shift), and says for every vehicle why
 * it could not take an order it left out. UnplacedDiagnosis gives the same
 * per-vehicle explanation after engines that do not explain themselves.
 */

function greedyFit_point(float $lat, float $lng): object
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

function greedyFit_driver(string $publicId, string $name, array $skills = [], array $attributes = []): object
{
    return (object) array_merge(['public_id' => $publicId, 'name' => $name, 'skills' => $skills], $attributes);
}

function greedyFit_vehicle(string $publicId, string $plate, ?object $driver, ?array $at = [1.30, 103.80], array $attributes = []): object
{
    return (object) array_merge([
        'public_id'    => $publicId,
        'plate_number' => $plate,
        'driver'       => $driver,
        'location'     => $at ? greedyFit_point($at[0], $at[1]) : null,
    ], $attributes);
}

function greedyFit_order(string $publicId, float $kg = 0, array $pickup = [1.301, 103.801], array $attributes = []): object
{
    $entities = $kg > 0 ? collect([(object) ['weight' => $kg, 'weight_unit' => 'kg']]) : collect();

    return (object) array_merge([
        'public_id'             => $publicId,
        'orchestrator_priority' => 0,
        'scheduled_at'          => null,
        'payload'               => (object) [
            'pickup'   => (object) ['lat' => $pickup[0], 'lng' => $pickup[1]],
            'dropoff'  => null,
            'entities' => $entities,
        ],
    ], $attributes);
}

test('greedy places several orders on one vehicle by default and one each with allow_multi_order off', function () {
    $engine   = new GreedyOrchestrationEngine();
    $vehicles = collect([greedyFit_vehicle('vehicle_a', 'GBB-1001', greedyFit_driver('driver_a', 'Ava Driver'))]);
    $orders   = collect([greedyFit_order('one'), greedyFit_order('two'), greedyFit_order('three')]);

    $multi  = $engine->allocate($orders, $vehicles);
    $single = $engine->allocate($orders, $vehicles, ['allow_multi_order' => false]);

    expect(array_column($multi['assignments'], 'sequence'))->toBe([1, 2, 3])
        ->and($multi['unassigned'])->toBe([])
        ->and($multi['summary'])->not->toHaveKey('unassigned_reasons')
        ->and($single['assignments'])->toHaveCount(1)
        ->and($single['unassigned'])->toBe(['two', 'three'])
        ->and($single['summary']['unassigned_reasons'][0]['details'][0])->toMatchArray([
            'vehicle_id'    => 'vehicle_a',
            'driver_id'     => 'driver_a',
            'vehicle_label' => 'GBB-1001',
            'driver_name'   => 'Ava Driver',
            'reason'        => 'single_order_limit',
            'message'       => 'GBB-1001 (Ava Driver): already has its one order (one order per vehicle)',
        ]);
});

test('greedy skips vehicles an order no longer fits and says why each one could not take it', function () {
    $engine   = new GreedyOrchestrationEngine();
    $vehicles = collect([
        greedyFit_vehicle('vehicle_a', 'GBB-1001', greedyFit_driver('driver_a', 'Ava Driver'), [1.30, 103.80], ['payload_capacity' => 10]),
        greedyFit_vehicle('vehicle_b', 'GBB-1002', greedyFit_driver('driver_b', 'Ken Driver'), [1.45, 103.95], ['payload_capacity' => 3]),
    ]);
    // Priorities fix the order the engine takes them in.
    $orders = collect([greedyFit_order('heavy', 8, attributes: ['orchestrator_priority' => 2]), greedyFit_order('more', 4, attributes: ['orchestrator_priority' => 1])]);

    $result = $engine->allocate($orders, $vehicles);
    $reason = $result['summary']['unassigned_reasons'][0];

    expect($result['assignments'])->toHaveCount(1)
        ->and($result['assignments'][0])->toMatchArray(['order_id' => 'heavy', 'vehicle_id' => 'vehicle_a'])
        ->and($result['unassigned'])->toBe(['more'])
        ->and($reason['reason'])->toBe('capacity_exceeded')
        ->and(array_column($reason['details'], 'message'))->toBe([
            'GBB-1001 (Ava Driver): full — 8 of 10 kg used, this order needs 4 kg',
            'GBB-1002 (Ken Driver): too small — holds 3 kg, this order needs 4 kg',
        ])
        ->and(array_column($reason['details'], 'reason'))->toBe(['vehicle_full', 'vehicle_too_small']);

    // The controller's reasons: the message summarises the details, the details lose their short form.
    $reasons = UnassignedReasons::fromResult($result, 'greedy');
    expect($reasons['more']['message'])->toBe('Neither vehicle fits: GBB-1001 is full, GBB-1002 is too small.')
        ->and($reasons['more']['details'][0])->toBe([
            'vehicle_id'    => 'vehicle_a',
            'driver_id'     => 'driver_a',
            'vehicle_label' => 'GBB-1001',
            'driver_name'   => 'Ava Driver',
            'reason'        => 'vehicle_full',
            'message'       => 'GBB-1001 (Ava Driver): full — 8 of 10 kg used, this order needs 4 kg',
        ]);

    // A bigger second vehicle takes what the first has no room for, even though it is farther.
    $vehicles[1]->payload_capacity = 5;
    $spill                         = $engine->allocate($orders, $vehicles);
    expect(array_column($spill['assignments'], 'vehicle_id'))->toBe(['vehicle_a', 'vehicle_b'])
        ->and($spill['unassigned'])->toBe([]);

    // Capacity off, or vehicle constraints ignored: the nearest vehicle takes both.
    foreach ([['respect_capacity' => false], ['ignore_vehicle_constraints' => true]] as $options) {
        expect(array_column($engine->allocate($orders, $vehicles, $options)['assignments'], 'vehicle_id'))->toBe(['vehicle_a', 'vehicle_a']);
    }

    // A vehicle with no weight capacity set is not limited by weight in greedy.
    $unset = collect([greedyFit_vehicle('vehicle_c', 'GBB-1003', null)]);
    expect($engine->allocate(collect([greedyFit_order('big', 900)]), $unset)['unassigned'])->toBe([]);
});

test('greedy matches required skills and the driver shift, and ignore_vehicle_constraints keeps only the driver skills', function () {
    $engine   = new GreedyOrchestrationEngine();
    $vehicles = collect([
        greedyFit_vehicle('vehicle_a', 'GBB-1001', greedyFit_driver('driver_a', 'Ava Driver')),
        greedyFit_vehicle('vehicle_b', 'GBB-1002', greedyFit_driver('driver_b', 'Ken Driver', ['cold-chain']), [1.45, 103.95]),
        greedyFit_vehicle('vehicle_c', 'GBB-1003', greedyFit_driver('driver_c', 'Lia Driver'), [1.30, 103.80], ['skills' => ['cold-chain']]),
    ]);
    $cold = greedyFit_order('cold', 0, [1.301, 103.801], ['required_skills' => ['cold-chain']]);

    $result = $engine->allocate(collect([$cold]), $vehicles);
    expect($result['assignments'][0]['vehicle_id'])->toBe('vehicle_c');

    // Without the vehicle's own skills only Ken can take it; with skills off the nearest does.
    expect($engine->allocate(collect([$cold]), $vehicles, ['ignore_vehicle_constraints' => true])['assignments'][0]['vehicle_id'])->toBe('vehicle_b')
        ->and($engine->allocate(collect([$cold]), $vehicles, ['respect_skills' => false])['assignments'][0]['vehicle_id'])->toBe('vehicle_a');

    $none   = $engine->allocate(collect([$cold]), collect([$vehicles[0], $vehicles[2]]), ['ignore_vehicle_constraints' => true]);
    $reason = UnassignedReasons::fromResult($none, 'greedy')['cold'];
    expect($reason['reason'])->toBe('missing_required_skills')
        ->and($reason['message'])->toBe('Neither vehicle fits: both lack cold-chain.')
        ->and(array_column($reason['details'], 'message'))->toBe([
            'GBB-1001 (Ava Driver): driver lacks skill cold-chain',
            'GBB-1003 (Lia Driver): driver lacks skill cold-chain',
        ]);

    // Shift: a driver who works the morning cannot take an evening window.
    $morning = greedyFit_vehicle('vehicle_m', 'GBB-2001', greedyFit_driver('driver_m', 'Mo Driver', [], [
        'time_window_start' => Carbon::parse('2026-12-15 08:00:00'),
        'time_window_end'   => Carbon::parse('2026-12-15 12:00:00'),
    ]));
    $evening = greedyFit_order('evening', 0, [1.301, 103.801], [
        'time_window_start' => Carbon::parse('2026-12-15 17:00:00'),
        'time_window_end'   => Carbon::parse('2026-12-15 19:00:00'),
    ]);
    $late = UnassignedReasons::fromResult($engine->allocate(collect([$evening]), collect([$morning])), 'greedy')['evening'];
    expect($late['reason'])->toBe('outside_driver_shift')
        ->and($late['message'])->toBe('The only vehicle doesn\'t fit: GBB-2001 is off shift then.')
        ->and($late['details'][0]['message'])->toBe('GBB-2001 (Mo Driver): driver\'s window 08:00–12:00 ends before the order\'s window 17:00–19:00');

    $evening->time_window_start = Carbon::parse('2026-12-15 10:00:00');
    expect($engine->allocate(collect([$evening]), collect([$morning]))['unassigned'])->toBe([]);
});

test('unplaced diagnosis explains each vehicle after an engine that did not, counting what the run already loaded', function () {
    $vehicles = collect([
        greedyFit_vehicle('vehicle_a', 'GBB-1001', greedyFit_driver('driver_a', 'Ava Driver'), [1.30, 103.80], ['payload_capacity' => 10]),
        greedyFit_vehicle('vehicle_b', 'GBB-1002', greedyFit_driver('driver_b', 'Ken Driver'), null, ['payload_capacity' => 50]),
        greedyFit_vehicle('vehicle_c', 'GBB-1003', null, [1.40, 103.90]),
        greedyFit_vehicle('vehicle_d', 'GBB-1004', null, [1.40, 103.90], ['payload_capacity' => 100]),
    ]);
    $orders = collect([greedyFit_order('placed', 8), greedyFit_order('left', 4), greedyFit_order('broken', 1)]);
    $result = [
        'assignments' => [['order_id' => 'placed', 'vehicle_id' => 'vehicle_a', 'driver_id' => 'driver_a']],
        'unassigned'  => ['left', 'broken'],
        'summary'     => ['engine' => 'vroom', 'invalid' => [['order_id' => 'broken', 'reason' => 'Order has no routable pickup, dropoff, or waypoint coordinates.']]],
    ];

    $reasons = UnplacedDiagnosis::explain(UnassignedReasons::fromResult($result, 'vroom'), $result, $orders, $vehicles, [], 'vroom');

    expect($reasons['left']['reason'])->toBe('not_feasible')
        ->and(array_column($reasons['left']['details'], 'reason'))->toBe(['vehicle_full', 'vehicle_no_location', 'vehicle_no_capacity', 'not_feasible'])
        ->and(array_column($reasons['left']['details'], 'message'))->toBe([
            'GBB-1001 (Ava Driver): full — 8 of 10 kg used, this order needs 4 kg',
            'GBB-1002 (Ken Driver): no location — neither the vehicle nor its driver has a position, so it could not be routed',
            'GBB-1003: no weight capacity set (0 kg), this order needs 4 kg',
            'GBB-1004: passes the capacity, skills and shift checks, but the solver could not fit this order into its route (travel time, time windows or stop limits)',
        ])
        ->and($reasons['left']['message'])->toBe('None of the 4 vehicles fits: GBB-1001 is full, GBB-1002 has no location, GBB-1003 has no weight capacity set, GBB-1004 could not fit it into its route.')
        // An order the engine could not read keeps its own message; every vehicle repeats it.
        ->and($reasons['broken']['reason'])->toBe('invalid_order')
        ->and($reasons['broken']['message'])->toBe('Order has no routable pickup, dropoff, or waypoint coordinates.')
        ->and($reasons['broken']['details'][0]['message'])->toBe('GBB-1001 (Ava Driver): the order itself cannot be planned — order has no routable pickup, dropoff, or waypoint coordinates');

    // With vehicle constraints ignored the capacity checks fall away; every vehicle's reason shared becomes the order's.
    $only    = collect([$vehicles[1]]);
    $ignored = UnplacedDiagnosis::explain(['left' => UnassignedReasons::describe('not_feasible')], ['assignments' => [], 'summary' => ['engine' => 'vroom']], $orders, $only, ['ignore_vehicle_constraints' => true], 'vroom');
    expect($ignored['left']['reason'])->toBe('vehicle_no_location')
        ->and($ignored['left']['message'])->toBe('The only vehicle doesn\'t fit: GBB-1002 has no location.');

    // Details an engine sent are kept; without vehicles there is nothing to explain.
    $kept = ['x' => ['reason' => 'no_available_vehicle', 'message' => 'm', 'details' => [['reason' => 'single_order_limit']]]];
    expect(UnplacedDiagnosis::explain($kept, [], $orders, $vehicles, [], 'greedy'))->toBe($kept)
        ->and(UnplacedDiagnosis::explain($kept, [], $orders, collect(), [], 'vroom'))->toBe($kept);
});

test('the capacity engine and the payload builder leave vehicle capacity and vehicle skills out with ignore_vehicle_constraints', function () {
    $vehicle                   = new Fleetbase\FleetOps\Models\Vehicle();
    $vehicle->public_id        = 'vehicle_one';
    $vehicle->payload_capacity = 1;
    $vehicle->skills           = ['tail-lift'];
    $vehicle->setRelation('driver', null);

    $entry   = OrchestrationPayloadBuilder::buildCapacityVehicles(collect([$vehicle]))[0];
    $ignored = OrchestrationPayloadBuilder::buildCapacityVehicles(collect([$vehicle]), ['ignore_vehicle_constraints' => true])[0];

    expect($entry['skills'])->toBe(OrchestrationPayloadBuilder::resolveSkills(['tail-lift']))
        ->and($ignored)->not->toHaveKey('skills')
        ->and(OrchestrationPayloadBuilder::ignoresVehicleConstraints(['ignore_vehicle_constraints' => true]))->toBeTrue()
        ->and(OrchestrationPayloadBuilder::ignoresVehicleConstraints([]))->toBeFalse()
        ->and(OrchestrationPayloadBuilder::demand(greedyFit_order('o', 4)))->toBe([4, 0, 0, 1])
        ->and(OrchestrationPayloadBuilder::capacityVector((object) ['payload_capacity' => 12]))->toBe([12, 0, 0, 100]);

    $summary = (new CapacityAllocationEngine())->allocate(collect(), collect([$vehicle]), ['ignore_vehicle_constraints' => true])['summary'];
    expect($summary['respect_capacity'])->toBeFalse();
});

test('unplaced diagnosis covers each engine, stop limits, skill wording, shifts from schedules and odd inputs', function () {
    Carbon::setTestNow('2026-12-15 06:00:00');

    // The checks each engine applies.
    $rules = fn (UnplacedDiagnosis $diagnosis) => (fn () => $this->rules)->call($diagnosis);
    expect($rules(UnplacedDiagnosis::forEngine('capacity', [], []))['shift'])->toBeFalse()
        ->and($rules(UnplacedDiagnosis::forEngine('vroom', ['summary' => ['allocation_strategy' => 'capacity_only']], []))['location'])->toBeFalse()
        ->and($rules(UnplacedDiagnosis::forEngine('vroom', [], ['respect_skills' => false]))['skills'])->toBeTrue()
        ->and($rules(UnplacedDiagnosis::forEngine(null, [], ['respect_capacity' => false]))['capacity'])->toBeFalse();

    $diagnosis = new UnplacedDiagnosis();
    $order     = $diagnosis->order(greedyFit_order('o', 0, attributes: ['required_skills' => ['hazmat', 'reefer']]));

    // A stop limit, and the four ways a skill can be missing.
    $limited             = $diagnosis->vehicle(greedyFit_vehicle('v1', 'L-1', null, attributes: ['max_tasks' => 2]));
    $limited['assigned'] = 2;
    $driverless          = $diagnosis->vehicle(greedyFit_vehicle('v2', 'L-2', null));
    $driven              = $diagnosis->vehicle(greedyFit_vehicle('v3', 'L-3', greedyFit_driver('d3', 'Dee')));
    $ignoring            = new UnplacedDiagnosis(['ignore_vehicle_constraints' => true]);

    expect($diagnosis->blocker($limited, $order)['message'])->toBe('has reached its limit of 2 stops')
        ->and($diagnosis->blocker($driverless, $order)['message'])->toBe('vehicle (no driver) lacks skills hazmat and reefer')
        ->and($diagnosis->blocker($driven, $order)['message'])->toBe('neither the vehicle nor its driver has skills hazmat and reefer')
        ->and($ignoring->blocker($driverless, $order)['message'])->toBe('no driver to bring skills hazmat and reefer');

    // Shifts: from the driver's schedule (looked up once per vehicle and day), from the
    // vehicle's window, and a schedule that cannot be read is no limit.
    $scheduled = new class {
        public string $public_id = 'd-s';
        public int $lookups      = 0;

        public function activeShiftFor($day)
        {
            $this->lookups++;

            return (object) ['start_at' => Carbon::parse($day->toDateString() . ' 13:00:00'), 'end_at' => '2026-12-15 18:00:00'];
        }
    };
    $broken = new class {
        public string $public_id = 'd-b';

        public function activeShiftFor($day)
        {
            throw new RuntimeException('no schedule table');
        }
    };
    $morning  = $diagnosis->order(greedyFit_order('m', 0, attributes: ['time_window_start' => '2026-12-15 08:00:00', 'time_window_end' => '2026-12-15 10:00:00']));
    $tomorrow = $diagnosis->order(greedyFit_order('t', 0, attributes: ['scheduled_at' => Carbon::parse('2026-12-16 07:00:00')]));
    $shifted  = $diagnosis->vehicle(greedyFit_vehicle('v4', 'S-1', $scheduled));
    $windowed = $diagnosis->vehicle(greedyFit_vehicle('v5', 'S-2', null, attributes: ['time_window_start' => '2026-12-15 08:00:00', 'time_window_end' => '2026-12-15 09:00:00']));

    expect($diagnosis->blocker($shifted, $morning)['message'])->toBe("shift 13:00–18:00 starts after the order's window 08:00–10:00")
        ->and($diagnosis->blocker($shifted, $morning)['reason'])->toBe('outside_driver_shift')
        ->and($scheduled->lookups)->toBe(1)
        ->and($diagnosis->blocker($windowed, $tomorrow)['message'])->toBe("vehicle's window Dec 15 08:00–09:00 ends before the order's window Dec 16 07:00–11:00")
        ->and($diagnosis->blocker($diagnosis->vehicle(greedyFit_vehicle('v6', 'S-3', $broken)), $morning))->toBeNull();

    // VROOM's payload takes today's shift, whatever day the order is on.
    $vroom = UnplacedDiagnosis::forEngine('vroom', [], []);
    expect($vroom->blocker($vroom->vehicle(greedyFit_vehicle('v7', 'S-4', $scheduled)), $vroom->order(greedyFit_order('t2', 0, attributes: ['scheduled_at' => Carbon::parse('2026-12-16 07:00:00')]))))
        ->toMatchArray(['reason' => 'outside_driver_shift', 'message' => "shift Dec 15 13:00–18:00 ends before the order's window Dec 16 07:00–11:00"]);

    // Volume is shown in m³.
    $boxed                    = greedyFit_order('box', 0);
    $boxed->payload->entities = collect([(object) ['weight' => 0, 'length' => 1, 'width' => 1, 'height' => 1.5, 'dimensions_unit' => 'm']]);
    $van                      = $diagnosis->vehicle(greedyFit_vehicle('v8', 'B-1', null, attributes: ['payload_capacity_volume' => 1.25]));
    expect($diagnosis->blocker($van, $diagnosis->order($boxed))['message'])->toBe('too small — holds 1.25 m³, this order needs 1.5 m³');

    // After the capacity engine: an order the run does not hold, one without a payload, an
    // assignment to a vehicle outside the run, and a vehicle that passes every check.
    $noPayload          = greedyFit_order('bare');
    $noPayload->payload = null;
    $vehicles           = collect([greedyFit_vehicle('cap_a', 'C-1', null, attributes: ['payload_capacity' => 10])]);
    $result             = ['assignments' => [['order_id' => 'fits', 'vehicle_id' => 'elsewhere']], 'summary' => ['engine' => 'capacity']];
    $reasons            = UnplacedDiagnosis::explain([
        'ghost' => UnassignedReasons::describe('no_available_vehicle'),
        'bare'  => UnassignedReasons::describe('no_available_vehicle'),
        'fits'  => UnassignedReasons::describe('no_available_vehicle'),
    ], $result, collect([$noPayload, greedyFit_order('fits', 1)]), $vehicles, [], 'capacity');

    expect($reasons['ghost']['details'][0]['message'])->toBe('C-1: the order was not found in this run')
        ->and($reasons['bare']['details'][0]['message'])->toBe('C-1: the order has no payload, so its size is unknown')
        ->and($reasons['bare']['reason'])->toBe('invalid_order')
        ->and($reasons['fits']['details'][0]['message'])->toBe('C-1: passes the capacity, skills and shift checks, but the engine did not place this order on it')
        ->and($reasons['fits']['message'])->toBe('The only vehicle doesn\'t fit: C-1 was not given it.');

    // Wording: many vehicles, none, labels, names and skill sources.
    $many     = array_map(fn ($n) => ['vehicle_label' => 'V' . $n, 'reason' => 'vehicle_full', 'short' => $n % 2 ? 'is full' : 'has no location'], range(1, 6));
    $nameless = new class {
        public function __isset($key)
        {
            return true;
        }

        public function __get($key)
        {
            throw new RuntimeException('no user');
        }
    };
    expect(UnplacedDiagnosis::summarise($many))->toBe('None of the 6 vehicles fits: V1 is full, V2 has no location, V3 is full, V4 has no location, and 2 more.')
        ->and(UnplacedDiagnosis::summarise([]))->toBeNull()
        ->and(UnplacedDiagnosis::vehicleLabel((object) ['plate_number' => ' ']))->toBe('Vehicle')
        ->and(UnplacedDiagnosis::driverName($nameless))->toBeNull()
        ->and(UnplacedDiagnosis::skillNames('["a","b"]', ['c' => true, 'd' => false]))->toBe(['a', 'b', 'c'])
        ->and(UnplacedDiagnosis::skillNames('solo'))->toBe(['solo'])
        ->and(UnplacedDiagnosis::orderWindow((object) ['scheduled_at' => 'not a date']))->toBeNull();

    Carbon::setTestNow();
});

test('skills match whatever their case, spaces, hyphens or underscores', function () {
    expect(OrchestrationPayloadBuilder::skillKey('Cold-chain'))->toBe('cold_chain')
        ->and(OrchestrationPayloadBuilder::skillKey(' cold chain '))->toBe('cold_chain')
        ->and(OrchestrationPayloadBuilder::skillKey('cold__chain-'))->toBe('cold_chain')
        ->and(OrchestrationPayloadBuilder::resolveSkills(['cold-chain']))->toBe(OrchestrationPayloadBuilder::resolveSkills(['Cold_Chain']))
        ->and(OrchestrationPayloadBuilder::resolveSkills([], ['Cold Chain' => true]))->toBe(OrchestrationPayloadBuilder::resolveSkills(['cold_chain']));
});

test('greedy with balance_workload spreads orders across vehicles instead of filling the nearest', function () {
    $orders = collect(range(1, 6))->map(fn ($i) => greedyFit_order("o{$i}"));
    $near   = greedyFit_vehicle('near', 'GBB-1', greedyFit_driver('d-near', 'Near'), [1.30, 103.80]);
    $far    = greedyFit_vehicle('far', 'GBB-2', greedyFit_driver('d-far', 'Far'), [1.40, 103.90]);

    $packed   = (new GreedyOrchestrationEngine())->allocate($orders, collect([$near, $far]), []);
    $balanced = (new GreedyOrchestrationEngine())->allocate($orders, collect([$near, $far]), ['balance_workload' => true]);

    $count = fn ($result) => collect($result['assignments'])->countBy('vehicle_id')->all();
    expect($count($packed))->toBe(['near' => 6])
        ->and($count($balanced))->toBe(['near' => 3, 'far' => 3]);
});
