<?php

require_once __DIR__ . '/covManifestsHarness.php';

use Fleetbase\FleetOps\Http\Controllers\Api\v1\ManifestController;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Manifest;
use Fleetbase\FleetOps\Models\ManifestStop;
use Fleetbase\FleetOps\Support\Manifests\ManifestBuilder;
use Fleetbase\FleetOps\Support\Manifests\ManifestSequencer;
use Fleetbase\FleetOps\Support\Manifests\ManifestStopSync;
use Fleetbase\LaravelMysqlSpatial\Types\Point;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

beforeEach(function () {
    covManifests_Db::boot();
    Carbon::setTestNow('2026-08-05 09:00:00');
});

afterEach(function () {
    covManifests_Db::reset();
});

if (!class_exists('covManifests_ApiBuilder')) {
    class covManifests_ApiBuilder extends ManifestBuilder
    {
        public ?Throwable $failEnsure = null;
        public array $ensured         = [];

        public function ensureDay(Driver $driver, ?string $date = null, string $source = 'system'): ?Manifest
        {
            $this->ensured[] = [$driver->uuid, $source];
            if ($this->failEnsure) {
                throw $this->failEnsure;
            }

            return null;
        }
    }

    class covManifests_ApiSync extends ManifestStopSync
    {
        public ?Throwable $failSync = null;

        public function syncManifest(Manifest $manifest, string $source = 'order_flow'): void
        {
            if ($this->failSync) {
                throw $this->failSync;
            }
            parent::syncManifest($manifest, $source);
        }
    }

    class covManifests_ApiSequencer extends ManifestSequencer
    {
        /** @var callable|null */
        public $planWith;
        public ?Throwable $failApply = null;
        public array $applied        = [];

        public function plan(Manifest $manifest, array $options = []): array
        {
            return $this->planWith ? ($this->planWith)($manifest, $options) : parent::plan($manifest, $options);
        }

        public function apply(Manifest $manifest, array $ordered, string $by, string $source, ?Point $from = null, array $meta = [], ?array $proposal = null): Manifest
        {
            if ($this->failApply) {
                throw $this->failApply;
            }
            $this->applied[] = [array_map(fn ($stop) => $stop->public_id, $ordered), $by, $source, $from, $meta, $proposal];

            return parent::apply($manifest, $ordered, $by, $source, $from, $meta, $proposal);
        }
    }
}

if (!function_exists('covManifests_runRoute')) {
    /** The driver's route today: one done, one arrived, three still to do. */
    function covManifests_runRoute(array $manifest = []): Manifest
    {
        covManifests_Db::driver();
        $route = covManifests_Db::manifest(array_merge(['revision' => 3], $manifest));
        foreach (['p1' => [51.50, -0.10], 'p2' => [51.51, -0.11], 'p3' => [51.52, -0.12], 'p4' => [51.53, -0.13], 'p5' => [51.54, -0.14]] as $uuid => [$lat, $lng]) {
            covManifests_Db::place($uuid, $lat, $lng);
        }
        covManifests_Db::stop('done', 1, ['place_uuid' => 'p1', 'status' => 'completed']);
        covManifests_Db::stop('here', 2, ['place_uuid' => 'p2', 'status' => 'arrived']);
        covManifests_Db::stop('a', 3, ['place_uuid' => 'p3']);
        covManifests_Db::stop('b', 4, ['place_uuid' => 'p4']);
        covManifests_Db::stop('c', 5, ['place_uuid' => 'p5']);

        return $route;
    }

    /** Signed in as the route's driver with their own token. */
    function covManifests_runAsDriver(): Request
    {
        $request = covManifests_Db::asDriver(Driver::withoutGlobalScopes()->where('uuid', 'driver-1')->first());
        session(['company' => 'company-1']);

        return $request;
    }

    function covManifests_runAsDispatch(): Request
    {
        $request = covManifests_Db::asDispatch();
        session(['company' => 'company-1']);

        return $request;
    }

    /** A request with input, as the driver or dispatch signed it. */
    function covManifests_runRequest(array $input, bool $driver = true): Request
    {
        $request = $driver ? covManifests_runAsDriver() : covManifests_runAsDispatch();
        $request->merge($input);

        return $request;
    }
}

test('today\'s route is made sure of on request, and a failure to do so still answers the list', function () {
    covManifests_runRoute();
    $builder              = new covManifests_ApiBuilder();
    $builder->failEnsure  = new RuntimeException('builder down');
    app()->instance(ManifestBuilder::class, $builder);

    [$status, $body] = covManifests_apiOut((new ManifestController())->forDriver(covManifests_runRequest(['ensure' => 'today']), 'driver_one'));

    expect($status)->toBe(200)
        ->and(array_column($body['data'], 'id'))->toBe(['manifest_one'])
        ->and($builder->ensured)->toBe([['driver-1', 'driver']])
        ->and(covManifests_Db::$log->messages('warning'))->toBe(['Today\'s manifest could not be ensured.']);
});

test('reading a route brings it up to date; the driver opening today\'s published route starts it; a failure still answers', function () {
    // A draft is the dispatcher's: the driver cannot open it at all.
    covManifests_runRoute(['status' => 'draft']);
    covManifests_runAsDriver();
    covManifests_apiRefused((new ManifestController())->show('manifest_one'), 404, 'Manifest resource not found.');

    Manifest::where('uuid', 'manifest-1')->update(['status' => 'published', 'published_at' => now()]);
    [$status, $body] = covManifests_apiOut((new ManifestController())->show('manifest_one'));

    expect($status)->toBe(200)
        ->and($body['data']['status'])->toBe('active')
        ->and(array_column($body['data']['stops'], 'id'))->toBe(['stop_done', 'stop_here', 'stop_a', 'stop_b', 'stop_c'])
        ->and(Manifest::where('uuid', 'manifest-1')->value('status'))->toBe('active');

    $sync           = new covManifests_ApiSync();
    $sync->failSync = new RuntimeException('sync down');
    app()->instance(ManifestStopSync::class, $sync);
    [$status] = covManifests_apiOut((new ManifestController())->show('manifest_one'));
    expect($status)->toBe(200)
        ->and(covManifests_Db::$log->messages('warning'))->toBe(['Manifest could not be brought up to date on read.']);
});

test('the road route is the engine\'s, from where the driver is when asked; an engine that throws gives no line', function () {
    covManifests_runRoute();
    covManifests_runAsDriver();
    $controller = new ManifestController();

    covManifests_apiRefused($controller->route(covManifests_runRequest([]), 'manifest_nope'), 404, 'Manifest resource not found.');

    [$status, $body] = covManifests_apiOut($controller->route(covManifests_runRequest(['remaining' => '1']), 'manifest_one'));
    expect($status)->toBe(200)
        ->and($body['remaining'])->toBeTrue()
        ->and($body['warnings'])->toBe(['fake'])
        ->and(covManifests_Db::$routes->calls)->toBe([['route', 'manifest_one', true]]);

    covManifests_Db::$routes->whole = fn () => throw new RuntimeException('engine down');
    [$status, $body]                = covManifests_apiOut($controller->route(covManifests_runRequest([]), 'manifest_one'));
    expect($status)->toBe(200)
        ->and($body['polyline'])->toBeNull()
        ->and($body['remaining'])->toBeFalse()
        ->and($body['warnings'])->toBe(['route_unavailable'])
        ->and(covManifests_Db::$log->messages('warning'))->toBe(['Manifest route could not be built.']);
});

test('a stop is pinned by the driver ("do this one next") or locked where it stands by dispatch', function () {
    covManifests_runRoute();
    $controller = new ManifestController();

    covManifests_apiRefused($controller->updateStop(covManifests_runRequest(['locked' => 'maybe']), 'stop_c'), 422, 'locked must be true or false.', 'invalid_locked');

    // The driver: stop C goes right after the one they are at, locked there.
    [$status, $body] = covManifests_apiOut($controller->updateStop(covManifests_runRequest(['locked' => true, 'revision' => 3]), 'stop_c'));
    expect($status)->toBe(200)
        ->and(array_column($body['data']['stops'], 'id'))->toBe(['stop_done', 'stop_here', 'stop_c', 'stop_a', 'stop_b'])
        ->and(ManifestStop::where('uuid', 'c')->first()->meta['locked_by'])->toBe('driver');

    // An old revision: 409 with the current one.
    [$status, $body] = covManifests_apiOut($controller->updateStop(covManifests_runRequest(['locked' => true, 'revision' => 3]), 'stop_b'));
    expect($status)->toBe(409)
        ->and($body)->toMatchArray(['error' => 'Your route changed since. Read it again.', 'code' => 'revision_changed', 'revision' => 4]);

    // Not a waypoint still to do.
    covManifests_apiRefused($controller->updateStop(covManifests_runRequest(['locked' => true]), 'stop_done'), 422, 'This waypoint is done already.', 'stop_not_pending');

    // Held for dispatch to approve.
    covManifests_Db::navigator(['driverRouteChangesNeedApproval' => true]);
    [$status, $body] = covManifests_apiOut($controller->updateStop(covManifests_runRequest(['locked' => true]), 'stop_b'));
    expect($status)->toBe(202)
        ->and($body['pending'])->toBeTrue();

    // Dispatch locks B where it stands.
    [$status, $body] = covManifests_apiOut($controller->updateStop(covManifests_runRequest(['locked' => 'true'], false), 'stop_b'));
    expect($status)->toBe(200)
        ->and($body['data']['id'])->toBe('manifest_one')
        ->and(ManifestStop::where('uuid', 'b')->first()->meta['locked_by'])->toBe('dispatch');

    // Pinning failing part way (the new order cannot be written): 500, the order as it was.
    covManifests_Db::navigator([]);
    $sequencer            = new covManifests_ApiSequencer();
    $sequencer->failApply = new RuntimeException('db down');
    app()->instance(ManifestSequencer::class, $sequencer);
    covManifests_apiRefused($controller->updateStop(covManifests_runRequest(['locked' => true]), 'stop_a'), 500, 'The waypoint could not be pinned. Your route is unchanged.', 'pin_failed');
    expect(covManifests_Db::$log->messages('warning'))->toBe(['Manifest stop could not be pinned.'])
        ->and(covManifests_Db::sequenceOf())->toBe(['stop_done', 'stop_here', 'stop_c', 'stop_a', 'stop_b']);
});

test('a stop\'s meta is the caller\'s to set, except who locked it', function () {
    covManifests_runRoute();
    covManifests_Db::$connection->table('manifest_stops')->where('uuid', 'a')->update(['locked' => 1, 'meta' => json_encode(['locked_by' => 'dispatch', 'locked_at' => '2026-08-05T08:00:00Z', 'note' => 'old'])]);

    [$status, $body] = covManifests_apiOut((new ManifestController())->updateStop(covManifests_runRequest(['meta' => ['note' => 'gate code 12', 'locked_by' => 'driver']]), 'stop_a'));

    expect($status)->toBe(200)
        ->and($body['data']['id'])->toBe('stop_a')
        ->and(ManifestStop::where('uuid', 'a')->first()->meta)->toBe(['note' => 'gate code 12', 'locked_by' => 'dispatch', 'locked_at' => '2026-08-05T08:00:00Z']);
});

test('optimising: refused when the organisation turned it off, or for a scope it cannot honour', function () {
    covManifests_runRoute();
    $controller = new ManifestController();

    covManifests_Db::navigator(['allowDriverOptimise' => false]);
    covManifests_apiRefused($controller->optimize(covManifests_runRequest([]), 'manifest_one'), 403, 'Your organisation plans your route; optimising it from the app is turned off.', 'optimise_not_allowed');
    covManifests_Db::navigator([]);

    covManifests_apiRefused($controller->optimize(covManifests_runRequest(['scope' => 'some']), 'manifest_one'), 422, 'scope must be all, from or next.', 'invalid_scope');
    covManifests_apiRefused($controller->optimize(covManifests_runRequest(['scope' => 'from']), 'manifest_one'), 422, 'from_stop_id names the first waypoint to optimise.', 'invalid_scope');
    covManifests_apiRefused($controller->optimize(covManifests_runRequest(['scope' => 'next', 'count' => 0]), 'manifest_one'), 422, 'count is how many of the next waypoints to optimise.', 'invalid_scope');
    covManifests_apiRefused($controller->optimize(covManifests_runRequest(['scope' => 'from', 'from_stop_id' => 'stop_done']), 'manifest_one'), 422, 'That waypoint is not one still to do on this route.', 'invalid_scope');
});

test('optimising reports each step under its progress key, and a failure as failed', function () {
    covManifests_runRoute();
    $controller = new ManifestController();
    $sequencer  = new covManifests_ApiSequencer();
    app()->instance(ManifestSequencer::class, $sequencer);

    covManifests_apiRefused($controller->optimizeProgress('manifest_nope', 'run-12345'), 404, 'Manifest resource not found.');
    covManifests_apiRefused($controller->optimizeProgress('manifest_one', 'short'), 422, 'Not a progress key.', 'invalid_progress_key');
    expect(covManifests_apiOut($controller->optimizeProgress('manifest_one', 'run-12345')))->toBe([200, ['phase' => 'waiting', 'phases' => []]]);

    // A dry run with a key: the steps are kept, and the proposal answered without the ids.
    [$status, $plan] = covManifests_apiOut($controller->optimize(covManifests_runRequest(['dry_run' => 1, 'progress_key' => 'run-12345', 'objective' => 'distance', 'end_at_depot' => '0', 'latitude' => 51.49, 'longitude' => -0.09]), 'manifest_one'));
    expect($status)->toBe(200)
        ->and($plan)->not->toHaveKey('stop_ids')
        ->and($plan['revision'])->toBe(3)
        ->and($plan)->toHaveKey('proposal_token');
    [, $progress] = covManifests_apiOut($controller->optimizeProgress('manifest_one', 'run-12345'));
    expect($progress['phase'])->toBe('done')
        ->and($progress['at'])->toBe('2026-08-05T09:00:00.000000Z');

    // A run that throws: 503, and the key says failed.
    $seen                = null;
    $sequencer->planWith = function ($manifest, array $options) use (&$seen) {
        $seen = $options;

        throw new RuntimeException('solver down');
    };
    covManifests_apiRefused($controller->optimize(covManifests_runRequest(['progress_key' => 'run-67890', 'scope' => 'next', 'count' => '2', 'keep_next' => 1]), 'manifest_one'), 503, 'The route could not be optimised. Try again in a moment.', 'optimise_failed');
    expect(Cache::get('manifest_optimise_progress:manifest-1:run-67890'))->toBe(['phase' => 'failed', 'at' => '2026-08-05T09:00:00.000000Z'])
        ->and($seen)->toMatchArray(['objective' => 'time', 'scope' => 'next', 'count' => 2, 'keep_next' => true, 'end_at_depot' => null, 'include_matrix' => false, 'from' => null])
        ->and(covManifests_Db::$log->messages('warning'))->toBe(['Manifest could not be optimised.']);

    // Without a key nothing is kept.
    covManifests_apiRefused($controller->optimize(covManifests_runRequest([]), 'manifest_one'), 503, 'The route could not be optimised. Try again in a moment.', 'optimise_failed');
});

test('optimising without a dry run applies the proposal at once, unless it fails its own checks', function () {
    covManifests_runRoute();
    $controller = new ManifestController();
    $sequencer  = new covManifests_ApiSequencer();
    app()->instance(ManifestSequencer::class, $sequencer);

    $sequencer->planWith = fn () => ['unchanged' => false, 'stop_ids' => ['stop_here', 'stop_c', 'stop_b', 'stop_a'], 'proposal_token' => null];
    [$status, $body]     = covManifests_apiOut($controller->optimize(covManifests_runRequest(['latitude' => 51.49, 'longitude' => -0.09]), 'manifest_one'));
    expect($status)->toBe(200)
        ->and(array_column($body['data']['stops'], 'id'))->toBe(['stop_done', 'stop_here', 'stop_c', 'stop_b', 'stop_a'])
        ->and($sequencer->applied[0][1])->toBe('driver')
        ->and($sequencer->applied[0][2])->toBe('optimise')
        ->and($sequencer->applied[0][3]->getLat())->toBe(51.49)
        ->and($sequencer->applied[0][4])->toBe(['legacy' => true]);

    // A sequence that leaves a waypoint out is not applied.
    $sequencer->planWith = fn () => ['unchanged' => false, 'stop_ids' => ['stop_here', 'stop_c'], 'proposal_token' => null];
    [$status]            = covManifests_apiOut($controller->optimize(covManifests_runRequest([]), 'manifest_one'));
    expect($status)->toBe(200)
        ->and($sequencer->applied)->toHaveCount(1)
        ->and(covManifests_Db::$log->messages('warning'))->toBe(['An optimised sequence failed its own checks.']);

    // Already the best order: nothing to do.
    $sequencer->planWith = fn () => ['unchanged' => true, 'stop_ids' => [], 'proposal_token' => null];
    expect(covManifests_apiOut($controller->optimize(covManifests_runRequest([]), 'manifest_one'))[0])->toBe(200)
        ->and($sequencer->applied)->toHaveCount(1);
});

test('a sequence is checked before it is stored', function () {
    covManifests_runRoute();
    $controller = new ManifestController();
    $order      = ['stop_here', 'stop_c', 'stop_a', 'stop_b'];

    covManifests_apiRefused($controller->sequence(covManifests_runRequest([]), 'manifest_nope'), 404, 'Manifest resource not found.');
    covManifests_apiRefused($controller->sequence(covManifests_runRequest(['stop_ids' => []]), 'manifest_one'), 422, 'stop_ids must list the waypoints in their new order.', 'stop_ids_required');
    covManifests_apiRefused($controller->sequence(covManifests_runRequest(['stop_ids' => $order]), 'manifest_one'), 422, 'revision is required: the revision of the route the sequence was made against.', 'revision_required');
    covManifests_apiRefused($controller->sequence(covManifests_runRequest(['stop_ids' => $order, 'revision' => 3, 'source' => 'magic']), 'manifest_one'), 422, 'source must be optimise or manual.', 'invalid_source');

    covManifests_Db::navigator(['allowDriverOptimise' => false, 'allowDriverReorder' => false]);
    covManifests_apiRefused($controller->sequence(covManifests_runRequest(['stop_ids' => $order, 'revision' => 3, 'source' => 'optimise']), 'manifest_one'), 403, 'Your organisation plans your route; optimising it from the app is turned off.', 'optimise_not_allowed');
    covManifests_apiRefused($controller->sequence(covManifests_runRequest(['stop_ids' => $order, 'revision' => 3]), 'manifest_one'), 403, 'Your organisation plans the order of your route; changing it from the app is turned off.', 'reorder_not_allowed');
    covManifests_Db::navigator([]);

    [$status, $body] = covManifests_apiOut($controller->sequence(covManifests_runRequest(['stop_ids' => $order, 'revision' => 2]), 'manifest_one'));
    expect($status)->toBe(409)
        ->and($body)->toBe(['error' => 'Your route changed since this order was worked out. Read it again.', 'code' => 'revision_changed', 'revision' => 3]);

    $body = covManifests_apiRefused($controller->sequence(covManifests_runRequest(['stop_ids' => ['stop_c', 'stop_here', 'stop_a', 'stop_b'], 'revision' => 3]), 'manifest_one'), 422, 'Waypoint stop_here cannot move: you are at it.', 'arrived_moved');
    expect(ManifestStop::where('uuid', 'c')->value('sequence'))->toBe(5);
});

test('a sequence is stored with its proposal\'s numbers only when the token is for it, held for approval, or refused when it cannot be saved', function () {
    covManifests_runRoute();
    $controller = new ManifestController();
    $sequencer  = new covManifests_ApiSequencer();
    app()->instance(ManifestSequencer::class, $sequencer);
    Cache::put('manifest_proposal:tok-other', ['manifest' => 'manifest-1', 'revision' => 3, 'stop_ids' => ['stop_done', 'stop_here', 'stop_a', 'stop_c', 'stop_b']], 600);
    Cache::put('manifest_proposal:tok-this', ['manifest' => 'manifest-1', 'revision' => 4, 'stop_ids' => ['stop_done', 'stop_here', 'stop_b', 'stop_a', 'stop_c']], 600);

    [$status, $body] = covManifests_apiOut($controller->sequence(covManifests_runRequest(['stop_ids' => ['stop_here', 'stop_c', 'stop_a', 'stop_b'], 'revision' => 3, 'proposal_token' => 'tok-other', 'latitude' => 51.5, 'longitude' => -0.1]), 'manifest_one'));
    expect($status)->toBe(200)
        ->and(array_column($body['data']['stops'], 'id'))->toBe(['stop_done', 'stop_here', 'stop_c', 'stop_a', 'stop_b'])
        ->and($sequencer->applied[0][4])->toBe([])
        ->and($sequencer->applied[0][5])->toBeNull()
        ->and($sequencer->applied[0][3]->getLng())->toBe(-0.1);

    $sequencer->applied = [];
    [$status]           = covManifests_apiOut($controller->sequence(covManifests_runRequest(['stop_ids' => ['stop_here', 'stop_b', 'stop_a', 'stop_c'], 'revision' => 4, 'proposal_token' => 'tok-this', 'source' => 'optimise']), 'manifest_one'));
    expect($status)->toBe(200)
        ->and($sequencer->applied[0][2])->toBe('optimise')
        ->and($sequencer->applied[0][4])->toBe(['proposal_token_used' => true])
        ->and($sequencer->applied[0][5]['revision'])->toBe(4);

    covManifests_Db::navigator(['driverRouteChangesNeedApproval' => true]);
    [$status, $body] = covManifests_apiOut($controller->sequence(covManifests_runRequest(['stop_ids' => ['stop_here', 'stop_a', 'stop_b', 'stop_c'], 'revision' => 5]), 'manifest_one'));
    expect($status)->toBe(202)
        ->and($body['pending'])->toBeTrue()
        ->and(covManifests_Db::sequenceOf())->toBe(['stop_done', 'stop_here', 'stop_b', 'stop_a', 'stop_c']);
    covManifests_Db::navigator([]);

    $sequencer->failApply = new RuntimeException('db down');
    covManifests_apiRefused($controller->sequence(covManifests_runRequest(['stop_ids' => ['stop_here', 'stop_a', 'stop_b', 'stop_c'], 'revision' => 5]), 'manifest_one'), 500, 'The new order could not be saved. Your route is unchanged.', 'sequence_failed');
    expect(covManifests_Db::$log->messages('warning'))->toBe(['Manifest sequence could not be applied.']);
});

test('a driver token without a driver, or for another driver, reads nothing', function () {
    covManifests_runRoute();
    covManifests_Db::asDriver(null);
    session(['company' => 'company-1']);
    $controller = new ManifestController();

    covManifests_apiRefused($controller->show('manifest_one'), 404, 'Manifest resource not found.');
    covManifests_apiRefused($controller->updateStop(new Request(['status' => 'arrived']), 'stop_a'), 404, 'Manifest stop resource not found.');
});

test('a driver\'s own token lists that driver\'s routes and no one else\'s', function () {
    covManifests_runRoute();
    covManifests_Db::driver(['uuid' => 'driver-2', 'public_id' => 'driver_two', 'user_uuid' => 'user-2'], ['uuid' => 'user-2', 'public_id' => 'user_two']);

    covManifests_apiRefused((new ManifestController())->forDriver(covManifests_runRequest([]), 'driver_two'), 404, 'Driver resource not found.');
    expect(covManifests_apiOut((new ManifestController())->forDriver(covManifests_runRequest([]), 'driver_one'))[0])->toBe(200);
});
