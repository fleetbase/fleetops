<?php

require_once __DIR__ . '/covManifestsHarness.php';

use Fleetbase\FleetOps\Http\Controllers\Api\v1\ManifestController;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Manifest;
use Fleetbase\FleetOps\Models\ManifestEvent;
use Fleetbase\FleetOps\Models\ManifestStop;
use Fleetbase\FleetOps\Support\Manifests\ManifestBroadcasts;
use Fleetbase\FleetOps\Support\Manifests\ManifestStops;
use Fleetbase\FleetOps\Support\Manifests\OrderWaypoints;
use Fleetbase\LaravelMysqlSpatial\Types\Point;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

beforeEach(function () {
    covManifests_Db::boot();
    Carbon::setTestNow('2026-08-05 09:00:00');
});

afterEach(function () {
    (new ReflectionProperty(ManifestBroadcasts::class, 'pending'))->setValue(null, []);
    covManifests_Db::reset();
});

if (!class_exists('covManifests_ApiStopsProbe')) {
    class covManifests_ApiStopsProbe extends ManifestStops
    {
        public ?Throwable $failFit    = null;
        public ?Throwable $failAdd    = null;
        public ?Throwable $failRemove = null;

        public function fit(Manifest $manifest, Point $point, int $serviceS = 0, ?Point $from = null, ?array $bounds = null): array
        {
            if ($this->failFit) {
                throw $this->failFit;
            }

            return parent::fit($manifest, $point, $serviceS, $from, $bounds);
        }

        public function add(Manifest $manifest, array $attributes, int $position, string $by, ?Point $from = null, array $meta = []): ManifestStop
        {
            if ($this->failAdd) {
                throw $this->failAdd;
            }

            return parent::add($manifest, $attributes, $position, $by, $from, $meta);
        }

        public function remove(ManifestStop $stop, string $by): ?Manifest
        {
            if ($this->failRemove) {
                throw $this->failRemove;
            }

            return parent::remove($stop, $by);
        }
    }

    class covManifests_ApiWaypointsProbe extends OrderWaypoints
    {
        public ?Throwable $failUndo = null;
        public bool $gone           = false;
        public array $undone        = [];

        public function undo(ManifestStop $stop, string $by): ?Manifest
        {
            $this->undone[] = [$stop->public_id, $by];
            if ($this->failUndo) {
                throw $this->failUndo;
            }

            return $this->gone ? null : Manifest::where('uuid', $stop->manifest_uuid)->first();
        }
    }
}

if (!function_exists('covManifests_asRoute')) {
    /** The driver's route today: one done, one arrived, three still to do; an order with two of them. */
    function covManifests_asRoute(array $manifest = []): Manifest
    {
        covManifests_Db::driver();
        $route = covManifests_Db::manifest(array_merge(['revision' => 3], $manifest));
        foreach (['p1' => [51.50, -0.10], 'p2' => [51.51, -0.11], 'p3' => [51.52, -0.12], 'p4' => [51.53, -0.13], 'p5' => [51.54, -0.14]] as $uuid => [$lat, $lng]) {
            covManifests_Db::place($uuid, $lat, $lng);
        }
        covManifests_Db::place('nowhere', null, null);
        covManifests_Db::order('o1', ['driver_assigned_uuid' => 'driver-1', 'public_id' => 'order_one'], ['pickup_uuid' => 'p3', 'dropoff_uuid' => 'p5']);
        covManifests_Db::order('o2', ['driver_assigned_uuid' => 'driver-2', 'public_id' => 'order_two'], ['pickup_uuid' => 'p3', 'dropoff_uuid' => 'p5']);
        covManifests_Db::stop('done', 1, ['place_uuid' => 'p1', 'status' => 'completed']);
        covManifests_Db::stop('here', 2, ['place_uuid' => 'p2', 'status' => 'arrived']);
        covManifests_Db::stop('pick', 3, ['place_uuid' => 'p3', 'kind' => 'order_point', 'role' => 'pickup', 'order_uuid' => 'o1']);
        covManifests_Db::stop('mine', 4, ['place_uuid' => 'p4', 'kind' => 'fuel', 'added_by' => 'driver', 'label' => 'Shell']);
        covManifests_Db::stop('drop', 5, ['place_uuid' => 'p5', 'kind' => 'order_point', 'role' => 'dropoff', 'order_uuid' => 'o1']);

        return $route;
    }

    function covManifests_asDriverRequest(array $input = []): Request
    {
        $request = covManifests_Db::asDriver(Driver::withoutGlobalScopes()->where('uuid', 'driver-1')->first());
        session(['company' => 'company-1']);
        $request->merge($input);

        return $request;
    }

    function covManifests_asDispatchRequest(array $input = []): Request
    {
        $request = covManifests_Db::asDispatch();
        session(['company' => 'company-1']);
        $request->merge($input);

        return $request;
    }
}

test('adding a stop is refused when the organisation turned it off, the route is cancelled, or the order is not the driver\'s', function () {
    covManifests_asRoute();
    $controller = new ManifestController();

    covManifests_apiRefused($controller->addStop(covManifests_asDriverRequest(), 'manifest_nope'), 404, 'Manifest resource not found.');

    covManifests_Db::navigator(['allowDriverAddStops' => false]);
    covManifests_apiRefused($controller->addStop(covManifests_asDriverRequest(['kind' => 'fuel']), 'manifest_one'), 403, 'Your organisation plans your route; adding stops from the app is turned off.', 'add_stops_not_allowed');
    covManifests_Db::navigator([]);

    covManifests_apiRefused($controller->addStop(covManifests_asDriverRequest(['order' => 'order_one']), 'manifest_one'), 422, 'A waypoint on an order is added with POST orders/{id}/waypoint-requests.', 'use_waypoint_requests');
    covManifests_apiRefused($controller->addStop(covManifests_asDriverRequest(['order' => 'order_one', 'dry_run' => 1]), 'manifest_one'), 403, 'Your organisation does not let drivers add waypoints to orders.', 'waypoint_requests_off');

    covManifests_Db::navigator(['allowDriverAddOrderWaypoints' => true]);
    covManifests_apiRefused($controller->addStop(covManifests_asDriverRequest(['order' => 'order_nope', 'dry_run' => 1]), 'manifest_one'), 404, 'Order resource not found.', 'unknown_order');
    covManifests_apiRefused($controller->addStop(covManifests_asDriverRequest(['order' => 'order_two', 'dry_run' => 1]), 'manifest_one'), 404, 'Order resource not found.', 'unknown_order');
    covManifests_apiRefused($controller->addStop(covManifests_asDriverRequest(['order' => 'o1', 'dry_run' => 1, 'role' => 'middle']), 'manifest_one'), 422, 'role must be pickup or dropoff.', 'invalid_role');

    covManifests_apiRefused($controller->addStop(covManifests_asDriverRequest(['kind' => 'shop']), 'manifest_one'), 422, 'kind must be one of: fuel, break, depot, custom.', 'invalid_kind');
    foreach (['soon', -1, 43201] as $duration) {
        covManifests_apiRefused($controller->addStop(covManifests_asDriverRequest(['kind' => 'fuel', 'planned_duration_s' => $duration]), 'manifest_one'), 422, 'planned_duration_s must be a number of seconds, up to 12 hours.', 'invalid_duration');
    }

    // Cancelled after it was published: the driver still sees it, and is told it was called off.
    Manifest::query()->update(['status' => 'cancelled', 'published_at' => now()]);
    covManifests_apiRefused($controller->addStop(covManifests_asDriverRequest(['kind' => 'fuel']), 'manifest_one'), 422, 'This route was cancelled.', 'manifest_closed');
});

test('a new stop goes after a waypoint still to do, never ahead of one locked next', function () {
    covManifests_asRoute();
    covManifests_Db::$connection->table('manifest_stops')->where('uuid', 'pick')->update(['locked' => 1, 'meta' => json_encode(['locked_by' => 'dispatch'])]);
    $controller = new ManifestController();

    covManifests_apiRefused($controller->addStop(covManifests_asDriverRequest(['kind' => 'fuel', 'after_stop_id' => 'stop_nope', 'latitude' => 51.6, 'longitude' => -0.2]), 'manifest_one'), 422, 'after_stop_id is not a waypoint on this route.', 'unknown_stop');
    covManifests_apiRefused($controller->addStop(covManifests_asDriverRequest(['kind' => 'fuel', 'after_stop_id' => 'stop_here', 'latitude' => 51.6, 'longitude' => -0.2]), 'manifest_one'), 422, 'A new stop cannot go ahead of the waypoint locked next on your route.', 'locked_ahead');

    // A dry run needs to know where; coordinates at 0,0 are nowhere.
    covManifests_apiRefused($controller->addStop(covManifests_asDriverRequest(['kind' => 'fuel', 'dry_run' => 1]), 'manifest_one'), 422, 'Say where the stop is: a place, or latitude and longitude.', 'place_required');
    covManifests_apiRefused($controller->addStop(covManifests_asDriverRequest(['kind' => 'fuel', 'dry_run' => 1, 'latitude' => 0, 'longitude' => 0]), 'manifest_one'), 422, 'Say where the stop is: a place, or latitude and longitude.', 'place_required');

    // Not a dry run: the place is made or found, and must be somewhere.
    covManifests_apiRefused($controller->addStop(covManifests_asDriverRequest(['kind' => 'fuel', 'place' => 'place_nope']), 'manifest_one'), 422, 'That place is not one of your organisation\'s.', 'unknown_place');
    covManifests_apiRefused($controller->addStop(covManifests_asDriverRequest(['kind' => 'fuel', 'place' => 'place_nowhere']), 'manifest_one'), 422, 'That place has no location on the map, so it cannot go on a route.', 'place_has_no_location');
});

test('a dry run says where a stop would go and what each gap costs, writing nothing', function () {
    covManifests_asRoute();
    $controller = new ManifestController();

    [$status, $best] = covManifests_apiOut($controller->addStop(covManifests_asDriverRequest(['kind' => 'break', 'dry_run' => 1, 'latitude' => 51.535, 'longitude' => -0.135, 'driver_latitude' => 51.51, 'driver_longitude' => -0.11]), 'manifest_one'));

    expect($status)->toBe(200)
        ->and($best['manifest'])->toBe('manifest_one')
        ->and($best['revision'])->toBe(3)
        ->and($best['planned_duration_s'])->toBe(2700)
        ->and($best['measured'])->toBe('straight_line')
        ->and($best['needs_approval'])->toBeFalse()
        ->and($best['order_locked'])->toBeNull()
        ->and($best['service_area'])->toBeNull()
        ->and(array_column($best['gaps'], 'position'))->toBe([0, 1, 2, 3])
        ->and(array_values(array_filter($best['gaps'], fn ($gap) => $gap['best']))[0]['position'])->toBe($best['position'])
        ->and($best['after_stop_id'])->toBe($best['gaps'][$best['position']]['after_stop_id'])
        ->and(ManifestStop::query()->count())->toBe(5);

    // Asked for a gap: its own price, and what it comes after.
    [$status, $after] = covManifests_apiOut($controller->addStop(covManifests_asDriverRequest(['kind' => 'fuel', 'dry_run' => 1, 'after_stop_id' => 'stop_pick', 'planned_duration_s' => '300', 'latitude' => 51.535, 'longitude' => -0.135]), 'manifest_one'));
    expect($status)->toBe(200)
        ->and($after['position'])->toBe(1)
        ->and($after['after_stop_id'])->toBe('stop_pick')
        ->and($after['after_name'])->toBe('Place p3')
        ->and($after['before_stop_id'])->toBeNull()
        ->and($after['added_duration_s'])->toBe($after['gaps'][1]['added_duration_s'])
        ->and($after['added_distance_m'])->toBe($after['gaps'][1]['added_distance_m'])
        ->and($after['planned_duration_s'])->toBe(300);

    // After the stop the driver is at: the front of what is left, and nothing to come after.
    [$status, $front] = covManifests_apiOut($controller->addStop(covManifests_asDriverRequest(['kind' => 'fuel', 'dry_run' => 1, 'after_stop_id' => 'stop_here', 'place' => 'place_p4']), 'manifest_one'));
    expect($status)->toBe(200)
        ->and($front['position'])->toBe(0)
        ->and($front['after_stop_id'])->toBeNull()
        ->and($front['after_name'])->toBeNull();

    // Held for approval: said so.
    covManifests_Db::navigator(['driverRouteChangesNeedApproval' => true]);
    [, $held] = covManifests_apiOut($controller->addStop(covManifests_asDriverRequest(['kind' => 'fuel', 'dry_run' => 1, 'latitude' => 51.535, 'longitude' => -0.135]), 'manifest_one'));
    expect($held['needs_approval'])->toBeTrue();
});

test('a dry run for a waypoint on the driver\'s order keeps to the order and says whether dispatch decides', function () {
    covManifests_asRoute();
    covManifests_Db::navigator(['allowDriverAddOrderWaypoints' => true, 'driverOrderWaypointsNeedApproval' => false]);
    covManifests_Db::insert('service_areas', ['uuid' => 'sa-1', 'public_id' => 'sa_one', 'company_uuid' => 'company-1', 'name' => 'Central', 'status' => 'active', 'border' => 'POLYGON((-1 51, 1 51, 1 52, -1 52, -1 51))', 'created_at' => '2026-08-01 00:00:00']);
    $controller = new ManifestController();

    [$status, $inside] = covManifests_apiOut($controller->addStop(covManifests_asDriverRequest(['order' => 'order_one', 'dry_run' => 1, 'latitude' => 51.535, 'longitude' => -0.135]), 'manifest_one'));
    expect($status)->toBe(200)
        ->and($inside['planned_duration_s'])->toBe(0)
        ->and($inside['order_locked'])->toBeFalse()
        ->and($inside['service_area'])->toBeNull()
        ->and($inside['needs_approval'])->toBeFalse()
        // Before the pickup, or after the drop-off: not allowed.
        ->and(array_column($inside['gaps'], 'reason'))->toBe(['pickup_first', null, null, 'order_ends_there']);

    [, $outside] = covManifests_apiOut($controller->addStop(covManifests_asDriverRequest(['order' => 'o1', 'role' => 'pickup', 'dry_run' => 1, 'latitude' => 53.5, 'longitude' => -0.135]), 'manifest_one'));
    expect($outside['service_area'])->toBe(['inside' => false, 'name' => 'Central'])
        ->and($outside['needs_approval'])->toBeTrue();
});

test('a stop is added where it fits best, or last when that cannot be worked out, or held for dispatch', function () {
    covManifests_asRoute();
    $controller = new ManifestController();

    $added           = $controller->addStop(covManifests_asDriverRequest(['kind' => 'fuel', 'latitude' => 51.535, 'longitude' => -0.135, 'name' => 'Shell Harrow', 'label' => '  Fill up  ']), 'manifest_one');
    [$status, $body] = covManifests_apiOut($added);
    $stop            = ManifestStop::where('public_id', $body['added']['stop_id'])->first();
    $events          = covManifests_Db::events('stop_added');
    $addedEvent      = end($events);
    expect($status)->toBe(201)
        ->and($body['data']['id'])->toBe('manifest_one')
        ->and($stop->kind)->toBe('fuel')
        ->and($stop->label)->toBe('Fill up')
        ->and($stop->planned_duration_s)->toBe(600)
        ->and($stop->added_by)->toBe('driver')
        ->and($addedEvent->meta)->toMatchArray(['placed' => 'best', 'measured' => 'straight_line', 'position' => $body['added']['sequence'] - 3])
        ->and($body['added']['sequence'])->toBe((int) $stop->sequence)
        ->and($body['added']['after_stop_id'])->toBe(ManifestStop::where('sequence', $stop->sequence - 1)->value('public_id'));

    // Where it fits cannot be worked out: last of what is left.
    $probe          = new covManifests_ApiStopsProbe();
    $probe->failFit = new RuntimeException('no matrix');
    app()->instance(ManifestStops::class, $probe);
    [$status, $body] = covManifests_apiOut($controller->addStop(covManifests_asDispatchRequest(['kind' => 'depot', 'place' => 'place_p1']), 'manifest_one'));
    expect($status)->toBe(201)
        ->and(covManifests_Db::sequenceOf()[count(covManifests_Db::sequenceOf()) - 1])->toBe($body['added']['stop_id'])
        ->and($body['added']['added_duration_s'])->toBeNull()
        ->and(ManifestStop::where('public_id', $body['added']['stop_id'])->value('added_by'))->toBe('dispatch')
        ->and(covManifests_Db::$log->messages('warning'))->toBe(['Where a new stop fits could not be worked out; it goes last.']);

    // Adding failing: 500, the route as it was.
    $probe->failFit = null;
    $probe->failAdd = new RuntimeException('db down');
    $before         = covManifests_Db::sequenceOf();
    covManifests_apiRefused($controller->addStop(covManifests_asDriverRequest(['kind' => 'custom', 'after_stop_id' => 'stop_mine', 'place' => 'place_p2']), 'manifest_one'), 500, 'The stop could not be added. Your route is unchanged.', 'add_stop_failed');
    expect(covManifests_Db::sequenceOf())->toBe($before);

    // Held for dispatch to approve.
    covManifests_Db::navigator(['driverRouteChangesNeedApproval' => true]);
    [$status, $body] = covManifests_apiOut($controller->addStop(covManifests_asDriverRequest(['kind' => 'custom', 'after_stop_id' => 'stop_mine', 'place' => 'place_p2']), 'manifest_one'));
    expect($status)->toBe(202)
        ->and($body['pending'])->toBeTrue()
        ->and(covManifests_Db::sequenceOf())->toBe($before);
});

test('only a stop of no order still to do comes off; a driver only their own', function () {
    covManifests_asRoute();
    covManifests_Db::stop('dispatchs', 6, ['place_uuid' => 'p1', 'kind' => 'depot', 'added_by' => 'dispatch']);
    covManifests_Db::stop('mine-at', 7, ['place_uuid' => 'p1', 'kind' => 'fuel', 'added_by' => 'driver', 'status' => 'arrived']);
    covManifests_Db::stop('mine-done', 8, ['place_uuid' => 'p1', 'kind' => 'fuel', 'added_by' => 'driver', 'status' => 'completed']);
    $controller = new ManifestController();

    covManifests_asDriverRequest();
    covManifests_apiRefused($controller->removeStop('stop_nope'), 404, 'Manifest stop resource not found.');
    covManifests_apiRefused($controller->removeStop('stop_pick'), 403, 'This waypoint is part of an order. Use Can\'t deliver or Skip instead.', 'not_your_stop');
    covManifests_apiRefused($controller->removeStop('stop_dispatchs'), 403, 'Dispatch put this stop on your route; only dispatch can take it off.', 'not_your_stop');
    covManifests_apiRefused($controller->removeStop('stop_mine-at'), 422, 'You are at this stop: mark it done or skip it instead.', 'stop_not_pending');
    covManifests_apiRefused($controller->removeStop('stop_mine-done'), 422, 'This stop is done already.', 'stop_not_pending');

    $probe             = new covManifests_ApiStopsProbe();
    $probe->failRemove = new RuntimeException('db down');
    app()->instance(ManifestStops::class, $probe);
    covManifests_apiRefused($controller->removeStop('stop_mine'), 500, 'The stop could not be removed. Your route is unchanged.', 'remove_stop_failed');
    expect(covManifests_Db::$log->messages('warning'))->toBe(['A stop could not be taken off a manifest.']);
    app()->forgetInstance(ManifestStops::class);

    [$status, $body] = covManifests_apiOut($controller->removeStop('stop_mine'));
    expect($status)->toBe(200)
        ->and(array_column($body['data']['stops'], 'id'))->not->toContain('stop_mine')
        ->and(ManifestStop::withTrashed()->where('uuid', 'mine')->first()->trashed())->toBeTrue();

    covManifests_asDispatchRequest();
    covManifests_apiRefused($controller->removeStop('stop_pick'), 422, 'This waypoint is part of an order; it comes off the route with the order.', 'order_stop');
    expect(covManifests_apiOut($controller->removeStop('stop_dispatchs'))[0])->toBe(200);
});

test('the last stop of a route nobody started takes the route with it', function () {
    covManifests_Db::driver();
    covManifests_Db::manifest(['status' => 'published', 'meta' => json_encode(['origin' => 'auto'])]);
    covManifests_Db::place('p1', 51.5, -0.1);
    covManifests_Db::stop('only', 1, ['place_uuid' => 'p1', 'kind' => 'fuel', 'added_by' => 'driver']);
    covManifests_asDriverRequest();

    expect(covManifests_apiOut((new ManifestController())->removeStop('stop_only')))->toBe([200, ['id' => 'manifest_one', 'deleted' => true, 'stops' => []]])
        ->and(Manifest::where('uuid', 'manifest-1')->exists())->toBeFalse();
});

test('a waypoint the driver added to their order comes off the order again', function () {
    covManifests_asRoute();
    covManifests_Db::stop('extra', 6, ['place_uuid' => 'p4', 'kind' => 'order_point', 'order_uuid' => 'o1', 'waypoint_uuid' => 'w-x', 'added_by' => 'driver', 'meta' => json_encode(['driver_added' => true])]);
    covManifests_Db::stop('extra-at', 7, ['place_uuid' => 'p4', 'kind' => 'order_point', 'order_uuid' => 'o1', 'waypoint_uuid' => 'w-y', 'added_by' => 'driver', 'status' => 'arrived', 'meta' => json_encode(['driver_added' => true])]);
    covManifests_Db::stop('extra-done', 8, ['place_uuid' => 'p4', 'kind' => 'order_point', 'order_uuid' => 'o1', 'waypoint_uuid' => 'w-z', 'added_by' => 'driver', 'status' => 'completed', 'meta' => json_encode(['driver_added' => true])]);
    $waypoints = new covManifests_ApiWaypointsProbe();
    app()->instance(OrderWaypoints::class, $waypoints);
    covManifests_asDriverRequest();
    $controller = new ManifestController();

    covManifests_apiRefused($controller->removeStop('stop_extra-at'), 422, 'You are at this waypoint: mark it done or skip it instead.', 'stop_not_pending');
    covManifests_apiRefused($controller->removeStop('stop_extra-done'), 422, 'This waypoint is done already.', 'stop_not_pending');

    [$status, $body] = covManifests_apiOut($controller->removeStop('stop_extra'));
    expect($status)->toBe(200)
        ->and($body['data']['id'])->toBe('manifest_one')
        ->and($waypoints->undone)->toBe([['stop_extra', 'driver']]);

    $waypoints->gone = true;
    expect(covManifests_apiOut($controller->removeStop('stop_extra')))->toBe([200, ['id' => 'manifest_one', 'deleted' => true, 'stops' => []]]);

    $waypoints->failUndo = new RuntimeException('order locked');
    covManifests_apiRefused($controller->removeStop('stop_extra'), 500, 'The waypoint could not be removed. Your route is unchanged.', 'remove_stop_failed');
    expect(covManifests_Db::$log->messages('warning'))->toBe(['An order waypoint could not be taken off.']);
});

test('a route change waiting for dispatch is withdrawn by the driver who asked', function () {
    covManifests_asRoute(['meta' => json_encode(['pending_proposal' => ['event' => 'prop-1'], 'origin' => 'auto'])]);
    covManifests_Db::driver(['uuid' => 'driver-2', 'public_id' => 'driver_two', 'user_uuid' => 'user-2'], ['uuid' => 'user-2', 'public_id' => 'user_two']);
    $proposal = fn (string $uuid, array $meta, ?string $driver = 'driver-1') => covManifests_Db::insert('manifest_events', ['uuid' => $uuid, 'manifest_uuid' => 'manifest-1', 'company_uuid' => 'company-1', 'type' => 'proposed', 'source' => 'driver', 'driver_uuid' => $driver, 'meta' => json_encode($meta), 'created_at' => '2026-08-05 08:00:00']);
    $proposal('prop-1', ['status' => 'pending']);
    $proposal('prop-2', ['status' => 'approved']);
    $proposal('prop-3', ['status' => 'pending'], 'driver-2');
    $proposal('prop-4', ['status' => 'pending'], null);
    covManifests_asDriverRequest();
    $controller = new ManifestController();

    covManifests_apiRefused($controller->withdrawProposal('manifest_nope', 'prop-1'), 404, 'Manifest resource not found.');
    covManifests_apiRefused($controller->withdrawProposal('manifest_one', 'prop-9'), 404, 'Route change not found.', 'proposal_not_found');
    $decided = covManifests_apiRefused($controller->withdrawProposal('manifest_one', 'prop-2'), 409, 'Dispatch has already answered this change.', 'proposal_decided');
    if (array_key_exists('status', $decided)) {
        expect($decided['status'])->toBe('approved');
    }
    covManifests_apiRefused($controller->withdrawProposal('manifest_one', 'prop-3'), 403, 'Only the driver who asked can withdraw this change.', 'not_your_proposal');

    [$status, $body] = covManifests_apiOut($controller->withdrawProposal('manifest_one', 'prop-1'));
    expect($status)->toBe(200)
        ->and($body['data']['id'])->toBe('manifest_one')
        ->and(ManifestEvent::where('uuid', 'prop-1')->first()->meta)->toBe(['status' => 'withdrawn', 'decided_at' => '2026-08-05T09:00:00.000000Z', 'withdrawn_by' => 'driver', 'decided_by' => 'user-1'])
        ->and(Manifest::where('uuid', 'manifest-1')->first()->meta)->toBe(['origin' => 'auto']);

    // The broadcast failing does not undo the withdrawal.
    (new ReflectionProperty(ManifestBroadcasts::class, 'pending'))->setValue(null, ['manifest-1' => 'not an entry']);
    expect(covManifests_apiOut($controller->withdrawProposal('manifest_one', 'prop-4'))[0])->toBe(200)
        ->and(ManifestEvent::where('uuid', 'prop-4')->first()->meta['status'])->toBe('withdrawn')
        ->and(covManifests_Db::$log->messages('warning'))->toBe(['A withdrawn route change could not be broadcast.']);
});

test('withdrawing the proposal the route holds, when it held nothing else, clears its meta', function () {
    covManifests_asRoute(['meta' => json_encode(['pending_proposal' => ['event' => 'prop-1']])]);
    covManifests_Db::insert('manifest_events', ['uuid' => 'prop-1', 'manifest_uuid' => 'manifest-1', 'company_uuid' => 'company-1', 'type' => 'proposed', 'source' => 'driver', 'driver_uuid' => 'driver-1', 'meta' => json_encode(['status' => 'pending']), 'created_at' => '2026-08-05 08:00:00']);
    covManifests_asDispatchRequest();

    expect(covManifests_apiOut((new ManifestController())->withdrawProposal('manifest_one', 'prop-1'))[0])->toBe(200)
        ->and(Manifest::where('uuid', 'manifest-1')->first()->meta)->toBeNull()
        ->and(ManifestEvent::where('uuid', 'prop-1')->first()->meta)->toBe(['status' => 'withdrawn', 'decided_at' => '2026-08-05T09:00:00.000000Z', 'withdrawn_by' => 'dispatch', 'decided_by' => 'user-dispatch']);
});
