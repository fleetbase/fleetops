<?php

require_once __DIR__ . '/CovDriverTimeHarness.php';

use Fleetbase\FleetOps\Http\Controllers\Api\v1\DriverShiftController;
use Fleetbase\FleetOps\Support\Manifests\ManifestBuilder;
use Fleetbase\Models\ScheduleException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

afterEach(function () {
    app()->forgetInstance(ManifestBuilder::class);
    covDriverTime_Db::reset();
});

if (!function_exists('covDriverTime_shiftControllerWorld')) {
    function covDriverTime_shiftControllerWorld(array $settings = [], array $driver = []): DriverShiftController
    {
        covDriverTime_Db::boot();
        Carbon::setTestNow(Carbon::parse('2026-06-03 10:00:00'));
        app()->instance(ManifestBuilder::class, new class extends ManifestBuilder {
            public function activateToday(Fleetbase\FleetOps\Models\Driver $driver, string $source = 'driver'): ?Fleetbase\FleetOps\Models\Manifest
            {
                return null;
            }
        });
        covDriverTime_Db::seedDriver($driver, [], ['timezone' => 'UTC']);
        covDriverTime_Db::navigatorSettings('company-1', $settings);
        covDriverTime_Db::insert('schedule_items', ['uuid' => 'shift-1', 'public_id' => 'shift_one', 'assignee_uuid' => 'driver-1', 'start_at' => '2026-06-03 08:00:00', 'end_at' => '2026-06-03 16:00:00', 'status' => 'scheduled', 'meta' => json_encode(['dispatch_change' => ['at' => '2026-06-02T10:00:00+00:00', 'seen_at' => null]])]);
        covDriverTime_Db::insert('schedule_items', ['uuid' => 'shift-2', 'public_id' => 'shift_two', 'assignee_uuid' => 'driver-1', 'start_at' => '2026-06-12 08:00:00', 'end_at' => '2026-06-12 16:00:00', 'status' => 'scheduled']);

        return new DriverShiftController();
    }
}

test('every endpoint answers 404 for a driver that is not found', function () {
    $controller = covDriverTime_shiftControllerWorld();
    $request    = new Request();

    foreach ([
        fn () => $controller->shifts('driver_none', $request),
        fn () => $controller->seen('driver_none', 'shift_one'),
        fn () => $controller->availability('driver_none', $request),
        fn () => $controller->requestAvailability('driver_none', $request),
        fn () => $controller->withdrawAvailability('driver_none', $request),
        fn () => $controller->requestTimeAway('driver_none', $request),
        fn () => $controller->withdrawTimeAway('driver_none', 'x', $request),
        fn () => $controller->hours('driver_none', $request),
        fn () => $controller->startBreak('driver_none', $request),
        fn () => $controller->endBreak('driver_none', $request),
    ] as $call) {
        $response = $call();
        expect($response->getStatusCode())->toBe(404)
            ->and($response->getData(true)['error'])->toBe('Driver resource not found.');
    }
});

test('shifts are this week unless asked for days, and the days asked for are checked', function () {
    $controller = covDriverTime_shiftControllerWorld();

    $week = $controller->shifts('driver_one', new Request(['timezone' => 'UTC']))->getData(true);
    expect($week['from'])->toBe('2026-06-01')
        ->and($week['to'])->toBe('2026-06-07')
        ->and(array_column($week['shifts'], 'id'))->toBe(['shift_one']);

    $asked = $controller->shifts('driver_one', new Request(['from' => '2026-06-10']))->getData(true);
    expect($asked['from'])->toBe('2026-06-10')
        ->and($asked['to'])->toBe('2026-06-16')
        ->and(array_column($asked['shifts'], 'id'))->toBe(['shift_two']);

    $bad = $controller->shifts('driver_one', new Request(['from' => '2026-02-30']));
    expect($bad->getStatusCode())->toBe(422)
        ->and($bad->getData(true)['error'])->toBe('from and to must be days written as YYYY-MM-DD.')
        ->and($controller->shifts('driver_one', new Request(['to' => 'June']))->getStatusCode())->toBe(422);

    $backwards = $controller->shifts('driver_one', new Request(['from' => '2026-06-10', 'to' => '2026-06-01']));
    $tooLong   = $controller->shifts('driver_one', new Request(['from' => '2026-01-01', 'to' => '2026-06-01']));
    expect($backwards->getStatusCode())->toBe(422)
        ->and($tooLong->getData(true)['error'])->toBe('Ask for at most two months of shifts, from a day before to.');
});

test('seeing a shift takes off the mark dispatch left on it', function () {
    $controller = covDriverTime_shiftControllerWorld();

    expect($controller->seen('driver_one', 'shift_none')->getStatusCode())->toBe(404);

    $seen = $controller->seen('driver_one', 'shift_one')->getData(true);
    expect($seen['id'])->toBe('shift_one')
        ->and($seen['changed'])->toBeNull()
        ->and(json_decode(covDriverTime_Db::$connection->table('schedule_items')->where('uuid', 'shift-1')->value('meta'), true)['dispatch_change']['seen_at'])->toBe('2026-06-03T10:00:00+00:00');
});

test('weekly hours are asked for, checked and withdrawn', function () {
    $controller = covDriverTime_shiftControllerWorld();

    $empty = $controller->requestAvailability('driver_one', new Request(['days' => [['day' => 9]]]));
    expect($empty->getStatusCode())->toBe(422)
        ->and($empty->getData(true)['error'])->toStartWith('Send days:');

    $backwards = $controller->requestAvailability('driver_one', new Request(['days' => [['day' => 1, 'available' => true, 'from' => '17:00', 'to' => '09:00']]]));
    expect($backwards->getStatusCode())->toBe(422)
        ->and($backwards->getData(true)['error'])->toBe('Each day\'s hours must end after they start.');

    $asked = $controller->requestAvailability('driver_one', new Request(['days' => [['day' => 1, 'available' => true, 'from' => '09:00', 'to' => '17:00'], ['day' => 2, 'available' => false]]]))->getData(true);
    expect($asked['request']['status'])->toBe('pending')
        ->and($asked['request']['days'][0])->toBe(['day' => 1, 'available' => true, 'from' => '09:00', 'to' => '17:00'])
        ->and($asked['request']['days'][1])->toBe(['day' => 2, 'available' => false, 'from' => null, 'to' => null])
        ->and($controller->availability('driver_one', new Request())->getData(true)['request']['status'])->toBe('pending');

    $withdrawn = $controller->withdrawAvailability('driver_one', new Request())->getData(true);
    expect($withdrawn['request'])->toBeNull()
        ->and(covDriverTime_Db::$connection->table('schedule_availability')->whereNull('deleted_at')->count())->toBe(0);
});

test('an organization that takes no availability from the app refuses it, and one with unreadable settings takes it', function () {
    $controller = covDriverTime_shiftControllerWorld(['driverShifts' => false]);

    $refused = $controller->requestAvailability('driver_one', new Request(['days' => [['day' => 1, 'available' => false]]]));
    expect($refused->getStatusCode())->toBe(403)
        ->and($refused->getData(true)['error'])->toBe('Your organization does not take availability from the app.')
        ->and($controller->requestTimeAway('driver_one', new Request(['from' => '2026-06-10']))->getData(true)['error'])->toBe('Your organization does not take time away from the app.');

    covDriverTime_Db::$connection->getSchemaBuilder()->drop('settings');
    $shiftsOn = new ReflectionMethod(DriverShiftController::class, 'shiftsOn');
    expect($shiftsOn->invoke($controller, covDriverTime_Db::driver('driver-1')))->toBeTrue();
});

test('time away is asked for within a year from today, and withdrawn only while dispatch has not answered', function () {
    $controller = covDriverTime_shiftControllerWorld();

    foreach ([
        [['from' => 'soon'], 'Send from and to as days written as YYYY-MM-DD, to on or after from.'],
        [['from' => '2026-06-10', 'to' => '2026-06-09'], 'Send from and to as days written as YYYY-MM-DD, to on or after from.'],
        [['from' => '2026-05-01', 'to' => '2026-05-02'], 'Time away has to end today or later.'],
        [['from' => '2026-06-10', 'to' => '2027-07-01'], 'Ask for at most a year away at a time.'],
    ] as [$input, $error]) {
        $response = $controller->requestTimeAway('driver_one', new Request($input));
        expect($response->getStatusCode())->toBe(422)
            ->and($response->getData(true)['error'])->toBe($error);
    }

    $asked = $controller->requestTimeAway('driver_one', new Request(['from' => '2026-06-10', 'reason' => '  Family wedding  ']))->getData(true);
    expect($asked['time_away'])->toHaveCount(1)
        ->and($asked['time_away'][0])->toMatchArray(['from' => '2026-06-10', 'to' => '2026-06-10', 'status' => 'pending', 'reason' => 'Family wedding']);

    $id = $asked['time_away'][0]['id'];
    expect($controller->withdrawTimeAway('driver_one', 'nope', new Request())->getStatusCode())->toBe(404);

    $withdrawn = $controller->withdrawTimeAway('driver_one', $id, new Request())->getData(true);
    expect($withdrawn['time_away'])->toBe([])
        ->and(ScheduleException::where('public_id', $id)->value('status'))->toBe('cancelled');

    // Answered by dispatch: theirs to change.
    $controller->requestTimeAway('driver_one', new Request(['from' => '2026-06-20', 'reason' => ['not', 'text']]));
    $answered = ScheduleException::where('status', 'pending')->first();
    expect($answered->reason)->toBeNull();
    $answered->update(['status' => 'approved']);
    $conflict = $controller->withdrawTimeAway('driver_one', $answered->public_id, new Request());
    expect($conflict->getStatusCode())->toBe(409);
});

test('the hours endpoint reads the clocks, or says there are no rules', function () {
    $controller = covDriverTime_shiftControllerWorld(['hoursOfServiceRules' => 'off']);
    expect($controller->hours('driver_one', new Request())->getData(true))->toBe(['rules' => null]);

    covDriverTime_Db::navigatorSettings('company-1', ['hoursOfServiceRules' => 'eu']);
    $clocks = $controller->hours('driver_one', new Request(['timezone' => 'Europe/London']))->getData(true);
    expect($clocks['rules']['key'])->toBe('eu')
        ->and($clocks['timezone'])->toBe('Europe/London');
});

test('breaks start and end from the app, and an organization may turn them off', function () {
    $controller = covDriverTime_shiftControllerWorld([], ['online' => 1]);

    $started = $controller->startBreak('driver_one', new Request(['started_at' => '2026-06-03T09:55:00Z', 'planned_minutes' => '30']))->getData(true);
    expect($started['on_break'])->toBeTrue()
        ->and($started['break_started_at'])->toBe('2026-06-03T09:55:00+00:00')
        ->and($started['break']['planned_minutes'])->toBe(30)
        ->and($started['break']['ended_at'])->toBeNull();

    $ended = $controller->endBreak('driver_one', new Request(['ended_at' => '2026-06-03T10:00:00Z']))->getData(true);
    expect($ended['on_break'])->toBeFalse()
        ->and($ended['break_started_at'])->toBeNull()
        ->and($ended['break']['ended_at'])->toBe('2026-06-03T10:00:00+00:00');

    covDriverTime_Db::$connection->table('driver_breaks')->delete();
    expect($controller->endBreak('driver_one', new Request())->getData(true)['break'])->toBeNull();

    covDriverTime_Db::navigatorSettings('company-1', ['driverBreaks' => false]);
    $off = $controller->startBreak('driver_one', new Request());
    expect($off->getStatusCode())->toBe(403)
        ->and($off->getData(true)['error'])->toBe('Your organization does not take breaks from the app.');
});
