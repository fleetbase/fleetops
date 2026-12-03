<?php

require_once __DIR__ . '/CovDriverTimeHarness.php';

use Fleetbase\FleetOps\Support\DriverHours;
use Fleetbase\FleetOps\Support\Manifests\ManifestBuilder;
use Illuminate\Support\Carbon;

afterEach(function () {
    app()->forgetInstance(ManifestBuilder::class);
    covDriverTime_Db::reset();
});

if (!function_exists('covDriverTime_drive')) {
    /** Positions a minute apart, moving about 220 m each minute, from one time to another. */
    function covDriverTime_drive(string $from, string $to, float $lat = 51.0): void
    {
        $at   = Carbon::parse($from);
        $end  = Carbon::parse($to);
        $step = 0;
        while ($at->lessThanOrEqualTo($end)) {
            covDriverTime_Db::insert('positions', ['subject_uuid' => 'driver-1', 'coordinates' => covDriverTime_Db::point($lat + $step * 0.002, -0.1), 'speed' => null, 'created_at' => $at->toDateTimeString()]);
            $at->addMinute();
            $step++;
        }
    }

    /** Positions standing still, every few minutes, reporting no speed. */
    function covDriverTime_stand(array $times, float $lat = 52.0): void
    {
        foreach ($times as $time) {
            covDriverTime_Db::insert('positions', ['subject_uuid' => 'driver-1', 'coordinates' => covDriverTime_Db::point($lat, -0.1), 'speed' => 0, 'created_at' => $time]);
        }
    }

    function covDriverTime_hoursWorld(string $rules, array $driver = []): Fleetbase\FleetOps\Models\Driver
    {
        covDriverTime_Db::boot();
        app()->instance(ManifestBuilder::class, new class extends ManifestBuilder {
            public function activateToday(Fleetbase\FleetOps\Models\Driver $driver, string $source = 'driver'): ?Fleetbase\FleetOps\Models\Manifest
            {
                return null;
            }
        });
        $model = covDriverTime_Db::seedDriver($driver, [], ['timezone' => 'UTC']);
        covDriverTime_Db::navigatorSettings('company-1', ['hoursOfServiceRules' => $rules]);

        return $model;
    }
}

test('an organization with no rules, or no organization, has no clocks', function () {
    $driver = covDriverTime_hoursWorld('off');

    expect(DriverHours::rulesFor(null))->toBeNull()
        ->and(DriverHours::rulesFor('company-1'))->toBeNull()
        ->and(DriverHours::clocks($driver))->toBeNull();
});

test('EU clocks: driving since a split break, today, the duty window, the week and fortnight, the last rest', function () {
    $driver = covDriverTime_hoursWorld('eu', ['online' => 1, 'online_since' => '2026-06-03 06:00:00']);
    Carbon::setTestNow(Carbon::parse('2026-06-03 12:00:00'));

    // Yesterday's day of duty, then a sixteen hour rest.
    covDriverTime_Db::insert('driver_duty_periods', ['uuid' => 'p-0', 'driver_uuid' => 'driver-1', 'started_at' => '2026-06-02 06:00:00', 'ended_at' => '2026-06-02 14:00:00']);
    // Today: on duty from 06:00, ten minutes off at 08:00.
    covDriverTime_Db::insert('driver_duty_periods', ['uuid' => 'p-1', 'driver_uuid' => 'driver-1', 'started_at' => '2026-06-03 06:00:00', 'ended_at' => '2026-06-03 08:00:00']);
    covDriverTime_Db::insert('driver_duty_periods', ['uuid' => 'p-2', 'driver_uuid' => 'driver-1', 'started_at' => '2026-06-03 08:10:00', 'ended_at' => null]);

    covDriverTime_drive('2026-06-03 06:00:00', '2026-06-03 07:00:00');
    // The same moment reported twice is not a speed.
    covDriverTime_stand(['2026-06-03 07:00:00'], 51.12);
    covDriverTime_stand(['2026-06-03 07:05:00', '2026-06-03 07:10:00', '2026-06-03 07:15:00', '2026-06-03 07:20:00'], 51.12);
    covDriverTime_drive('2026-06-03 08:20:00', '2026-06-03 10:00:00', 51.3);
    covDriverTime_drive('2026-06-03 10:30:00', '2026-06-03 11:30:00', 51.6);
    // A phone with no fix yet reports 0,0.
    covDriverTime_Db::insert('positions', ['subject_uuid' => 'driver-1', 'coordinates' => covDriverTime_Db::point(0, 0), 'created_at' => '2026-06-03 11:45:00']);

    // A first part of 20 minutes, then the second part of 30.
    covDriverTime_Db::insert('driver_breaks', ['uuid' => 'b-1', 'driver_uuid' => 'driver-1', 'started_at' => '2026-06-03 08:00:00', 'ended_at' => '2026-06-03 08:20:00']);
    covDriverTime_Db::insert('driver_breaks', ['uuid' => 'b-2', 'driver_uuid' => 'driver-1', 'started_at' => '2026-06-03 10:00:00', 'ended_at' => '2026-06-03 10:30:00']);

    // Monday: ten hours at the wheel (a long day). Last Thursday: two hours.
    covDriverTime_drive('2026-06-01 08:00:00', '2026-06-01 18:00:00', 50.0);
    covDriverTime_drive('2026-05-28 08:00:00', '2026-05-28 10:00:00', 49.0);

    covDriverTime_Db::insert('schedule_items', ['uuid' => 'shift-1', 'public_id' => 'shift_one', 'assignee_uuid' => 'driver-1', 'start_at' => '2026-06-03 08:00:00', 'end_at' => '2026-06-03 16:00:00', 'status' => 'scheduled']);

    $clocks = DriverHours::clocks($driver, 'UTC');

    expect($clocks['rules']['key'])->toBe('eu')
        ->and($clocks['as_of'])->toBe('2026-06-03T12:00:00+00:00')
        ->and($clocks['timezone'])->toBe('UTC')
        ->and($clocks['online'])->toBeTrue()
        ->and($clocks['on_duty'])->toBeTrue()
        ->and($clocks['duty_started_at'])->toBe('2026-06-03T06:00:00+00:00')
        ->and($clocks['on_break'])->toBeNull()
        ->and($clocks['break'])->toBe([
            'driven_s'         => 3600,
            'limit_s'          => 16200,
            'left_s'           => 12600,
            'due_at'           => '2026-06-03T15:30:00+00:00',
            'needed_s'         => 2700,
            'split_available'  => true,
            'first_part_taken' => false,
            'last'             => ['started_at' => '2026-06-03T10:00:00+00:00', 'ended_at' => '2026-06-03T10:30:00+00:00', 'seconds' => 1800, 'counts' => 'second_part'],
        ])
        ->and($clocks['day'])->toBe(['driven_s' => 13200, 'limit_s' => 32400, 'left_s' => 19200, 'extended' => ['limit_s' => 36000, 'per_week' => 2, 'used' => 1]])
        ->and($clocks['duty'])->toBe(['elapsed_s' => 21600, 'limit_s' => 46800, 'left_s' => 25200, 'ends_at' => '2026-06-03T19:00:00+00:00', 'rest_until' => '2026-06-04T03:00:00+00:00'])
        ->and($clocks['week'])->toBe([
            'kind'      => 'driving_week',
            'used_s'    => 49200,
            'limit_s'   => 201600,
            'left_s'    => 152400,
            'fortnight' => ['used_s' => 56400, 'limit_s' => 324000, 'left_s' => 267600],
        ])
        ->and($clocks['last_rest'])->toBe(['seconds' => 57600, 'required_s' => 39600, 'reduced_s' => 32400, 'enough' => true])
        ->and(array_column($clocks['timeline']['segments'], 'kind'))->toBe(['driving', 'work', 'break', 'driving', 'break', 'driving', 'work'])
        ->and($clocks['timeline']['from'])->toBe('2026-06-03T06:00:00+00:00')
        ->and($clocks['shift'])->toBe(['id' => 'shift_one', 'start_at' => '2026-06-03T08:00:00+00:00', 'end_at' => '2026-06-03T16:00:00+00:00']);

    // A day that is over is kept: the figure does not change once read.
    covDriverTime_Db::$connection->table('positions')->where('created_at', '<', '2026-06-02 00:00:00')->delete();
    expect(DriverHours::drivingByDay($driver, 'UTC', Carbon::parse('2026-06-01'), Carbon::parse('2026-06-02'))['2026-06-01'])->toBe(36000)
        ->and(DriverHours::drivingSeconds($driver, Carbon::parse('2026-06-01'), Carbon::parse('2026-06-02')))->toBe(0)
        ->and(DriverHours::drivingIntervals(new Fleetbase\FleetOps\Models\Driver(), Carbon::parse('2026-06-01'), Carbon::parse('2026-06-02')))->toBe([])
        ->and(DriverHours::drivingIntervals($driver, Carbon::parse('2026-06-02'), Carbon::parse('2026-06-01')))->toBe([]);
});

test('US clocks: any half hour not driving is the break, the week is time on duty over eight days', function () {
    $driver = covDriverTime_hoursWorld('us_fmcsa', ['online' => 1, 'online_since' => '2026-06-03 06:00:00']);
    Carbon::setTestNow(Carbon::parse('2026-06-03 08:30:00'));
    covDriverTime_Db::insert('driver_duty_periods', ['uuid' => 'p-1', 'driver_uuid' => 'driver-1', 'started_at' => '2026-06-03 06:00:00', 'ended_at' => null]);

    covDriverTime_drive('2026-06-03 06:00:00', '2026-06-03 07:00:00');
    // Twelve minutes at a door: noted, but not a break.
    covDriverTime_stand(['2026-06-03 07:04:00', '2026-06-03 07:08:00', '2026-06-03 07:12:00'], 51.12);
    covDriverTime_drive('2026-06-03 07:13:00', '2026-06-03 07:30:00', 51.2);
    // Thirty-six minutes loading (the drive ends at the first fix there): a full break under these rules.
    $loading = [];
    for ($minute = 34; $minute <= 70; $minute += 4) {
        $loading[] = Carbon::parse('2026-06-03 07:00:00')->addMinutes($minute)->toDateTimeString();
    }
    covDriverTime_stand($loading, 51.3);
    covDriverTime_drive('2026-06-03 08:11:00', '2026-06-03 08:30:00', 51.4);

    $clocks = DriverHours::clocks($driver, 'UTC');

    expect($clocks['rules']['key'])->toBe('us_fmcsa')
        ->and($clocks['break']['driven_s'])->toBe(1200)
        ->and($clocks['break']['left_s'])->toBe(27600)
        ->and($clocks['break']['needed_s'])->toBe(1800)
        ->and($clocks['break']['split_available'])->toBeFalse()
        ->and($clocks['break']['last']['counts'])->toBe('full')
        ->and($clocks['break']['last']['seconds'])->toBe(2160)
        ->and($clocks['day'])->toBe(['driven_s' => 6120, 'limit_s' => 39600, 'left_s' => 33480, 'extended' => null])
        ->and($clocks['week'])->toBe(['kind' => 'duty_8_days', 'used_s' => 9000, 'limit_s' => 252000, 'left_s' => 243000, 'fortnight' => null])
        ->and($clocks['duty']['ends_at'])->toBe('2026-06-03T20:00:00+00:00')
        ->and($clocks['duty']['rest_until'])->toBe('2026-06-04T06:00:00+00:00')
        ->and($clocks['last_rest'])->toBeNull()
        ->and($clocks['shift'])->toBeNull();

    // Sent mid-stretch, a short pause first reads "none".
    $segments = array_map(fn ($segment) => [$segment['kind'], $segment['from'], $segment['to']], $clocks['timeline']['segments']);
    expect($segments[1])->toBe(['work', '2026-06-03T07:00:00+00:00', '2026-06-03T07:12:00+00:00']);
});

test('off duty for a full rest: no day of duty has begun, and a break left running still shows', function () {
    $driver = covDriverTime_hoursWorld('eu', ['online' => 0]);
    Carbon::setTestNow(Carbon::parse('2026-06-03 12:00:00'));
    covDriverTime_Db::insert('driver_duty_periods', ['uuid' => 'p-0', 'driver_uuid' => 'driver-1', 'started_at' => '2026-06-02 06:00:00', 'ended_at' => '2026-06-02 14:00:00']);
    covDriverTime_Db::insert('driver_breaks', ['uuid' => 'b-1', 'driver_uuid' => 'driver-1', 'started_at' => '2026-06-02 13:00:00', 'planned_minutes' => 30]);

    $clocks = DriverHours::clocks($driver);

    expect($clocks['online'])->toBeFalse()
        ->and($clocks['timezone'])->toBe('UTC')
        ->and($clocks['on_duty'])->toBeFalse()
        ->and($clocks['duty_started_at'])->toBeNull()
        ->and($clocks['on_break'])->toBe(['started_at' => '2026-06-02T13:00:00+00:00', 'planned_minutes' => 30])
        ->and($clocks['break']['due_at'])->toBeNull()
        ->and($clocks['break']['last'])->toBeNull()
        ->and($clocks['duty'])->toBe(['elapsed_s' => 0, 'limit_s' => 46800, 'left_s' => 46800, 'ends_at' => null, 'rest_until' => null])
        ->and($clocks['last_rest'])->toBeNull()
        ->and($clocks['timeline'])->toBe(['from' => null, 'to' => '2026-06-03T12:00:00+00:00', 'segments' => []]);
});

test('a driver found online with no record of it gets one when the clocks are read', function () {
    $driver = covDriverTime_hoursWorld('eu', ['online' => 1]);
    Carbon::setTestNow(Carbon::parse('2026-06-03 12:00:00'));

    $clocks = DriverHours::clocks($driver, 'UTC');

    expect(covDriverTime_Db::$connection->table('driver_duty_periods')->where('driver_uuid', 'driver-1')->value('started_at'))->toBe('2026-06-03 12:00:00')
        ->and($clocks['online'])->toBeTrue();
});

test('a slot painter and run builder keep to the day\'s slots', function () {
    $paint = new ReflectionMethod(DriverHours::class, 'paint');
    $runs  = new ReflectionMethod(DriverHours::class, 'runs');

    $slots = array_fill(0, 3, 'break');
    $args  = [&$slots, 0, -60, 600, 'work'];
    $paint->invokeArgs(null, $args);

    expect($slots)->toBe(['work', 'work', 'work'])
        ->and($runs->invoke(null, [], 0))->toBe([]);
});
