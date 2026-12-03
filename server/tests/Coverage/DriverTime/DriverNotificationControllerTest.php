<?php

require_once __DIR__ . '/CovDriverTimeHarness.php';

use Fleetbase\FleetOps\Http\Controllers\Api\v1\DriverNotificationController;
use Fleetbase\FleetOps\Http\Controllers\Api\v1\DriverNotificationPreferenceController;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

afterEach(fn () => covDriverTime_Db::reset());

if (!function_exists('covDriverTime_bellWorld')) {
    /** Driver one's list: two order rows (one order still theirs), a shift, a message, and a row too old to keep. */
    function covDriverTime_bellWorld(): DriverNotificationController
    {
        covDriverTime_Db::boot();
        Carbon::setTestNow(Carbon::parse('2026-06-03 10:00:00'));
        $driver = covDriverTime_Db::seedDriver();
        // Booting the order model maps the driver's morph name, which the rows are filed under.
        new Fleetbase\FleetOps\Models\Order();
        covDriverTime_Db::insert('orders', ['uuid' => 'order-1', 'public_id' => 'order_mine', 'company_uuid' => 'company-1', 'driver_assigned_uuid' => 'driver-1', 'status' => 'dispatched']);
        covDriverTime_Db::insert('orders', ['uuid' => 'order-2', 'public_id' => 'order_gone', 'company_uuid' => 'company-1', 'driver_assigned_uuid' => 'driver-1', 'status' => 'canceled']);

        $row = fn (string $id, array $data, string $at, ?string $read = null, string $driverUuid = 'driver-1') => covDriverTime_Db::insert('notifications', [
            'id'              => $id,
            'type'            => 'Test',
            'notifiable_type' => $driver->getMorphClass(),
            'notifiable_id'   => $driverUuid,
            'data'            => json_encode($data),
            'read_at'         => $read,
            'created_at'      => $at,
            'updated_at'      => $at,
        ]);
        $row('n-order', ['kind' => 'order', 'event' => 'order.assigned', 'title' => 'New order', 'subject' => ['type' => 'order', 'id' => 'order_mine'], 'link' => 'navigator://orders/order_mine'], '2026-06-03 09:00:00');
        $row('n-gone', ['kind' => 'order', 'title' => 'Order canceled', 'subject' => ['type' => 'order', 'id' => 'order_gone'], 'link' => 'navigator://orders/order_gone'], '2026-06-03 08:00:00');
        $row('n-shift', ['kind' => 'shift', 'title' => 'Shift moved', 'subject' => ['type' => 'shift', 'id' => 'shift_one']], '2026-06-02 08:00:00', '2026-06-02 09:00:00');
        $row('n-message', ['kind' => 'message', 'title' => 'Dispatch wrote'], '2026-06-01 08:00:00');
        $row('n-old', ['kind' => 'message', 'title' => 'Last month'], '2026-04-01 08:00:00');
        $row('n-other', ['kind' => 'order', 'title' => 'Not yours'], '2026-06-03 09:30:00', null, 'driver-2');

        return new DriverNotificationController();
    }
}

test('every endpoint answers 404 for a driver that is not found', function () {
    $controller = covDriverTime_bellWorld();
    $request    = new Request(['all' => true]);

    foreach ([
        $controller->index('driver_none', $request),
        $controller->read('driver_none', $request),
        $controller->unread('driver_none', $request),
        $controller->clear('driver_none', $request),
        $controller->destroy('driver_none', 'n-order'),
        (new DriverNotificationPreferenceController())->show('driver_none'),
        (new DriverNotificationPreferenceController())->update('driver_none', $request),
    ] as $response) {
        expect($response->getStatusCode())->toBe(404)
            ->and($response->getData(true)['error'])->toBe('Driver resource not found.');
    }
});

test('the list is newest first, pages, filters by kind and unread, and opens only orders still the driver\'s', function () {
    $controller = covDriverTime_bellWorld();

    $all = $controller->index('driver_one', new Request())->getData(true);
    expect(array_column($all['data'], 'id'))->toBe(['n-order', 'n-gone', 'n-shift', 'n-message'])
        ->and($all['data'][0])->toMatchArray(['kind' => 'order', 'event' => 'order.assigned', 'link' => 'navigator://orders/order_mine', 'openable' => true, 'read' => false])
        ->and($all['data'][1])->toMatchArray(['link' => null, 'openable' => false])
        ->and($all['data'][2])->toMatchArray(['read' => true, 'read_at' => '2026-06-02T09:00:00+00:00', 'openable' => false])
        ->and($all['meta'])->toMatchArray(['unread' => 3, 'total' => 4, 'page' => 1, 'limit' => 50, 'has_more' => false, 'keep_days' => 30, 'as_of' => '2026-06-03T10:00:00+00:00'])
        ->and($all['meta']['unread_by_kind'])->toMatchArray(['order' => 2, 'message' => 1, 'shift' => 0])
        // The row past the keeping time is gone from the table.
        ->and(covDriverTime_Db::$connection->table('notifications')->where('id', 'n-old')->count())->toBe(0);

    $paged = $controller->index('driver_one', new Request(['limit' => 1, 'page' => 2]))->getData(true);
    expect(array_column($paged['data'], 'id'))->toBe(['n-gone'])
        ->and($paged['meta'])->toMatchArray(['page' => 2, 'limit' => 1, 'has_more' => true]);

    $clamped = $controller->index('driver_one', new Request(['limit' => 500, 'page' => -3]))->getData(true);
    expect($clamped['meta'])->toMatchArray(['page' => 1, 'limit' => 100]);

    $orders = $controller->index('driver_one', new Request(['kind' => 'order', 'unread' => '1']))->getData(true);
    expect(array_column($orders['data'], 'id'))->toBe(['n-order', 'n-gone'])
        ->and(array_column($controller->index('driver_one', new Request(['kind' => 'nonsense']))->getData(true)['data'], 'id'))->toHaveCount(4);
});

test('marking read takes ids, a subject, a kind or all, and needs one of them', function () {
    $controller = covDriverTime_bellWorld();

    $none = $controller->read('driver_one', new Request(['kind' => 'nonsense']));
    expect($none->getStatusCode())->toBe(422)
        ->and($none->getData(true)['error'])->toBe('Say which to mark read: ids, subject, kind or all.');

    $byId = $controller->read('driver_one', new Request(['ids' => 'n-order,,n-other']))->getData(true);
    expect($byId)->toMatchArray(['marked' => 1, 'ids' => ['n-order']])
        ->and($byId['meta']['unread'])->toBe(2);

    $bySubject = $controller->read('driver_one', new Request(['subject' => 'order_gone']))->getData(true);
    expect($bySubject['ids'])->toBe(['n-gone']);

    $byKind = $controller->read('driver_one', new Request(['kind' => 'message']))->getData(true);
    expect($byKind['ids'])->toBe(['n-message'])
        ->and($byKind['meta']['unread'])->toBe(0);

    $nothingLeft = $controller->read('driver_one', new Request(['all' => true]))->getData(true);
    expect($nothingLeft)->toMatchArray(['marked' => 0, 'ids' => []])
        ->and(covDriverTime_Db::$connection->table('notifications')->where('id', 'n-other')->value('read_at'))->toBeNull();
});

test('marking unread needs ids, and clearing takes ids or all', function () {
    $controller = covDriverTime_bellWorld();

    expect($controller->unread('driver_one', new Request())->getData(true)['error'])->toBe('Say which to mark unread: ids.');
    $unread = $controller->unread('driver_one', new Request(['notifications' => ['n-shift', 7]]))->getData(true);
    expect($unread['marked'])->toBe(1)
        ->and($unread['meta']['unread'])->toBe(4);

    // A subject or kind is not enough to clear.
    $refused = $controller->clear('driver_one', new Request(['subject' => 'order_mine', 'kind' => 'order']));
    expect($refused->getStatusCode())->toBe(422)
        ->and($refused->getData(true)['error'])->toBe('Say which to clear: ids or all.');

    expect($controller->clear('driver_one', new Request(['ids' => ['n-shift']]))->getData(true)['cleared'])->toBe(1)
        ->and($controller->destroy('driver_one', 'n-order')->getData(true)['cleared'])->toBe(1)
        // Already gone: nothing to clear, and not an error.
        ->and($controller->destroy('driver_one', 'n-order')->getData(true)['cleared'])->toBe(0)
        ->and($controller->destroy('driver_one', 'n-other')->getData(true)['cleared'])->toBe(0);

    $cleared = $controller->clear('driver_one', new Request(['all' => true]))->getData(true);
    expect($cleared['cleared'])->toBe(2)
        ->and($cleared['meta']['unread'])->toBe(0)
        ->and(covDriverTime_Db::$connection->table('notifications')->orderBy('id')->pluck('id')->all())->toBe(['n-old', 'n-other']);
});

test('a driver\'s notification preferences are read and changed one kind at a time', function () {
    covDriverTime_Db::boot();
    covDriverTime_Db::seedDriver();
    covDriverTime_Db::insert('drivers', ['uuid' => 'driver-9', 'public_id' => 'driver_nouser', 'company_uuid' => 'company-1']);
    $controller = new DriverNotificationPreferenceController();

    expect($controller->show('driver_one')->getData(true)['preferences'])->toBe(['new_work' => true, 'order_changes' => true, 'messages' => true, 'offers' => true])
        ->and($controller->show('driver_nouser')->getStatusCode())->toBe(404);

    $empty = $controller->update('driver_one', new Request(['colour' => 'blue']));
    expect($empty->getStatusCode())->toBe(422)
        ->and($empty->getData(true)['error'])->toBe('Send at least one of: new_work, order_changes, messages, offers.');

    expect($controller->update('driver_one', new Request(['messages' => 'false']))->getData(true)['preferences'])->toMatchArray(['messages' => false, 'offers' => true])
        ->and($controller->update('driver_one', new Request(['preferences' => ['offers' => 0]]))->getData(true)['preferences'])->toMatchArray(['messages' => false, 'offers' => false])
        ->and(json_decode(covDriverTime_Db::$connection->table('users')->where('uuid', 'user-1')->value('meta'), true)['notification_preferences']['offers'])->toBeFalse();
});
