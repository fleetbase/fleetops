<?php

require_once __DIR__ . '/covManifestsHarness.php';

use Fleetbase\FleetOps\Http\Controllers\Internal\v1\OrchestrationController;
use Fleetbase\FleetOps\Models\Manifest;
use Fleetbase\FleetOps\Models\ManifestStop;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Orchestration\OrchestrationEngineRegistry;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

beforeEach(function () {
    covManifests_Db::boot();
    Carbon::setTestNow('2026-08-05 09:00:00');
    session(['company' => 'company-1', 'user' => 'user-dispatch']);
});

afterEach(function () {
    covManifests_Db::reset();
});

if (!function_exists('covManifests_ocSetup')) {
    /** A driver, a vehicle, and two orders: o1 with a waypoint between its pickup and drop-off. */
    function covManifests_ocSetup(): void
    {
        covManifests_Db::driver();
        covManifests_Db::insert('vehicles', ['uuid' => 'v-1', 'public_id' => 'vehicle_one', 'company_uuid' => 'company-1', 'created_at' => covManifests_Db::now()]);
        foreach (['pk1' => 51.50, 'wp1' => 51.51, 'dr1' => 51.52, 'pk2' => 51.53, 'dr2' => 51.54, 'old' => 51.49] as $uuid => $lat) {
            covManifests_Db::place($uuid, $lat, -0.1);
        }
        covManifests_Db::order('o1', ['status' => 'created'], ['pickup_uuid' => 'pk1', 'dropoff_uuid' => 'dr1'], ['w-1' => 'wp1']);
        covManifests_Db::order('o2', ['status' => 'created'], ['pickup_uuid' => 'pk2', 'dropoff_uuid' => 'dr2']);
        covManifests_Db::order('o-old', ['status' => 'completed'], ['pickup_uuid' => 'old', 'dropoff_uuid' => 'old']);
    }

    function covManifests_ocCommit(): array
    {
        $request = Request::create('/int/v1/fleet-ops/orchestrator/commit', 'POST', [
            'scheduled_date' => '2026-08-05',
            'assignments'    => [
                ['order_id' => 'order_o2', 'vehicle_id' => 'vehicle_one', 'driver_id' => 'driver_one', 'sequence' => 3, 'arrival' => 1786000000, 'distance' => 900, 'duration' => 120],
                ['order_id' => 'order_o1', 'vehicle_id' => 'vehicle_one', 'driver_id' => 'driver_one', 'sequence' => 2, 'pickup_sequence' => 1, 'pickup_arrival' => 1785990000, 'distance' => 500, 'duration' => 60],
            ],
        ]);
        $response = (new OrchestrationController(new OrchestrationEngineRegistry()))->commit($request);

        return [$response->getStatusCode(), $response->getData(true)];
    }

    /** [public id, role or kind, status] of each stop in sequence. */
    function covManifests_ocStops(): array
    {
        return ManifestStop::where('manifest_uuid', 'manifest-1')->orderBy('sequence')->get()
            ->map(fn ($stop) => [$stop->public_id, $stop->role ?? $stop->kind, $stop->status, (int) $stop->sequence])->all();
    }
}

test('a plan committed onto the driver\'s open route keeps what is done or under way in front, replaces its orders\' stops and keeps the rest after', function () {
    covManifests_ocSetup();
    covManifests_Db::manifest(['revision' => 2]);
    covManifests_Db::stop('done', 4, ['order_uuid' => 'o-old', 'kind' => 'order_point', 'role' => 'dropoff', 'place_uuid' => 'old', 'status' => 'completed']);
    covManifests_Db::stop('here', 1, ['kind' => 'fuel', 'place_uuid' => 'old', 'status' => 'arrived']);
    covManifests_Db::stop('stale', 2, ['order_uuid' => 'o1', 'kind' => 'order_point', 'role' => 'dropoff', 'place_uuid' => 'dr1']);
    covManifests_Db::stop('depot', 3, ['kind' => 'depot', 'place_uuid' => 'old']);

    [$status, $body] = covManifests_ocCommit();

    expect($status)->toBe(200)
        ->and($body)->toBe(['committed' => ['order_o1', 'order_o2'], 'failed' => [], 'manifests' => ['manifest_one'], 'scheduled_date' => '2026-08-05', 'published' => [], 'scheduled' => []])
        ->and(Manifest::where('uuid', 'manifest-1')->value('vehicle_uuid'))->toBe('v-1')
        ->and(Manifest::query()->count())->toBe(1);

    $stops = covManifests_ocStops();
    expect(array_map(fn ($s) => [$s[1], $s[2], $s[3]], $stops))->toBe([
        ['fuel', 'arrived', 1],
        ['dropoff', 'completed', 2],
        ['pickup', 'pending', 3],
        ['waypoint', 'pending', 4],
        ['dropoff', 'pending', 5],
        ['pickup', 'pending', 6],
        ['dropoff', 'pending', 7],
        ['depot', 'pending', 8],
    ])
        ->and(ManifestStop::withTrashed()->where('uuid', 'stale')->first()->trashed())->toBeTrue()
        ->and(ManifestStop::where('manifest_uuid', 'manifest-1')->orderBy('sequence')->pluck('order_uuid')->slice(2, 5)->values()->all())->toBe(['o1', 'o1', 'o1', 'o2', 'o2'])
        ->and(ManifestStop::where('manifest_uuid', 'manifest-1')->where('role', 'pickup')->where('order_uuid', 'o1')->first()->estimated_arrival->getTimestamp())->toBe(1785990000)
        ->and(ManifestStop::where('manifest_uuid', 'manifest-1')->where('role', 'waypoint')->first()->estimated_arrival)->toBeNull()
        ->and(ManifestStop::where('manifest_uuid', 'manifest-1')->where('role', 'dropoff')->where('order_uuid', 'o2')->value('distance_from_prev_m'))->toBe(900);

    $manifest = Manifest::where('uuid', 'manifest-1')->first();
    expect((int) $manifest->revision)->toBeGreaterThan(2)
        ->and($manifest->optimized_by)->toBe('user-dispatch')
        ->and($manifest->optimized_at->toDateTimeString())->toBe('2026-08-05 09:00:00');
    $sequenced = covManifests_Db::events('sequenced');
    expect(end($sequenced)->source)->toBe('orchestrator')
        ->and(end($sequenced)->after)->toBe(['stops' => 5]);
    expect(Order::where('uuid', 'o1')->first())
        ->vehicle_assigned_uuid->toBe('v-1')
        ->manifest_uuid->toBe('manifest-1')
        ->is_route_optimized->toBeTruthy();
});

test('a plan committed onto a route the driver finished today opens it again', function () {
    covManifests_ocSetup();
    covManifests_Db::manifest(['status' => 'completed', 'completed_at' => '2026-08-05 08:00:00']);
    covManifests_Db::stop('done', 1, ['order_uuid' => 'o-old', 'kind' => 'order_point', 'role' => 'dropoff', 'place_uuid' => 'old', 'status' => 'completed']);

    [$status, $body] = covManifests_ocCommit();

    expect($status)->toBe(200)
        ->and($body['manifests'])->toBe(['manifest_one'])
        ->and(Manifest::where('uuid', 'manifest-1')->value('status'))->toBe('active')
        ->and(array_column(covManifests_ocStops(), 3))->toBe([1, 2, 3, 4, 5, 6]);
});
