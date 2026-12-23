<?php

require_once __DIR__ . '/../Manifests/covManifestsHarness.php';

use Fleetbase\FleetOps\Models\Manifest;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Support\Dispatch\InsertionEstimator;
use Fleetbase\FleetOps\Support\Manifests\ManifestStops;
use Illuminate\Support\Carbon;

/**
 * An order with nowhere to go is close to no route; and what taking an order off its route
 * saves is nothing when the route cannot be priced, or the order is not on it.
 */
beforeEach(function () {
    covManifests_Db::boot();
    Carbon::setTestNow('2026-08-05 09:00:00');
});

afterEach(function () {
    app()->forgetInstance(ManifestStops::class);
    covManifests_Db::reset();
    Carbon::setTestNow();
});

if (!class_exists('covAssign_SavingStops')) {
    /** The route pricing, answering a removal as the test says. */
    class covAssign_SavingStops extends ManifestStops
    {
        public ?Throwable $failure = null;

        public ?array $answer = null;

        public array $asked = [];

        public function saving(Manifest $manifest, string $orderUuid): ?array
        {
            $this->asked[] = [$manifest->public_id, $orderUuid];
            if ($this->failure) {
                throw $this->failure;
            }

            return $this->answer;
        }
    }
}

test('an order with no drop-off and no stops is close to no route', function () {
    covManifests_Db::driver();
    covManifests_Db::manifest();
    covManifests_Db::place('a', 51.5, -0.12);
    covManifests_Db::stop('s-1', 1, ['place_uuid' => 'a']);
    $order = covManifests_Db::order('o', [], null);

    $closest = (new InsertionEstimator())->closest($order, Manifest::with('stops.place')->get());

    expect($closest)->toBeInstanceOf(Illuminate\Support\Collection::class)
        ->and($closest->all())->toBe([]);
});

test('a route that cannot be priced, or that the order is not on, saves nothing to take it off', function () {
    covManifests_Db::driver();
    $manifest = covManifests_Db::manifest();
    $order    = covManifests_Db::order('o', [], null);
    $stops    = new covAssign_SavingStops();
    app()->instance(ManifestStops::class, $stops);

    $stops->failure = new RuntimeException('matrix down');
    expect((new InsertionEstimator())->source($order, $manifest))->toBeNull()
        ->and(covManifests_Db::$log->messages('warning'))->toBe(['A route could not be priced for a removal']);

    $stops->failure = null;
    expect((new InsertionEstimator())->source($order, $manifest))->toBeNull()
        ->and($stops->asked)->toBe([['manifest_one', 'o'], ['manifest_one', 'o']]);

    // Priced: what it saves, in minutes and kilometres too.
    $stops->answer = ['saved_duration_s' => 540, 'saved_distance_m' => 4250, 'saved_late_s' => 0, 'measured' => 'road'];
    expect((new InsertionEstimator())->source($order, $manifest))->toBe([
        'manifest_id'      => 'manifest_one',
        'driver_id'        => 'driver_one',
        'minutes_saved'    => 9.0,
        'km_saved'         => 4.25,
        'saved_duration_s' => 540,
        'saved_distance_m' => 4250,
        'saved_late_s'     => 0,
        'measured'         => 'road',
    ]);
});
