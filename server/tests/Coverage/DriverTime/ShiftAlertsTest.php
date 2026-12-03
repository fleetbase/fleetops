<?php

require_once __DIR__ . '/CovDriverTimeHarness.php';

use Fleetbase\FleetOps\Listeners\NotifyDriverOnShiftChange;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Notifications\DriverHoursLimitReached;
use Fleetbase\FleetOps\Notifications\DriverShiftAlert;
use Fleetbase\FleetOps\Notifications\DriverShiftChanged;
use Fleetbase\FleetOps\Observers\ScheduleItemShiftObserver;
use Fleetbase\Models\ScheduleItem;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

afterEach(fn () => covDriverTime_Db::reset());

if (!function_exists('covDriverTime_shiftItem')) {
    function covDriverTime_shiftItem(array $row = []): ScheduleItem
    {
        covDriverTime_Db::insert('schedule_items', array_merge(['uuid' => 'shift-1', 'public_id' => 'shift_one', 'company_uuid' => 'company-1', 'assignee_uuid' => 'driver-1', 'start_at' => '2026-06-04 08:00:00', 'end_at' => '2026-06-04 16:00:00', 'status' => 'scheduled', 'updated_at' => '2026-06-03 09:00:00'], $row));

        return ScheduleItem::where('uuid', $row['uuid'] ?? 'shift-1')->first();
    }
}

test('an hours alert reaches the driver\'s channels and apps, and a shift reminder follows the new work switch', function () {
    covDriverTime_Db::boot();
    Carbon::setTestNow(Carbon::parse('2026-06-03 10:00:00'));
    config(['api.version' => 'v1']);
    $driver = covDriverTime_Db::seedDriver();

    $alert = new DriverShiftAlert($driver, 'break_due', 'Break due in 10 min', 'Stop when it is safe.', ['minutes' => 10]);
    expect($alert->broadcastType())->toBe('driver.shift_alert')
        ->and(array_map(fn ($channel) => $channel->name, $alert->broadcastOn()))->toBe(['driver.driver-1', 'driver.driver_one'])
        ->and($alert->toArray())->toBe([
            'event' => 'driver.shift_alert',
            'title' => 'Break due in 10 min',
            'body'  => 'Stop when it is safe.',
            'data'  => ['id' => 'driver_one', 'type' => 'driver_shift_alert', 'kind' => 'break_due', 'minutes' => 10],
        ])
        ->and($alert->via($driver))->toContain('broadcast');

    $broadcast = $alert->toBroadcast($driver)->data;
    expect($broadcast)->toMatchArray(['api_version' => 'v1', 'event' => 'driver.shift_alert', 'created_at' => '2026-06-03 10:00:00'])
        ->and($broadcast['data'])->toMatchArray(['kind' => 'break_due', 'title' => 'Break due in 10 min', 'body' => 'Stop when it is safe.']);

    // Safety warnings are not silenced; a reminder is, with new work switched off.
    covDriverTime_Db::$connection->table('users')->update(['meta' => json_encode(['notification_preferences' => ['new_work' => false]])]);
    $driver   = covDriverTime_Db::driver('driver-1');
    $reminder = new DriverShiftAlert($driver, 'shift_starting', 'Your shift starts at 09:00', 'In 15 min.', ['shift' => 'shift_one']);
    expect($alert->via($driver))->toContain('broadcast')
        ->and($reminder->via($driver))->not->toContain(Fleetbase\Push\PushAppChannel::class);

    expect(covDriverTime_Db::attempt(fn () => $alert->toFcm($driver)))->toBeObject()
        ->and(covDriverTime_Db::attempt(fn () => $alert->toApn($driver)))->toBeObject();
});

test('dispatch is told which limit a driver reached, by mail and in the console', function () {
    covDriverTime_Db::boot();
    $driver = covDriverTime_Db::seedDriver();

    $named = new DriverHoursLimitReached($driver, ['limit' => 'day']);
    expect($named->via(null))->toBe(['mail', 'database'])
        ->and($named->toArray(null))->toBe([
            'event'       => 'driver.hours_limit_reached',
            'driver_id'   => 'driver_one',
            'driver_uuid' => 'driver-1',
            'context'     => ['limit' => 'day'],
            'message'     => "{$driver->name} has driven the day's limit.",
        ]);

    $mail = $named->toMail(null);
    expect($mail)->toBeInstanceOf(MailMessage::class)
        ->and($mail->subject)->toBe("{$driver->name} reached a drivers' hours limit")
        ->and($mail->introLines)->toBe(["{$driver->name} has driven the day's limit.", 'The count comes from the driver\'s phone and is a guide, not a tachograph record.']);

    $nameless            = new Driver(['public_id' => 'driver_nameless']);
    $nameless->public_id = 'driver_nameless';
    expect((new DriverHoursLimitReached($nameless, ['limit' => 'duty']))->toArray(null)['message'])->toBe('driver_nameless has been on duty for the day\'s limit.')
        ->and((new DriverHoursLimitReached($nameless))->toArray(null)['message'])->toBe('driver_nameless has driven the limit without a break.')
        ->and((new DriverHoursLimitReached($nameless))->toMail(null)->subject)->toBe('A driver reached a drivers\' hours limit');
});

test('a changed shift is told on the driver\'s channels and to their apps', function () {
    covDriverTime_Db::boot();
    Carbon::setTestNow(Carbon::parse('2026-06-03 10:00:00'));
    config(['api.version' => 'v1']);
    $driver = covDriverTime_Db::seedDriver([], [], ['timezone' => 'UTC']);
    $item   = covDriverTime_shiftItem();

    $changed = new DriverShiftChanged($item, false, $driver);
    expect($changed->broadcastType())->toBe('driver.shift_changed')
        ->and(array_map(fn ($channel) => $channel->name, $changed->broadcastOn()))->toBe(['driver.driver-1', 'driver.driver_one'])
        ->and((new DriverShiftChanged($item))->broadcastOn())->toBe([]);

    $broadcast = $changed->toBroadcast($driver)->data;
    expect($broadcast)->toMatchArray(['api_version' => 'v1', 'event' => 'driver.shift_changed', 'created_at' => '2026-06-03 10:00:00'])
        ->and($broadcast['data'])->toMatchArray(['id' => 'shift_one', 'is_new' => false, 'title' => 'Shift changed: Thu 4 Jun', 'body' => 'Your shift on Thu 4 Jun is now 08:00–16:00.']);

    expect(covDriverTime_Db::attempt(fn () => $changed->toFcm($driver)))->toBeObject()
        ->and(covDriverTime_Db::attempt(fn () => $changed->toApn($driver)))->toBeObject();
});

test('a shift with no assignee reaches the driver whose schedule it is on', function () {
    covDriverTime_Db::boot();
    $driver = covDriverTime_Db::seedDriver();
    covDriverTime_Db::insert('schedules', ['uuid' => 'schedule-1', 'public_id' => 'schedule_one', 'company_uuid' => 'company-1', 'subject_uuid' => 'driver-1', 'subject_type' => $driver->getMorphClass()]);
    covDriverTime_Db::insert('schedules', ['uuid' => 'schedule-2', 'public_id' => 'schedule_two', 'company_uuid' => 'company-1', 'subject_uuid' => 'vehicle-1', 'subject_type' => Fleetbase\FleetOps\Models\Vehicle::class]);

    expect(NotifyDriverOnShiftChange::driverOf(covDriverTime_shiftItem(['assignee_uuid' => null, 'schedule_uuid' => 'schedule-1']))->uuid)->toBe('driver-1')
        // Assigned to someone no longer here: the schedule's driver still hears.
        ->and(NotifyDriverOnShiftChange::driverOf(covDriverTime_shiftItem(['uuid' => 'shift-2', 'assignee_uuid' => 'driver-gone', 'schedule_uuid' => 'schedule-1']))->uuid)->toBe('driver-1')
        ->and(NotifyDriverOnShiftChange::driverOf(covDriverTime_shiftItem(['uuid' => 'shift-3', 'assignee_uuid' => null, 'schedule_uuid' => 'schedule-2'])))->toBeNull()
        ->and(NotifyDriverOnShiftChange::driverOf(covDriverTime_shiftItem(['uuid' => 'shift-4', 'assignee_uuid' => null, 'schedule_uuid' => null])))->toBeNull();
});

test('dispatch moving a shift is marked on it with what it was and who moved it, and the driver is told', function () {
    covDriverTime_Db::boot();
    Carbon::setTestNow(Carbon::parse('2026-06-03 10:00:00'));
    covDriverTime_Db::seedDriver([], [], ['timezone' => 'UTC']);
    covDriverTime_Db::insert('users', ['uuid' => 'user-9', 'public_id' => 'user_dispatch', 'company_uuid' => 'company-1', 'name' => 'Dee Dispatch']);
    covDriverTime_Db::fakeNotifications();
    $observer = new ScheduleItemShiftObserver();

    $item = covDriverTime_shiftItem(['meta' => json_encode(['notes' => 'Bring the pallet jack'])]);
    session(['user' => 'user-9']);
    $item->start_at = '2026-06-04 09:00:00';
    $observer->updating($item);
    expect($item->meta['notes'])->toBe('Bring the pallet jack')
        ->and($item->meta['dispatch_change'])->toBe([
            'at'            => '2026-06-03T10:00:00+00:00',
            'by'            => 'Dee Dispatch',
            'by_uuid'       => 'user-9',
            'from_start_at' => '2026-06-04T08:00:00+00:00',
            'from_end_at'   => '2026-06-04T16:00:00+00:00',
            'from_status'   => 'scheduled',
            'seen_at'       => null,
        ]);

    $item->save();
    $observer->updated($item);
    expect(covDriverTime_Db::$notified)->toHaveCount(1)
        ->and(covDriverTime_Db::$notified[0]['notification'])->toBeInstanceOf(DriverShiftChanged::class)
        ->and(covDriverTime_Db::$notified[0]['notification']->message)->toBe('Now 09:00–16:00, was 08:00–16:00.');

    // With nobody signed in, nobody is named; a shift with no times before has none to show.
    session(['user' => null]);
    $blank         = covDriverTime_shiftItem(['uuid' => 'shift-2', 'public_id' => 'shift_two', 'start_at' => null, 'end_at' => null]);
    $blank->status = 'cancelled';
    $observer->updating($blank);
    expect($blank->meta['dispatch_change'])->toMatchArray(['by' => null, 'by_uuid' => null, 'from_start_at' => null, 'from_end_at' => null]);
});

test('a shift nobody holds, a change to something else, or a change the driver made is not marked or told', function () {
    covDriverTime_Db::boot();
    covDriverTime_Db::seedDriver();
    covDriverTime_Db::fakeNotifications();
    $observer = new ScheduleItemShiftObserver();

    $nobody         = covDriverTime_shiftItem(['assignee_uuid' => null]);
    $nobody->status = 'cancelled';
    $observer->updating($nobody);
    $nobody->save();
    $observer->updated($nobody);

    $notes       = covDriverTime_shiftItem(['uuid' => 'shift-2', 'public_id' => 'shift_two']);
    $notes->meta = ['notes' => 'Gate code 1234'];
    $observer->updating($notes);
    $notes->save();
    $observer->updated($notes);
    expect($notes->meta)->toBe(['notes' => 'Gate code 1234']);

    $own = covDriverTime_shiftItem(['uuid' => 'shift-3', 'public_id' => 'shift_three']);
    covDriverTime_Db::asPerson(function () use ($own, $observer) {
        session(['company' => 'company-1']);
        $own->status = 'cancelled';
        $observer->updating($own);
        $own->save();
        $observer->updated($own);
    });
    expect($own->meta)->toBeNull()
        ->and(covDriverTime_Db::$notified)->toBe([]);

    // When who signed can't be read, the change is taken as dispatch's.
    $unreadable = covDriverTime_shiftItem(['uuid' => 'shift-4', 'public_id' => 'shift_four']);
    covDriverTime_Db::asPerson(function () use ($unreadable, $observer) {
        session(['company' => 'company-1']);
        covDriverTime_Db::$connection->getSchemaBuilder()->rename('drivers', 'drivers_away');
        $unreadable->status = 'cancelled';
        $observer->updating($unreadable);
        covDriverTime_Db::$connection->getSchemaBuilder()->rename('drivers_away', 'drivers');
    });
    expect($unreadable->meta['dispatch_change']['from_status'])->toBe('scheduled');
});

test('a shift added by hand is told, one made from a template is not, and a failure to tell is reported', function () {
    covDriverTime_Db::boot();
    Carbon::setTestNow(Carbon::parse('2026-06-03 10:00:00'));
    covDriverTime_Db::seedDriver([], [], ['timezone' => 'UTC']);
    covDriverTime_Db::fakeNotifications();
    $observer = new ScheduleItemShiftObserver();

    $observer->created(covDriverTime_shiftItem(['template_uuid' => 'template-1']));
    $observer->created(covDriverTime_shiftItem(['uuid' => 'shift-0', 'assignee_uuid' => null]));
    expect(covDriverTime_Db::$notified)->toBe([]);

    $observer->created(covDriverTime_shiftItem(['uuid' => 'shift-2', 'public_id' => 'shift_two']));
    expect(covDriverTime_Db::$notified)->toHaveCount(1)
        ->and(covDriverTime_Db::$notified[0]['notification']->title)->toBe('New shift: Thu 4 Jun');

    Cache::flush();
    covDriverTime_Db::fakeNotifications(new RuntimeException('push is down'));
    $observer->created(covDriverTime_shiftItem(['uuid' => 'shift-3', 'public_id' => 'shift_three']));
    expect(array_map(fn ($e) => $e->getMessage(), covDriverTime_Db::$reported))->toBe(['push is down']);

    // Scheduling settings that cannot be read send no email, and the driver is still told.
    covDriverTime_Db::fakeNotifications();
    covDriverTime_Db::$notified = [];
    covDriverTime_Db::insert('settings', ['key' => 'company.company-1.fleet-ops.scheduling-settings', 'value' => json_encode(['notify_drivers_on_shift_change' => true])]);
    $observer->created(covDriverTime_shiftItem(['uuid' => 'shift-4', 'public_id' => 'shift_four']));
    covDriverTime_Db::$connection->getSchemaBuilder()->drop('settings');
    $observer->created(covDriverTime_shiftItem(['uuid' => 'shift-5', 'public_id' => 'shift_five']));
    expect(array_map(fn ($sent) => $sent['notification']->sendMail, covDriverTime_Db::$notified))->toBe([true, false]);
});
