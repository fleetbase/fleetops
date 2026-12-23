<?php

require_once __DIR__ . '/covManifestsHarness.php';

use Fleetbase\FleetOps\Http\Controllers\Internal\v1\OrderManifestController;
use Fleetbase\FleetOps\Models\Manifest;
use Fleetbase\FleetOps\Models\ManifestStop;
use Fleetbase\FleetOps\Support\Manifests\ManifestStops;
use Illuminate\Support\Carbon;

/**
 * Where an order fits on a manifest for a day to come: the day starts when the manifest says,
 * else at the driver's shift, else at the first of its orders, else there are no times at all.
 * And what is saved by taking an order off a route with nowhere on the map to drive to.
 *
 * Today is 5 August 2026, 09:00 (UTC). Driver one works in London.
 */
beforeEach(function () {
    covManifests_Db::boot();
    Carbon::setTestNow('2026-08-05 09:00:00');
    session(['company' => 'company-1', 'user' => 'user-dispatch']);
    covManifests_Db::driver();
});

afterEach(function () {
    covManifests_Db::reset();
});

if (!function_exists('covFitAhead_route')) {
    /**
     * Tomorrow's manifest for driver one with two orders' drop-offs on it (each scheduled as
     * given), and a third order, not on it, to fit.
     */
    function covFitAhead_route(array $manifest = [], array $scheduled = [null, null]): Manifest
    {
        covManifests_Db::manifest(array_merge(['status' => 'draft', 'scheduled_date' => '2026-08-06'], $manifest));
        foreach (['o1' => [51.51, -0.12], 'o2' => [51.53, -0.12], 'late' => [51.52, -0.12]] as $key => [$lat, $lng]) {
            covManifests_Db::place('drop-' . $key, $lat, $lng);
        }
        foreach (['o1', 'o2'] as $index => $key) {
            covManifests_Db::order($key, ['status' => 'created', 'started' => 0, 'dispatched' => 0, 'scheduled_at' => $scheduled[$index]], ['dropoff_uuid' => 'drop-' . $key]);
            covManifests_Db::stop('stop-' . $key, $index + 1, ['kind' => ManifestStop::KIND_ORDER_POINT, 'role' => 'dropoff', 'order_uuid' => $key, 'place_uuid' => 'drop-' . $key]);
        }
        covManifests_Db::order('late', ['status' => 'created', 'started' => 0, 'dispatched' => 0, 'driver_assigned_uuid' => null], ['dropoff_uuid' => 'drop-late']);

        return Manifest::where('uuid', 'manifest-1')->first();
    }

    /** When the route as it stands reaches its first stop, after the day starts at `$start`. */
    function covFitAhead_firstArrival(array $fit): float
    {
        return $fit['now']['arrives']['stop-o1'];
    }

    function covFitAhead_fit(Manifest $manifest): array
    {
        return ManifestStops::make()->fitOrder($manifest, Fleetbase\FleetOps\Models\Order::where('uuid', 'late')->first());
    }
}

test('a day to come starts at the time the manifest gives, measured from its first stop, not where the driver is now', function () {
    $fit = covFitAhead_fit(covFitAhead_route(['meta' => json_encode(['starts_at' => '08:00'])]));

    expect($fit['is_timed'])->toBeTrue()
        // The driver is in London today; tomorrow starts at the first stop.
        ->and($fit['origin']->getLat())->toBe(51.51)
        ->and($fit['origin']->getLng())->toBe(-0.12)
        // From the first stop to itself: reached when the day starts.
        ->and((int) covFitAhead_firstArrival($fit))->toBe(Carbon::parse('2026-08-06 08:00:00')->timestamp)
        ->and(array_column($fit['runs'], 'position'))->toBe([0, 1, 2]);
});

test('without a time of its own (or one that is no time) a day to come starts at the driver\'s shift', function () {
    covManifests_Db::insert('schedule_items', ['uuid' => 'shift-1', 'public_id' => 'shift_one', 'company_uuid' => 'company-1', 'assignee_uuid' => 'driver-1', 'start_at' => '2026-08-06 07:00:00', 'end_at' => '2026-08-06 16:00:00', 'status' => 'scheduled', 'created_at' => covManifests_Db::now()]);
    $fit = covFitAhead_fit(covFitAhead_route(['meta' => json_encode(['starts_at' => 'early'])]));

    expect($fit['is_timed'])->toBeTrue()
        ->and((int) covFitAhead_firstArrival($fit))->toBe(Carbon::parse('2026-08-06 07:00:00')->timestamp);
});

test('without a shift a day to come starts with the first of its orders; shifts that cannot be read are passed over', function () {
    $manifest = covFitAhead_route([], ['2026-08-06 11:00:00', '2026-08-06 10:30:00']);

    expect((int) covFitAhead_firstArrival(covFitAhead_fit($manifest)))->toBe(Carbon::parse('2026-08-06 10:30:00')->timestamp);

    covManifests_Db::$connection->getSchemaBuilder()->drop('schedule_items');
    $fit = covFitAhead_fit($manifest);
    expect($fit['is_timed'])->toBeTrue()
        ->and((int) covFitAhead_firstArrival($fit))->toBe(Carbon::parse('2026-08-06 10:30:00')->timestamp);
});

test('a day to come that nothing says when it starts has no times, and its windows are not kept to', function () {
    $fit = covFitAhead_fit(covFitAhead_route());

    expect($fit['is_timed'])->toBeFalse()
        ->and($fit['windows'])->toBe([])
        ->and($fit['origin']->getLat())->toBe(51.51)
        // Only the driving: the best place for the order is between the two stops it lies between.
        ->and($fit['position'])->toBe(1);

    // The console shows no times for it.
    $body = (new OrderManifestController())->fit('order_late', 'manifest_one')->getData(true);
    expect($body['arrives'])->toBe([null, null])
        ->and($body['position'])->toBe(1);
});

test('an order with nowhere on the map cannot be fitted on a manifest', function () {
    covManifests_Db::manifest();
    covManifests_Db::place('nowhere', null, null);
    covManifests_Db::order('lost', ['status' => 'created', 'started' => 0, 'driver_assigned_uuid' => null], ['dropoff_uuid' => 'nowhere']);

    $response = (new OrderManifestController())->fit('order_lost', 'manifest_one');

    expect($response->getStatusCode())->toBe(422)
        ->and($response->getData(true))->toBe(['error' => 'The order has no place on the map to measure from.']);
});

test('taking an order off a route with nowhere to drive to saves nothing, but says how many stops go', function () {
    covManifests_Db::$connection->table('drivers')->update(['location' => null]);
    covManifests_Db::manifest();
    covManifests_Db::place('nowhere', null, null);
    covManifests_Db::place('also-nowhere', null, null);
    covManifests_Db::order('lost', [], ['pickup_uuid' => 'also-nowhere', 'dropoff_uuid' => 'nowhere']);
    covManifests_Db::stop('stop-pickup', 1, ['kind' => ManifestStop::KIND_ORDER_POINT, 'role' => 'pickup', 'order_uuid' => 'lost', 'place_uuid' => 'also-nowhere']);
    covManifests_Db::stop('stop-dropoff', 2, ['kind' => ManifestStop::KIND_ORDER_POINT, 'role' => 'dropoff', 'order_uuid' => 'lost', 'place_uuid' => 'nowhere']);

    expect(ManifestStops::make()->saving(Manifest::where('uuid', 'manifest-1')->first(), 'lost'))
        ->toBe(['saved_duration_s' => 0, 'saved_distance_m' => 0, 'saved_late_s' => 0, 'stops' => 2, 'measured' => null, 'matrix' => null]);
});
