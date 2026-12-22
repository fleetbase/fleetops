<?php

require_once __DIR__ . '/covManifestsHarness.php';

use Fleetbase\FleetOps\Events\ManifestChanged;
use Fleetbase\FleetOps\Events\WaypointCompleted;
use Fleetbase\FleetOps\Models\Contact;
use Fleetbase\FleetOps\Models\DriverBreak;
use Fleetbase\FleetOps\Models\FuelReport;
use Fleetbase\FleetOps\Models\Manifest;
use Fleetbase\FleetOps\Models\ManifestEvent;
use Fleetbase\FleetOps\Models\ManifestStop;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\Waypoint;
use Fleetbase\FleetOps\Support\Manifests\ManifestEvents;
use Fleetbase\FleetOps\Support\Manifests\ManifestHooks;
use Fleetbase\FleetOps\Support\Manifests\ManifestVroomClient;
use Fleetbase\FleetOps\Support\ManifestStopRole;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    covManifests_Db::boot();
});

afterEach(function () {
    covManifests_Db::reset();
});

/* -- ManifestStopRole ----------------------------------------------------------------------- */

test('a stop built one per point says which point it is, where it falls and the window there', function () {
    covManifests_Db::driver();
    covManifests_Db::manifest();
    foreach (['pick', 'w1p', 'w2p', 'drop', 'ret'] as $place) {
        covManifests_Db::place($place, 51.5, -0.1);
    }
    covManifests_Db::insert('contacts', ['uuid' => 'contact-1', 'public_id' => 'contact_one', 'company_uuid' => 'company-1', 'name' => 'Ana Lima', 'phone' => '+447700900123']);
    covManifests_Db::order('o1', ['time_window_start' => '2026-08-05 09:00:00', 'time_window_end' => '2026-08-05 17:00:00'], ['pickup_uuid' => 'pick', 'dropoff_uuid' => 'drop', 'return_uuid' => 'ret'], [
        'w1' => ['place_uuid' => 'w1p', 'time_window_start' => '2026-08-05 10:00:00', 'time_window_end' => '2026-08-05 11:00:00', 'service_time' => 300, 'notes' => 'Ring twice', 'pod_required' => 1, 'pod_method' => 'signature', 'customer_uuid' => 'contact-1', 'customer_type' => Contact::class],
        'w2' => ['place_uuid' => 'w2p'],
    ]);

    $waypoint = ManifestStopRole::describe(covManifests_Db::stop('s-w1', 2, ['order_uuid' => 'o1', 'kind' => 'order_point', 'role' => 'waypoint', 'place_uuid' => 'w1p', 'waypoint_uuid' => 'w1']));
    expect($waypoint)->toMatchArray([
        'type'           => 'waypoint',
        'position'       => 2,
        'position_total' => 4,
        'waypoint_id'    => 'waypoint_w1',
        'waypoint_index' => 1,
        'waypoint_total' => 2,
        'service_time'   => 300,
        'notes'          => 'Ring twice',
        'pod_required'   => true,
        'pod_method'     => 'signature',
        'customer'       => ['name' => 'Ana Lima', 'phone' => '+447700900123'],
    ])->and(Carbon::parse($waypoint['time_window_end'])->toDateTimeString())->toBe('2026-08-05 11:00:00');

    // Found by its place when the stop does not name the waypoint, and its customer is nobody.
    $byPlace = ManifestStopRole::describe(covManifests_Db::stop('s-w2', 3, ['order_uuid' => 'o1', 'kind' => 'order_point', 'place_uuid' => 'w2p']));
    expect($byPlace)->toMatchArray(['type' => 'waypoint', 'position' => 3, 'waypoint_index' => 2, 'customer' => null, 'pod_required' => false]);

    // A stop from before roles: its role read from the payload's places.
    expect(ManifestStopRole::describe(covManifests_Db::stop('s-p', 1, ['order_uuid' => 'o1', 'kind' => 'order_point', 'place_uuid' => 'pick'])))->toMatchArray(['type' => 'pickup', 'position' => 1, 'waypoint_id' => null, 'notes' => null, 'customer' => null]);
    $dropoff = ManifestStopRole::describe(covManifests_Db::stop('s-d', 4, ['order_uuid' => 'o1', 'kind' => 'order_point', 'place_uuid' => 'drop']));
    expect($dropoff)->toMatchArray(['type' => 'dropoff', 'position' => 4])
        ->and(Carbon::parse($dropoff['time_window_start'])->toDateTimeString())->toBe('2026-08-05 09:00:00');
    expect(ManifestStopRole::describe(covManifests_Db::stop('s-r', 5, ['order_uuid' => 'o1', 'kind' => 'order_point', 'place_uuid' => 'ret'])))->toMatchArray(['type' => 'return', 'position' => null]);
    // No place of its own: the order's drop-off.
    expect(ManifestStopRole::describe(covManifests_Db::stop('s-none', 6, ['order_uuid' => 'o1', 'kind' => 'order_point'])))->toMatchArray(['type' => 'dropoff', 'position' => 4]);
    // A place the order does not have: no role at all.
    covManifests_Db::place('elsewhere', 51.6, -0.2);
    expect(ManifestStopRole::describe(covManifests_Db::stop('s-x', 7, ['order_uuid' => 'o1', 'kind' => 'order_point', 'place_uuid' => 'elsewhere']))['type'])->toBeNull();
});

test('a waypoint customer is left out when it has no contact details or cannot be read', function () {
    covManifests_Db::insert('contacts', ['uuid' => 'contact-blank', 'public_id' => 'contact_blank', 'company_uuid' => 'company-1', 'name' => '  ', 'phone' => '']);
    $customerOf = new ReflectionMethod(ManifestStopRole::class, 'customerOf');

    $blank = new Waypoint();
    $blank->setRawAttributes(['uuid' => 'w', 'customer_uuid' => 'contact-blank', 'customer_type' => Contact::class], true);
    $missing = new Waypoint();
    $missing->setRawAttributes(['uuid' => 'w', 'customer_uuid' => 'contact-gone', 'customer_type' => Contact::class], true);
    $broken = new class extends Waypoint {
        public function getRelationValue($key)
        {
            throw new RuntimeException('no such table');
        }
    };
    $broken->setRawAttributes(['uuid' => 'w', 'customer_uuid' => 'c', 'customer_type' => Contact::class], true);
    $none = new Waypoint();
    $none->setRawAttributes(['uuid' => 'w'], true);

    expect($customerOf->invoke(null, $blank))->toBeNull()
        ->and($customerOf->invoke(null, $missing))->toBeNull()
        ->and($customerOf->invoke(null, $broken))->toBeNull()
        ->and($customerOf->invoke(null, $none))->toBeNull()
        ->and($customerOf->invoke(null, null))->toBeNull();
});

/* -- ManifestEvents ------------------------------------------------------------------------- */

test('an event names the driver when the driver made the change and the user from the session', function () {
    $driver   = covManifests_Db::driver();
    $manifest = covManifests_Db::manifest(['revision' => 4]);
    $stop     = covManifests_Db::stop('s1', 1, ['label' => 'Shell', 'kind' => 'fuel', 'place_uuid' => 'p1']);
    covManifests_Db::asDriver($driver);

    $event = ManifestEvents::record($manifest, ManifestEvents::TYPE_STOP_ADDED, ManifestEvents::SOURCE_DRIVER, $stop, null, ManifestEvents::snapshot($stop), ['distance_delta_m' => 120, 'duration_delta_s' => 30, 'meta' => ['why' => 'fuel']]);

    $row = ManifestEvent::where('uuid', $event->uuid)->first();
    expect($row->type)->toBe('stop_added')
        ->and($row->source)->toBe('driver')
        ->and($row->user_uuid)->toBe('user-1')
        ->and($row->driver_uuid)->toBe('driver-1')
        ->and($row->manifest_stop_uuid)->toBe('s1')
        ->and($row->revision)->toBe(4)
        ->and($row->distance_delta_m)->toBe(120)
        ->and($row->duration_delta_s)->toBe(30)
        ->and($row->meta)->toBe(['why' => 'fuel'])
        ->and($row->after)->toBe(['id' => 'stop_s1', 'kind' => 'fuel', 'place' => 'p1', 'status' => 'pending', 'sequence' => 1, 'label' => 'Shell'])
        ->and($row->manifest)->toBeInstanceOf(Manifest::class)
        ->and($row->stop->uuid)->toBe('s1')
        ->and($row->driver->uuid)->toBe('driver-1');

    // Who is named explicitly wins over the request.
    $explicit = ManifestEvents::record($manifest, ManifestEvents::TYPE_STATUS, ManifestEvents::SOURCE_SYSTEM, null, null, null, ['user_uuid' => 'someone', 'driver_uuid' => 'other-driver']);
    expect($explicit->user_uuid)->toBe('someone')->and($explicit->driver_uuid)->toBe('other-driver');
});

test('writing history never fails the change it records, and the source follows the request', function () {
    $manifest = covManifests_Db::manifest();
    covManifests_Db::$connection->getSchemaBuilder()->drop('manifest_events');

    expect(ManifestEvents::record($manifest, ManifestEvents::TYPE_STATUS, ManifestEvents::SOURCE_SYSTEM))->toBeNull()
        ->and(covManifests_Db::$log->messages('warning'))->toContain('Manifest event not recorded');

    // No route: a command or a job.
    expect(ManifestEvents::requestSource())->toBe(ManifestEvents::SOURCE_SYSTEM);
    covManifests_Db::asDispatch();
    expect(ManifestEvents::requestSource())->toBe(ManifestEvents::SOURCE_DISPATCH);
    $driver = covManifests_Db::driver();
    covManifests_Db::asDriver($driver);
    expect(ManifestEvents::requestSource())->toBe(ManifestEvents::SOURCE_DRIVER)
        ->and(ManifestEvents::actor())->toBe(['user-1', 'driver-1']);

    // A request that cannot be read is the system's, and has no actor.
    app()->instance('request', new class {
        public function route()
        {
            throw new RuntimeException('broken');
        }
    });
    expect(ManifestEvents::requestSource())->toBe(ManifestEvents::SOURCE_SYSTEM);
    app()->bind('request', fn () => throw new RuntimeException('no request'));
    expect(ManifestEvents::actor())->toBe([null, null]);
});

/* -- ManifestChanged ------------------------------------------------------------------------- */

test('manifest.changed goes to the driver and company channels with its data', function () {
    covManifests_Db::driver();
    $manifest = covManifests_Db::manifest();
    Carbon::setTestNow('2026-08-05 12:00:00');

    $event = new ManifestChanged($manifest, ['reason' => 'sequenced']);
    expect($event->channelNames)->toBe(['driver.driver_one', 'driver.driver-1', 'company.company-1'])
        ->and(array_map(fn ($channel) => $channel->name, $event->broadcastOn()))->toBe(['driver.driver_one', 'driver.driver-1', 'company.company-1'])
        ->and($event->broadcastAs())->toBe('manifest.changed')
        ->and($event->broadcastWith())->toMatchArray(['event' => 'manifest.changed', 'created_at' => '2026-08-05 12:00:00', 'data' => ['reason' => 'sequenced']])
        ->and($event->eventId)->toStartWith('event_');

    $noDriver = new Manifest();
    $noDriver->setRawAttributes(['uuid' => 'm2', 'driver_uuid' => 'ghost'], true);
    expect(ManifestChanged::channelNamesFor($noDriver))->toBe(['driver.ghost'])
        ->and(ManifestChanged::channelNamesFor(new Manifest()))->toBe([]);
});

/* -- ManifestHooks --------------------------------------------------------------------------- */

test('the hooks finish fuel and break stops, flush broadcasts after jobs and follow a finished waypoint', function () {
    $driver = covManifests_Db::driver();
    covManifests_Db::manifest();
    covManifests_Db::place('fuel-place', 51.5, -0.1);
    covManifests_Db::stop('fuel', 1, ['kind' => 'fuel', 'place_uuid' => 'fuel-place', 'status' => 'arrived']);
    covManifests_Db::stop('break', 2, ['kind' => 'break']);
    covManifests_Db::order('o1', ['status' => 'completed'], ['pickup_uuid' => 'fuel-place', 'dropoff_uuid' => 'fuel-place']);
    covManifests_Db::stop('drop', 3, ['kind' => 'order_point', 'role' => 'dropoff', 'order_uuid' => 'o1', 'place_uuid' => 'fuel-place']);

    ManifestHooks::register();

    FuelReport::create(['company_uuid' => 'company-1', 'driver_uuid' => 'driver-1', 'report' => 'Filled up']);
    expect(ManifestStop::where('uuid', 'fuel')->value('status'))->toBe('completed')
        ->and(ManifestStop::where('uuid', 'fuel')->first()->meta['finished_by'])->toBe('fuel_report');

    $break = DriverBreak::create(['company_uuid' => 'company-1', 'driver_uuid' => 'driver-1', 'started_at' => now()->subMinutes(30)]);
    expect(ManifestStop::where('uuid', 'break')->value('status'))->toBe('pending');
    $break->update(['ended_at' => now()]);
    expect(ManifestStop::where('uuid', 'break')->value('status'))->toBe('completed');

    // A queued job that ends sends what it collected.
    Fleetbase\FleetOps\Support\Manifests\ManifestBroadcasts::$enabled = true;
    (new ReflectionProperty(Fleetbase\FleetOps\Support\Manifests\ManifestBroadcasts::class, 'hookedApp'))->setValue(null, spl_object_id(app()));
    Fleetbase\FleetOps\Support\Manifests\ManifestBroadcasts::reason(Manifest::where('uuid', 'manifest-1')->first(), 'reverted', 'dispatch');
    expect(covManifests_Db::$events)->toBe([]);
    app('events')->dispatch(new Illuminate\Queue\Events\JobProcessed('redis', new stdClass()));
    expect(covManifests_Db::$events)->toHaveCount(1);
    Fleetbase\FleetOps\Support\Manifests\ManifestBroadcasts::$enabled = false;

    // A waypoint finished in the order flow: its order's stops follow.
    $waypoint = new Waypoint();
    $waypoint->setRawAttributes(['uuid' => 'w', 'payload_uuid' => 'payload-o1'], true);
    app('events')->dispatch(new WaypointCompleted($waypoint, new Fleetbase\FleetOps\Flow\Activity(['code' => 'completed'])));
    expect(ManifestStop::where('uuid', 'drop')->value('status'))->toBe('completed');

    // No payload: nothing to follow. A failure is logged, never thrown.
    $loose = new Waypoint();
    $loose->setRawAttributes(['uuid' => 'w2'], true);
    app('events')->dispatch(new WaypointCompleted($loose, new Fleetbase\FleetOps\Flow\Activity(['code' => 'completed'])));
    covManifests_Db::$connection->getSchemaBuilder()->drop('orders');
    app('events')->dispatch(new WaypointCompleted($waypoint, new Fleetbase\FleetOps\Flow\Activity(['code' => 'completed'])));
    expect(covManifests_Db::$log->messages('warning'))->toContain('Manifest sync after a waypoint completed failed');
});

/* -- ManifestVroomClient --------------------------------------------------------------------- */

test('the VROOM client posts the problem to the organisation server and reads its answer', function () {
    covManifests_Db::setting('vroom', ['api_host' => 'https://vroom.example.test/', 'api_key' => 'k e y', 'endpoint_mode' => 'saas']);
    $http = new HttpFactory();
    $http->fake(['vroom.example.test/*' => $http->response(['code' => 0, 'routes' => [['steps' => []]]])]);
    app()->instance(HttpFactory::class, $http);
    Http::clearResolvedInstance(HttpFactory::class);

    $client = ManifestVroomClient::forCompany('company-1');
    expect($client->solve(['vehicles' => []]))->toBe(['code' => 0, 'routes' => [['steps' => []]]]);
    $http->assertSent(fn ($request) => $request->url() === 'https://vroom.example.test/solve?api_key=k+e+y' && $request['vehicles'] === []);

    // A server of its own, called as a binary endpoint, with no key.
    covManifests_Db::setting('vroom', ['api_host' => 'https://own.example.test', 'endpoint_mode' => 'binary']);
    $http = new HttpFactory();
    $http->fake([
        'own.example.test' => $http->sequence()
            ->push(['code' => 3, 'error' => 'Invalid problem'])
            ->push(['code' => 2])
            ->push('', 500)
            ->push('null'),
    ]);
    app()->instance(HttpFactory::class, $http);
    Http::clearResolvedInstance(HttpFactory::class);

    expect(fn () => $client->solve([]))->toThrow(RuntimeException::class, 'VROOM answered with an error: Invalid problem')
        ->and(fn () => $client->solve([]))->toThrow(RuntimeException::class, 'VROOM answered with an error: code 2')
        ->and(fn () => $client->solve([]))->toThrow(RuntimeException::class, 'VROOM returned HTTP 500')
        ->and(fn () => $client->solve([]))->toThrow(RuntimeException::class, 'VROOM answered with an error: no body');
    $http->assertSent(fn ($request) => $request->url() === 'https://own.example.test');
});

/* -- Models ------------------------------------------------------------------------------------ */

test('a manifest keeps its revision, count, status and completion', function () {
    covManifests_Db::driver();
    covManifests_Db::insert('vehicles', ['uuid' => 'vehicle-1', 'public_id' => 'vehicle_one', 'company_uuid' => 'company-1', 'make' => 'Ford', 'model' => 'Transit', 'name' => 'Van 1']);
    // A draft is the dispatcher's: neither the driver opening it nor working a stop starts it.
    $draft = covManifests_Db::manifest(['uuid' => 'plan', 'public_id' => 'plan', 'status' => 'draft']);
    expect($draft->activate()->status)->toBe('draft')
        ->and($draft->markStarted()->status)->toBe('draft');

    $manifest = covManifests_Db::manifest(['status' => 'published', 'vehicle_uuid' => 'vehicle-1', 'stop_count' => 5]);
    covManifests_Db::stop('a', 1, ['status' => 'completed']);
    covManifests_Db::stop('b', 2);

    expect($manifest->events()->getRelated())->toBeInstanceOf(ManifestEvent::class)
        ->and($manifest->driver_name)->toBe('Dana Driver')
        ->and($manifest->vehicle_name)->not->toBeNull()
        ->and($manifest->activate()->status)->toBe('active')
        ->and($manifest->markStarted()->status)->toBe('in_progress')
        ->and($manifest->started_at)->not->toBeNull()
        ->and($manifest->recount()->stop_count)->toBe(2);
    expect(Manifest::where('uuid', 'manifest-1')->value('stop_count'))->toBe(2);

    // An empty manifest is not complete; one with nothing left to do is.
    $empty = covManifests_Db::manifest(['uuid' => 'empty', 'public_id' => 'empty', 'status' => 'active']);
    $empty->checkAndAutoComplete();
    expect($empty->status)->toBe('active');
    $closed = covManifests_Db::manifest(['uuid' => 'closed', 'public_id' => 'closed', 'status' => 'cancelled']);
    $closed->checkAndAutoComplete();
    expect($closed->status)->toBe('cancelled');

    ManifestStop::where('uuid', 'b')->update(['status' => 'skipped']);
    $unstarted = covManifests_Db::manifest(['uuid' => 'u', 'public_id' => 'u', 'status' => 'active']);
    covManifests_Db::stop('u1', 1, ['manifest_uuid' => 'u', 'status' => 'completed']);
    $unstarted->checkAndAutoComplete();
    expect($unstarted->status)->toBe('completed')->and($unstarted->started_at)->not->toBeNull();

    // Reopened: back to where it was before it completed.
    expect($unstarted->reopen()->status)->toBe('in_progress');
    $never = covManifests_Db::manifest(['uuid' => 'n', 'public_id' => 'n', 'status' => 'completed']);
    expect($never->reopen()->status)->toBe('active')->and($never->completed_at)->toBeNull();
    expect($never->reopen()->status)->toBe('active');

    $arrivedStop = covManifests_Db::stop('arr', 3, ['manifest_uuid' => 'n']);
    $arrivedStop->load('manifest');
    expect($arrivedStop->markArrived()->status)->toBe('arrived')
        ->and($arrivedStop->manifest->status)->toBe('in_progress');
});
