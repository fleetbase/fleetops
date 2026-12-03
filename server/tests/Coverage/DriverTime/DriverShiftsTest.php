<?php

require_once __DIR__ . '/CovDriverTimeHarness.php';

use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Vehicle;
use Fleetbase\FleetOps\Support\DriverShifts;
use Fleetbase\Models\Schedule;
use Fleetbase\Models\ScheduleAvailability;
use Fleetbase\Models\ScheduleException;
use Fleetbase\Models\ScheduleItem;
use Illuminate\Support\Carbon;

afterEach(fn () => covDriverTime_Db::reset());

if (!function_exists('covDriverTime_shiftsWeek')) {
    /** A driver with a week of shifts around Wednesday 3 June 2026, 10:00 UTC. */
    function covDriverTime_shiftsWeek(): Driver
    {
        covDriverTime_Db::boot();
        Carbon::setTestNow(Carbon::parse('2026-06-03 10:00:00', 'UTC'));
        $driver = covDriverTime_Db::seedDriver(['vehicle_uuid' => 'vehicle-1']);

        covDriverTime_Db::insert('vehicles', ['uuid' => 'vehicle-1', 'public_id' => 'vehicle_one', 'company_uuid' => 'company-1', 'name' => 'Van 7', 'plate_number' => 'VN-7']);
        covDriverTime_Db::insert('vehicles', ['uuid' => 'vehicle-2', 'public_id' => 'vehicle_two', 'company_uuid' => 'company-1', 'name' => 'Truck 2', 'plate_number' => 'TR-2']);

        $shift = fn (array $row) => covDriverTime_Db::insert('schedule_items', array_merge(['company_uuid' => 'company-1', 'assignee_uuid' => 'driver-1', 'status' => 'scheduled'], $row));
        // Monday: worked, with a half hour break, at the north depot.
        $shift(['uuid' => 'shift-mon', 'public_id' => 'shift_mon', 'start_at' => '2026-06-01 08:00:00', 'end_at' => '2026-06-01 16:00:00', 'break_start_at' => '2026-06-01 12:00:00', 'break_end_at' => '2026-06-01 12:30:00', 'status' => 'completed', 'meta' => json_encode(['depot' => ['name' => 'North Depot'], 'title' => 'Early'])]);
        // Tuesday: over, though nobody marked it completed.
        $shift(['uuid' => 'shift-tue', 'public_id' => 'shift_tue', 'start_at' => '2026-06-02 08:00:00', 'end_at' => '2026-06-02 12:00:00']);
        // Wednesday: running now, moved by dispatch, in another vehicle.
        $shift(['uuid' => 'shift-wed', 'public_id' => 'shift_wed', 'start_at' => '2026-06-03 08:00:00', 'end_at' => '2026-06-03 16:00:00', 'resource_type' => Vehicle::class, 'resource_uuid' => 'vehicle-2', 'meta' => json_encode([
            'location'        => 'Yard 2',
            'notes'           => 'Bring the scanner',
            'break_minutes'   => 30,
            'dispatch_change' => ['at' => '2026-06-02T18:00:00+00:00', 'by' => 'Pat Dispatcher', 'from_start_at' => '2026-06-03T09:00:00+00:00', 'from_end_at' => '2026-06-03T17:00:00+00:00', 'from_status' => 'scheduled', 'seen_at' => null],
        ])]);
        // Thursday: cancelled, so left out.
        $shift(['uuid' => 'shift-thu', 'public_id' => 'shift_thu', 'start_at' => '2026-06-04 08:00:00', 'end_at' => '2026-06-04 16:00:00', 'status' => 'cancelled']);
        // Friday: to come, a short one.
        $shift(['uuid' => 'shift-fri', 'public_id' => 'shift_fri', 'start_at' => '2026-06-05 08:00:00', 'end_at' => '2026-06-05 12:00:00']);
        // Another driver's shift is never theirs.
        $shift(['uuid' => 'shift-other', 'public_id' => 'shift_other', 'assignee_uuid' => 'driver-2', 'start_at' => '2026-06-03 08:00:00', 'end_at' => '2026-06-03 16:00:00']);

        // On duty from 07:55 to 09:00, then again from 09:30.
        covDriverTime_Db::insert('driver_duty_periods', ['uuid' => 'duty-1', 'driver_uuid' => 'driver-1', 'started_at' => '2026-06-03 07:55:00', 'ended_at' => '2026-06-03 09:00:00']);
        covDriverTime_Db::insert('driver_duty_periods', ['uuid' => 'duty-2', 'driver_uuid' => 'driver-1', 'started_at' => '2026-06-03 09:30:00', 'ended_at' => null]);

        // Today's work: one scheduled order with three waypoints, one started with no time.
        covDriverTime_Db::insert('payloads', ['uuid' => 'payload-1', 'company_uuid' => 'company-1']);
        covDriverTime_Db::insert('payloads', ['uuid' => 'payload-2', 'company_uuid' => 'company-1', 'pickup_uuid' => 'place-a', 'dropoff_uuid' => 'place-b']);
        foreach (['wp-1', 'wp-2', 'wp-3'] as $waypoint) {
            covDriverTime_Db::insert('waypoints', ['uuid' => $waypoint, 'payload_uuid' => 'payload-1']);
        }
        covDriverTime_Db::insert('orders', ['uuid' => 'order-1', 'public_id' => 'order_one', 'company_uuid' => 'company-1', 'driver_assigned_uuid' => 'driver-1', 'payload_uuid' => 'payload-1', 'status' => 'dispatched', 'scheduled_at' => '2026-06-03 09:00:00']);
        covDriverTime_Db::insert('orders', ['uuid' => 'order-2', 'public_id' => 'order_two', 'company_uuid' => 'company-1', 'driver_assigned_uuid' => 'driver-1', 'payload_uuid' => 'payload-2', 'status' => 'started', 'started' => 1]);
        covDriverTime_Db::insert('orders', ['uuid' => 'order-3', 'public_id' => 'order_three', 'company_uuid' => 'company-1', 'driver_assigned_uuid' => 'driver-1', 'payload_uuid' => 'payload-2', 'status' => 'completed', 'scheduled_at' => '2026-06-03 09:00:00']);

        return $driver;
    }
}

test('the timezone is the one asked in, else the driver\'s, the organization\'s, the server\'s, else UTC', function () {
    covDriverTime_Db::boot();
    $driver = covDriverTime_Db::seedDriver([], ['timezone' => 'Asia/Tokyo']);

    expect(DriverShifts::timezone($driver, 'America/New_York'))->toBe('America/New_York')
        ->and(DriverShifts::timezone($driver, 'Not/AZone'))->toBe('Asia/Tokyo');

    covDriverTime_Db::$connection->table('users')->update(['timezone' => null]);
    expect(DriverShifts::timezone(covDriverTime_Db::driver('driver-1')))->toBe('Europe/London');

    covDriverTime_Db::$connection->table('companies')->update(['timezone' => null]);
    config()->set('app.timezone', 'Europe/Paris');
    expect(DriverShifts::timezone(covDriverTime_Db::driver('driver-1')))->toBe('Europe/Paris');

    config()->set('app.timezone', 'Mars/Olympus');
    expect(DriverShifts::timezone(covDriverTime_Db::driver('driver-1')))->toBe('UTC');
    config()->set('app.timezone', 'UTC');
});

test('a week of shifts reads each shift, the hours planned and worked, today and the next', function () {
    $driver = covDriverTime_shiftsWeek();

    $week = DriverShifts::forRange($driver, 'Europe/London', '2026-06-01', '2026-06-07');

    expect($week['timezone'])->toBe('Europe/London')
        ->and($week['from'])->toBe('2026-06-01')
        ->and($week['to'])->toBe('2026-06-07')
        ->and($week['as_of'])->toBe('2026-06-03T10:00:00+00:00')
        ->and(array_column($week['shifts'], 'id'))->toBe(['shift_mon', 'shift_tue', 'shift_wed', 'shift_fri'])
        // 7 h 30 + 4 h + 8 h + 4 h, Monday's break taken off.
        ->and($week['week'])->toBe(['shifts' => 4, 'planned_s' => 84600, 'worked_s' => 5700])
        ->and($week['today']['id'])->toBe('shift_wed')
        ->and($week['next']['id'])->toBe('shift_fri');

    [$monday, $tuesday, $wednesday, $friday] = $week['shifts'];

    expect($monday)->toMatchArray([
        'status'     => 'completed',
        'state'      => 'done',
        'title'      => 'Early',
        'depot'      => ['name' => 'North Depot'],
        'vehicle'    => null,
        'break'      => ['start_at' => '2026-06-01T12:00:00+00:00', 'end_at' => '2026-06-01T12:30:00+00:00', 'minutes' => 30],
        'worked_s'   => null,
        'started_at' => null,
        'work'       => null,
        'changed'    => null,
    ])->and($monday['date'])->toBe('2026-06-01');

    expect($tuesday['state'])->toBe('done')
        ->and($tuesday['depot'])->toBeNull()
        ->and($tuesday['break'])->toBeNull();

    expect($wednesday)->toMatchArray([
        'state'      => 'on_shift',
        'notes'      => 'Bring the scanner',
        'depot'      => ['name' => 'Yard 2'],
        'vehicle'    => ['id' => 'vehicle_two', 'name' => 'Truck 2', 'plate' => 'TR-2'],
        'break'      => ['start_at' => null, 'end_at' => null, 'minutes' => 30],
        'worked_s'   => 5700,
        'started_at' => '2026-06-03T07:55:00+00:00',
        'work'       => ['orders' => 2, 'waypoints' => 3],
        'changed'    => [
            'at'            => '2026-06-02T18:00:00+00:00',
            'by'            => 'Pat Dispatcher',
            'from_start_at' => '2026-06-03T09:00:00+00:00',
            'from_end_at'   => '2026-06-03T17:00:00+00:00',
            'from_status'   => 'scheduled',
        ],
    ]);

    // A shift to come is driven in the driver's own vehicle.
    expect($friday)->toMatchArray(['state' => 'upcoming', 'worked_s' => null, 'work' => null])
        ->and($friday['vehicle']['id'])->toBe('vehicle_one');
});

test('today is the shift running now, else the first not yet over, else the last; none on a free day', function () {
    covDriverTime_Db::boot();
    $driver = covDriverTime_Db::seedDriver();
    $shift  = fn (array $row) => covDriverTime_Db::insert('schedule_items', array_merge(['company_uuid' => 'company-1', 'assignee_uuid' => 'driver-1', 'status' => 'scheduled'], $row));
    $shift(['uuid' => 's-early', 'public_id' => 's_early', 'start_at' => '2026-06-03 06:00:00', 'end_at' => '2026-06-03 08:00:00']);
    $shift(['uuid' => 's-late', 'public_id' => 's_late', 'start_at' => '2026-06-03 14:00:00', 'end_at' => '2026-06-03 18:00:00']);

    expect(DriverShifts::todayFor($driver, 'UTC', Carbon::parse('2026-06-03 10:00:00'))->public_id)->toBe('s_late')
        ->and(DriverShifts::todayFor($driver, 'UTC', Carbon::parse('2026-06-03 15:00:00'))->public_id)->toBe('s_late')
        ->and(DriverShifts::todayFor($driver, 'UTC', Carbon::parse('2026-06-03 07:00:00'))->public_id)->toBe('s_early')
        ->and(DriverShifts::todayFor($driver, 'UTC', Carbon::parse('2026-06-03 20:00:00'))->public_id)->toBe('s_late')
        ->and(DriverShifts::todayFor($driver, 'UTC', Carbon::parse('2026-06-04 10:00:00')))->toBeNull()
        ->and(DriverShifts::nextFor($driver, Carbon::parse('2026-06-03 10:00:00'))->public_id)->toBe('s_late')
        ->and(DriverShifts::nextFor($driver, Carbon::parse('2026-06-03 19:00:00')))->toBeNull();
});

test('a shift reads cancelled, and today\'s work counts each order\'s two ends when it lists no waypoints', function () {
    $driver = covDriverTime_shiftsWeek();
    covDriverTime_Db::$connection->table('waypoints')->delete();

    $cancelled = ScheduleItem::where('uuid', 'shift-thu')->first();
    expect(DriverShifts::present($cancelled, $driver, 'UTC')['state'])->toBe('cancelled');

    $today = ScheduleItem::where('uuid', 'shift-wed')->first();
    // payload-1 has no ends; payload-2 has a pickup and a drop-off.
    expect(DriverShifts::present($today, $driver, 'UTC')['work'])->toBe(['orders' => 2, 'waypoints' => 2]);

    // With no orders today there is nothing to say.
    covDriverTime_Db::$connection->table('orders')->delete();
    expect(DriverShifts::present($today, $driver, 'UTC')['work'])->toBeNull();

    // Orders with no payload count no waypoints.
    covDriverTime_Db::insert('orders', ['uuid' => 'order-9', 'company_uuid' => 'company-1', 'driver_assigned_uuid' => 'driver-1', 'status' => 'started', 'started' => 1]);
    expect(DriverShifts::present($today, $driver, 'UTC')['work'])->toBe(['orders' => 1, 'waypoints' => 0]);
});

test('seeing a change takes the mark off once, and a driver finds only their own shifts', function () {
    $driver = covDriverTime_shiftsWeek();

    $wednesday = DriverShifts::ownShift($driver, 'shift_wed');
    DriverShifts::markSeen($wednesday);

    $stored = ScheduleItem::where('uuid', 'shift-wed')->first();
    expect(data_get($stored->meta, 'dispatch_change.seen_at'))->toBe('2026-06-03T10:00:00+00:00')
        ->and(DriverShifts::present($stored, $driver, 'UTC')['changed'])->toBeNull();

    // Already seen, or never changed: nothing is written.
    Carbon::setTestNow(Carbon::parse('2026-06-03 11:00:00'));
    DriverShifts::markSeen($stored);
    $friday = DriverShifts::ownShift($driver, 'shift-fri');
    DriverShifts::markSeen($friday);

    expect(data_get(ScheduleItem::where('uuid', 'shift-wed')->first()->meta, 'dispatch_change.seen_at'))->toBe('2026-06-03T10:00:00+00:00')
        ->and(ScheduleItem::where('uuid', 'shift-fri')->first()->meta)->toBeEmpty()
        ->and(DriverShifts::ownShift($driver, 'shift_other'))->toBeNull()
        ->and($friday->public_id)->toBe('shift_fri');
});

test('a depot named as a string is read, and a blank one is not', function () {
    $depotOf = new ReflectionMethod(DriverShifts::class, 'depotOf');

    expect($depotOf->invoke(null, ['depot' => 'South Yard']))->toBe(['name' => 'South Yard'])
        ->and($depotOf->invoke(null, ['depot' => '']))->toBeNull()
        ->and($depotOf->invoke(null, []))->toBeNull();
});

test('weekly hours: the driver asks, dispatch approves, a later request is declined with a reason', function () {
    covDriverTime_Db::boot();
    Carbon::setTestNow(Carbon::parse('2026-06-03 10:00:00'));
    $driver = covDriverTime_Db::seedDriver();
    covDriverTime_Db::insert('users', ['uuid' => 'user-dispatch', 'name' => 'Pat Dispatcher', 'company_uuid' => 'company-1']);

    // Nothing on record: seven days not said, no request, no time away.
    $empty = DriverShifts::availability($driver, 'UTC');
    expect($empty['weekly'])->toHaveCount(7)
        ->and($empty['weekly'][0])->toBe(['day' => 1, 'available' => null, 'from' => null, 'to' => null])
        ->and($empty['request'])->toBeNull()
        ->and($empty['time_away'])->toBe([]);

    expect(DriverShifts::reviewWeekly($driver, true))->toBeFalse();

    DriverShifts::requestWeekly($driver, [
        ['day' => 1, 'available' => true, 'from' => '08:00', 'to' => '16:00'],
        ['day' => 2, 'available' => 'false'],
        ['day' => 9, 'available' => true, 'from' => '08:00', 'to' => '16:00'],
    ], 'Europe/London');

    $rows = ScheduleAvailability::where('subject_uuid', 'driver-1')->orderBy('id')->get();
    expect($rows)->toHaveCount(2)
        ->and($rows[0]->rrule)->toBe('FREQ=WEEKLY;BYDAY=MO')
        ->and($rows[0]->start_at->toDateTimeString())->toBe('2001-01-01 08:00:00')
        ->and($rows[0]->end_at->toDateTimeString())->toBe('2001-01-01 16:00:00')
        ->and($rows[0]->is_available)->toBeTrue()
        ->and($rows[1]->rrule)->toBe('FREQ=WEEKLY;BYDAY=TU')
        ->and($rows[1]->start_at->toDateTimeString())->toBe('2001-01-02 00:00:00')
        ->and($rows[1]->end_at->toDateTimeString())->toBe('2001-01-02 23:59:00')
        ->and($rows[1]->is_available)->toBeFalse()
        ->and(data_get($rows[0]->meta, 'status'))->toBe('pending')
        ->and(data_get($rows[0]->meta, 'timezone'))->toBe('Europe/London')
        ->and(data_get($rows[0]->meta, 'company_uuid'))->toBe('company-1');

    $pending = DriverShifts::availability($driver, 'UTC');
    expect($pending['request']['status'])->toBe('pending')
        ->and($pending['request']['sent_at'])->toBe('2026-06-03T10:00:00+00:00')
        ->and($pending['request']['reviewed_by'])->toBeNull()
        ->and($pending['request']['days'][0])->toBe(['day' => 1, 'available' => true, 'from' => '08:00', 'to' => '16:00'])
        ->and($pending['request']['days'][1])->toBe(['day' => 2, 'available' => false, 'from' => null, 'to' => null])
        ->and($pending['weekly'][0]['available'])->toBeNull();

    // Dispatch approves: the hours become the driver's week.
    Carbon::setTestNow(Carbon::parse('2026-06-03 11:00:00'));
    expect(DriverShifts::reviewWeekly($driver, true, 'user-dispatch'))->toBeTrue();
    $approved = DriverShifts::availability($driver, 'UTC');
    expect($approved['request'])->toBeNull()
        ->and($approved['weekly'][0])->toBe(['day' => 1, 'available' => true, 'from' => '08:00', 'to' => '16:00']);

    // A new request replaces nothing approved until it is answered; declined, it says why.
    Carbon::setTestNow(Carbon::parse('2026-06-03 12:00:00'));
    DriverShifts::requestWeekly($driver, [['day' => 3, 'available' => true, 'from' => '09:00', 'to' => '17:00']], 'UTC');
    Carbon::setTestNow(Carbon::parse('2026-06-03 13:00:00'));
    expect(DriverShifts::reviewWeekly($driver, false, 'user-dispatch', 'We need you Mondays'))->toBeTrue();

    $declined = DriverShifts::availability($driver, 'UTC');
    expect($declined['request'])->toMatchArray([
        'status'         => 'rejected',
        'reviewed_at'    => '2026-06-03T13:00:00+00:00',
        'reviewed_by'    => 'Pat Dispatcher',
        'decline_reason' => 'We need you Mondays',
    ])->and($declined['request']['days'][2])->toBe(['day' => 3, 'available' => true, 'from' => '09:00', 'to' => '17:00'])
        ->and($declined['weekly'][0]['from'])->toBe('08:00');

    // Something approved after the decline hides it.
    Carbon::setTestNow(Carbon::parse('2026-06-03 14:00:00'));
    DriverShifts::requestWeekly($driver, [['day' => 4, 'available' => true, 'from' => '10:00', 'to' => '18:00']], 'UTC');
    expect(DriverShifts::withdrawWeekly($driver))->toBe(1);
    DriverShifts::requestWeekly($driver, [['day' => 4, 'available' => true, 'from' => '10:00', 'to' => '18:00']], 'UTC');
    DriverShifts::reviewWeekly($driver, true, 'user-dispatch');
    $later = DriverShifts::availability($driver, 'UTC');
    expect($later['request'])->toBeNull()
        ->and($later['weekly'][3])->toBe(['day' => 4, 'available' => true, 'from' => '10:00', 'to' => '18:00'])
        // Approving replaced the earlier week.
        ->and($later['weekly'][0]['available'])->toBeNull();
});

test('time away is asked for, listed with who answered it, and found only for its own driver', function () {
    covDriverTime_Db::boot();
    Carbon::setTestNow(Carbon::parse('2026-06-03 10:00:00'));
    $driver = covDriverTime_Db::seedDriver();
    covDriverTime_Db::insert('users', ['uuid' => 'user-dispatch', 'name' => 'Pat Dispatcher', 'company_uuid' => 'company-1']);

    $request = DriverShifts::requestTimeAway($driver, '2026-06-10', '2026-06-12', 'Europe/London', str_repeat('a', 300));

    expect($request->type)->toBe('time_off')
        ->and($request->status)->toBe('pending')
        ->and(strlen($request->reason))->toBe(250)
        ->and($request->start_at->toDateTimeString())->toBe('2026-06-09 23:00:00')
        ->and($request->end_at->toDateTimeString())->toBe('2026-06-12 22:59:59')
        // The driver had no schedule: a draft one is made, as the console does.
        ->and(Schedule::where('subject_uuid', 'driver-1')->first()->status)->toBe('draft')
        ->and($request->schedule_uuid)->toBe(Schedule::where('subject_uuid', 'driver-1')->value('uuid'));

    // A second request uses the same schedule.
    $second = DriverShifts::requestTimeAway($driver, '2026-07-01', '2026-07-01', 'UTC');
    expect($second->reason)->toBeNull()
        ->and($second->schedule_uuid)->toBe($request->schedule_uuid)
        ->and(Schedule::where('subject_uuid', 'driver-1')->count())->toBe(1);

    // Dispatch declined an earlier request, and an old one has dropped off the list.
    covDriverTime_Db::insert('schedule_exceptions', ['uuid' => 'ex-declined', 'public_id' => 'exception_declined', 'subject_uuid' => 'driver-1', 'type' => 'time_off', 'status' => 'rejected', 'notes' => 'Peak week', 'reviewed_by_uuid' => 'user-dispatch', 'reviewed_at' => '2026-06-02 09:00:00', 'start_at' => '2026-06-20 00:00:00', 'end_at' => '2026-06-21 00:00:00', 'created_at' => '2026-06-01 09:00:00']);
    covDriverTime_Db::insert('schedule_exceptions', ['uuid' => 'ex-old', 'public_id' => 'exception_old', 'subject_uuid' => 'driver-1', 'type' => 'time_off', 'status' => 'approved', 'start_at' => '2026-01-01 00:00:00', 'end_at' => '2026-01-02 00:00:00']);
    covDriverTime_Db::insert('schedule_exceptions', ['uuid' => 'ex-withdrawn', 'public_id' => 'exception_withdrawn', 'subject_uuid' => 'driver-1', 'type' => 'time_off', 'status' => 'cancelled', 'start_at' => '2026-06-25 00:00:00', 'end_at' => '2026-06-26 00:00:00']);

    $away = DriverShifts::availability($driver, 'Europe/London')['time_away'];
    expect(array_column($away, 'id'))->toBe([$request->public_id, 'exception_declined', $second->public_id])
        ->and($away[0])->toMatchArray(['from' => '2026-06-10', 'to' => '2026-06-12', 'status' => 'pending', 'from_driver' => true, 'reviewed_by' => null, 'decline_reason' => null])
        ->and($away[1])->toMatchArray(['status' => 'rejected', 'reviewed_by' => 'Pat Dispatcher', 'decline_reason' => 'Peak week', 'from_driver' => false, 'reviewed_at' => '2026-06-02T09:00:00+00:00']);

    expect(DriverShifts::ownTimeAway($driver, 'exception_declined')->uuid)->toBe('ex-declined')
        ->and(DriverShifts::ownTimeAway($driver, 'ex-old')->public_id)->toBe('exception_old')
        ->and(DriverShifts::ownTimeAway($driver, 'nope'))->toBeNull();

    // A decline reason in meta wins over the notes.
    $exception       = ScheduleException::where('uuid', 'ex-declined')->first();
    $exception->meta = ['decline_reason' => 'Short staffed'];
    expect(DriverShifts::presentTimeAway($exception, 'UTC')['decline_reason'])->toBe('Short staffed');
});

test('the driver\'s schedule prefers an active one, and a draft that cannot be made is reported, not thrown', function () {
    covDriverTime_Db::boot();
    $driver = covDriverTime_Db::seedDriver();
    covDriverTime_Db::insert('schedules', ['uuid' => 'sched-draft', 'subject_uuid' => 'driver-1', 'status' => 'draft', 'created_at' => '2026-06-02 00:00:00']);
    covDriverTime_Db::insert('schedules', ['uuid' => 'sched-active', 'subject_uuid' => 'driver-1', 'status' => 'active', 'created_at' => '2026-06-01 00:00:00']);

    expect(DriverShifts::scheduleOf($driver, 'UTC')->uuid)->toBe('sched-active');

    covDriverTime_Db::$connection->getSchemaBuilder()->drop('schedules');
    covDriverTime_Db::$connection->getSchemaBuilder()->create('schedules', function ($table) {
        $table->increments('id');
        $table->string('uuid')->nullable();
        $table->string('subject_uuid')->nullable();
        $table->string('status')->nullable();
        $table->timestamp('created_at')->nullable();
        $table->timestamp('deleted_at')->nullable();
    });

    expect(DriverShifts::scheduleOf($driver, 'UTC'))->toBeNull()
        ->and(covDriverTime_Db::$reported)->not->toBeEmpty();
});

test('a weekly day is kept only when it names a weekday and, if available, both times', function () {
    expect(DriverShifts::normalizeDays([
        ['day' => 7, 'available' => true, 'from' => '06:00', 'to' => '24:00'],
        ['day' => 0, 'available' => true, 'from' => '06:00', 'to' => '10:00'],
        ['day' => 3, 'available' => true, 'from' => '6am', 'to' => '10:00'],
        ['day' => 2, 'available' => false, 'from' => '06:00', 'to' => '10:00'],
        ['day' => 1, 'from' => '07:30', 'to' => '15:45'],
    ]))->toBe([
        1 => ['available' => true, 'from' => '07:30', 'to' => '15:45'],
        2 => ['available' => false, 'from' => null, 'to' => null],
        7 => ['available' => true, 'from' => '06:00', 'to' => '23:59'],
    ]);
});
