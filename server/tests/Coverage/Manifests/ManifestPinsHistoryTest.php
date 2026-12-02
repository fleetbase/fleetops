<?php

require_once __DIR__ . '/covManifestsHarness.php';

use Fleetbase\FleetOps\Models\Manifest;
use Fleetbase\FleetOps\Models\ManifestEvent;
use Fleetbase\FleetOps\Models\ManifestStop;
use Fleetbase\FleetOps\Notifications\DriverRouteChanged;
use Fleetbase\FleetOps\Support\Manifests\ManifestBroadcasts;
use Fleetbase\FleetOps\Support\Manifests\ManifestEvents;
use Fleetbase\FleetOps\Support\Manifests\ManifestHistory;
use Fleetbase\FleetOps\Support\Manifests\ManifestPins;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

beforeEach(function () {
    covManifests_Db::boot();
    Carbon::setTestNow('2026-08-05 09:00:00');
});

afterEach(function () {
    covManifests_Db::reset();
});

if (!function_exists('covManifests_pinsRoute')) {
    /** A driver's route: one done, one arrived, and four still to do (an order's pickup and drop-off among them). */
    function covManifests_pinsRoute(): Manifest
    {
        covManifests_Db::driver();
        $manifest = covManifests_Db::manifest(['revision' => 3]);
        foreach (['pa' => [51.50, -0.10], 'pb' => [51.51, -0.11], 'pick' => [51.52, -0.12], 'drop' => [51.53, -0.13], 'pc' => [51.54, -0.14]] as $uuid => [$lat, $lng]) {
            covManifests_Db::place($uuid, $lat, $lng);
        }
        covManifests_Db::order('o1', [], ['pickup_uuid' => 'pick', 'dropoff_uuid' => 'drop']);
        covManifests_Db::stop('done', 1, ['status' => 'completed', 'place_uuid' => 'pa']);
        covManifests_Db::stop('here', 2, ['status' => 'arrived', 'place_uuid' => 'pb']);
        covManifests_Db::stop('pickup', 3, ['kind' => 'order_point', 'role' => 'pickup', 'order_uuid' => 'o1', 'place_uuid' => 'pick']);
        covManifests_Db::stop('fuel', 4, ['kind' => 'fuel', 'place_uuid' => 'pc', 'label' => 'Shell']);
        covManifests_Db::stop('dropoff', 5, ['kind' => 'order_point', 'role' => 'dropoff', 'order_uuid' => 'o1', 'place_uuid' => 'drop']);
        covManifests_Db::stop('custom', 6, ['place_uuid' => 'pa']);

        return $manifest;
    }
}

/* -- ManifestPins ---------------------------------------------------------------------------- */

test('who locked a stop is read from its meta, and a stop is named by its place, label or role', function () {
    $stop = new ManifestStop();
    $stop->setRawAttributes(['locked' => 0], true);
    expect(ManifestPins::lockedBy($stop))->toBeNull();
    $stop->setRawAttributes(['locked' => 1, 'meta' => json_encode(['locked_by' => 'driver'])], true);
    expect(ManifestPins::lockedBy($stop))->toBe('driver');
    $stop->setRawAttributes(['locked' => 1], true);
    expect(ManifestPins::lockedBy($stop))->toBe('dispatch');

    covManifests_Db::place('named', 1, 1, ['name' => 'Depot North']);
    covManifests_Db::place('street', 1, 1, ['name' => null, 'street1' => '1 High Street']);
    $named = fn (array $attributes) => ManifestPins::nameOf(tap(new ManifestStop(), fn ($s) => $s->setRawAttributes($attributes, true)));
    expect($named(['place_uuid' => 'named']))->toBe('Depot North')
        ->and($named(['place_uuid' => 'street']))->toBe('1 High Street')
        ->and($named(['label' => 'Lunch']))->toBe('Lunch')
        ->and($named(['role' => 'pickup']))->toBe('The pickup')
        ->and($named(['role' => 'dropoff']))->toBe('The drop-off')
        ->and($named(['role' => 'return']))->toBe('The return')
        ->and($named([]))->toBe('An earlier waypoint');
});

test('a driver is refused a pin the organisation, the revision, the stop or a dispatch lock does not allow', function () {
    $manifest = covManifests_pinsRoute();
    $pins     = ManifestPins::make();
    $fuel     = ManifestStop::where('uuid', 'fuel')->first();

    covManifests_Db::navigator(['allowDriverReorder' => false]);
    expect($pins->driverSetLocked($manifest, $fuel, true))->toBe(['refused', 403, 'reorder_not_allowed', 'Your organisation plans the order of your route; changing it from the app is turned off.', []]);
    covManifests_Db::navigator([]);

    expect($pins->driverSetLocked($manifest, $fuel, true, 2))->toBe(['refused', 409, 'revision_changed', 'Your route changed since. Read it again.', ['revision' => 3]])
        ->and($pins->driverSetLocked($manifest, ManifestStop::where('uuid', 'done')->first(), true)[2])->toBe('stop_not_pending')
        ->and($pins->driverSetLocked($manifest, ManifestStop::where('uuid', 'here')->first(), true)[3])->toBe('You are at this waypoint: it is next already.');

    $pins->dispatchSetLocked($manifest, $fuel, true);
    expect($pins->driverSetLocked($manifest, $fuel->fresh(), false))->toBe(['refused', 403, 'locked_by_dispatch', 'Dispatch locked this waypoint in place.', []]);
});

test('a driver pin moves the waypoint up past dispatch locks, replaces the old pin and is written to the history', function () {
    $manifest = covManifests_pinsRoute();
    $pins     = ManifestPins::make();

    // Dispatch holds the pickup where it is; the driver's earlier pin is on the drop-off.
    $pins->dispatchSetLocked($manifest, ManifestStop::where('uuid', 'pickup')->first(), true);
    $pins->writeLock(ManifestStop::where('uuid', 'dropoff')->first(), ManifestPins::BY_DRIVER);
    $revision = (int) $manifest->revision;

    $result = $pins->driverSetLocked($manifest, ManifestStop::where('uuid', 'custom')->first(), true, $revision);

    expect($result[0])->toBe('applied')
        ->and(covManifests_Db::sequenceOf())->toBe(['stop_done', 'stop_here', 'stop_pickup', 'stop_custom', 'stop_fuel', 'stop_dropoff'])
        ->and(ManifestPins::lockedBy(ManifestStop::where('uuid', 'custom')->first()))->toBe('driver')
        ->and(ManifestPins::lockedBy(ManifestStop::where('uuid', 'dropoff')->first()))->toBeNull()
        ->and(ManifestPins::lockedBy(ManifestStop::where('uuid', 'pickup')->first()))->toBe('dispatch');

    $pinned = covManifests_Db::events(ManifestPins::TYPE_STOP_PINNED);
    expect(end($pinned)->meta)->toBe(['locked_by' => 'driver', 'replaced' => ['stop_dropoff'], 'moved' => true])
        ->and(covManifests_Db::events(ManifestEvents::TYPE_SEQUENCED)[0]->meta)->toMatchArray(['source' => 'pin', 'pinned' => 'stop_custom']);

    // Pinned again with nothing to change: nothing is written.
    $count = ManifestEvent::count();
    expect($pins->driverSetLocked($manifest, ManifestStop::where('uuid', 'custom')->first(), true)[0])->toBe('applied')
        ->and(ManifestEvent::count())->toBe($count);

    // The driver pins the waypoint that is already next: the lock is written, nothing moves.
    $pins->writeLock(ManifestStop::where('uuid', 'custom')->first(), null);
    $pins->dispatchSetLocked($manifest, ManifestStop::where('uuid', 'pickup')->first(), false);
    $before = (int) Manifest::where('uuid', 'manifest-1')->value('revision');
    expect($pins->driverSetLocked($manifest, ManifestStop::where('uuid', 'pickup')->first(), true)[0])->toBe('applied')
        ->and((int) Manifest::where('uuid', 'manifest-1')->value('revision'))->toBe($before + 1)
        ->and(end(covManifests_Db::events(ManifestPins::TYPE_STOP_PINNED))->meta)->toBe(['locked_by' => 'driver', 'moved' => false]);

    // Unpinning leaves it where it is; unpinning what is not locked changes nothing.
    expect($pins->driverSetLocked($manifest, ManifestStop::where('uuid', 'pickup')->first(), false)[0])->toBe('applied')
        ->and(ManifestStop::where('uuid', 'pickup')->first()->locked)->toBeFalse()
        ->and(end(covManifests_Db::events(ManifestPins::TYPE_STOP_UNPINNED))->meta)->toBe(['locked_by' => 'driver']);
    $count = ManifestEvent::count();
    expect($pins->driverSetLocked($manifest, ManifestStop::where('uuid', 'pickup')->first(), false)[0])->toBe('applied')
        ->and(ManifestEvent::count())->toBe($count);
});

test('a pin that would put a drop-off ahead of its pickup is refused, naming the pickup', function () {
    $manifest = covManifests_pinsRoute();
    $pins     = ManifestPins::make();

    $result = $pins->driverSetLocked($manifest, ManifestStop::where('uuid', 'dropoff')->first(), true);
    expect($result)->toBe(['refused', 422, 'precedence', 'Place pick must come first: an order\'s waypoints keep their order (pickup before drop-off).', [
        'must_come_first' => ['id' => 'stop_pickup', 'role' => 'pickup', 'name' => 'Place pick'],
    ]]);

    // A route that already breaks the order (data from before the rules): a stop of no order is refused without a name.
    ManifestStop::where('uuid', 'dropoff')->update(['sequence' => 2]);
    ManifestStop::where('uuid', 'pickup')->update(['sequence' => 5]);
    $result = $pins->driverSetLocked($manifest, ManifestStop::where('uuid', 'custom')->first(), true);
    expect($result)->toBe(['refused', 422, 'precedence', 'An order\'s waypoints must keep their order (pickup before drop-off).', []]);

    // A stop that is not on the route still to do.
    $other = covManifests_Db::stop('elsewhere', 1, ['manifest_uuid' => 'manifest-2']);
    $pin   = new ReflectionMethod(ManifestPins::class, 'pin');
    expect($pin->invoke($pins, $manifest, $other)[2])->toBe('stop_not_pending');
});

test('a pin goes to dispatch when the organisation approves route changes', function () {
    $manifest = covManifests_pinsRoute();
    covManifests_Db::navigator(['driverRouteChangesNeedApproval' => true]);

    $result = ManifestPins::make()->driverSetLocked($manifest, ManifestStop::where('uuid', 'custom')->first(), true);

    expect($result[0])->toBe('pending')
        ->and($result[1]['pending'])->toBeTrue()
        ->and(covManifests_Db::sequenceOf())->toBe(['stop_done', 'stop_here', 'stop_pickup', 'stop_fuel', 'stop_dropoff', 'stop_custom'])
        ->and(Manifest::where('uuid', 'manifest-1')->first()->meta['pending_proposal']['stop_ids'])->toBe(['stop_done', 'stop_here', 'stop_custom', 'stop_pickup', 'stop_fuel', 'stop_dropoff'])
        ->and(covManifests_Db::events('proposed')[0]->meta)->toMatchArray(['status' => 'pending', 'source' => 'pin', 'pinned' => 'stop_custom']);
});

test('dispatch locks and unlocks where the stop stands, and does nothing when it already is', function () {
    $manifest = covManifests_pinsRoute();
    $pins     = ManifestPins::make();
    $fuel     = ManifestStop::where('uuid', 'fuel')->first();

    $pins->dispatchSetLocked($manifest, $fuel, true, ManifestEvents::SOURCE_ORCHESTRATOR);
    expect(ManifestStop::where('uuid', 'fuel')->first()->meta)->toBe(['locked_by' => 'dispatch', 'locked_at' => '2026-08-05T09:00:00.000000Z'])
        ->and((int) $manifest->revision)->toBe(4)
        ->and(covManifests_Db::events(ManifestPins::TYPE_STOP_PINNED)[0]->source)->toBe('orchestrator');

    $count = ManifestEvent::count();
    $pins->dispatchSetLocked($manifest, $fuel, true);
    expect(ManifestEvent::count())->toBe($count);

    // A driver's pin is taken over as dispatch's lock.
    $pins->writeLock($fuel, ManifestPins::BY_DRIVER);
    $pins->dispatchSetLocked($manifest, $fuel, true);
    expect(ManifestPins::lockedBy(ManifestStop::where('uuid', 'fuel')->first()))->toBe('dispatch');

    $pins->dispatchSetLocked($manifest, $fuel, false);
    expect(ManifestStop::where('uuid', 'fuel')->value('meta'))->toBeNull()
        ->and(end(covManifests_Db::events(ManifestPins::TYPE_STOP_UNPINNED))->meta)->toBe(['locked_by' => 'dispatch']);
    $count = ManifestEvent::count();
    $pins->dispatchSetLocked($manifest, $fuel, false);
    expect(ManifestEvent::count())->toBe($count);
});

/* -- ManifestHistory ------------------------------------------------------------------------- */

if (!function_exists('covManifests_historyEvent')) {
    function covManifests_historyEvent(array $attributes): ManifestEvent
    {
        $event = new ManifestEvent();
        $event->forceFill(array_merge(['uuid' => 'e-' . uniqid(), 'manifest_uuid' => 'manifest-1', 'company_uuid' => 'company-1', 'source' => 'dispatch', 'revision' => 2], $attributes));

        return $event;
    }
}

test('the history names who made each change and says what it was', function () {
    covManifests_Db::driver();
    covManifests_Db::insert('users', ['uuid' => 'user-dispatch', 'name' => 'Sam Dispatch', 'company_uuid' => 'company-1']);
    covManifests_Db::place('shell', 1, 1, ['name' => 'Shell Orchard']);
    covManifests_Db::insert('tracking_numbers', ['uuid' => 'tn-1', 'tracking_number' => 'TRK123', 'owner_uuid' => 'o1']);
    covManifests_Db::order('o1', ['tracking_number_uuid' => 'tn-1'], ['pickup_uuid' => 'shell']);
    covManifests_Db::stop('pinned', 1, ['place_uuid' => 'shell']);

    $e      = fn (array $a) => covManifests_historyEvent($a);
    $events = [
        $e(['type' => 'sequenced', 'source' => 'dispatch', 'user_uuid' => 'user-dispatch', 'meta' => ['source' => 'optimise', 'moved' => 3], 'before' => ['stops' => ['a']], 'created_at' => '2026-08-05 08:00:00', 'distance_delta_m' => -500, 'duration_delta_s' => -60]),
        $e(['type' => 'sequenced', 'source' => 'driver', 'driver_uuid' => 'driver-1', 'meta' => ['source' => 'pin', 'moved' => 1]]),
        $e(['type' => 'sequenced', 'meta' => ['source' => 'revert', 'reverts' => 'e-x']]),
        $e(['type' => 'sequenced', 'meta' => ['source' => 'manual', 'order_waypoint' => true, 'moved' => 2]]),
        $e(['type' => 'sequenced', 'source' => 'orchestrator', 'meta' => ['source' => 'manual']]),
        $e(['type' => 'sequenced', 'source' => 'driver', 'meta' => ['source' => 'manual', 'moved' => 1, 'approved_proposal' => 'p']]),
        $e(['type' => 'stop_added', 'after' => ['place' => 'shell', 'kind' => 'fuel']]),
        $e(['type' => 'stop_removed', 'before' => ['kind' => 'break'], 'meta' => ['reason' => 'order_canceled']]),
        $e(['type' => 'stop_status', 'source' => 'order_flow', 'after' => ['role' => 'dropoff', 'status' => 'completed']]),
        $e(['type' => 'stop_moved', 'source' => 'system', 'after' => ['kind' => 'depot']]),
        $e(['type' => 'stop_pinned', 'source' => 'driver', 'meta' => ['locked_by' => 'driver'], 'after' => ['label' => 'Lunch']]),
        $e(['type' => 'stop_pinned', 'after' => ['role' => 'pickup']]),
        $e(['type' => 'stop_unpinned', 'source' => 'driver', 'meta' => ['locked_by' => 'driver'], 'after' => ['role' => 'return']]),
        $e(['type' => 'stop_unpinned', 'after' => []]),
        $e(['type' => 'created', 'source' => 'system']),
        $e(['type' => 'status', 'source' => 'system', 'after' => ['status' => 'in_progress']]),
        $e(['type' => 'rebuilt', 'source' => 'backfill']),
        $e(['type' => 'mystery', 'source' => 'orchestrator']),
    ];

    expect(array_column(ManifestHistory::present($events), 'summary'))->toBe([
        'Sam Dispatch optimised the route · 3 waypoints moved',
        'Dana Driver moved a waypoint up to do it next · 1 waypoint moved',
        'Reverted: Dispatch put the route back as it was',
        'Dispatch put the new order waypoint in its place',
        'The orchestrator planned the route',
        'The driver reordered the route · 1 waypoint moved (approved by dispatch)',
        'Dispatch added Shell Orchard',
        'Dispatch removed a break (order canceled)',
        'A drop-off: completed',
        'The depot moved to the end of the route',
        'The driver pinned Lunch to do next',
        'Dispatch locked a pickup in place',
        'The driver unpinned a return',
        'Dispatch unlocked a waypoint',
        'Route created',
        'Route in progress',
        'Route rebuilt with one waypoint per order point',
        'The orchestrator changed the route',
    ]);

    $row = ManifestHistory::row($events[0]);
    expect($row)->toMatchArray([
        'type'             => 'sequenced', 'by' => 'dispatch', 'who' => 'Sam Dispatch', 'moved' => 3, 'revertable' => true, 'reverted' => false,
        'distance_delta_m' => -500, 'duration_delta_s' => -60, 'status' => null, 'change' => null,
    ])->and($row['created_at'])->toBe('2026-08-05T08:00:00.000000Z');

    expect(ManifestHistory::byOf('order_flow'))->toBe('system')
        ->and(ManifestHistory::whoOf($e(['source' => 'order_flow'])))->toBe('The order flow')
        ->and(ManifestHistory::whoOf($e(['source' => 'backfill'])))->toBe('System')
        ->and(ManifestHistory::plural(1, 'waypoint'))->toBe('1 waypoint')
        ->and(ManifestHistory::plural(0, 'waypoint'))->toBe('0 waypoints');

    foreach (['order_unassigned' => ' (order unassigned)', 'order_reassigned' => ' (order given to another driver)', 'order_deleted' => ' (order deleted)', 'point_removed' => ' (taken off the order)', 'other' => ''] as $reason => $suffix) {
        expect(ManifestHistory::summary($e(['type' => 'stop_removed', 'before' => [], 'meta' => ['reason' => $reason]])))->toBe('Dispatch removed a waypoint' . $suffix);
    }
});

test('proposals say what they would change and where they stand', function () {
    covManifests_Db::driver();
    covManifests_Db::place('shell', 1, 1, ['name' => 'Shell Orchard']);
    covManifests_Db::insert('tracking_numbers', ['uuid' => 'tn-1', 'tracking_number' => 'TRK123', 'owner_uuid' => 'o1']);
    covManifests_Db::order('o1', ['tracking_number_uuid' => 'tn-1']);
    covManifests_Db::stop('pinned', 1, ['place_uuid' => 'shell']);

    $e     = fn (array $a) => covManifests_historyEvent(array_merge(['type' => 'proposed', 'source' => 'driver', 'driver_uuid' => 'driver-1'], $a));
    $lines = [
        $e(['meta' => ['status' => 'pending', 'change' => 'stop_added'], 'after' => ['stop' => ['place' => 'shell']]]),
        $e(['meta' => ['status' => 'approved', 'change' => 'order_waypoint'], 'after' => ['order' => 'o1', 'place' => 'shell']]),
        $e(['meta' => ['status' => 'declined', 'change' => 'order_waypoint'], 'after' => ['order' => 'gone', 'order_id' => 'order_gone']]),
        $e(['meta' => ['status' => 'withdrawn', 'source' => 'pin', 'pinned' => 'stop_pinned']]),
        $e(['meta' => ['pinned' => 'stop_unknown']]),
        $e(['meta' => ['source' => 'optimise', 'moved' => 4]]),
        $e(['meta' => ['source' => 'manual']]),
    ];

    expect(array_column(ManifestHistory::present(collect($lines)), 'summary'))->toBe([
        'Dana Driver asked to add Shell Orchard · waiting for approval',
        'Dana Driver asked to add a waypoint to order TRK123 at Shell Orchard · approved',
        'Dana Driver asked to add a waypoint to order order_gone · declined',
        'Dana Driver asked to do Shell Orchard next · withdrawn',
        'Dana Driver asked to do a waypoint next · waiting for approval',
        'Dana Driver proposed a new order · 4 waypoints moved · waiting for approval',
        'Dana Driver proposed a new order · waiting for approval',
    ]);

    $row = ManifestHistory::row($lines[1]);
    expect($row['status'])->toBe('approved')->and($row['change'])->toBe('order_waypoint')
        ->and(ManifestHistory::changeOf($lines[3]))->toBe('pin')
        ->and(ManifestHistory::changeOf($lines[5]))->toBe('sequence');
});

test('only a driver or dispatch change of the right kind can be put back, once', function () {
    $e = fn (array $a) => covManifests_historyEvent($a);

    expect(ManifestHistory::revertable($e(['type' => 'status'])))->toBeFalse()
        ->and(ManifestHistory::revertable($e(['type' => 'sequenced', 'source' => 'system', 'before' => ['stops' => []]])))->toBeFalse()
        ->and(ManifestHistory::revertable($e(['type' => 'sequenced', 'meta' => ['reverted_at' => 'yesterday'], 'before' => ['stops' => []]])))->toBeFalse()
        ->and(ManifestHistory::revertable($e(['type' => 'sequenced', 'before' => ['stops' => ['a']]])))->toBeTrue()
        ->and(ManifestHistory::revertable($e(['type' => 'sequenced'])))->toBeFalse()
        ->and(ManifestHistory::revertable($e(['type' => 'stop_added', 'after' => ['kind' => 'fuel']])))->toBeTrue()
        ->and(ManifestHistory::revertable($e(['type' => 'stop_removed', 'before' => ['order' => 'o1']])))->toBeFalse()
        ->and(ManifestHistory::revertable($e(['type' => 'stop_pinned', 'source' => 'driver'])))->toBeTrue();
});

test('the driver hears in one line what someone else did to their route', function () {
    expect(ManifestHistory::driverLine('sequenced', 'dispatch', 2))->toBe('Dispatch reordered your route · 2 waypoints moved')
        ->and(ManifestHistory::driverLine('sequenced', 'system', 0))->toBe('Your organisation reordered your route')
        ->and(ManifestHistory::driverLine('stop_added', 'orchestrator', 0, 'Shell'))->toBe('Dispatch added Shell to your route')
        ->and(ManifestHistory::driverLine('stop_added', 'dispatch', 0))->toBe('Dispatch added a waypoint to your route')
        ->and(ManifestHistory::driverLine('stop_removed', 'dispatch', 0))->toBe('Dispatch removed a waypoint from your route')
        ->and(ManifestHistory::driverLine('stop_moved', 'dispatch', 0, 'Depot'))->toBe('Dispatch moved Depot on your route')
        ->and(ManifestHistory::driverLine('stop_pinned', 'dispatch', 0))->toBe('Dispatch locked a waypoint in place')
        ->and(ManifestHistory::driverLine('stop_unpinned', 'dispatch', 0))->toBe('Dispatch unlocked a waypoint')
        ->and(ManifestHistory::driverLine('status', 'dispatch', 0))->toBe('Dispatch changed your route');
});

test('names that cannot be looked up leave the words generic', function () {
    covManifests_Db::$connection->getSchemaBuilder()->drop('users');
    $event = covManifests_historyEvent(['type' => 'stop_added', 'user_uuid' => 'user-x', 'after' => ['place' => 'p']]);

    expect(ManifestHistory::namesFor([$event]))->toBe(['users' => [], 'drivers' => [], 'places' => [], 'orders' => [], 'stops' => []])
        ->and(ManifestHistory::summary($event))->toBe('Dispatch added a waypoint');
});

/* -- ManifestBroadcasts --------------------------------------------------------------------- */

if (!function_exists('covManifests_broadcastEvent')) {
    function covManifests_broadcastEvent(Manifest $manifest, string $type, string $source, array $extra = []): ManifestEvent
    {
        $event = ManifestEvent::create(array_merge(['company_uuid' => 'company-1', 'manifest_uuid' => $manifest->uuid, 'type' => $type, 'source' => $source, 'revision' => $manifest->revision, 'created_at' => now()], $extra));
        ManifestBroadcasts::noted($manifest, $event);

        return $event;
    }
}

test('a burst of changes is sent once, named by its most telling reason, and the driver is told', function () {
    covManifests_Db::driver();
    $manifest = covManifests_Db::manifest(['status' => 'in_progress']);
    covManifests_Db::place('shell', 1, 1, ['name' => 'Shell']);
    ManifestBroadcasts::$enabled = true;
    (new ReflectionProperty(ManifestBroadcasts::class, 'hookedApp'))->setValue(null, spl_object_id(app()));

    $manifest->bumpRevision();
    covManifests_broadcastEvent($manifest, 'stop_status', 'dispatch');
    covManifests_broadcastEvent($manifest, 'sequenced', 'dispatch', ['meta' => ['moved' => 2]]);
    covManifests_broadcastEvent($manifest, 'sequenced', 'dispatch', ['meta' => ['moved' => 5]]);
    expect(covManifests_Db::$events)->toBe([]);

    ManifestBroadcasts::flush();

    expect(covManifests_Db::$events)->toHaveCount(1)
        ->and(covManifests_Db::$events[0]->data)->toMatchArray([
            'manifest_id' => 'manifest_one', 'revision' => 2, 'reason' => 'sequenced', 'by' => 'dispatch', 'moved_count' => 5,
            'summary'     => 'Dispatch reordered your route · 5 waypoints moved', 'notice' => true, 'deleted' => false, 'pending_proposals' => 0, 'driver_id' => 'driver_one',
        ])
        ->and(covManifests_Db::$notified)->toHaveCount(1)
        ->and(covManifests_Db::$notified[0]['notification'])->toBeInstanceOf(DriverRouteChanged::class);

    // Flushed: nothing is sent twice.
    ManifestBroadcasts::flush();
    expect(covManifests_Db::$events)->toHaveCount(1);
});

test('a revert, a proposal decision and a driver change are worded for who did them', function () {
    covManifests_Db::driver();
    $manifest                    = covManifests_Db::manifest(['status' => 'active']);
    ManifestBroadcasts::$enabled = true;
    (new ReflectionProperty(ManifestBroadcasts::class, 'hookedApp'))->setValue(null, spl_object_id(app()));

    covManifests_broadcastEvent($manifest, 'stop_added', 'dispatch', ['after' => ['label' => 'Lunch']]);
    ManifestBroadcasts::reason($manifest, 'reverted', 'dispatch');
    ManifestBroadcasts::flush();
    expect(end(covManifests_Db::$events)->data['summary'])->toBe('Dispatch added Lunch to your route');

    ManifestBroadcasts::reason($manifest, 'reverted');
    ManifestBroadcasts::flush();
    expect(end(covManifests_Db::$events)->data)->toMatchArray(['reason' => 'reverted', 'by' => 'system', 'summary' => 'Your organisation reordered your route']);

    ManifestBroadcasts::reason($manifest, 'proposal_approved', 'dispatch');
    ManifestBroadcasts::flush();
    expect(end(covManifests_Db::$events)->data['summary'])->toBe('Dispatch approved your route change');
    ManifestBroadcasts::reason($manifest, 'proposal_declined', 'dispatch');
    ManifestBroadcasts::flush();
    expect(end(covManifests_Db::$events)->data)->toMatchArray(['summary' => 'Dispatch declined your route change', 'notice' => false]);
    ManifestBroadcasts::reason($manifest, 'proposal_withdrawn', 'driver');
    ManifestBroadcasts::flush();
    expect(end(covManifests_Db::$events)->data['summary'])->toBe('The driver withdrew a route change');

    // The driver's own change: dispatch is told, once in a while.
    covManifests_broadcastEvent($manifest, 'stop_status', 'system');
    covManifests_broadcastEvent($manifest, 'sequenced', 'driver', ['meta' => ['source' => 'manual', 'moved' => 1]]);
    ManifestBroadcasts::flush();
    expect(end(covManifests_Db::$events)->data)->toMatchArray(['by' => 'driver', 'summary' => 'The driver reordered the route · 1 waypoint moved', 'notice' => false])
        ->and(Cache::has('manifest_dispatch_notice:manifest-1'))->toBeTrue();
    covManifests_broadcastEvent($manifest, 'stop_pinned', 'driver', ['meta' => ['locked_by' => 'driver']]);
    ManifestBroadcasts::flush();
    covManifests_broadcastEvent($manifest, 'proposed', 'driver', ['meta' => ['status' => 'pending']]);
    ManifestBroadcasts::flush();
    covManifests_broadcastEvent($manifest, 'proposed', 'driver', ['meta' => ['status' => 'pending', 'change' => 'order_waypoint']]);
    ManifestBroadcasts::flush();
    expect(end(covManifests_Db::$events)->data['reason'])->toBe('proposed');

    // Only the revision moved: the reason is plain, and who comes from the request.
    covManifests_Db::asDispatch();
    $manifest->bumpRevision();
    ManifestBroadcasts::flush();
    expect(end(covManifests_Db::$events)->data)->toMatchArray(['reason' => 'changed', 'by' => 'dispatch', 'summary' => 'Dispatch changed your route']);

    // An order's own points coming and going are not news for the driver here.
    covManifests_broadcastEvent($manifest, 'stop_added', 'dispatch', ['after' => ['order' => 'o1']]);
    ManifestBroadcasts::flush();
    expect(end(covManifests_Db::$events)->data['notice'])->toBeFalse();

    expect(count(covManifests_Db::$notified))->toBe(1);
});

test('broadcasting is skipped when off, hooked to the end of the request, and never fails the change', function () {
    covManifests_Db::driver();
    $manifest = covManifests_Db::manifest(['status' => 'in_progress']);

    // Off: what was collected is dropped.
    ManifestBroadcasts::reason($manifest, 'sequenced', 'dispatch');
    ManifestBroadcasts::$enabled = true;
    ManifestBroadcasts::$enabled = false;
    ManifestBroadcasts::flush();
    expect(covManifests_Db::$events)->toBe([]);
    ManifestBroadcasts::$enabled = true;

    // An application that runs callbacks when it ends: sent then, hooked once.
    $previous = app();
    $app      = new class extends Illuminate\Container\Container {
        public array $terminating = [];

        public function terminating($callback)
        {
            $this->terminating[] = $callback;

            return $this;
        }
    };
    foreach (['config', 'events', 'db', 'log', 'request', Illuminate\Contracts\Broadcasting\Factory::class, Illuminate\Contracts\Notifications\Dispatcher::class, Illuminate\Contracts\Events\Dispatcher::class] as $binding) {
        $app->instance($binding, $previous->make($binding));
    }
    Illuminate\Container\Container::setInstance($app);
    try {
        ManifestBroadcasts::reason($manifest, 'sequenced', 'dispatch');
        ManifestBroadcasts::reason($manifest, 'sequenced', 'dispatch');
        expect($app->terminating)->toHaveCount(1)->and(covManifests_Db::$events)->toBe([]);
        ($app->terminating[0])();
        expect(covManifests_Db::$events)->toHaveCount(1);
    } finally {
        Illuminate\Container\Container::setInstance($previous);
    }

    // No application to hook: sent at once.
    covManifests_Db::resetStatics();
    ManifestBroadcasts::reason($manifest, 'stop_moved', 'dispatch');
    expect(covManifests_Db::$events)->toHaveCount(2);

    // The driver cannot be told, dispatch cannot be told, the event cannot be sent: logged.
    covManifests_Db::fakeNotifications(new RuntimeException('push down'));
    $tellDriver = new ReflectionMethod(ManifestBroadcasts::class, 'tellDriver');
    $tellDriver->invoke(null, $manifest, ['summary' => 'x']);
    $tellDispatch = new ReflectionMethod(ManifestBroadcasts::class, 'tellDispatch');
    Cache::swap(new class extends Illuminate\Cache\Repository {
        public function __construct()
        {
        }

        public function add($key, $value, $ttl = null)
        {
            throw new RuntimeException('cache down');
        }
    });
    $tellDispatch->invoke(null, $manifest, ['summary' => 'x', 'reason' => 'sequenced', 'moved_count' => 0], false);
    (new ReflectionProperty(ManifestBroadcasts::class, 'hookedApp'))->setValue(null, spl_object_id(app()));
    covManifests_Db::$connection->getSchemaBuilder()->drop('manifests');
    ManifestBroadcasts::reason($manifest, 'sequenced', 'dispatch');
    ManifestBroadcasts::flush();

    expect(covManifests_Db::$log->messages('warning'))->toContain('The driver could not be told their route changed')
        ->toContain('Dispatch could not be told a driver changed their route')
        ->toContain('manifest.changed could not be sent');
});

test('a fuel waypoint is named as one, and an entry with nothing in it sends nothing', function () {
    expect(ManifestHistory::nameOf(['kind' => 'fuel']))->toBe('a fuel waypoint');

    $manifest                    = covManifests_Db::manifest();
    ManifestBroadcasts::$enabled = true;
    (new ReflectionProperty(ManifestBroadcasts::class, 'pending'))->setValue(null, [$manifest->uuid => ['manifest' => $manifest, 'bumped' => false, 'events' => [], 'reason' => null, 'by' => null]]);
    ManifestBroadcasts::flush();

    expect(covManifests_Db::$events)->toBe([]);
});
