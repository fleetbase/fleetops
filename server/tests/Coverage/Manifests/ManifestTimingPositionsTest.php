<?php

use Fleetbase\FleetOps\Http\Controllers\Internal\v1\ManifestDispatchController;
use Fleetbase\FleetOps\Support\Manifests\ManifestTiming;
use Fleetbase\LaravelMysqlSpatial\Types\Point;
use Illuminate\Support\Carbon;

test('the stop the driver is at is the current one, ahead of an open stop before it; a time that is none is no plan', function () {
    $now    = Carbon::parse('2026-08-05 09:30:00');
    $timing = ManifestTiming::of([
        // Skipped past, with a plan nobody can read.
        ['status' => 'pending', 'estimated_arrival' => 'half past never'],
        (object) ['status' => 'arrived', 'estimated_arrival' => '2026-08-05 09:00:00', 'actual_arrival' => '2026-08-05 09:02:00'],
        ['status' => 'pending', 'estimated_arrival' => '2026-08-05 10:00:00'],
    ], 'active', $now);

    expect($timing['stops'])->toBe([
        ['timing' => ManifestTiming::UPCOMING, 'late_s' => 0],
        // Judged on when it arrived: two minutes late is on time.
        ['timing' => ManifestTiming::CURRENT, 'late_s' => 0],
        ['timing' => ManifestTiming::UPCOMING, 'late_s' => 0],
    ])
        ->and($timing['state'])->toBe(ManifestTiming::STATE_IN_PROGRESS)
        ->and($timing['late_s'])->toBe(0);

    // Arrived ten minutes after its plan: the route runs late.
    $late = ManifestTiming::of([
        ['status' => 'completed', 'estimated_arrival' => '2026-08-05 08:00:00', 'actual_arrival' => '2026-08-05 08:01:00'],
        ['status' => 'arrived', 'estimated_arrival' => '2026-08-05 09:00:00', 'actual_arrival' => '2026-08-05 09:10:00'],
    ], null, $now);
    expect($late['stops'][1])->toBe(['timing' => ManifestTiming::DELAYED, 'late_s' => 600])
        ->and($late['state'])->toBe(ManifestTiming::STATE_DELAYED);
});

test('a position is where a model is on the map, and none when it has no point or sits at 0,0', function () {
    $position = fn ($model) => (new ReflectionMethod(ManifestDispatchController::class, 'positionOf'))->invoke(null, $model);

    expect($position(null))->toBeNull()
        ->and($position((object) ['location' => null]))->toBeNull()
        ->and($position((object) ['location' => 'POINT(103.8 1.3)']))->toBeNull()
        ->and($position((object) ['location' => new Point(0, 0)]))->toBeNull()
        ->and($position((object) ['location' => new Point(1.3, 103.8)]))->toBe(['latitude' => 1.3, 'longitude' => 103.8]);
});
