<?php

require_once __DIR__ . '/CovPaySupport.php';

use Fleetbase\FleetOps\Http\Controllers\Internal\v1\DriverController;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

afterEach(function () {
    covPay_events(false);
    Carbon::setTestNow();
});

if (!function_exists('covPay_hoursWorld')) {
    /** Ann asked for new weekly hours (Monday 08:00-16:00, Sunday off); her approved hours were Monday 09:00-17:00. */
    function covPay_hoursWorld(): Illuminate\Database\SQLiteConnection
    {
        Carbon::setTestNow(Carbon::parse('2026-12-02 12:00:00', 'UTC'));
        $db = covPay_boot([
            'schedule_availability' => ['public_id', 'company_uuid', 'subject_uuid', 'subject_type', 'start_at', 'end_at', 'is_available', 'preference_level', 'rrule', 'reason', 'notes', 'meta'],
            'schedule_exceptions'   => ['public_id', 'company_uuid', 'subject_uuid', 'subject_type', 'schedule_uuid', 'start_at', 'end_at', 'type', 'status', 'reason', 'notes', 'reviewed_at', 'reviewed_by_uuid', 'meta'],
        ]);
        covPay_driver($db, 'ann', [], ['timezone' => 'Asia/Singapore']);
        covPay_driver($db, 'bob');
        covPay_driver($db, 'zed', ['company_uuid' => 'other-co']);
        $db->table('users')->insert(['uuid' => 'user-sam', 'public_id' => 'user_sam', 'company_uuid' => covPay_COMPANY, 'name' => 'Sam Reyes', 'type' => 'user']);
        $row = fn (string $key, int $day, bool $available, ?string $from, ?string $to, string $status) => [
            'uuid'       => 'avail-' . $key, 'public_id' => 'avail_' . $key, 'company_uuid' => covPay_COMPANY, 'subject_uuid' => 'driver-ann', 'subject_type' => 'fleet-ops:driver', 'is_available' => $available ? 1 : 0,
            'meta'       => json_encode(['kind' => 'weekly_hours', 'day' => $day, 'from' => $from, 'to' => $to, 'status' => $status, 'request' => 'req-1', 'sent_at' => '2026-12-01T09:00:00+08:00']),
            'created_at' => '2026-11-01 08:00:00',
        ];
        $db->table('schedule_availability')->insert([
            $row('old-mon', 1, true, '09:00', '17:00', 'approved'),
            $row('new-mon', 1, true, '08:00', '16:00', 'pending'),
            $row('new-sun', 7, false, null, null, 'pending'),
        ]);

        return $db;
    }
}

if (!function_exists('covPay_hoursStatus')) {
    function covPay_hoursStatus(Illuminate\Database\SQLiteConnection $db): array
    {
        return $db->table('schedule_availability')->orderBy('id')->get()->mapWithKeys(fn ($r) => [$r->uuid => [json_decode($r->meta, true)['status'] ?? null, $r->deleted_at !== null]])->all();
    }
}

test('the console sees the hours a driver asked for beside the hours last approved, in the timezone asked', function () {
    covPay_hoursWorld();

    $body = covPay_json((new DriverController())->availabilityRequest('driver_ann', Request::create('/', 'GET', ['timezone' => 'Europe/London'])));
    expect($body['timezone'])->toBe('Europe/London')
        ->and($body['weekly'][0])->toBe(['day' => 1, 'available' => true, 'from' => '09:00', 'to' => '17:00'])
        ->and($body['request']['status'])->toBe('pending')
        ->and($body['request']['days'][0])->toBe(['day' => 1, 'available' => true, 'from' => '08:00', 'to' => '16:00'])
        ->and($body['request']['days'][6])->toBe(['day' => 7, 'available' => false, 'from' => null, 'to' => null])
        ->and($body['time_away'])->toBe([]);

    // Without a timezone asked: the driver's own.
    expect(covPay_json((new DriverController())->availabilityRequest('driver-ann', Request::create('/')))['timezone'])->toBe('Asia/Singapore');
});

test('approving the hours replaces the ones approved before', function () {
    $db = covPay_hoursWorld();
    session(['user' => 'user-sam']);

    $body = covPay_json((new DriverController())->approveAvailabilityRequest('driver_ann', Request::create('/', 'POST')));
    expect(covPay_hoursStatus($db))->toBe(['avail-old-mon' => ['approved', true], 'avail-new-mon' => ['approved', false], 'avail-new-sun' => ['approved', false]])
        ->and($body['timezone'])->toBe('Asia/Singapore')
        ->and($body['weekly'][0])->toBe(['day' => 1, 'available' => true, 'from' => '08:00', 'to' => '16:00'])
        ->and($body['request'])->toBeNull();

    // Nothing is waiting any more.
    $again = (new DriverController())->approveAvailabilityRequest('driver_ann', Request::create('/', 'POST'));
    expect($again->getStatusCode())->toBe(404)
        ->and(covPay_json($again))->toBe(['errors' => ['This driver has no hours waiting for an answer.']]);
});

test('declining the hours keeps the approved ones and tells the driver why', function () {
    $db = covPay_hoursWorld();
    session(['user' => 'user-sam']);

    $body = covPay_json((new DriverController())->declineAvailabilityRequest('driver_ann', Request::create('/', 'POST', ['reason' => '  We need you on Sundays  '])));
    expect(covPay_hoursStatus($db))->toBe(['avail-old-mon' => ['approved', false], 'avail-new-mon' => ['rejected', false], 'avail-new-sun' => ['rejected', false]])
        ->and($body['weekly'][0])->toBe(['day' => 1, 'available' => true, 'from' => '09:00', 'to' => '17:00'])
        ->and($body['request'])->toMatchArray(['status' => 'rejected', 'reviewed_by' => 'Sam Reyes', 'decline_reason' => 'We need you on Sundays']);

    // Another organization's driver is not found; one with nothing waiting has nothing to decline.
    expect((new DriverController())->declineAvailabilityRequest('driver_zed', Request::create('/', 'POST'))->getStatusCode())->toBe(404)
        ->and(covPay_json((new DriverController())->declineAvailabilityRequest('driver_bob', Request::create('/', 'POST', ['reason' => ['not', 'text']]))))->toBe(['errors' => ['This driver has no hours waiting for an answer.']]);
});
