<?php

require_once __DIR__ . '/CovDriverTimeHarness.php';

use Fleetbase\FleetOps\Console\Commands\WatchDriverHours;
use Fleetbase\FleetOps\Notifications\DriverHoursLimitReached;
use Fleetbase\FleetOps\Notifications\DriverShiftAlert;
use Fleetbase\FleetOps\Support\Manifests\ManifestBuilder;
use Fleetbase\Models\User;
use Fleetbase\Support\NotificationRegistry;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

afterEach(function () {
    app()->forgetInstance(ManifestBuilder::class);
    covDriverTime_Db::reset();
});

if (!function_exists('covDriverTime_watchWorld')) {
    /** Driver one online and on duty from a time, held to the EU rules, with dispatch told of limits through user nine. */
    function covDriverTime_watchWorld(string $now, ?string $dutyFrom, array $driver = ['online' => 1], string $rules = 'eu'): void
    {
        covDriverTime_Db::boot();
        Carbon::setTestNow(Carbon::parse($now));
        app()->instance(ManifestBuilder::class, new class extends ManifestBuilder {
            public function activateToday(Fleetbase\FleetOps\Models\Driver $driver, string $source = 'driver'): ?Fleetbase\FleetOps\Models\Manifest
            {
                return null;
            }
        });
        covDriverTime_Db::seedDriver($driver, [], ['timezone' => 'UTC']);
        covDriverTime_Db::navigatorSettings('company-1', ['hoursOfServiceRules' => $rules]);
        covDriverTime_Db::fakeNotifications();
        if ($dutyFrom) {
            covDriverTime_Db::insert('driver_duty_periods', ['uuid' => 'p-1', 'driver_uuid' => 'driver-1', 'started_at' => $dutyFrom, 'ended_at' => null]);
        }

        if (!NotificationRegistry::findNotificationRegistrationByDefinition(DriverHoursLimitReached::class)) {
            NotificationRegistry::register(DriverHoursLimitReached::class);
        }
        if (!NotificationRegistry::isRegisteredNotifiable(User::class)) {
            NotificationRegistry::registerNotifiable(User::class);
        }
        covDriverTime_Db::insert('users', ['uuid' => 'user-9', 'public_id' => 'user_dispatch', 'company_uuid' => 'company-1', 'name' => 'Dee Dispatch', 'email' => 'dee@example.com', 'type' => 'user']);
        $key = Str::camel(str_replace('\\', '', DriverHoursLimitReached::class)) . '__' . Str::camel(DriverHoursLimitReached::$name);
        covDriverTime_Db::insert('settings', ['key' => 'company.company-1.notification_settings', 'value' => json_encode([$key => ['notifiables' => [['definition' => User::class, 'primaryKey' => 'uuid', 'key' => 'user-9']]]])]);
    }

    /** Positions a minute apart, moving about 220 m each minute. */
    function covDriverTime_watchDrive(string $from, string $to, float $lat = 51.0): void
    {
        $at   = Carbon::parse($from);
        $end  = Carbon::parse($to);
        $step = 0;
        while ($at->lessThanOrEqualTo($end)) {
            covDriverTime_Db::insert('positions', ['subject_uuid' => 'driver-1', 'coordinates' => covDriverTime_Db::point($lat + $step * 0.002, -0.1), 'created_at' => $at->toDateTimeString()]);
            $at->addMinute();
            $step++;
        }
    }

    /** @return array{0: int, 1: string} the exit code and what the command printed */
    function covDriverTime_watch(array $options = []): array
    {
        $command = new WatchDriverHours();
        $command->setLaravel(app());
        $output = new BufferedOutput();
        $input  = new ArrayInput($options, $command->getDefinition());
        $command->setInput($input);
        $command->setOutput(new Illuminate\Console\OutputStyle($input, $output));
        $code = $command->handle();

        return [$code, $output->fetch()];
    }

    /** What was sent: [notification class, who to, title or limit]. */
    function covDriverTime_watchSent(): array
    {
        return array_map(fn ($sent) => [
            class_basename($sent['notification']),
            $sent['notifiable']->uuid,
            $sent['notification'] instanceof DriverShiftAlert ? $sent['notification']->title : $sent['notification']->context['limit'],
        ], covDriverTime_Db::$notified);
    }
}

test('a break due in half an hour, then in a quarter, is told once each', function () {
    covDriverTime_watchWorld('2026-06-03 10:05:00', '2026-06-03 06:00:00');
    covDriverTime_watchDrive('2026-06-03 06:00:00', '2026-06-03 10:05:00');

    [$code, $printed] = covDriverTime_watch();
    expect($code)->toBe(0)
        ->and(trim($printed))->toBe('Sent 1 alert(s).')
        ->and(covDriverTime_watchSent())->toBe([['DriverShiftAlert', 'driver-1', 'Break due in 25 min']])
        ->and(covDriverTime_Db::$notified[0]['notification']->message)->toBe('Plan a 45 min break at your next waypoint.')
        ->and(covDriverTime_Db::$notified[0]['notification']->data)->toMatchArray(['kind' => 'break_due', 'minutes' => 25]);

    // Told already: not again.
    expect(trim(covDriverTime_watch()[1]))->toBe('Sent 0 alert(s).');

    Carbon::setTestNow(Carbon::parse('2026-06-03 10:20:00'));
    covDriverTime_watchDrive('2026-06-03 10:06:00', '2026-06-03 10:20:00', 51.6);
    covDriverTime_Db::$notified = [];
    covDriverTime_watch();
    expect(covDriverTime_watchSent())->toBe([['DriverShiftAlert', 'driver-1', 'Break due in 10 min']])
        ->and(covDriverTime_Db::$notified[0]['notification']->message)->toBe("You have 45 min of break to take. Stop when it's safe.");
});

test('driving past the limit with no break tells the driver and dispatch', function () {
    covDriverTime_watchWorld('2026-06-03 10:40:00', '2026-06-03 06:00:00');
    covDriverTime_watchDrive('2026-06-03 06:00:00', '2026-06-03 10:40:00');

    covDriverTime_watch();
    expect(covDriverTime_watchSent())->toBe([
        ['DriverShiftAlert', 'driver-1', '4 h 30 driving with no break'],
        ['DriverHoursLimitReached', 'user-9', 'break'],
    ])->and(covDriverTime_Db::$notified[0]['notification']->data)->toMatchArray(['kind' => 'limit_reached', 'limit' => 'break']);
});

test('a full day of driving and of duty is told once each, after the breaks that counted', function () {
    covDriverTime_watchWorld('2026-06-03 18:30:00', '2026-06-03 05:00:00');
    covDriverTime_watchDrive('2026-06-03 05:00:00', '2026-06-03 09:30:00');
    covDriverTime_Db::insert('driver_breaks', ['uuid' => 'b-1', 'driver_uuid' => 'driver-1', 'started_at' => '2026-06-03 09:30:00', 'ended_at' => '2026-06-03 10:15:00']);
    covDriverTime_watchDrive('2026-06-03 10:15:00', '2026-06-03 14:45:00', 52.0);
    covDriverTime_Db::insert('driver_breaks', ['uuid' => 'b-2', 'driver_uuid' => 'driver-1', 'started_at' => '2026-06-03 14:45:00', 'ended_at' => '2026-06-03 15:30:00']);

    // A dry run says what it would send, and sends nothing.
    [, $dry] = covDriverTime_watch(['--dry' => true]);
    expect($dry)->toContain('driver_one fleetops:driver-hours-alert:driver-1:day-limit:2026-06-03T05:00:00+00:00')
        ->and($dry)->toContain('duty-limit:2026-06-03T05:00:00+00:00')
        ->and($dry)->toContain('Would send 2 alert(s).')
        ->and(covDriverTime_Db::$notified)->toBe([]);

    covDriverTime_watch();
    expect(covDriverTime_watchSent())->toBe([
        ['DriverShiftAlert', 'driver-1', '9 h driving today'],
        ['DriverHoursLimitReached', 'user-9', 'day'],
        ['DriverShiftAlert', 'driver-1', '13 h on duty'],
        ['DriverHoursLimitReached', 'user-9', 'duty'],
    ]);

    [, $again] = covDriverTime_watch(['--dry' => true]);
    expect($again)->toContain('day-limit:2026-06-03T05:00:00+00:00 (already sent)')
        ->and($again)->toContain('Would send 0 alert(s).');
});

test('a driver on a break, off duty, held to no rules or whose clocks fail is not warned; a run already going is left to finish', function () {
    covDriverTime_watchWorld('2026-06-03 10:40:00', '2026-06-03 06:00:00');
    covDriverTime_watchDrive('2026-06-03 06:00:00', '2026-06-03 10:40:00');
    covDriverTime_Db::insert('driver_breaks', ['uuid' => 'b-open', 'driver_uuid' => 'driver-1', 'started_at' => '2026-06-03 10:39:00', 'ended_at' => null]);
    expect(trim(covDriverTime_watch()[1]))->toBe('Sent 0 alert(s).');

    $lock = Cache::lock('fleetops:watch-driver-hours', 300);
    $lock->get();
    expect(covDriverTime_watch())->toBe([0, '']);
    $lock->release();

    covDriverTime_watchWorld('2026-06-03 10:40:00', null, ['online' => 1], 'off');
    covDriverTime_watchDrive('2026-06-03 06:00:00', '2026-06-03 10:40:00');
    expect(trim(covDriverTime_watch()[1]))->toBe('Sent 0 alert(s).');

    // Clocks that cannot be read are reported, and the run goes on.
    covDriverTime_watchWorld('2026-06-03 10:40:00', '2026-06-03 06:00:00');
    covDriverTime_Db::$connection->getSchemaBuilder()->drop('positions');
    expect(trim(covDriverTime_watch()[1]))->toBe('Sent 0 alert(s).')
        ->and(covDriverTime_Db::$reported)->not->toBe([]);
});

test('an offline driver is reminded once that their shift starts soon, unless their organization plans no shifts', function () {
    covDriverTime_watchWorld('2026-06-03 07:45:00', null, ['online' => 0], 'off');
    covDriverTime_Db::$connection->table('companies')->update(['timezone' => 'Europe/London']);
    covDriverTime_Db::insert('schedule_items', ['uuid' => 'shift-1', 'public_id' => 'shift_one', 'assignee_uuid' => 'driver-1', 'start_at' => '2026-06-03 08:00:00', 'end_at' => '2026-06-03 16:00:00', 'status' => 'scheduled']);
    // Not soon, cancelled, or nobody's.
    covDriverTime_Db::insert('schedule_items', ['uuid' => 'shift-2', 'public_id' => 'shift_two', 'assignee_uuid' => 'driver-1', 'start_at' => '2026-06-03 12:00:00', 'status' => 'scheduled']);
    covDriverTime_Db::insert('schedule_items', ['uuid' => 'shift-3', 'public_id' => 'shift_three', 'assignee_uuid' => 'driver-1', 'start_at' => '2026-06-03 08:00:00', 'status' => 'cancelled']);
    covDriverTime_Db::insert('schedule_items', ['uuid' => 'shift-4', 'public_id' => 'shift_four', 'assignee_uuid' => null, 'start_at' => '2026-06-03 08:00:00', 'status' => 'scheduled']);
    // Someone not found, and someone already online.
    covDriverTime_Db::insert('schedule_items', ['uuid' => 'shift-5', 'public_id' => 'shift_five', 'assignee_uuid' => 'driver-gone', 'start_at' => '2026-06-03 08:00:00', 'status' => 'scheduled']);
    covDriverTime_Db::insert('drivers', ['uuid' => 'driver-2', 'public_id' => 'driver_two', 'company_uuid' => 'company-2', 'online' => 1]);
    covDriverTime_Db::insert('schedule_items', ['uuid' => 'shift-6', 'public_id' => 'shift_six', 'assignee_uuid' => 'driver-2', 'start_at' => '2026-06-03 08:00:00', 'status' => 'scheduled']);
    covDriverTime_Db::navigatorSettings('company-2', ['hoursOfServiceRules' => 'off']);

    covDriverTime_watch();
    expect(covDriverTime_watchSent())->toBe([['DriverShiftAlert', 'driver-1', 'Your shift starts at 09:00']])
        ->and(covDriverTime_Db::$notified[0]['notification']->message)->toBe("In 15 min. Go online when you're ready.")
        ->and(covDriverTime_Db::$notified[0]['notification']->data)->toMatchArray(['kind' => 'shift_starting', 'shift' => 'shift_one', 'minutes' => 15]);

    covDriverTime_Db::$notified = [];
    expect(trim(covDriverTime_watch()[1]))->toBe('Sent 0 alert(s).');

    Cache::flush();
    covDriverTime_Db::navigatorSettings('company-1', ['hoursOfServiceRules' => 'off', 'driverShifts' => false]);
    expect(trim(covDriverTime_watch()[1]))->toBe('Sent 0 alert(s).');

    // Settings that cannot be read: no reminder.
    covDriverTime_Db::$connection->getSchemaBuilder()->drop('settings');
    expect(trim(covDriverTime_watch()[1]))->toBe('Sent 0 alert(s).')
        ->and(covDriverTime_Db::$notified)->toBe([]);
});
