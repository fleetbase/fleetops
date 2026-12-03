<?php

require_once __DIR__ . '/covOrdersHarness.php';

use Fleetbase\FleetOps\Http\Controllers\Api\v1\DeliveryAttemptController;
use Fleetbase\FleetOps\Models\DeliveryAttempt;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Support\NavigatorSettings;
use Fleetbase\Models\Setting;
use Illuminate\Http\Request;

if (!function_exists('covOrders_adWorld')) {
    /** An order on its way to a drop-off, with its driver, and attempts already on it. */
    function covOrders_adWorld(array $settings = []): object
    {
        // What the order resource reads besides the order's own tables.
        covOrders_db([
            'comments' => ['subject_uuid', 'subject_type', 'parent_comment_uuid', 'author_uuid', 'content'],
        ]);
        covOrders_insert('users', ['uuid' => 'user-driver', 'public_id' => 'user_driver', 'company_uuid' => 'company-1', 'name' => 'Dee Driver', 'type' => 'driver']);
        covOrders_insert('users', ['uuid' => 'user-other', 'public_id' => 'user_other', 'company_uuid' => 'company-1', 'name' => 'Oli Other', 'type' => 'driver']);
        covOrders_insert('drivers', ['uuid' => 'driver-1', 'public_id' => 'driver_one', 'company_uuid' => 'company-1', 'user_uuid' => 'user-driver']);
        covOrders_insert('drivers', ['uuid' => 'driver-2', 'public_id' => 'driver_two', 'company_uuid' => 'company-1', 'user_uuid' => 'user-other']);
        covOrders_place(['uuid' => 'pickup', 'public_id' => 'place_pickup', 'company_uuid' => 'company-1', 'name' => 'Depot']);
        covOrders_place(['uuid' => 'dropoff', 'public_id' => 'place_dropoff', 'company_uuid' => 'company-1', 'name' => 'Front door']);
        covOrders_insert('payloads', ['uuid' => 'payload-1', 'public_id' => 'payload_one', 'company_uuid' => 'company-1', 'pickup_uuid' => 'pickup', 'dropoff_uuid' => 'dropoff']);
        covOrders_insert('order_configs', ['uuid' => 'config-1', 'public_id' => 'order_config_one', 'company_uuid' => 'company-1', 'name' => 'Transport', 'key' => 'transport', 'namespace' => 'system:order-config:transport', 'flow' => json_encode([
            'created'    => ['key' => 'order_created', 'code' => 'created', 'status' => 'Order created', 'activities' => ['dispatched'], 'events' => [], 'complete' => false],
            'dispatched' => ['key' => 'order_dispatched', 'code' => 'dispatched', 'status' => 'Order dispatched', 'activities' => ['started'], 'events' => [], 'complete' => false],
            'started'    => ['key' => 'order_started', 'code' => 'started', 'status' => 'Order started', 'activities' => ['completed'], 'events' => [], 'complete' => false],
            'completed'  => ['key' => 'order_completed', 'code' => 'completed', 'status' => 'Order completed', 'activities' => [], 'events' => [], 'complete' => true],
        ])]);
        covOrders_insert('orders', ['uuid' => 'order-1', 'public_id' => 'order_one', 'company_uuid' => 'company-1', 'payload_uuid' => 'payload-1', 'order_config_uuid' => 'config-1', 'driver_assigned_uuid' => 'driver-1', 'status' => 'started']);
        covOrders_insert('orders', ['uuid' => 'order-done', 'public_id' => 'order_done', 'company_uuid' => 'company-1', 'payload_uuid' => 'payload-1', 'driver_assigned_uuid' => 'driver-1', 'status' => 'completed']);
        covOrders_insert('delivery_attempts', ['uuid' => 'attempt-settled', 'public_id' => 'attempt_settled', 'company_uuid' => 'company-1', 'order_uuid' => 'order-1', 'driver_uuid' => 'driver-1', 'place_uuid' => 'dropoff', 'number' => 1, 'reason' => 'not_home', 'outcome' => 'try_later', 'status' => 'settled', 'decided_by' => 'fallback', 'occurred_at' => '2026-11-20 09:00:00', 'created_at' => '2026-11-20 09:00:00']);
        covOrders_insert('delivery_attempts', ['uuid' => 'attempt-waiting', 'public_id' => 'attempt_waiting', 'company_uuid' => 'company-1', 'order_uuid' => 'order-1', 'driver_uuid' => 'driver-1', 'place_uuid' => 'dropoff', 'number' => 2, 'reason' => 'refused', 'status' => 'awaiting_dispatch', 'occurred_at' => '2026-11-21 09:00:00', 'created_at' => '2026-11-21 09:00:00']);
        covOrders_insert('delivery_attempts', ['uuid' => 'attempt-told', 'public_id' => 'attempt_told', 'company_uuid' => 'company-1', 'order_uuid' => 'order-1', 'driver_uuid' => 'driver-2', 'place_uuid' => 'dropoff', 'number' => 3, 'reason' => 'refused', 'status' => 'awaiting_dispatch', 'instruction' => json_encode(['outcome' => 'safe_place']), 'occurred_at' => '2026-11-22 09:00:00', 'created_at' => '2026-11-22 09:00:00']);
        covOrders_insert('delivery_attempts', ['uuid' => 'attempt-theirs', 'public_id' => 'attempt_theirs', 'company_uuid' => 'company-2', 'order_uuid' => 'order-9', 'reason' => 'not_home', 'status' => 'settled', 'occurred_at' => '2026-11-22 09:00:00']);
        if ($settings) {
            Setting::withoutEvents(fn () => NavigatorSettings::save('company-1', $settings));
        }

        return (object) ['driver' => Driver::where('uuid', 'driver-1')->first(), 'other' => Driver::where('uuid', 'driver-2')->first()];
    }
}

if (!function_exists('covOrders_adRequest')) {
    /** A request to the attempts API, signed with a driver's own token or the organisation's key. */
    function covOrders_adRequest(array $input = [], ?Driver $driver = null, string $method = 'POST'): Request
    {
        $request = Request::create('/v1/delivery-attempts', $method, $input);
        $request->attributes->set('fleetops.person_token', $driver !== null);
        $request->attributes->set('fleetops.token_driver', $driver ?: false);
        app()->instance('request', $request);

        return $request;
    }
}

if (!function_exists('covOrders_adFail')) {
    function covOrders_adFail(string $id, array $input = [], ?Driver $driver = null): array
    {
        $response = (new DeliveryAttemptController())->fail($id, covOrders_adRequest($input, $driver));

        return [$response->getStatusCode(), covOrders_apiBody($response)];
    }
}

test('a failed delivery is refused for an order that is not there, not the driver\'s, or finished', function () {
    $w = covOrders_adWorld();

    expect(covOrders_adFail('order_missing'))->toBe([404, ['error' => 'Order resource not found.']])
        ->and(covOrders_adFail('order_one', [], $w->other))->toBe([403, ['error' => 'This order is not assigned to you.']])
        ->and(covOrders_adFail('order_done', [], $w->driver))->toBe([422, ['error' => 'This order has already finished.']]);
});

test('settling an attempt left to dispatch: unknown, already settled, or an outcome not allowed', function () {
    $w = covOrders_adWorld();

    expect(covOrders_adFail('order_one', ['attempt' => 'attempt_nowhere'], $w->driver))->toBe([404, ['error' => 'Delivery attempt not found on this order.']]);

    // Already settled: said as it stands.
    [$status, $body] = covOrders_adFail('order_one', ['attempt' => 'attempt_settled', 'outcome' => 'depot'], $w->driver);
    expect($status)->toBe(200)
        ->and($body['attempt']['id'])->toBe('attempt_settled')
        ->and($body['attempt']['outcome'])->toBe('try_later')
        ->and($body['order']['id'])->toBe('order_one')
        ->and(DeliveryAttempt::where('uuid', 'attempt-settled')->value('outcome'))->toBe('try_later');

    // A refused parcel is not left anywhere, unless dispatch said so.
    expect(covOrders_adFail('order_one', ['attempt' => 'attempt_waiting', 'outcome' => 'neighbour'], $w->driver))->toBe([422, ['error' => 'This parcel cannot be left with a neighbour here.']])
        ->and(covOrders_adFail('order_one', ['attempt' => 'attempt_waiting', 'outcome' => 'teleport'], $w->driver))->toBe([422, ['error' => 'outcome must be one of try_later, neighbour, safe_place, depot, reschedule.']])
        // Dispatch's instruction is the driver's to carry out, with a photo of where.
        ->and(covOrders_adFail('order_one', ['attempt' => 'attempt_told', 'outcome' => 'safe_place']))->toBe([422, ['error' => 'Take a photo of where you left it.']]);
});

test('a new failed delivery needs a reason, a call when asked for, and what happens to the parcel', function () {
    $w = covOrders_adWorld(['failedDeliveryCallFirst' => true]);

    expect(covOrders_adFail('order_one', ['reason' => 'bored'], $w->driver)[1]['error'])->toStartWith('Say why it could not be delivered: reason must be one of not_home, refused')
        ->and(covOrders_adFail('order_one', ['reason' => 'not_home'], $w->driver))->toBe([422, ['error' => 'Call the customer before leaving.']])
        ->and(covOrders_adFail('order_one', ['reason' => 'not_home', 'calls' => 'yes'], $w->driver))->toBe([422, ['error' => 'Call the customer before leaving.']])
        // Unsafe: no call needed, but still an outcome.
        ->and(covOrders_adFail('order_one', ['reason' => 'unsafe'], $w->driver))->toBe([422, ['error' => 'Choose what happens to the parcel: outcome must be one of try_later, neighbour, safe_place, depot, reschedule.']])
        ->and(covOrders_adFail('order_one', ['reason' => 'unsafe', 'ask_dispatch' => true], $w->driver))->toBe([422, ['error' => 'Your organisation does not have dispatch decide failed deliveries.']])
        ->and(covOrders_adFail('order_one', ['reason' => 'unsafe', 'outcome' => 'safe_place'], $w->driver))->toBe([422, ['error' => 'This parcel cannot be left in a safe place here.']])
        ->and(covOrders_adFail('order_one', ['reason' => 'not_home', 'calls' => [['at' => '2026-11-22 09:00']], 'outcome' => 'neighbour', 'neighbour_name' => 'Pat'], $w->driver))->toBe([422, ['error' => "Give the neighbour's name and house number."]])
        ->and(covOrders_adFail('order_one', ['reason' => 'not_home', 'calls' => [['at' => '2026-11-22 09:00']], 'outcome' => 'safe_place', 'safe_place_photos' => []], $w->driver))->toBe([422, ['error' => 'Take a photo of where you left it.']])
        ->and(DeliveryAttempt::query()->count())->toBe(4);
});

test('the parcel that went back to the depot: refused when it is not on its way back', function () {
    $w          = covOrders_adWorld();
    $controller = new DeliveryAttemptController();

    $answer = fn (string $id, ?Driver $driver = null) => (fn ($r) => [$r->getStatusCode(), covOrders_apiBody($r)])($controller->returned($id, covOrders_adRequest([], $driver)));

    expect($answer('order_missing'))->toBe([404, ['error' => 'Order resource not found.']])
        ->and($answer('order_one', $w->other))->toBe([403, ['error' => 'This order is not assigned to you.']])
        ->and($answer('order_one', $w->driver))->toBe([422, ['error' => 'This order has no parcel on its way back to the depot.']]);
});

test('attempts across the organisation, filtered, and one by its id', function () {
    covOrders_adWorld();
    $controller = new DeliveryAttemptController();
    $ids        = fn (array $input) => $controller->query(covOrders_adRequest($input, null, 'GET'))->collection->map(fn ($resource) => $resource->resource->public_id)->all();

    expect($ids([]))->toBe(['attempt_told', 'attempt_waiting', 'attempt_settled'])
        ->and($ids(['order' => 'order_one', 'limit' => 2]))->toBe(['attempt_told', 'attempt_waiting'])
        ->and($ids(['order' => 'order_nowhere']))->toBe([])
        ->and($ids(['driver' => 'driver_two']))->toBe(['attempt_told'])
        ->and($ids(['driver' => 'driver_nobody']))->toBe([])
        ->and($ids(['reason' => 'not_home']))->toBe(['attempt_settled'])
        ->and($ids(['outcome' => 'try_later', 'status' => 'settled']))->toBe(['attempt_settled'])
        ->and($ids(['from' => '2026-11-21', 'to' => '2026-11-21']))->toBe(['attempt_waiting'])
        ->and($ids(['limit' => 0]))->toBe(['attempt_told'])
        ->and(covOrders_Page::$lastPerPage)->toBe(1)
        ->and($ids(['limit' => 500]))->toHaveCount(3)
        ->and(covOrders_Page::$lastPerPage)->toBe(100);

    $found = $controller->find('attempt_waiting');
    expect($found->resource->uuid)->toBe('attempt-waiting')
        ->and($found->toArray(Request::create('/'))['reason_label'])->toBe('Refused');

    $missing = $controller->find('attempt_theirs');
    expect([$missing->getStatusCode(), covOrders_apiBody($missing)])->toBe([404, ['error' => 'Delivery attempt resource not found.']]);
});

test('a failed delivery left to dispatch is recorded, waits, and is announced', function () {
    $w = covOrders_adWorld(['failedDeliveryDispatchDecides' => true, 'failedDeliveryDecideMinutes' => 10]);

    [$status, $body] = covOrders_adFail('order_one', ['reason' => 'not_home', 'note' => 'Nobody in', 'ask_dispatch' => true], $w->driver);

    $attempt = DeliveryAttempt::where('note', 'Nobody in')->first();
    expect($status)->toBe(200)
        ->and($body['attempt']['id'])->toBe($attempt->public_id)
        ->and($body['attempt']['status'])->toBe('awaiting_dispatch')
        ->and($body['attempt']['note'])->toBe('Nobody in')
        ->and($attempt->driver_uuid)->toBe('driver-1')
        ->and($attempt->number)->toBe(4)
        ->and($attempt->decide_by)->not->toBeNull()
        ->and(Order::where('uuid', 'order-1')->value('status'))->toBe('attempt_failed');
});

test('a failed delivery the driver settles at once, and one left to dispatch the driver settles later', function () {
    $w = covOrders_adWorld();

    [$status, $body] = covOrders_adFail('order_one', ['reason' => 'not_home', 'outcome' => 'try_later'], $w->driver);
    expect($status)->toBe(200)
        ->and($body['attempt']['outcome'])->toBe('try_later')
        ->and($body['attempt']['decided_by'])->toBe('driver');

    [$status, $body] = covOrders_adFail('order_one', ['attempt' => 'attempt_waiting', 'outcome' => 'depot'], $w->driver);
    expect($status)->toBe(200)
        ->and($body['attempt']['id'])->toBe('attempt_waiting')
        ->and($body['attempt']['outcome'])->toBe('depot')
        ->and(DeliveryAttempt::where('uuid', 'attempt-waiting')->value('decided_by'))->toBe('driver');

    // The parcel handed in at the depot.
    $response = (new DeliveryAttemptController())->returned('order_one', covOrders_adRequest([], $w->driver));
    $body     = covOrders_apiBody($response);
    expect($response->getStatusCode())->toBe(200)
        ->and($body['attempt']['id'])->toBe('attempt_waiting')
        ->and($body['attempt']['status'])->toBe('returned');
});
