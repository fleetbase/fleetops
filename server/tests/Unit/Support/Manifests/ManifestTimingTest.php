<?php

use Carbon\Carbon;
use Fleetbase\FleetOps\Support\Manifests\ManifestTiming;

function timingStop(string $status, ?string $planned = null, ?string $actual = null): array
{
    return ['status' => $status, 'estimated_arrival' => $planned, 'actual_arrival' => $actual];
}

beforeEach(function () {
    $this->now = Carbon::parse('2026-12-08 12:00:00');
});

test('a completed stop is on time within the grace and delayed past it', function () {
    expect(ManifestTiming::stop(timingStop('completed', '2026-12-08 10:00', '2026-12-08 10:04'), false, $this->now))->toBe(['timing' => 'on_time', 'late_s' => 240]);
    expect(ManifestTiming::stop(timingStop('completed', '2026-12-08 10:00', '2026-12-08 10:20'), false, $this->now))->toBe(['timing' => 'delayed', 'late_s' => 1200]);
    expect(ManifestTiming::stop(timingStop('completed'), false, $this->now)['timing'])->toBe('on_time');
});

test('a skipped stop was not visited', function () {
    expect(ManifestTiming::stop(timingStop('skipped', '2026-12-08 09:00'), false, $this->now)['timing'])->toBe('not_visited');
});

test('an open stop is current or upcoming until its plan has passed', function () {
    expect(ManifestTiming::stop(timingStop('pending', '2026-12-08 12:30'), true, $this->now)['timing'])->toBe('current');
    expect(ManifestTiming::stop(timingStop('pending', '2026-12-08 13:00'), false, $this->now)['timing'])->toBe('upcoming');
    expect(ManifestTiming::stop(timingStop('pending', '2026-12-08 11:30'), true, $this->now))->toBe(['timing' => 'delayed', 'late_s' => 1800]);
    expect(ManifestTiming::stop(timingStop('pending'), false, $this->now)['timing'])->toBe('upcoming');
});

test('a stop arrived at is judged on when it arrived', function () {
    expect(ManifestTiming::stop(timingStop('arrived', '2026-12-08 11:00', '2026-12-08 11:02'), true, $this->now)['timing'])->toBe('current');
    expect(ManifestTiming::stop(timingStop('arrived', '2026-12-08 11:00', '2026-12-08 11:30'), true, $this->now)['timing'])->toBe('delayed');
});

test('the first open stop is the current one, and the route state follows its open stops', function () {
    $stops = [
        timingStop('completed', '2026-12-08 10:00', '2026-12-08 10:30'),
        timingStop('pending', '2026-12-08 12:20'),
        timingStop('pending', '2026-12-08 13:00'),
    ];
    $timing = ManifestTiming::of($stops, 'in_progress', $this->now);

    expect(array_column($timing['stops'], 'timing'))->toBe(['delayed', 'current', 'upcoming']);
    expect($timing['state'])->toBe('in_progress');
    expect($timing['late_s'])->toBe(0);
});

test('a route runs delayed while an open stop is past its plan', function () {
    $timing = ManifestTiming::of([timingStop('completed'), timingStop('pending', '2026-12-08 11:00')], 'in_progress', $this->now);

    expect($timing['state'])->toBe('delayed');
    expect($timing['late_s'])->toBe(3600);
});

test('a route is scheduled before its first stop and completed after its last', function () {
    expect(ManifestTiming::of([timingStop('pending', '2026-12-08 14:00')], 'published', $this->now)['state'])->toBe('scheduled');
    expect(ManifestTiming::of([timingStop('completed'), timingStop('skipped')], 'in_progress', $this->now)['state'])->toBe('completed');
    expect(ManifestTiming::of([], 'completed', $this->now)['state'])->toBe('completed');
    expect(ManifestTiming::of([], 'draft', $this->now)['state'])->toBe('scheduled');
});
