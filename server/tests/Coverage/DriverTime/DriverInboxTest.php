<?php

require_once __DIR__ . '/CovDriverTimeHarness.php';

use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Support\DriverInbox;
use Fleetbase\Models\Notification as StoredNotification;
use Fleetbase\Models\ScheduleItem;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;

afterEach(fn () => covDriverTime_Db::reset());

if (!class_exists('covDriverTime_InboxNotification')) {
    /** A driver notification shaped the way the real ones are: public title, message and data. */
    #[AllowDynamicProperties]
    class covDriverTime_InboxNotification extends Notification
    {
        public function __construct(array $properties = [])
        {
            foreach ($properties as $key => $value) {
                $this->{$key} = $value;
            }
        }
    }

    /** A notification that keeps its data only in toArray(). */
    class covDriverTime_ArrayNotification extends Notification
    {
        public function __construct(public $array = [], public bool $throws = false)
        {
        }

        public function toArray($notifiable)
        {
            if ($this->throws) {
                throw new RuntimeException('no array today');
            }

            return $this->array;
        }
    }

    /** A notification with a typed order on it, the way order notifications carry one. */
    class covDriverTime_OrderNotification extends Notification
    {
        public array $data = ['type' => 'order_updated'];

        public function __construct(public $order)
        {
        }
    }

    /** A shift notification carrying the shift it is about. */
    class covDriverTime_ShiftNotification extends Notification
    {
        public function __construct(public array $data, public $scheduleItem = null)
        {
        }
    }
}

if (!function_exists('covDriverTime_inboxWorld')) {
    function covDriverTime_inboxWorld(): Driver
    {
        covDriverTime_Db::boot();
        Carbon::setTestNow(Carbon::parse('2026-06-03 10:00:00'));
        $driver = covDriverTime_Db::seedDriver();

        covDriverTime_Db::insert('places', ['uuid' => 'place-a', 'name' => 'Warehouse A']);
        covDriverTime_Db::insert('places', ['uuid' => 'place-b', 'name' => '', 'street1' => '1 High Street']);
        covDriverTime_Db::insert('payloads', ['uuid' => 'payload-1', 'pickup_uuid' => 'place-a', 'dropoff_uuid' => 'place-b']);
        covDriverTime_Db::insert('payloads', ['uuid' => 'payload-2', 'pickup_uuid' => 'place-a']);
        covDriverTime_Db::insert('waypoints', ['uuid' => 'wp-1', 'payload_uuid' => 'payload-2', 'place_uuid' => 'place-a']);
        covDriverTime_Db::insert('waypoints', ['uuid' => 'wp-2', 'payload_uuid' => 'payload-2', 'place_uuid' => 'place-b']);
        covDriverTime_Db::insert('tracking_numbers', ['uuid' => 'tn-1', 'tracking_number' => 'TRK-001']);
        covDriverTime_Db::insert('orders', ['uuid' => 'order-1', 'public_id' => 'order_one', 'company_uuid' => 'company-1', 'payload_uuid' => 'payload-1', 'tracking_number_uuid' => 'tn-1', 'driver_assigned_uuid' => 'driver-1', 'status' => 'dispatched', 'scheduled_at' => '2026-06-03 14:00:00']);
        covDriverTime_Db::insert('orders', ['uuid' => 'order-2', 'public_id' => 'order_two', 'company_uuid' => 'company-1', 'payload_uuid' => 'payload-2', 'driver_assigned_uuid' => 'driver-1', 'status' => 'started']);
        covDriverTime_Db::insert('orders', ['uuid' => 'order-3', 'public_id' => 'order_three', 'company_uuid' => 'company-1', 'driver_assigned_uuid' => 'driver-1', 'status' => 'canceled']);
        covDriverTime_Db::insert('orders', ['uuid' => 'order-4', 'public_id' => 'order_four', 'company_uuid' => 'company-1', 'driver_assigned_uuid' => 'driver-2', 'status' => 'started']);

        covDriverTime_Db::insert('vehicles', ['uuid' => 'vehicle-1', 'public_id' => 'vehicle_one', 'name' => 'Van 7', 'plate_number' => 'VN-7']);
        covDriverTime_Db::insert('issues', ['uuid' => 'issue-1', 'public_id' => 'issue_one', 'company_uuid' => 'company-1', 'driver_uuid' => 'driver-1', 'vehicle_uuid' => 'vehicle-1', 'title' => 'Flat tyre', 'status' => 'pending']);

        return $driver;
    }
}

test('order notifications read the order, its tracking number, route, waypoints and what changed', function () {
    $driver = covDriverTime_inboxWorld();

    $entry = DriverInbox::describe(new covDriverTime_InboxNotification([
        'title'   => '  New order  ',
        'message' => 'Pick up at Warehouse A',
        'data'    => ['type' => 'order_assigned', 'order' => 'order_one', 'changes' => ['pickup', 7, 'dropoff'], 'reason' => 'Customer asked'],
    ]), $driver);

    expect($entry)->toMatchArray([
        'kind'    => 'order',
        'event'   => 'order_assigned',
        'title'   => 'New order',
        'body'    => 'Pick up at Warehouse A',
        'subject' => ['type' => 'order', 'id' => 'order_one', 'label' => 'TRK-001', 'detail' => 'Warehouse A → 1 High Street'],
        'link'    => ['screen' => 'order', 'id' => 'order_one'],
        'meta'    => [
            'tracking_number' => 'TRK-001',
            'waypoints'       => 2,
            'pickup'          => 'Warehouse A',
            'dropoff'         => '1 High Street',
            'route'           => 'Warehouse A → 1 High Street',
            'scheduled_at'    => '2026-06-03T14:00:00+00:00',
            'changes'         => ['pickup', 'dropoff'],
            'reason'          => 'Customer asked',
        ],
    ]);

    // A completed waypoint names the waypoint from `id`, and the order from `order_id`; listed waypoints count.
    $waypoint = DriverInbox::describe(new covDriverTime_InboxNotification(['data' => ['type' => 'waypoint_completed', 'order_id' => 'order_two', 'id' => 'wp-1']]));
    expect($waypoint['kind'])->toBe('order')
        ->and($waypoint['title'])->toBeNull()
        ->and($waypoint['meta'])->toBe(['waypoints' => 2, 'pickup' => 'Warehouse A', 'route' => 'Warehouse A', 'waypoint' => 'wp-1'])
        ->and($waypoint['subject'])->toBe(['type' => 'order', 'id' => 'order_two', 'detail' => 'Warehouse A']);

    // The order named only by `id`, or only by the typed order on the notification; an order that is gone.
    $byId = DriverInbox::describe(new covDriverTime_InboxNotification(['data' => ['type' => 'order_canceled', 'id' => 'order_three', 'waypoint' => 'wp-9']]));
    expect($byId['subject'])->toBe(['type' => 'order', 'id' => 'order_three'])
        ->and($byId['meta'])->toBe(['waypoint' => 'wp-9']);

    $typed = DriverInbox::describe(new covDriverTime_OrderNotification(Order::where('uuid', 'order-2')->first()));
    expect($typed['subject']['id'])->toBe('order_two');

    $none = DriverInbox::describe(new covDriverTime_InboxNotification(['data' => ['type' => 'order_dispatched']]));
    expect($none['subject'])->toBeNull()
        ->and($none['link'])->toBeNull()
        ->and($none['meta'])->toEqual((object) []);
});

test('an order whose payload cannot be read still describes, with no details', function () {
    $driver    = covDriverTime_inboxWorld();
    $orderMeta = new ReflectionMethod(DriverInbox::class, 'orderMeta');

    $order = new class extends Order {
        public function getAttribute($key)
        {
            if ($key === 'payload') {
                throw new RuntimeException('payload unreadable');
            }

            return parent::getAttribute($key);
        }
    };

    expect($orderMeta->invoke(null, $order))->toBe([])
        ->and($orderMeta->invoke(null, null))->toBe([]);
});

test('route, issue, document, shift, message, money, vehicle and other notifications each file under their chip', function () {
    $driver = covDriverTime_inboxWorld();
    covDriverTime_Db::seedDriver(['uuid' => 'driver-x', 'public_id' => 'driver_x'], ['uuid' => 'user-x'], ['uuid' => 'company-x']);

    $route = DriverInbox::describe(new covDriverTime_InboxNotification(['data' => ['type' => 'route_change_decided', 'manifest' => 'manifest_one', 'decision' => 'declined', 'reason' => 'Keep the order', 'moved_count' => '3', 'change' => '']]));
    expect($route)->toMatchArray([
        'kind'    => 'order',
        'subject' => ['type' => 'manifest', 'id' => 'manifest_one'],
        'link'    => ['screen' => 'route', 'id' => 'manifest_one'],
        'meta'    => ['reason' => 'Keep the order', 'decision' => 'declined', 'moved_count' => 3, 'note' => 'Keep the order'],
    ]);
    $routeById = DriverInbox::describe(new covDriverTime_InboxNotification(['data' => ['type' => 'route_updated', 'id' => 'manifest_two']]));
    expect($routeById['subject'])->toBe(['type' => 'manifest', 'id' => 'manifest_two']);
    $routeNone = DriverInbox::describe(new covDriverTime_InboxNotification(['data' => ['type' => 'route_updated']]));
    expect($routeNone['subject'])->toBeNull()->and($routeNone['link'])->toBe(['screen' => 'route', 'id' => null]);

    $issue = DriverInbox::describe(new covDriverTime_InboxNotification([
        'title'   => 'Issue update · In progress',
        'message' => 'Flat tyre: "Fitter is on the way"',
        'data'    => ['type' => 'issue_updated', 'issue' => 'issue_one', 'change' => 'note', 'status' => 'in_progress', 'group' => 'in_progress', 'actor_name' => 'Pat'],
    ]));
    expect($issue)->toMatchArray([
        'kind'    => 'issue',
        'subject' => ['type' => 'issue', 'id' => 'issue_one', 'label' => 'Flat tyre', 'detail' => 'Van 7'],
        'link'    => ['screen' => 'issue', 'id' => 'issue_one'],
        'meta'    => ['heading' => 'Flat tyre', 'change' => 'note', 'status' => 'in_progress', 'group' => 'in_progress', 'actor_name' => 'Pat', 'note' => 'Fitter is on the way', 'vehicle' => 'Van 7', 'plate' => 'VN-7'],
    ]);
    $unknownIssue = DriverInbox::describe(new covDriverTime_InboxNotification(['message' => 'No quotes here', 'data' => ['type' => 'issue_updated', 'id' => 'issue_gone']]));
    expect($unknownIssue['subject'])->toBe(['type' => 'issue', 'id' => 'issue_gone'])
        ->and($unknownIssue['meta'])->toEqual((object) []);
    $noIssue = DriverInbox::describe(new covDriverTime_InboxNotification(['data' => ['type' => 'issue_updated', 'id' => 5]]));
    expect($noIssue['subject'])->toBeNull()->and($noIssue['link'])->toBeNull();

    $rejected = DriverInbox::describe(new covDriverTime_InboxNotification([
        'title'   => 'Driving licence needs another look',
        'message' => 'The photo is blurred',
        'data'    => ['type' => 'driver_document_reviewed', 'document' => 'Driving licence', 'decision' => 'rejected', 'released' => 0],
    ]), $driver);
    expect($rejected)->toMatchArray([
        'kind'    => 'document',
        'subject' => ['type' => 'document', 'id' => 'driving-licence', 'label' => 'Driving licence'],
        'link'    => ['screen' => 'documents', 'id' => null],
        'meta'    => ['document' => 'Driving licence', 'decision' => 'rejected', 'released' => false, 'note' => 'The photo is blurred', 'company' => 'Acme Haulage'],
    ]);
    $documents = DriverInbox::describe(new covDriverTime_InboxNotification(['data' => ['type' => 'document_expiring']]));
    expect($documents['subject'])->toBe(['type' => 'document', 'id' => 'documents']);

    $item       = new ScheduleItem();
    $item->meta = ['dispatch_change' => ['from_start_at' => '2026-06-03 07:00:00', 'from_end_at' => '2026-06-03 15:00:00']];
    $moved      = DriverInbox::describe(new covDriverTime_ShiftNotification(['type' => 'driver_shift_changed', 'id' => 'shift_one', 'status' => 'scheduled', 'is_new' => 0, 'start_at' => '2026-06-03 08:00:00', 'end_at' => 'not a time'], $item));
    expect($moved)->toMatchArray([
        'kind'    => 'shift',
        'subject' => ['type' => 'shift', 'id' => 'shift_one'],
        'link'    => ['screen' => 'shifts', 'id' => 'shift_one'],
        'meta'    => ['status' => 'scheduled', 'is_new' => false, 'start_at' => '2026-06-03T08:00:00+00:00', 'was_start_at' => '2026-06-03T07:00:00+00:00', 'was_end_at' => '2026-06-03T15:00:00+00:00'],
    ]);
    $alert = DriverInbox::describe(new covDriverTime_InboxNotification(['data' => ['type' => 'driver_shift_alert', 'kind' => 'break_due']]));
    expect($alert['meta'])->toBe(['alert' => 'break_due'])
        ->and($alert['subject'])->toBe(['type' => 'shift', 'id' => 'shifts'])
        ->and($alert['link'])->toBe(['screen' => 'shifts', 'id' => null]);
    $schedule = DriverInbox::describe(new covDriverTime_ShiftNotification(['type' => 'schedule_published']));
    expect($schedule['kind'])->toBe('shift');

    $message = DriverInbox::describe(new covDriverTime_InboxNotification(['body' => 'Call the office', 'data' => ['type' => 'driver_message', 'sent_by' => 'Pat']]));
    expect($message)->toMatchArray(['kind' => 'message', 'body' => 'Call the office', 'subject' => ['type' => 'message', 'id' => 'dispatch'], 'link' => ['screen' => 'message', 'id' => null], 'meta' => ['sent_by' => 'Pat']]);

    $money = DriverInbox::describe(new covDriverTime_InboxNotification(['data' => ['type' => 'cash_handover_requested', 'id' => 'handover_1', 'amount' => 4200, 'currency' => 'GBP', 'status' => ['nested'], 'due_at' => '2026-06-04']]));
    expect($money)->toMatchArray(['kind' => 'money', 'subject' => ['type' => 'money', 'id' => 'handover_1'], 'link' => ['screen' => 'money', 'id' => 'handover_1'], 'meta' => ['amount' => 4200, 'currency' => 'GBP', 'due_at' => '2026-06-04']]);

    $vehicle = DriverInbox::describe(new covDriverTime_InboxNotification(['data' => ['type' => 'work_order_assigned', 'id' => 'work_order_1']]));
    expect($vehicle['link'])->toBe(['screen' => 'vehicle', 'id' => 'work_order_1']);

    $other = DriverInbox::describe(new covDriverTime_InboxNotification(['data' => ['type' => 'something_new', 'title' => 'Hello', 'body' => 'From data']]));
    expect($other)->toMatchArray(['kind' => 'other', 'title' => 'Hello', 'body' => 'From data', 'subject' => null, 'link' => null]);

    // Chat, offers and test pushes are not kept.
    expect(DriverInbox::describe(new covDriverTime_InboxNotification(['data' => ['type' => 'order_ping']])))->toBeNull()
        ->and(DriverInbox::describe(new covDriverTime_InboxNotification(['data' => ['type' => 'chat_message_received']])))->toBeNull();
});

test('a notification with no data property is read from toArray, its data key or the whole array, or its class name', function () {
    covDriverTime_inboxWorld();

    expect(DriverInbox::describe(new covDriverTime_ArrayNotification(['title' => 'T', 'data' => ['type' => 'payout_sent', 'id' => 'payout_1']]))['kind'])->toBe('money')
        ->and(DriverInbox::describe(new covDriverTime_ArrayNotification(['type' => 'vehicle_assigned', 'id' => 'vehicle_one']))['link'])->toBe(['screen' => 'vehicle', 'id' => 'vehicle_one'])
        ->and(DriverInbox::describe(new covDriverTime_ArrayNotification('not an array'))['event'])->toBe('cov_driver_time__array_notification')
        ->and(DriverInbox::describe(new covDriverTime_ArrayNotification([], true))['kind'])->toBe('other');
});

test('the chip for each kind of event', function () {
    expect(DriverInbox::kindOf('issue_created'))->toBe('issue')
        ->and(DriverInbox::kindOf('driver_document_reviewed'))->toBe('document')
        ->and(DriverInbox::kindOf('document_expiring'))->toBe('document')
        ->and(DriverInbox::kindOf('driver_shift_changed'))->toBe('shift')
        ->and(DriverInbox::kindOf('schedule_published'))->toBe('shift')
        ->and(DriverInbox::kindOf('driver_message'))->toBe('message')
        ->and(DriverInbox::kindOf('cash_collected'))->toBe('money')
        ->and(DriverInbox::kindOf('handover_due'))->toBe('money')
        ->and(DriverInbox::kindOf('hand_over_due'))->toBe('money')
        ->and(DriverInbox::kindOf('earnings_ready'))->toBe('money')
        ->and(DriverInbox::kindOf('payout_sent'))->toBe('money')
        ->and(DriverInbox::kindOf('work_order_assigned'))->toBe('vehicle')
        ->and(DriverInbox::kindOf('vehicle_assigned'))->toBe('vehicle')
        ->and(DriverInbox::kindOf('maintenance_due'))->toBe('vehicle')
        ->and(DriverInbox::kindOf('route_updated'))->toBe('order')
        ->and(DriverInbox::kindOf('order_assigned'))->toBe('order')
        ->and(DriverInbox::kindOf('waypoint_completed'))->toBe('order')
        ->and(DriverInbox::kindOf('proof_requested', ['order' => 'order_one']))->toBe('order')
        ->and(DriverInbox::kindOf('proof_requested', ['id' => 'order_two']))->toBe('order')
        ->and(DriverInbox::kindOf('anything'))->toBe('other');
});

test('storing keeps a notification once, lists it, counts it unread, and tells the app', function () {
    $driver = covDriverTime_inboxWorld();

    $first = DriverInbox::store($driver, new covDriverTime_InboxNotification(['id' => 'note-1', 'title' => 'New order', 'data' => ['type' => 'order_assigned', 'order' => 'order_one']]));
    expect($first)->toBeInstanceOf(StoredNotification::class)
        ->and($first->id)->toBe('note-1')
        ->and($first->notifiable_id)->toBe('driver-1')
        ->and($first->type)->toBe(covDriverTime_InboxNotification::class);

    // Sent again (a retried job): the row already kept is returned.
    $again = DriverInbox::store($driver, new covDriverTime_InboxNotification(['id' => 'note-1', 'title' => 'Changed', 'data' => ['type' => 'order_assigned']]));
    expect($again->id)->toBe('note-1')
        ->and(StoredNotification::query()->count())->toBe(1);

    // No id of its own: one is made. Chat is not kept.
    Carbon::setTestNow(Carbon::parse('2026-06-03 10:05:00'));
    $made = DriverInbox::store($driver, new covDriverTime_InboxNotification(['title' => 'Shift moved', 'data' => ['type' => 'driver_shift_changed', 'id' => 'shift_one']]));
    expect($made->id)->toMatch('/^[0-9a-f-]{36}$/')
        ->and(DriverInbox::store($driver, new covDriverTime_InboxNotification(['data' => ['type' => 'chat_message_received']])))->toBeNull()
        ->and(StoredNotification::query()->count())->toBe(2);

    expect(DriverInbox::unread($driver))->toBe([
        'total'   => 2,
        'by_kind' => ['order' => 1, 'issue' => 0, 'document' => 0, 'shift' => 1, 'message' => 0, 'money' => 0, 'vehicle' => 0, 'other' => 0],
    ]);

    // A row of a kind the app does not know counts under other.
    covDriverTime_Db::insert('notifications', ['id' => 'note-odd', 'notifiable_type' => $driver->getMorphClass(), 'notifiable_id' => 'driver-1', 'data' => json_encode(['kind' => 'weather']), 'created_at' => '2026-06-03 09:00:00']);
    expect(DriverInbox::unread($driver)['by_kind']['other'])->toBe(1);

    $rows = DriverInbox::query($driver)->get();
    expect($rows->pluck('id')->all())->toBe([$made->id, 'note-1', 'note-odd']);
});

test('a row reads as the app shows it, and opens only while the order is still the driver\'s', function () {
    $driver = covDriverTime_inboxWorld();

    $row = new StoredNotification();
    $row->forceFill([
        'id'         => 'note-1',
        'data'       => json_encode(['kind' => 'order', 'event' => 'order_assigned', 'title' => 'New order', 'body' => 'Go', 'subject' => ['type' => 'order', 'id' => 'order_one'], 'link' => ['screen' => 'order', 'id' => 'order_one'], 'meta' => ['tracking_number' => 'TRK-001']]),
        'read_at'    => '2026-06-03 09:30:00',
        'created_at' => '2026-06-03 09:00:00',
    ]);

    $own = DriverInbox::ownOrders($driver, ['order_one', 'order_two', 'order_three', 'order_four', 7, 'order_one']);
    expect($own)->toBe(['order_one' => true, 'order_two' => true])
        ->and(DriverInbox::ownOrders($driver, [null, 3]))->toBe([]);

    expect(DriverInbox::present($row, $own))->toEqual([
        'id'         => 'note-1',
        'kind'       => 'order',
        'event'      => 'order_assigned',
        'title'      => 'New order',
        'body'       => 'Go',
        'subject'    => ['type' => 'order', 'id' => 'order_one'],
        'link'       => ['screen' => 'order', 'id' => 'order_one'],
        'openable'   => true,
        'meta'       => (object) ['tracking_number' => 'TRK-001'],
        'read'       => true,
        'read_at'    => '2026-06-03T09:30:00+00:00',
        'created_at' => '2026-06-03T09:00:00+00:00',
    ]);

    // Taken off the driver: it reads, it does not open.
    $closed = DriverInbox::present($row, []);
    expect($closed['link'])->toBeNull()->and($closed['openable'])->toBeFalse();

    // Nothing stored but an id.
    $bare = new StoredNotification();
    $bare->forceFill(['id' => 'note-2', 'data' => 'not json']);
    expect(DriverInbox::present($bare))->toMatchArray(['kind' => 'other', 'link' => null, 'openable' => false, 'read' => false, 'read_at' => null, 'created_at' => null]);
});

test('rows older than thirty days are pruned, and pruning or a broken table never throws', function () {
    $driver = covDriverTime_inboxWorld();
    $type   = $driver->getMorphClass();
    covDriverTime_Db::insert('notifications', ['id' => 'old', 'notifiable_type' => $type, 'notifiable_id' => 'driver-1', 'data' => '{}', 'created_at' => '2026-04-01 00:00:00']);
    covDriverTime_Db::insert('notifications', ['id' => 'new', 'notifiable_type' => $type, 'notifiable_id' => 'driver-1', 'data' => '{}', 'created_at' => '2026-06-01 00:00:00']);
    covDriverTime_Db::insert('notifications', ['id' => 'theirs', 'notifiable_type' => $type, 'notifiable_id' => 'driver-2', 'data' => '{}', 'created_at' => '2026-04-01 00:00:00']);

    DriverInbox::prune($driver);
    expect(StoredNotification::orderBy('id')->pluck('id')->all())->toBe(['new', 'theirs']);

    covDriverTime_Db::$connection->getSchemaBuilder()->drop('notifications');
    DriverInbox::prune($driver);

    $row = DriverInbox::store($driver, new covDriverTime_InboxNotification(['data' => ['type' => 'order_assigned']]));
    expect($row)->toBeNull()
        ->and(covDriverTime_Db::$reported)->not->toBeEmpty();

    // Telling the app fails quietly too.
    $stored = new StoredNotification();
    $stored->forceFill(['id' => 'x', 'data' => ['kind' => 'order']]);
    DriverInbox::announce($driver, $stored);
});

test('an issue note is read from inside its quotes', function () {
    $quotedNote = new ReflectionMethod(DriverInbox::class, 'quotedNote');

    expect($quotedNote->invoke(null, 'Flat tyre: "On my way"', 'Flat tyre'))->toBe('On my way')
        ->and($quotedNote->invoke(null, 'Flat tyre: now resolved.', 'Flat tyre'))->toBeNull()
        ->and($quotedNote->invoke(null, null, null))->toBeNull();
});
