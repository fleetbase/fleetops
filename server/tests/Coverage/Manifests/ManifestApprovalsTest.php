<?php

require_once __DIR__ . '/covManifestsHarness.php';

use Fleetbase\FleetOps\Models\Manifest;
use Fleetbase\FleetOps\Models\ManifestEvent;
use Fleetbase\FleetOps\Models\ManifestStop;
use Fleetbase\FleetOps\Models\Waypoint;
use Fleetbase\FleetOps\Notifications\RouteProposalDecided;
use Fleetbase\FleetOps\Support\Manifests\ManifestApprovals;
use Fleetbase\FleetOps\Support\Manifests\ManifestStops;
use Fleetbase\FleetOps\Support\Manifests\OrderWaypoints;
use Fleetbase\LaravelMysqlSpatial\Types\Point;
use Illuminate\Support\Carbon;

beforeEach(function () {
    covManifests_Db::boot();
    Carbon::setTestNow('2026-08-05 09:00:00');
    foreach (range(1, 5) as $i) {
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

if (!function_exists('covManifests_apProposal')) {
    function covManifests_apProposal(array $after, array $meta = [], array $attributes = []): ManifestEvent
    {
        return ManifestEvent::create(array_merge([
            'company_uuid'  => 'company-1',
            'manifest_uuid' => 'manifest-1',
            'type'          => 'proposed',
            'source'        => 'driver',
            'driver_uuid'   => 'driver-1',
            'revision'      => 1,
            'after'         => $after,
            'meta'          => array_merge(['status' => 'pending'], $meta),
            'created_at'    => Carbon::now(),
        ], $attributes));
    }

    /** Three stops of no order on manifest-1. */
    function covManifests_apRoute(array $manifest = []): Manifest
    {
        $route = covManifests_Db::manifest($manifest);
        covManifests_Db::stop('a', 1, ['place_uuid' => 'p3']);
        covManifests_Db::stop('b', 2, ['place_uuid' => 'p1']);
        covManifests_Db::stop('c', 3, ['place_uuid' => 'p2']);

        return $route;
    }

    /** An order on the route: pickup p1, waypoint p2, drop-off p3. */
    function covManifests_apOrder(): void
    {
        covManifests_Db::insert('tracking_numbers', ['uuid' => 'tn-1', 'public_id' => 'tn_1', 'tracking_number' => 'TRK1', 'company_uuid' => 'company-1']);
        covManifests_Db::order('o1', ['tracking_number_uuid' => 'tn-1'], ['pickup_uuid' => 'p1', 'dropoff_uuid' => 'p3'], ['w1' => ['place_uuid' => 'p2', 'type' => 'dropoff']]);
        Fleetbase\FleetOps\Support\Manifests\ManifestBuilder::make()->placeOrder(Fleetbase\FleetOps\Models\Order::where('uuid', 'o1')->first());
    }
}

test('pending proposals are counted and shown with what each asks for', function () {
    covManifests_apRoute();
    covManifests_apOrder();
    $sequence  = covManifests_apProposal(['stops' => ['stop_b', 'stop_a']], ['source' => 'manual'], ['before' => ['stops' => ['stop_a', 'stop_b']]]);
    $stop      = covManifests_apProposal(['change' => 'stop_added', 'stop' => ['kind' => 'fuel', 'label' => 'Shell', 'planned_duration_s' => 300, 'place' => 'p4', 'after_stop_id' => 'stop_a', 'position' => 1]], ['change' => 'stop_added']);
    $waypoint  = covManifests_apProposal(['change' => 'order_waypoint', 'order' => 'o1', 'order_id' => 'order_o1', 'place' => 'p5', 'role' => 'dropoff', 'items' => ['entity_x'], 'new_items' => [['name' => 'Box']], 'note' => 'Back door'], ['change' => 'order_waypoint', 'why' => 'Customer asked']);
    $gone      = covManifests_apProposal(['change' => 'order_waypoint', 'order' => 'gone', 'order_id' => 'order_gone'], ['change' => 'order_waypoint']);
    $pin       = covManifests_apProposal(['stops' => ['stop_c', 'stop_a', 'stop_b']], ['source' => 'pin', 'pinned' => 'stop_c']);
    $approvals = ManifestApprovals::make();
    $manifest  = Manifest::where('uuid', 'manifest-1')->first();

    expect(ManifestApprovals::pendingCount($manifest))->toBe(5)
        ->and(ManifestApprovals::pendingCounts([]))->toBe([])
        ->and(ManifestApprovals::pendingCounts(['manifest-1', 'other']))->toBe(['manifest-1' => 5]);

    $detail = $approvals->present($stop)['detail'];
    expect($detail)->toMatchArray(['kind' => 'fuel', 'label' => 'Shell', 'planned_duration_s' => 300, 'after_stop_id' => 'stop_a', 'position' => 1])
        ->and($detail['place'])->toMatchArray(['id' => 'place_p4', 'name' => 'Place p4', 'address' => 'PLACE P4 - P4 STREET'])
        ->and($detail['place']['location']['longitude'])->toEqualWithDelta(-0.04, 0.000001)
        ->and($approvals->present($waypoint)['detail'])->toMatchArray(['order' => ['id' => 'order_o1', 'tracking_number' => 'TRK1'], 'role' => 'dropoff', 'items' => ['entity_x'], 'new_items' => 1, 'note' => 'Back door', 'why' => 'Customer asked'])
        ->and($approvals->present($gone)['detail'])->toMatchArray(['order' => ['id' => 'order_gone'], 'place' => null])
        ->and($approvals->present($pin)['detail']['pinned'])->toBe('stop_c')
        ->and($approvals->present($sequence)['driver'])->toBe(['id' => 'driver_one', 'name' => 'Dana Driver']);

    $forDriver = ManifestApprovals::forDriver($manifest);
    expect(array_column($forDriver, 'change'))->toBe(['sequence', 'stop_added', 'order_waypoint', 'order_waypoint', 'pin'])
        ->and($forDriver[0]['stop_ids'])->toBe(['stop_b', 'stop_a'])
        ->and($forDriver[1]['stop'])->toBe(['kind' => 'fuel', 'label' => 'Shell', 'name' => 'Place p4'])
        ->and($forDriver[2]['order'])->toBe(['id' => 'order_o1', 'tracking_number' => 'TRK1', 'place' => 'Place p5'])
        ->and($forDriver[4]['pinned'])->toBe('stop_c');

    covManifests_Db::$connection->getSchemaBuilder()->drop('manifest_events');
    expect(ManifestApprovals::pendingCount($manifest))->toBe(0)
        ->and(ManifestApprovals::forDriver($manifest))->toBe([]);
});

test('an approved order of waypoints is applied as the driver\'s, and the driver is told', function () {
    covManifests_apRoute(['meta' => json_encode(['origin' => 'auto'])]);
    $event = covManifests_apProposal(['stops' => ['stop_b', 'stop_c', 'stop_a'], 'totals' => ['distance_m' => 3, 'measured' => 'straight_line']], ['source' => 'optimise', 'engine' => 'builtin'], ['before' => ['totals' => ['distance_m' => 9, 'measured' => 'straight_line']]]);
    Manifest::where('uuid', 'manifest-1')->update(['meta' => json_encode(['origin' => 'auto', 'pending_proposal' => ['event' => $event->uuid]])]);

    [$status, $manifest] = ManifestApprovals::make()->approve($event);

    $sequenced = covManifests_Db::events('sequenced')[0];
    expect($status)->toBe('approved')
        ->and(covManifests_Db::sequenceOf())->toBe(['stop_b', 'stop_c', 'stop_a'])
        ->and($manifest->meta)->toBe(['origin' => 'auto'])
        ->and($sequenced->driver_uuid)->toBe('driver-1')
        ->and($sequenced->source)->toBe('driver')
        ->and($sequenced->before['totals'])->toBe(['distance_m' => 9, 'measured' => 'straight_line'])
        ->and($sequenced->meta)->toMatchArray(['source' => 'optimise', 'engine' => 'builtin', 'approved_proposal' => $event->uuid, 'approved_by' => 'user-dispatch'])
        ->and(ManifestEvent::where('uuid', $event->uuid)->first()->meta)->toMatchArray(['status' => 'approved', 'decided_by' => 'user-dispatch', 'decided_by_name' => 'Sam Dispatch'])
        ->and(covManifests_Db::$notified[0]['notification'])->toBeInstanceOf(RouteProposalDecided::class)
        ->and(covManifests_Db::$notified[0]['notification']->message)->toBe('Approved: your new order of waypoints.');

    // A proposal already in place: nothing to apply, still approved.
    $same = covManifests_apProposal(['stops' => ['stop_b', 'stop_c', 'stop_a']], [], ['revision' => 2]);
    expect(ManifestApprovals::make()->approve($same)[0])->toBe('approved')
        ->and(covManifests_Db::events('sequenced'))->toHaveCount(1);
});

test('a proposal that no longer fits the route is refused with the reason', function () {
    covManifests_apRoute();
    covManifests_Db::manifest(['uuid' => 'closed', 'public_id' => 'closed', 'status' => 'cancelled']);
    ManifestStop::where('uuid', 'a')->update(['status' => 'arrived']);
    $approvals = ManifestApprovals::make();

    expect($approvals->approve(covManifests_apProposal(['stops' => []], [], ['manifest_uuid' => 'closed'])))->toBe(['refused', 409, 'manifest_closed', 'This route was cancelled or deleted; the proposal cannot be applied.'])
        ->and($approvals->approve(covManifests_apProposal(['stops' => []], [], ['type' => 'sequenced'])))->toBe(['refused', 422, 'not_a_proposal', 'This is not a proposal.'])
        ->and($approvals->decline(covManifests_apProposal(['stops' => []], ['status' => null]))[3])->toBe('This proposal was decided already.')
        // A waypoint added since the driver proposed.
        ->and($approvals->approve(covManifests_apProposal(['stops' => ['stop_a', 'stop_b']]))[2])->toBe('proposal_stale')
        // The driver is at a stop the proposal moves.
        ->and($approvals->approve(covManifests_apProposal(['stops' => ['stop_b', 'stop_a', 'stop_c', 42]])))->toBe(['refused', 422, 'arrived_moved', 'Waypoint stop_a cannot move: you are at it.'])
        ->and($approvals->approve(covManifests_apProposal(['stops' => ['stop_b', 'stop_a', 'stop_c']], [], ['revision' => 0])))->toBe(['refused', 409, 'proposal_stale', 'The route changed since the driver proposed this, and the proposal no longer fits it: Waypoint stop_a cannot move: you are at it.']);
});

test('an approved "do this one next" pins the stop for the driver, in place of any pin before', function () {
    covManifests_apRoute();
    ManifestStop::where('uuid', 'c')->update(['locked' => 1, 'meta' => json_encode(['locked_by' => 'driver'])]);
    $approvals = ManifestApprovals::make();

    // Dispatch locked it since.
    ManifestStop::where('uuid', 'b')->update(['locked' => 1, 'meta' => json_encode(['locked_by' => 'dispatch'])]);
    expect($approvals->approve(covManifests_apProposal(['stops' => ['stop_a', 'stop_b', 'stop_c']], ['source' => 'pin', 'pinned' => 'stop_b']))[2])->toBe('locked_by_dispatch');
    ManifestStop::where('uuid', 'b')->update(['locked' => 0, 'meta' => null]);

    // Already first: only the locks change.
    $first = covManifests_apProposal(['stops' => ['stop_a', 'stop_b', 'stop_c']], ['source' => 'pin', 'pinned' => 'stop_a']);
    expect($approvals->approve($first)[0])->toBe('approved')
        ->and(Manifest::where('uuid', 'manifest-1')->value('revision'))->toBe(2)
        ->and((bool) ManifestStop::where('uuid', 'c')->value('locked'))->toBeFalse()
        ->and(ManifestStop::where('uuid', 'a')->first()->meta['locked_by'])->toBe('driver')
        ->and(covManifests_Db::events('stop_pinned')[0]->meta)->toBe(['locked_by' => 'driver', 'approved_proposal' => $first->uuid])
        ->and(covManifests_Db::$notified[0]['notification']->message)->toBe('Approved: doing Place p3 next.');

    ManifestStop::where('uuid', 'a')->update(['locked' => 0, 'meta' => null]);
    $event = covManifests_apProposal(['stops' => ['stop_b', 'stop_a', 'stop_c']], ['source' => 'pin', 'pinned' => 'stop_b'], ['revision' => 2]);
    expect($approvals->approve($event)[0])->toBe('approved')
        ->and(covManifests_Db::sequenceOf())->toBe(['stop_b', 'stop_a', 'stop_c'])
        ->and(ManifestStop::where('uuid', 'b')->first()->meta['locked_by'])->toBe('driver')
        ->and(covManifests_Db::events('sequenced')[0]->meta['pinned'])->toBe('stop_b')
        ->and(covManifests_Db::$notified[1]['notification']->message)->toBe('Approved: doing Place p1 next.');
});

test('an approved stop of the driver\'s own goes where the driver asked, else where it fits', function () {
    covManifests_apRoute();
    ManifestStop::where('uuid', 'a')->update(['status' => 'completed']);
    ManifestStop::where('uuid', 'b')->update(['locked' => 1]);
    $approvals = ManifestApprovals::make();
    $ask       = fn (array $stop) => covManifests_apProposal(['change' => 'stop_added', 'stop' => $stop], ['change' => 'stop_added']);

    expect($approvals->approve($ask(['place' => 'gone']))[2])->toBe('place_gone');

    $approvals->approve($ask(['kind' => 'fuel', 'place' => 'p4', 'after_stop_id' => 'stop_c', 'label' => 'Shell']));
    $fuel = ManifestStop::where('kind', 'fuel')->first();
    expect(covManifests_Db::sequenceOf())->toBe(['stop_a', 'stop_b', 'stop_c', $fuel->public_id])
        ->and($fuel->added_by)->toBe('dispatch')
        ->and(end(covManifests_Db::events('stop_added'))->meta)->toMatchArray(['approved_proposal' => ManifestEvent::where('type', 'proposed')->orderBy('id', 'desc')->first()->uuid, 'proposed_by' => 'driver'])
        ->and(end(covManifests_Db::$notified)['notification']->message)->toBe('Approved: the waypoint you asked for (Place p4).');

    // Where it fits best; never ahead of the locked stop.
    $approvals->approve($ask(['kind' => 'snack', 'place' => 'p1', 'after_stop_id' => 'stop_gone']));
    $custom = ManifestStop::where('kind', 'custom')->where('place_uuid', 'p1')->where('uuid', '!=', 'b')->first();
    expect(array_search($custom->public_id, covManifests_Db::sequenceOf(), true))->toBeGreaterThan(1);

    // A place with no position on the map: at the position asked for, else last.
    $approvals->approve($ask(['kind' => 'depot', 'place' => 'nowhere', 'position' => 0]));
    expect(covManifests_Db::sequenceOf()[2])->toBe(ManifestStop::where('kind', 'depot')->value('public_id'));

    app()->instance(ManifestStops::class, new class extends ManifestStops {
        public function fit(Manifest $manifest, Point $point, int $serviceS = 0, ?Point $from = null, ?array $bounds = null): array
        {
            throw new RuntimeException('no matrix');
        }
    });
    $approvals->approve($ask(['kind' => 'break', 'place' => 'p5']));
    expect(end(covManifests_Db::sequenceOf()))->toBe(ManifestStop::where('kind', 'break')->value('public_id'));

    // Adding it failed: nothing changes.
    app()->instance(ManifestStops::class, new class extends ManifestStops {
        public function add(Manifest $manifest, array $attributes, int $position, string $by, ?Point $from = null, array $meta = []): ManifestStop
        {
            throw new RuntimeException('disk full');
        }
    });
    $failed = $ask(['kind' => 'fuel', 'place' => 'p5']);
    expect($approvals->approve($failed))->toBe(['refused', 500, 'approve_failed', 'The change could not be applied. The route is unchanged.'])
        ->and(ManifestEvent::where('uuid', $failed->uuid)->first()->meta['status'])->toBe('pending');
});

test('an approved waypoint on an order is added through the order, at the gap asked for while it holds', function () {
    covManifests_apRoute();
    covManifests_apOrder();
    covManifests_Db::insert('entities', ['uuid' => 'parcel', 'public_id' => 'entity_parcel', 'company_uuid' => 'company-1', 'payload_uuid' => 'payload-o1']);
    $approvals = ManifestApprovals::make();
    $ask       = fn (array $after) => covManifests_apProposal(array_merge(['change' => 'order_waypoint', 'order' => 'o1', 'order_id' => 'order_o1'], $after), ['change' => 'order_waypoint']);

    expect($approvals->approve($ask(['place' => 'gone']))[2])->toBe('order_gone')
        ->and($approvals->approve($ask(['order' => null, 'place' => 'p4']))[2])->toBe('order_gone');

    // After the order's pickup, at the gap the driver chose.
    $pickStop = ManifestStop::where('order_uuid', 'o1')->where('role', 'pickup')->first();
    expect($approvals->approve($ask(['place' => 'p4', 'role' => 'dropoff', 'after_stop_id' => $pickStop->public_id, 'items' => ['entity_parcel'], 'note' => 'Side gate']))[0])->toBe('approved');
    $new = ManifestStop::where('order_uuid', 'o1')->where('place_uuid', 'p4')->first();
    $seq = covManifests_Db::sequenceOf();
    expect(array_search($new->public_id, $seq, true))->toBe(array_search($pickStop->public_id, $seq, true) + 1)
        ->and(covManifests_Db::$connection->table('entities')->where('uuid', 'parcel')->value('destination_uuid'))->toBe('p4')
        ->and(Waypoint::where('place_uuid', 'p4')->value('notes'))->toBe('Side gate')
        ->and(end(covManifests_Db::$notified)['notification']->message)->toBe('Approved: the waypoint you asked for on order TRK1.');

    // A gap past the order's drop-off is not allowed: it goes where it fits; with no place on the map, last.
    $last = ManifestStop::where('uuid', 'c')->first();
    expect($approvals->approve($ask(['place' => 'p5', 'role' => 'sideways', 'after_stop_id' => $last->public_id]))[0])->toBe('approved')
        ->and($approvals->approve($ask(['place' => 'nowhere', 'role' => 'pickup']))[0])->toBe('approved');

    app()->instance(ManifestStops::class, new class extends ManifestStops {
        public function fit(Manifest $manifest, Point $point, int $serviceS = 0, ?Point $from = null, ?array $bounds = null): array
        {
            throw new RuntimeException('no matrix');
        }
    });
    covManifests_Db::place('p6', 51.6, -0.1);
    expect($approvals->approve($ask(['place' => 'p6', 'role' => 'dropoff', 'customer' => 'contact-1']))[0])->toBe('approved');

    app()->instance(OrderWaypoints::class, new class extends OrderWaypoints {
        public function apply(Manifest $manifest, Fleetbase\FleetOps\Models\Order $order, Fleetbase\FleetOps\Models\Place $place, array $input, ?int $position, string $by, array $meta = []): ?ManifestStop
        {
            return null;
        }
    });
    expect($approvals->approve($ask(['place' => 'p6', 'role' => 'dropoff'])))->toBe(['refused', 500, 'approve_failed', 'The waypoint could not be added. The order is unchanged.']);
});

test('an older request for a waypoint on an order is added after the point it follows', function () {
    covManifests_apRoute();
    covManifests_apOrder();
    $approvals = ManifestApprovals::make();
    $ask       = fn (array $after) => covManifests_apProposal(array_merge(['change' => 'order_waypoint', 'order' => 'o1', 'order_id' => 'order_o1'], $after), ['change' => 'order_waypoint']);
    $position  = fn (string $place) => array_search(ManifestStop::where('order_uuid', 'o1')->where('place_uuid', $place)->value('public_id'), covManifests_Db::sequenceOf(), true);

    // Right after the pickup.
    $approvals->approve($ask(['place' => 'p4', 'after_waypoint' => ['role' => 'pickup']]));
    expect(Waypoint::where('payload_uuid', 'payload-o1')->orderBy('order')->pluck('place_uuid')->all())->toBe(['p4', 'p2'])
        ->and($position('p4'))->toBe($position('p1') + 1);

    // After a waypoint of the order.
    $approvals->approve($ask(['place' => 'p5', 'after_waypoint' => ['waypoint' => 'w1']]));
    expect(Waypoint::where('payload_uuid', 'payload-o1')->orderBy('order')->pluck('place_uuid')->all())->toBe(['p4', 'p2', 'p5'])
        ->and($position('p5'))->toBe($position('p2') + 1);

    // At the end of the order's waypoints, when its route cannot take it there: it stays last.
    ManifestStop::where('order_uuid', 'o1')->where('role', 'dropoff')->update(['status' => 'completed']);
    covManifests_Db::place('p6', 51.6, -0.1);
    $approvals->approve($ask(['place' => 'p6']));
    expect(end(covManifests_Db::sequenceOf()))->toBe(ManifestStop::where('place_uuid', 'p6')->value('public_id'));

    // The driver is at a stop further on: the route cannot be reordered round it, so the new point stays last.
    ManifestStop::where('uuid', 'c')->update(['status' => 'arrived']);
    covManifests_Db::place('p7', 51.7, -0.1);
    $approvals->approve($ask(['place' => 'p7', 'after_waypoint' => ['role' => 'pickup']]));
    expect(end(covManifests_Db::sequenceOf()))->toBe(ManifestStop::where('place_uuid', 'p7')->value('public_id'))
        ->and(covManifests_Db::$log->messages('info'))->toContain('An approved order waypoint stays at the end of the route.');

    // The order is finished, or has no route.
    covManifests_Db::$connection->table('orders')->update(['status' => 'completed']);
    expect($approvals->approve($ask(['place' => 'p6']))[2])->toBe('order_finished');
    covManifests_Db::$connection->table('orders')->update(['status' => 'started', 'payload_uuid' => null]);
    expect($approvals->approve($ask(['place' => 'p6']))[2])->toBe('order_has_no_payload');
});

test('a declined proposal is closed with the reason, on a route that is gone too, and the driver is told when they can be', function () {
    covManifests_apRoute();
    $approvals = ManifestApprovals::make();

    $event = covManifests_apProposal(['change' => 'stop_added', 'stop' => ['place' => 'p4']], ['change' => 'stop_added']);
    Manifest::where('uuid', 'manifest-1')->update(['meta' => json_encode(['pending_proposal' => ['event' => $event->uuid]])]);
    [$status, $manifest] = $approvals->decline($event, 'Too far');
    expect($status)->toBe('declined')
        ->and($manifest->uuid)->toBe('manifest-1')
        ->and(Manifest::where('uuid', 'manifest-1')->value('meta'))->toBeNull()
        ->and(ManifestEvent::where('uuid', $event->uuid)->first()->meta)->toMatchArray(['status' => 'declined', 'decline_reason' => 'Too far'])
        ->and(covManifests_Db::$notified[0]['notification']->message)->toBe('Declined: the waypoint you asked for (Place p4). "Too far"')
        ->and(covManifests_Db::$notified[0]['notification']->data['place'])->toBe('Place p4');

    // Nobody to tell: the decision still stands.
    covManifests_Db::fakeNotifications(new RuntimeException('push down'));
    $event = covManifests_apProposal(['stops' => ['stop_a']]);
    expect($approvals->decline($event)[0])->toBe('declined')
        ->and(covManifests_Db::$log->messages('warning'))->toContain('The driver could not be told about a route proposal decision.');

    $event = covManifests_apProposal(['stops' => ['stop_a']], [], ['manifest_uuid' => 'gone']);
    expect($approvals->decline($event))->toBe(['declined', null])
        ->and(ManifestEvent::where('uuid', $event->uuid)->first()->meta['status'])->toBe('declined');
});
