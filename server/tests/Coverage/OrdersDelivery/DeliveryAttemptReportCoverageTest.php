<?php

require_once __DIR__ . '/covOrdersHarness.php';

use Fleetbase\FleetOps\Http\Controllers\Internal\v1\DeliveryAttemptController;
use Fleetbase\FleetOps\Http\Resources\Internal\v1\DeliveryAttempt as InternalDeliveryAttempt;
use Fleetbase\FleetOps\Http\Resources\v1\DeliveryAttempt as DeliveryAttemptResource;
use Fleetbase\FleetOps\Jobs\ApplyDeliveryAttemptFallback;
use Fleetbase\FleetOps\Models\DeliveryAttempt;
use Fleetbase\FleetOps\Notifications\OrderChanged;
use Fleetbase\FleetOps\Support\DeliveryAttemptReport;
use Fleetbase\FleetOps\Support\DeliveryAttempts;
use Fleetbase\LaravelMysqlSpatial\Types\Point;
use Illuminate\Http\Request;

if (!function_exists('covOrders_darWorld')) {
    /**
     * Two drivers' failed attempts over a week (16–22 Nov 2026), one the week before, and one of
     * another organisation; orders completed in and before the week.
     */
    function covOrders_darWorld(): void
    {
        covOrders_db();
        covOrders_insert('users', ['uuid' => 'user-driver', 'public_id' => 'user_driver', 'company_uuid' => 'company-1', 'name' => 'Dee Driver', 'type' => 'driver']);
        covOrders_insert('users', ['uuid' => 'user-1', 'public_id' => 'user_one', 'company_uuid' => 'company-1', 'name' => 'Dana Dispatch', 'type' => 'admin']);
        covOrders_insert('drivers', ['uuid' => 'driver-1', 'public_id' => 'driver_one', 'company_uuid' => 'company-1', 'user_uuid' => 'user-driver']);
        covOrders_insert('users', ['uuid' => 'user-driver-2', 'public_id' => 'user_driver_two', 'company_uuid' => 'company-1', 'name' => 'Rae Rider', 'type' => 'driver']);
        covOrders_insert('drivers', ['uuid' => 'driver-2', 'public_id' => 'driver_two', 'company_uuid' => 'company-1', 'user_uuid' => 'user-driver-2']);

        covOrders_insert('tracking_numbers', ['uuid' => 'tn-1', 'public_id' => 'tracking_one', 'company_uuid' => 'company-1', 'tracking_number' => 'TRK-1']);
        covOrders_insert('orders', ['uuid' => 'order-1', 'public_id' => 'order_one', 'company_uuid' => 'company-1', 'status' => 'completed', 'tracking_number_uuid' => 'tn-1', 'driver_assigned_uuid' => 'driver-1']);
        covOrders_insert('orders', ['uuid' => 'order-2', 'public_id' => 'order_two', 'company_uuid' => 'company-1', 'status' => 'started', 'tracking_number_uuid' => 'tn-2', 'driver_assigned_uuid' => 'driver-2']);
        covOrders_insert('orders', ['uuid' => 'order-3', 'public_id' => 'order_three', 'company_uuid' => 'company-1', 'status' => 'completed', 'tracking_number_uuid' => 'tn-3', 'driver_assigned_uuid' => 'driver-1']);
        covOrders_insert('orders', ['uuid' => 'order-4', 'public_id' => 'order_four', 'company_uuid' => 'company-1', 'status' => 'completed', 'tracking_number_uuid' => 'tn-4', 'driver_assigned_uuid' => 'driver-1']);
        covOrders_insert('tracking_statuses', ['uuid' => 'ts-1', 'tracking_number_uuid' => 'tn-1', 'code' => 'COMPLETED', 'created_at' => '2026-11-20 10:00:00']);
        covOrders_insert('tracking_statuses', ['uuid' => 'ts-3', 'tracking_number_uuid' => 'tn-3', 'code' => 'COMPLETED', 'created_at' => '2026-11-21 10:00:00']);
        covOrders_insert('tracking_statuses', ['uuid' => 'ts-4', 'tracking_number_uuid' => 'tn-4', 'code' => 'COMPLETED', 'created_at' => '2026-11-12 10:00:00']);
        covOrders_insert('tracking_statuses', ['uuid' => 'ts-2', 'tracking_number_uuid' => 'tn-2', 'code' => 'STARTED', 'created_at' => '2026-11-21 07:00:00']);

        $attempt = fn (string $id, array $row) => covOrders_insert('delivery_attempts', array_merge(['uuid' => $id, 'public_id' => str_replace('-', '_', $id), 'company_uuid' => 'company-1', 'number' => 1, 'status' => 'settled'], $row));
        $attempt('attempt-1', ['order_uuid' => 'order-1', 'driver_uuid' => 'driver-1', 'reason' => 'not_home', 'outcome' => 'neighbour', 'decided_by' => 'driver', 'occurred_at' => '2026-11-20 09:00:00', 'created_at' => '2026-11-20 09:00:00']);
        $attempt('attempt-2', ['order_uuid' => 'order-2', 'driver_uuid' => 'driver-2', 'reason' => 'refused', 'status' => 'awaiting_dispatch', 'occurred_at' => '2026-11-21 09:00:00', 'created_at' => '2026-11-21 09:00:00']);
        $attempt('attempt-3', ['order_uuid' => 'order-2', 'driver_uuid' => 'driver-2', 'reason' => 'not_home', 'outcome' => 'try_later', 'decided_by' => 'dispatch', 'occurred_at' => '2026-11-21 08:00:00', 'applied_at' => '2026-11-21 08:10:00', 'created_at' => '2026-11-21 08:00:00']);
        $attempt('attempt-4', ['order_uuid' => 'order-2', 'driver_uuid' => 'driver-1', 'reason' => 'other', 'outcome' => 'depot', 'status' => 'returning', 'decided_by' => 'dispatch', 'decided_by_user_uuid' => 'user-1', 'occurred_at' => '2026-11-22 08:00:00', 'applied_at' => '2026-11-22 08:30:00', 'created_at' => '2026-11-22 08:00:00']);
        $attempt('attempt-5', ['order_uuid' => 'order-2', 'driver_uuid' => 'driver-2', 'reason' => 'no_access', 'outcome' => 'try_later', 'decided_by' => 'fallback', 'occurred_at' => '2026-11-22 12:00:00', 'created_at' => '2026-11-22 12:00:00']);
        $attempt('attempt-7', ['order_uuid' => 'order-2', 'reason' => 'other', 'outcome' => 'try_later', 'decided_by' => 'driver', 'occurred_at' => '2026-11-22 13:00:00', 'created_at' => '2026-11-22 13:00:00', 'note' => 'Gate shut']);
        $attempt('attempt-6', ['order_uuid' => 'order-4', 'driver_uuid' => 'driver-1', 'reason' => 'not_home', 'outcome' => 'try_later', 'decided_by' => 'driver', 'occurred_at' => '2026-11-10 09:00:00', 'created_at' => '2026-11-10 09:00:00']);
        $attempt('attempt-9', ['company_uuid' => 'company-2', 'order_uuid' => 'order-9', 'reason' => 'not_home', 'occurred_at' => '2026-11-21 09:00:00']);
    }
}

if (!function_exists('covOrders_darIds')) {
    function covOrders_darIds(array $input): array
    {
        return DeliveryAttemptReport::make(Request::create('/', 'GET', $input))->query()->orderBy('delivery_attempts.uuid')->pluck('uuid')->all();
    }
}

if (!function_exists('covOrders_darJson')) {
    function covOrders_darJson($response): array
    {
        return [$response->getStatusCode(), json_decode($response->getContent(), true)];
    }
}

test('the report filters attempts by order, driver, reason, outcome, decider and days', function () {
    covOrders_darWorld();

    expect(covOrders_darIds([]))->toBe(['attempt-1', 'attempt-2', 'attempt-3', 'attempt-4', 'attempt-5', 'attempt-6', 'attempt-7'])
        ->and(covOrders_darIds(['order' => 'order_one']))->toBe(['attempt-1'])
        ->and(covOrders_darIds(['order' => 'order-4']))->toBe(['attempt-6'])
        ->and(covOrders_darIds(['driver' => 'driver_one']))->toBe(['attempt-1', 'attempt-4', 'attempt-6'])
        ->and(covOrders_darIds(['driver' => 'driver_nobody']))->toBe([])
        ->and(covOrders_darIds(['reason' => 'refused,no_access']))->toBe(['attempt-2', 'attempt-5'])
        ->and(covOrders_darIds(['outcome' => 'none']))->toBe(['attempt-2'])
        ->and(covOrders_darIds(['outcome' => 'none,depot']))->toBe(['attempt-2', 'attempt-4'])
        ->and(covOrders_darIds(['status' => 'returning']))->toBe(['attempt-4'])
        ->and(covOrders_darIds(['decided_by' => 'fallback']))->toBe(['attempt-5'])
        ->and(covOrders_darIds(['from' => '2026-11-22']))->toBe(['attempt-4', 'attempt-5', 'attempt-7'])
        ->and(covOrders_darIds(['to' => '2026-11-10']))->toBe(['attempt-6']);

    [$from, $to] = DeliveryAttemptReport::make(Request::create('/', 'GET', ['from' => '2026-11-16', 'to' => '2026-11-22']))->range();
    expect($from->toDateTimeString())->toBe('2026-11-16 00:00:00')
        ->and($to->toDateTimeString())->toBe('2026-11-22 23:59:59')
        ->and((new DeliveryAttemptReport('company-1', Request::create('/')))->range())->toBe([null, null]);
});

test('the summary over a week: the rate, the week before, who decided and how long dispatch took', function () {
    covOrders_darWorld();

    $summary = DeliveryAttemptReport::make(Request::create('/', 'GET', ['from' => '2026-11-16', 'to' => '2026-11-22']))->summary();

    expect($summary['total'])->toBe(6)
        ->and($summary['orders'])->toBe(2)
        // 6 failed of 6 + 2 completed tries.
        ->and($summary['rate'])->toBe(75.0)
        // The week before: 1 failed, 1 completed.
        ->and($summary['previous'])->toBe(['rate' => 50.0, 'from' => '2026-11-09', 'to' => '2026-11-15', 'days' => 7.0])
        // order-1 was delivered after all, order-2 not.
        ->and($summary['delivered_later'])->toBe(50)
        // Dispatch answered in 10 and 30 minutes.
        ->and($summary['answer_median_s'])->toBe(1200)
        ->and($summary['fallback'])->toBe(1)
        ->and($summary['by_reason'])->toEqualCanonicalizing(['not_home' => 2, 'other' => 2, 'refused' => 1, 'no_access' => 1])
        ->and($summary['by_outcome'])->toEqualCanonicalizing(['try_later' => 3, 'neighbour' => 1, 'none' => 1, 'depot' => 1])
        ->and($summary['by_decided_by'])->toEqualCanonicalizing(['driver' => 2, 'dispatch' => 2, 'fallback' => 1, 'none' => 1])
        ->and($summary['by_driver'])->toBe([
            ['id' => 'driver_two', 'uuid' => 'driver-2', 'name' => 'Rae Rider', 'attempts' => 3, 'rate' => 100.0],
            ['id' => 'driver_one', 'uuid' => 'driver-1', 'name' => 'Dee Driver', 'attempts' => 2, 'rate' => 50.0],
        ])
        ->and($summary['reasons'])->toBe(DeliveryAttempts::REASONS)
        ->and($summary['outcomes'])->toBe(DeliveryAttempts::OUTCOMES);
});

test('the summary of one driver, and of nothing at all', function () {
    covOrders_darWorld();

    $driver = DeliveryAttemptReport::make(Request::create('/', 'GET', ['driver' => 'driver_two']))->summary();
    expect($driver['total'])->toBe(3)
        ->and($driver['previous'])->toBeNull()
        // Only one answer from dispatch: the middle one.
        ->and($driver['answer_median_s'])->toBe(600)
        ->and($driver['by_driver'])->toBe([['id' => 'driver_two', 'uuid' => 'driver-2', 'name' => 'Rae Rider', 'attempts' => 3, 'rate' => 100.0]]);

    $none = DeliveryAttemptReport::make(Request::create('/', 'GET', ['driver' => 'driver_two', 'reason' => 'unsafe']))->summary();
    expect($none['total'])->toBe(0)
        ->and($none['orders'])->toBe(0)
        ->and($none['rate'])->toBeNull()
        ->and($none['delivered_later'])->toBeNull()
        ->and($none['answer_median_s'])->toBeNull()
        ->and($none['fallback'])->toBe(0)
        ->and($none['by_driver'])->toBe([]);
});

test('the console lists the attempts a page at a time, with the summary over the same filters', function () {
    covOrders_darWorld();
    $controller = new DeliveryAttemptController();

    [$status, $body] = covOrders_darJson($controller->query(Request::create('/', 'GET', ['order' => 'order_two', 'limit' => 2])));
    expect($status)->toBe(200)
        ->and(array_column($body['attempts'], 'uuid'))->toBe(['attempt-7', 'attempt-5'])
        ->and($body['meta'])->toBe(['total' => 5, 'page' => 1, 'last_page' => 3, 'limit' => 2])
        ->and($body['reasons'])->toBe(DeliveryAttempts::REASONS)
        ->and($body['attempts'][0]['order_public_id'])->toBe('order_two')
        ->and($body['attempts'][0]['allowed'])->toBe(DeliveryAttempts::OVERRIDABLE);

    [, $body] = covOrders_darJson($controller->query(Request::create('/', 'GET', ['limit' => 5000])));
    expect($body['meta']['limit'])->toBe(200)
        ->and($body['meta']['total'])->toBe(7);

    [$status, $body] = covOrders_darJson($controller->summary(Request::create('/', 'GET', ['reason' => 'refused'])));
    expect($status)->toBe(200)->and($body['total'])->toBe(1);
});

test('the console exports the filtered attempts as CSV', function () {
    covOrders_darWorld();
    covOrders_insert('places', ['uuid' => 'place-1', 'public_id' => 'place_one', 'company_uuid' => 'company-1', 'name' => '', 'street1' => '1 High St']);
    DeliveryAttempt::where('uuid', 'attempt-4')->update(['place_uuid' => 'place-1']);
    DeliveryAttempt::where('uuid', 'attempt-3')->update(['reason' => 'gone_fishing', 'outcome' => 'teleported', 'decided_by' => 'robot']);

    $response = (new DeliveryAttemptController())->export(Request::create('/', 'GET', ['order' => 'order_two', 'reason' => 'other,refused,gone_fishing']));
    ob_start();
    $response->sendContent();
    // PHP 8.4 prints a deprecation for fputcsv's default escape between the lines; the rows are the rest.
    $lines = array_filter(explode("\n", (string) ob_get_clean()), fn ($line) => trim($line) !== '' && !str_contains($line, 'Deprecated:'));
    $rows  = array_values(array_map(fn ($line) => str_getcsv($line, ',', '"', '\\'), $lines));

    expect($response->headers->get('Content-Type'))->toBe('text/csv; charset=UTF-8')
        ->and($response->headers->get('Content-Disposition'))->toContain('delivery-attempts-' . now()->format('Y-m-d') . '.csv')
        ->and($rows[0])->toBe(['When', 'Order', 'Tracking number', 'Waypoint', 'Attempt', 'Driver', 'Reason', 'Outcome', 'Status', 'Decided by', 'Decided by user', 'Note'])
        ->and($rows[1])->toBe(['2026-11-22 13:00:00', 'order_two', '', '', '1', '', 'Other', 'Try again later today', 'settled', 'Driver', '', 'Gate shut'])
        ->and($rows[2])->toBe(['2026-11-22 08:00:00', 'order_two', '', '1 High St', '1', 'Dee Driver', 'Other', 'Back to the depot', 'returning', 'Dispatch', 'Dana Dispatch', ''])
        ->and($rows[3])->toBe(['2026-11-21 09:00:00', 'order_two', '', '', '1', 'Rae Rider', 'Refused', 'Waiting for dispatch', 'awaiting_dispatch', '', '', ''])
        ->and($rows[4])->toBe(['2026-11-21 08:00:00', 'order_two', '', '', '1', 'Rae Rider', 'gone_fishing', 'teleported', 'settled', 'robot', '', ''])
        ->and($rows)->toHaveCount(5);
});

test('an order\'s attempts, newest first, with what dispatch may answer', function () {
    covOrders_darWorld();
    $controller = new DeliveryAttemptController();

    expect(covOrders_darJson($controller->index('order_missing', Request::create('/'))))->toBe([404, ['errors' => ['Order not found for this organization.']]]);

    [$status, $body] = covOrders_darJson($controller->index('order_one', Request::create('/')));
    expect($status)->toBe(200)
        ->and($body['attempts'])->toHaveCount(1)
        ->and($body['attempts'][0]['id'])->toBe('attempt_1')
        ->and($body['attempts'][0]['order_tracking'])->toBe('TRK-1')
        ->and($body['attempts'][0]['order_status'])->toBe('completed')
        ->and($body['attempts'][0]['driver_name'])->toBe('Dee Driver')
        // Left with a neighbour: nothing more to answer.
        ->and($body['attempts'][0]['allowed'])->toBe([])
        ->and($body['outcomes'])->toBe(DeliveryAttempts::OUTCOMES);
});

test('dispatch answers an attempt from the console, when allowed', function () {
    covOrders_darWorld();
    $controller = new DeliveryAttemptController();

    // Nobody signed in.
    session(['user' => null]);
    expect(covOrders_darJson($controller->instruct('order_two', Request::create('/', 'POST', ['outcome' => 'neighbour']))))->toBe([403, ['errors' => ['You are not allowed to change this order.']]]);

    session(['user' => 'user-1']);
    expect(covOrders_darJson($controller->instruct('order_missing', Request::create('/', 'POST')))[0])->toBe(404)
        ->and(covOrders_darJson($controller->instruct('order_two', Request::create('/', 'POST', ['outcome' => 'teleport']))))->toBe([422, ['errors' => ['Unknown outcome.']]]);

    [$status, $body] = covOrders_darJson($controller->instruct('order_two', Request::create('/', 'POST', ['outcome' => 'neighbour', 'message' => 'Number 4 has it', 'attempt' => 'attempt_2'])));
    $attempt         = DeliveryAttempt::where('uuid', 'attempt-2')->first();
    expect($status)->toBe(200)
        ->and($attempt->instruction['outcome'])->toBe('neighbour')
        ->and($attempt->instruction['message'])->toBe('Number 4 has it')
        ->and($attempt->instruction['by_name'])->toBe('Dana Dispatch')
        ->and($attempt->decided_by_user_uuid)->toBe('user-1')
        ->and(collect($body['attempts'])->firstWhere('uuid', 'attempt-2')['instruction']['outcome'])->toBe('neighbour')
        ->and(collect(covOrders_Recorder::$notifications)->contains(fn ($n) => $n['notification'] instanceof OrderChanged))->toBeTrue();
});

test('the attempt resource: photos, location, the proof that delivered it, its labels', function () {
    covOrders_darWorld();
    covOrders_insert('files', ['uuid' => 'file-1', 'public_id' => 'file_one', 'company_uuid' => 'company-1', 'disk' => 'public', 'path' => 'p/one.jpg']);
    covOrders_insert('files', ['uuid' => 'file-2', 'public_id' => 'file_two', 'company_uuid' => 'company-1', 'disk' => 'public', 'path' => 'p/two.jpg']);
    covOrders_insert('files', ['uuid' => 'file-3', 'public_id' => 'file_three', 'company_uuid' => 'company-1', 'disk' => 'public', 'path' => 'p/sig.png']);
    covOrders_insert('proofs', ['uuid' => 'proof-1', 'public_id' => 'proof_one', 'company_uuid' => 'company-1', 'subject_uuid' => 'attempt-1', 'file_uuid' => 'file-1', 'data' => json_encode(['attempt_role' => 'evidence']), 'created_at' => '2026-11-20 09:00:00']);
    covOrders_insert('proofs', ['uuid' => 'proof-2', 'public_id' => 'proof_two', 'company_uuid' => 'company-1', 'subject_uuid' => 'attempt-1', 'file_uuid' => 'file-2', 'data' => json_encode(['attempt_role' => 'safe_place']), 'created_at' => '2026-11-20 09:01:00']);
    covOrders_insert('proofs', ['uuid' => 'proof-3', 'public_id' => 'proof_three', 'company_uuid' => 'company-1', 'subject_uuid' => 'attempt-1', 'file_uuid' => 'file-3', 'data' => json_encode(['attempt_role' => 'signature']), 'created_at' => '2026-11-20 09:02:00']);
    covOrders_insert('vehicles', ['uuid' => 'vehicle-1', 'public_id' => 'vehicle_one', 'company_uuid' => 'company-1']);
    covOrders_insert('work_orders', ['uuid' => 'wo-1', 'public_id' => 'work_order_one', 'company_uuid' => 'company-1']);
    covOrders_insert('places', ['uuid' => 'place-1', 'public_id' => 'place_one', 'company_uuid' => 'company-1', 'name' => 'Front door']);

    $attempt = DeliveryAttempt::where('uuid', 'attempt-1')->first();
    $attempt->forceFill([
        'place_uuid'      => 'place-1',
        'vehicle_uuid'    => 'vehicle-1',
        'work_order_uuid' => 'wo-1',
        'neighbour_name'  => 'Pat',
        'neighbour_house' => '4',
        'calls'           => ['a' => ['at' => '2026-11-20 08:58:00']],
        'rescheduled_for' => '2026-11-24',
        'meta'            => ['proof' => 'proof_three', 'overridden' => true, 'depot' => 'place_depot', 'reschedule_asked' => true, 'moved' => 'to_end'],
    ]);
    $attempt->setAttribute('location', new Point(50.7, -1.9));

    $array = (new DeliveryAttemptResource($attempt))->toArray(Request::create('/'));
    expect($array['id'])->toBe('attempt_1')
        ->and($array['order'])->toBe('order_one')
        ->and($array['waypoint'])->toBe('place_one')
        ->and($array['waypoint_name'])->toBe('Front door')
        ->and($array['reason_label'])->toBe('Customer not there')
        ->and($array['calls'])->toBe([['at' => '2026-11-20 08:58:00']])
        ->and($array['work_order'])->toBe('work_order_one')
        ->and($array['photos'])->toBe([['id' => 'proof_one', 'url' => 'https://files.test/p/one.jpg'], ['id' => 'proof_two', 'url' => 'https://files.test/p/two.jpg', 'safe_place' => true]])
        ->and($array['location'])->toBe(['latitude' => 50.7, 'longitude' => -1.9])
        ->and($array['driver'])->toBe('driver_one')
        ->and($array['vehicle'])->toBe('vehicle_one')
        ->and($array['outcome_label'])->toBe('Left with a neighbour')
        ->and($array['overridden'])->toBeTrue()
        ->and($array['neighbour'])->toBe(['name' => 'Pat', 'house' => '4'])
        ->and($array['depot'])->toBe('place_depot')
        ->and($array['reschedule_date'])->toBe('2026-11-24')
        ->and($array['reschedule_asked'])->toBeTrue()
        ->and($array['moved'])->toBe('to_end')
        ->and($array['proof'])->toBe('proof_three')
        ->and($array['proof_url'])->toBe('https://files.test/p/sig.png');

    // Nothing loaded, nothing known: read from its relations, labels from its own words.
    $bare         = DeliveryAttempt::where('uuid', 'attempt-2')->first();
    $bare->reason = 'gone_fishing';
    $array        = (new InternalDeliveryAttempt($bare))->toArray(Request::create('/'));
    expect($array['reason_label'])->toBe('Gone Fishing')
        ->and($array['waypoint'])->toBeNull()
        ->and($array['location'])->toBeNull()
        ->and($array['photos'])->toBe([])
        ->and($array['outcome_label'])->toBeNull()
        ->and($array['neighbour'])->toBeNull()
        ->and($array['vehicle'])->toBeNull()
        ->and($array['work_order'])->toBeNull()
        ->and($array['order_public_id'])->toBe('order_two')
        ->and($array['decided_by_name'])->toBeNull()
        ->and($array['allowed'])->toContain('try_later');

    $dispatch = (new InternalDeliveryAttempt(DeliveryAttempt::where('uuid', 'attempt-4')->first()))->toArray(Request::create('/'));
    expect($dispatch['decided_by_name'])->toBe('Dana Dispatch')
        ->and($dispatch['waypoint'])->toBeNull();

    $orphan = (new InternalDeliveryAttempt(DeliveryAttempt::where('uuid', 'attempt-9')->first()))->toArray(Request::create('/'));
    expect($orphan['allowed'])->toBe([])
        ->and($orphan['order_public_id'])->toBeNull();

    expect($attempt->waypoint()->getRelated())->toBeInstanceOf(Fleetbase\FleetOps\Models\Waypoint::class)
        ->and($attempt->isAwaitingDispatch())->toBeFalse()
        ->and($bare->isAwaitingDispatch())->toBeTrue();
});

test('the fallback job leaves alone an order that is gone or an attempt already settled', function () {
    covOrders_darWorld();
    session(['company' => null]);

    expect((new ApplyDeliveryAttemptFallback('order-missing', 'attempt_1'))->handle())->toBeFalse()
        ->and((new ApplyDeliveryAttemptFallback('order-1', 'attempt_1'))->handle())->toBeFalse()
        ->and(session('company'))->toBe('company-1');
});
