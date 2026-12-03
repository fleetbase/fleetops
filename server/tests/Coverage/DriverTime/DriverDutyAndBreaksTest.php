<?php

require_once __DIR__ . '/CovDriverTimeHarness.php';

use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\DriverBreak;
use Fleetbase\FleetOps\Models\DriverDutyPeriod;
use Fleetbase\FleetOps\Support\DriverBreaks;
use Fleetbase\FleetOps\Support\DriverDuty;
use Fleetbase\FleetOps\Support\Manifests\ManifestBuilder;
use Illuminate\Support\Carbon;

afterEach(function () {
    app()->forgetInstance(ManifestBuilder::class);
    covDriverTime_Db::reset();
});

if (!class_exists('covDriverTime_ManifestBuilder')) {
    /** Records the drivers whose day was made ready, instead of building their route. */
    class covDriverTime_ManifestBuilder extends ManifestBuilder
    {
        public static array $activated = [];

        public function activateToday(Driver $driver, string $source = 'driver'): ?Fleetbase\FleetOps\Models\Manifest
        {
            static::$activated[] = $driver->uuid;

            return null;
        }
    }
}

if (!function_exists('covDriverTime_dutyWorld')) {
    function covDriverTime_dutyWorld(array $driver = []): Driver
    {
        covDriverTime_Db::boot();
        Carbon::setTestNow(Carbon::parse('2026-06-03 10:00:00'));
        covDriverTime_ManifestBuilder::$activated = [];
        app()->instance(ManifestBuilder::class, new covDriverTime_ManifestBuilder());

        return covDriverTime_Db::seedDriver($driver);
    }
}

test('going on duty stamps the time once, and going off clears it', function () {
    covDriverTime_Db::boot();
    $driver = new Driver();

    $driver->online = true;
    DriverDuty::stamp($driver, Carbon::parse('2026-06-03 08:00:00'));
    expect($driver->online_since->toDateTimeString())->toBe('2026-06-03 08:00:00');

    DriverDuty::stamp($driver, Carbon::parse('2026-06-03 09:00:00'));
    expect($driver->online_since->toDateTimeString())->toBe('2026-06-03 08:00:00');

    $driver->online = false;
    DriverDuty::stamp($driver);
    expect($driver->online_since)->toBeNull();
});

test('syncing opens one duty period while on duty, makes the day ready, and closes it and any break when off', function () {
    $driver = covDriverTime_dutyWorld(['online' => 1, 'online_since' => '2026-06-03 07:30:00']);

    DriverDuty::sync($driver);
    DriverDuty::sync($driver);

    $periods = DriverDutyPeriod::query()->where('driver_uuid', 'driver-1')->get();
    expect($periods)->toHaveCount(1)
        ->and($periods[0]->started_at->toDateTimeString())->toBe('2026-06-03 07:30:00')
        ->and($periods[0]->company_uuid)->toBe('company-1')
        ->and($periods[0]->driver()->first()->uuid)->toBe('driver-1')
        ->and(covDriverTime_ManifestBuilder::$activated)->toBe(['driver-1']);

    covDriverTime_Db::insert('driver_breaks', ['uuid' => 'break-1', 'driver_uuid' => 'driver-1', 'started_at' => '2026-06-03 09:30:00']);
    covDriverTime_Db::$connection->table('drivers')->update(['online' => 0, 'break_started_at' => '2026-06-03 09:30:00']);
    $offline = covDriverTime_Db::driver('driver-1');

    DriverDuty::sync($offline, Carbon::parse('2026-06-03 09:45:00'));

    expect(covDriverTime_Db::$connection->table('driver_duty_periods')->where('driver_uuid', 'driver-1')->value('ended_at'))->toBe('2026-06-03 09:45:00')
        ->and(covDriverTime_Db::$connection->table('driver_breaks')->where('uuid', 'break-1')->value('ended_at'))->toBe('2026-06-03 09:45:00')
        ->and(covDriverTime_Db::$connection->table('drivers')->value('break_started_at'))->toBeNull();

    // A driver not yet saved has no record to keep.
    DriverDuty::sync(new Driver());
    DriverDuty::close(new Driver());
    DriverDuty::reconcile(new Driver());
    expect(DriverDutyPeriod::query()->count())->toBe(1);
});

test('a driver found online with no record gets one from now, and a record that cannot be written is reported', function () {
    $driver = covDriverTime_dutyWorld(['online' => 1]);

    DriverDuty::reconcile($driver);

    expect(covDriverTime_Db::$connection->table('drivers')->value('online_since'))->toBe('2026-06-03 10:00:00')
        ->and(covDriverTime_Db::$connection->table('driver_duty_periods')->where('driver_uuid', 'driver-1')->whereNull('ended_at')->value('started_at'))->toBe('2026-06-03 10:00:00');

    // Already stamped: only the period is checked.
    DriverDuty::reconcile(covDriverTime_Db::driver('driver-1'));
    expect(DriverDutyPeriod::query()->count())->toBe(1);

    // Off duty: nothing to reconcile.
    $offline         = covDriverTime_Db::driver('driver-1');
    $offline->online = false;
    DriverDuty::reconcile($offline);

    covDriverTime_Db::$connection->getSchemaBuilder()->drop('driver_duty_periods');
    DriverDuty::reconcile(covDriverTime_Db::driver('driver-1'));
    expect(covDriverTime_Db::$reported)->toHaveCount(1);
});

test('closing ends whatever is open, and time on duty in a window is clipped to it', function () {
    $driver = covDriverTime_dutyWorld();

    expect(DriverDuty::within($driver, Carbon::parse('2026-06-03 00:00:00'), Carbon::parse('2026-06-04 00:00:00')))->toBe(['seconds' => null, 'first_at' => null, 'last_at' => null]);

    covDriverTime_Db::insert('driver_duty_periods', ['uuid' => 'p-1', 'driver_uuid' => 'driver-1', 'started_at' => '2026-06-02 22:00:00', 'ended_at' => '2026-06-03 01:00:00']);
    covDriverTime_Db::insert('driver_duty_periods', ['uuid' => 'p-2', 'driver_uuid' => 'driver-1', 'started_at' => '2026-06-03 05:00:00', 'ended_at' => '2026-06-03 05:00:00']);
    covDriverTime_Db::insert('driver_duty_periods', ['uuid' => 'p-3', 'driver_uuid' => 'driver-1', 'started_at' => '2026-06-03 08:00:00', 'ended_at' => null]);

    $within = DriverDuty::within($driver, Carbon::parse('2026-06-03 00:00:00'), Carbon::parse('2026-06-04 00:00:00'));
    // One hour after midnight, and two up to now; the empty period adds nothing.
    expect($within['seconds'])->toBe(10800)
        ->and($within['first_at']->toDateTimeString())->toBe('2026-06-03 00:00:00')
        ->and($within['last_at']->toDateTimeString())->toBe('2026-06-03 10:00:00');

    DriverDuty::close($driver, Carbon::parse('2026-06-03 09:00:00'));
    expect(covDriverTime_Db::$connection->table('driver_duty_periods')->where('uuid', 'p-3')->value('ended_at'))->toBe('2026-06-03 09:00:00');

    // Clipped at the window's end, and the earliest start kept when the latest period is first.
    $evening = DriverDuty::within($driver, Carbon::parse('2026-06-02 23:00:00'), Carbon::parse('2026-06-03 08:30:00'));
    expect($evening['seconds'])->toBe(9000)
        ->and($evening['first_at']->toDateTimeString())->toBe('2026-06-02 23:00:00')
        ->and($evening['last_at']->toDateTimeString())->toBe('2026-06-03 08:30:00');
});

test('a break starts once, takes the planned length the first time it is given, and shows the driver on a break', function () {
    $driver = covDriverTime_dutyWorld(['online' => 1]);

    expect(DriverBreaks::current(new Driver()))->toBeNull()
        ->and(DriverBreaks::current($driver))->toBeNull();

    $break = DriverBreaks::start($driver, '2026-06-03T09:50:00Z');
    expect($break->started_at->toDateTimeString())->toBe('2026-06-03 09:50:00')
        ->and($break->planned_minutes)->toBeNull()
        ->and($break->driver()->first()->uuid)->toBe('driver-1')
        ->and(covDriverTime_Db::$connection->table('drivers')->value('break_started_at'))->toBe('2026-06-03 09:50:00');

    // Sent again after no answer: the same break, now with its planned length.
    $again = DriverBreaks::start(covDriverTime_Db::driver('driver-1'), null, 45);
    expect($again->uuid)->toBe($break->uuid)
        ->and($again->planned_minutes)->toBe(45)
        ->and(DriverBreak::query()->count())->toBe(1);

    // A planned length already set stays.
    DriverBreaks::start(covDriverTime_Db::driver('driver-1'), null, 60);
    expect(covDriverTime_Db::$connection->table('driver_breaks')->where('uuid', $break->uuid)->value('planned_minutes'))->toBe('45');
});

test('a break taken off duty is kept for the hours but does not show, and a planned length is held between 1 and 600', function () {
    $driver = covDriverTime_dutyWorld(['online' => 0]);

    $break = DriverBreaks::start($driver, null, 2000);

    expect($break->planned_minutes)->toBe(600)
        ->and($break->started_at->toDateTimeString())->toBe('2026-06-03 10:00:00')
        ->and(covDriverTime_Db::$connection->table('drivers')->value('break_started_at'))->toBeNull();
});

test('ending a break closes it no earlier than it began, and ending twice is not an error', function () {
    $driver = covDriverTime_dutyWorld(['online' => 1, 'break_started_at' => '2026-06-03 09:40:00']);
    covDriverTime_Db::insert('driver_breaks', ['uuid' => 'break-1', 'driver_uuid' => 'driver-1', 'started_at' => '2026-06-03 09:40:00']);

    // The phone says it ended before it began.
    $ended = DriverBreaks::end($driver, '2026-06-03T09:30:00Z');
    expect($ended->ended_at->toDateTimeString())->toBe('2026-06-03 09:40:00')
        ->and(covDriverTime_Db::$connection->table('drivers')->value('break_started_at'))->toBeNull();

    $again = DriverBreaks::end(covDriverTime_Db::driver('driver-1'));
    expect($again->uuid)->toBe('break-1');

    // Nothing ever taken.
    covDriverTime_Db::$connection->table('driver_breaks')->delete();
    expect(DriverBreaks::end(covDriverTime_Db::driver('driver-1')))->toBeNull();
});

test('closing a break left running clears the driver\'s break, and a failure is reported', function () {
    $driver = covDriverTime_dutyWorld(['online' => 0]);
    covDriverTime_Db::insert('driver_breaks', ['uuid' => 'break-1', 'driver_uuid' => 'driver-1', 'started_at' => '2026-06-03 09:40:00']);

    DriverBreaks::closeOpen(new Driver());
    DriverBreaks::closeOpen($driver);
    expect(covDriverTime_Db::$connection->table('driver_breaks')->where('uuid', 'break-1')->value('ended_at'))->toBe('2026-06-03 10:00:00');

    covDriverTime_Db::$connection->getSchemaBuilder()->drop('driver_breaks');
    DriverBreaks::closeOpen($driver);
    expect(covDriverTime_Db::$reported)->toHaveCount(1);
});

test('breaks in a window are clipped to it, a running one up to the window\'s end', function () {
    $driver = covDriverTime_dutyWorld();
    covDriverTime_Db::insert('driver_breaks', ['uuid' => 'b-1', 'driver_uuid' => 'driver-1', 'started_at' => '2026-06-03 06:50:00', 'ended_at' => '2026-06-03 07:10:00']);
    covDriverTime_Db::insert('driver_breaks', ['uuid' => 'b-2', 'driver_uuid' => 'driver-1', 'started_at' => '2026-06-03 08:00:00', 'ended_at' => '2026-06-03 08:00:00']);
    covDriverTime_Db::insert('driver_breaks', ['uuid' => 'b-3', 'driver_uuid' => 'driver-1', 'started_at' => '2026-06-03 09:00:00']);

    $from = Carbon::parse('2026-06-03 07:00:00');
    $to   = Carbon::parse('2026-06-03 09:30:00');

    expect(DriverBreaks::within($driver, $from, $to))->toBe([
        [$from->getTimestamp(), Carbon::parse('2026-06-03 07:10:00')->getTimestamp()],
        [Carbon::parse('2026-06-03 09:00:00')->getTimestamp(), $to->getTimestamp()],
    ]);
});

test('the phone\'s time for a break is believed only when it is recent and not ahead', function () {
    Carbon::setTestNow(Carbon::parse('2026-06-03 10:00:00'));

    expect(DriverBreaks::believable(null)->toDateTimeString())->toBe('2026-06-03 10:00:00')
        ->and(DriverBreaks::believable('not a time at all')->toDateTimeString())->toBe('2026-06-03 10:00:00')
        ->and(DriverBreaks::believable('2026-06-03T10:10:00Z')->toDateTimeString())->toBe('2026-06-03 10:00:00')
        ->and(DriverBreaks::believable('2026-06-02T10:00:00Z')->toDateTimeString())->toBe('2026-06-03 10:00:00')
        ->and(DriverBreaks::believable('2026-06-03T10:01:00Z')->toDateTimeString())->toBe('2026-06-03 10:00:00')
        ->and(DriverBreaks::believable('2026-06-03T11:30:00+02:00')->toDateTimeString())->toBe('2026-06-03 09:30:00');
});
