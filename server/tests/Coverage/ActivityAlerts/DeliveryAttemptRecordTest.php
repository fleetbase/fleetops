<?php

require_once __DIR__ . '/../OrdersDelivery/covOrdersHarness.php';

use Fleetbase\FleetOps\Http\Controllers\Internal\v1\DeliveryAttemptController;
use Fleetbase\FleetOps\Models\DeliveryAttempt;
use Fleetbase\FleetOps\Models\Order;
use Illuminate\Http\Request;

if (!function_exists('covAttemptRecord_world')) {
    /** An order on its way to a drop-off with its driver, one finished, and a dispatcher signed in. */
    function covAttemptRecord_world(): void
    {
        covOrders_db([
            'comments' => ['subject_uuid', 'subject_type', 'parent_comment_uuid', 'author_uuid', 'content'],
        ]);
        covOrders_insert('users', ['uuid' => 'user-driver', 'public_id' => 'user_driver', 'company_uuid' => 'company-1', 'name' => 'Dee Driver', 'type' => 'driver']);
        covOrders_insert('users', ['uuid' => 'user-1', 'public_id' => 'user_one', 'company_uuid' => 'company-1', 'name' => 'Dana Dispatch', 'type' => 'admin']);
        covOrders_insert('drivers', ['uuid' => 'driver-1', 'public_id' => 'driver_one', 'company_uuid' => 'company-1', 'user_uuid' => 'user-driver']);
        covOrders_place(['uuid' => 'pickup', 'public_id' => 'place_pickup', 'name' => 'Depot']);
        covOrders_place(['uuid' => 'dropoff', 'public_id' => 'place_dropoff', 'name' => 'Front door']);
        covOrders_insert('payloads', ['uuid' => 'payload-1', 'public_id' => 'payload_one', 'company_uuid' => 'company-1', 'pickup_uuid' => 'pickup', 'dropoff_uuid' => 'dropoff']);
        covOrders_insert('order_configs', ['uuid' => 'config-1', 'public_id' => 'order_config_one', 'company_uuid' => 'company-1', 'name' => 'Transport', 'key' => 'transport', 'namespace' => 'system:order-config:transport', 'flow' => json_encode([
            'created'    => ['key' => 'order_created', 'code' => 'created', 'status' => 'Order created', 'activities' => ['dispatched'], 'events' => [], 'complete' => false],
            'dispatched' => ['key' => 'order_dispatched', 'code' => 'dispatched', 'status' => 'Order dispatched', 'activities' => ['started'], 'events' => [], 'complete' => false],
            'started'    => ['key' => 'order_started', 'code' => 'started', 'status' => 'Order started', 'activities' => ['completed'], 'events' => [], 'complete' => false],
            'completed'  => ['key' => 'order_completed', 'code' => 'completed', 'status' => 'Order completed', 'activities' => [], 'events' => [], 'complete' => true],
        ])]);
        covOrders_insert('tracking_numbers', ['uuid' => 'tn-1', 'public_id' => 'tracking_one', 'company_uuid' => 'company-1', 'tracking_number' => 'TRK-1']);
        covOrders_insert('orders', ['uuid' => 'order-1', 'public_id' => 'order_one', 'company_uuid' => 'company-1', 'payload_uuid' => 'payload-1', 'order_config_uuid' => 'config-1', 'tracking_number_uuid' => 'tn-1', 'driver_assigned_uuid' => 'driver-1', 'status' => 'started', 'started' => 1]);
        covOrders_insert('orders', ['uuid' => 'order-done', 'public_id' => 'order_done', 'company_uuid' => 'company-1', 'payload_uuid' => 'payload-1', 'order_config_uuid' => 'config-1', 'driver_assigned_uuid' => 'driver-1', 'status' => 'completed']);
        covOrders_insert('orders', ['uuid' => 'order-expired', 'public_id' => 'order_expired', 'company_uuid' => 'company-1', 'payload_uuid' => 'payload-1', 'order_config_uuid' => 'config-1', 'driver_assigned_uuid' => 'driver-1', 'status' => 'expired']);
        // What happened last on the order: nothing written down may be before it.
        covOrders_insert('tracking_statuses', ['uuid' => 'ts-1', 'public_id' => 'ts_one', 'company_uuid' => 'company-1', 'tracking_number_uuid' => 'tn-1', 'code' => 'STARTED', 'status' => 'Order started', 'created_at' => now()->subHour()->toDateTimeString()]);
        session(['user' => 'user-1']);
    }

    function covAttemptRecord_send(string $id, array $input = []): array
    {
        $response = (new DeliveryAttemptController())->record($id, Request::create('/', 'POST', $input));

        return [$response->getStatusCode(), json_decode($response->getContent(), true)];
    }
}

test('a failed delivery called in to dispatch is refused for nobody signed in, an order not there or finished, no reason, or a time it cannot be', function () {
    covAttemptRecord_world();

    session(['user' => null]);
    expect(covAttemptRecord_send('order_one', ['reason' => 'not_home']))->toBe([403, ['errors' => ['You are not allowed to change this order.']]]);

    session(['user' => 'user-1']);
    expect(covAttemptRecord_send('order_missing', ['reason' => 'not_home']))->toBe([404, ['errors' => ['Order not found for this organization.']]])
        ->and(covAttemptRecord_send('order_done', ['reason' => 'not_home']))->toBe([422, ['errors' => ['This order has already finished.']]])
        // Not among the attempt's finished statuses, but over all the same.
        ->and(covAttemptRecord_send('order_expired', ['reason' => 'not_home']))->toBe([422, ['errors' => ['This order has already finished.']]])
        ->and(covAttemptRecord_send('order_one', ['reason' => 'bored']))->toBe([422, ['errors' => ['Say why it could not be delivered.']]])
        ->and(covAttemptRecord_send('order_one'))->toBe([422, ['errors' => ['Say why it could not be delivered.']]])
        ->and(covAttemptRecord_send('order_one', ['reason' => 'not_home', 'occurred_at' => now()->addHour()->toISOString()]))->toBe([422, ['errors' => ['It cannot have happened yet.']]])
        ->and(covAttemptRecord_send('order_one', ['reason' => 'not_home', 'occurred_at' => now()->subDay()->toISOString()]))->toBe([422, ['errors' => ['It must be after the last update.']]])
        ->and(covAttemptRecord_send('order_one', ['reason' => 'not_home', 'occurred_at' => 'teatime']))->toBe([422, ['errors' => ['That is not a time.']]])
        ->and(DeliveryAttempt::query()->count())->toBe(0);
});

test('a failed delivery called in to dispatch is written down for the driver, at the time given, and waits for dispatch\'s answer', function () {
    covAttemptRecord_world();
    $at = now()->subMinutes(10)->startOfSecond();

    [$status, $body] = covAttemptRecord_send('order_one', ['reason' => 'not_home', 'note' => 'Rang twice', 'occurred_at' => $at->toISOString()]);
    $attempt         = DeliveryAttempt::where('order_uuid', 'order-1')->first();

    expect($status)->toBe(200)
        ->and($body['attempts'])->toHaveCount(1)
        ->and($body['attempts'][0]['id'])->toBe($attempt->public_id)
        ->and($body['attempts'][0]['status'])->toBe('awaiting_dispatch')
        ->and($body['reasons'])->toHaveKey('not_home')
        ->and($attempt->driver_uuid)->toBe('driver-1')
        ->and($attempt->reason)->toBe('not_home')
        ->and($attempt->note)->toBe('Rang twice')
        ->and($attempt->number)->toBe(1)
        ->and($attempt->decide_by)->not->toBeNull()
        ->and(Order::where('uuid', 'order-1')->value('status'))->toBe('attempt_failed');

    // The order's history has the attempt at the time the dispatcher gave.
    $written = Illuminate\Database\Eloquent\Model::resolveConnection()->table('tracking_statuses')->where('tracking_number_uuid', 'tn-1')->where('code', 'ATTEMPT_FAILED')->first();
    expect($written)->not->toBeNull()
        ->and($written->created_at)->toBe($at->toDateTimeString());
});
