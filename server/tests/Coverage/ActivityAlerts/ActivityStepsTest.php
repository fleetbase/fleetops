<?php

require_once __DIR__ . '/../OrdersDelivery/covOrdersHarness.php';

use Fleetbase\FleetOps\Flow\Activity;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\OrderConfig;
use Fleetbase\FleetOps\Notifications\OrderChanged;
use Fleetbase\FleetOps\Notifications\OrderCompleted;
use Fleetbase\FleetOps\Support\ActivitySteps;
use Fleetbase\Models\Comment;
use Illuminate\Support\Str;

if (!class_exists('covActivity_Log', false)) {
    /** A logger that keeps the warnings it was given. */
    class covActivity_Log extends Psr\Log\AbstractLogger
    {
        public array $records = [];

        public function log($level, string|Stringable $message, array $context = []): void
        {
            $this->records[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
        }

        public function channel(?string $name = null): self
        {
            return $this;
        }
    }
}

if (!function_exists('covActivity_world')) {
    /**
     * A started order with two stops of its own (waypoint markers, each with a tracking number),
     * its driver Dee and its customer Cara, on the four-step transport flow.
     */
    function covActivity_world(array $order = []): Order
    {
        covOrders_db([
            'comments' => ['subject_uuid', 'subject_type', 'parent_comment_uuid', 'author_uuid', 'content'],
        ]);
        $log = new covActivity_Log();
        app()->instance('log', $log);
        Illuminate\Support\Facades\Log::clearResolvedInstance('log');

        covOrders_insert('users', ['uuid' => 'user-driver', 'public_id' => 'user_driver', 'company_uuid' => 'company-1', 'name' => 'Dee Driver', 'type' => 'driver']);
        covOrders_insert('users', ['uuid' => 'user-1', 'public_id' => 'user_one', 'company_uuid' => 'company-1', 'name' => 'Dana Dispatch', 'type' => 'admin']);
        covOrders_insert('drivers', ['uuid' => 'driver-1', 'public_id' => 'driver_one', 'company_uuid' => 'company-1', 'user_uuid' => 'user-driver']);
        covOrders_insert('contacts', ['uuid' => 'contact-1', 'public_id' => 'contact_one', 'company_uuid' => 'company-1', 'name' => 'Cara Customer']);
        covOrders_place(['uuid' => 'place-1', 'public_id' => 'place_one', 'name' => 'First Stop', 'location' => new Fleetbase\LaravelMysqlSpatial\Types\Point(1.30, 103.80)]);
        covOrders_place(['uuid' => 'place-2', 'public_id' => 'place_two', 'name' => null, 'street1' => '2 Second Street', 'location' => new Fleetbase\LaravelMysqlSpatial\Types\Point(1.31, 103.81)]);
        covOrders_insert('payloads', ['uuid' => 'payload-1', 'public_id' => 'payload_one', 'company_uuid' => 'company-1', 'current_waypoint_uuid' => 'place-1']);
        covOrders_insert('tracking_numbers', ['uuid' => 'tn-order', 'public_id' => 'tn_order', 'company_uuid' => 'company-1', 'tracking_number' => 'TRK-ORDER']);
        covOrders_insert('tracking_numbers', ['uuid' => 'tn-w1', 'public_id' => 'tn_w1', 'company_uuid' => 'company-1', 'tracking_number' => 'TRK-W1']);
        covOrders_insert('tracking_numbers', ['uuid' => 'tn-w2', 'public_id' => 'tn_w2', 'company_uuid' => 'company-1', 'tracking_number' => 'TRK-W2']);
        covOrders_insert('waypoints', ['uuid' => 'wp-1', 'public_id' => 'waypoint_one', 'company_uuid' => 'company-1', 'payload_uuid' => 'payload-1', 'place_uuid' => 'place-1', 'tracking_number_uuid' => 'tn-w1', 'order' => 0]);
        covOrders_insert('waypoints', ['uuid' => 'wp-2', 'public_id' => 'waypoint_two', 'company_uuid' => 'company-1', 'payload_uuid' => 'payload-1', 'place_uuid' => 'place-2', 'tracking_number_uuid' => 'tn-w2', 'order' => 1]);
        covOrders_insert('entities', ['uuid' => 'entity-1', 'public_id' => 'entity_one', 'company_uuid' => 'company-1', 'payload_uuid' => 'payload-1', 'destination_uuid' => 'place-1', 'name' => 'Box A']);
        covOrders_insert('entities', ['uuid' => 'entity-2', 'public_id' => 'entity_two', 'company_uuid' => 'company-1', 'payload_uuid' => 'payload-1', 'destination_uuid' => 'place-2', 'name' => 'Box B']);
        covOrders_insert('entities', ['uuid' => 'entity-3', 'public_id' => 'entity_three', 'company_uuid' => 'company-1', 'payload_uuid' => 'payload-1', 'destination_uuid' => 'place-2', 'name' => 'Box C']);
        covOrders_insert('order_configs', ['uuid' => 'config-1', 'public_id' => 'order_config_one', 'company_uuid' => 'company-1', 'name' => 'Transport', 'key' => 'transport', 'namespace' => 'system:order-config:transport', 'flow' => json_encode([
            'created'    => ['key' => 'order_created', 'code' => 'created', 'status' => 'Order created', 'activities' => ['dispatched'], 'events' => [], 'complete' => false],
            'dispatched' => ['key' => 'order_dispatched', 'code' => 'dispatched', 'status' => 'Order dispatched', 'activities' => ['started'], 'events' => [], 'complete' => false],
            'started'    => ['key' => 'order_started', 'code' => 'started', 'status' => 'Order started', 'activities' => ['enroute', 'canceled'], 'events' => [], 'complete' => false],
            'enroute'    => ['key' => 'order_enroute', 'code' => 'enroute', 'status' => 'On the way to {waypoint}', 'activities' => ['completed'], 'events' => [], 'complete' => false],
            'completed'  => ['key' => 'order_completed', 'code' => 'completed', 'status' => 'Order completed', 'activities' => [], 'events' => [], 'complete' => true],
            'canceled'   => ['key' => 'order_canceled', 'code' => 'canceled', 'status' => 'Order canceled', 'activities' => [], 'events' => [], 'complete' => false],
        ])]);
        covOrders_insert('orders', array_merge([
            'uuid'                 => 'order-1',
            'public_id'            => 'order_one',
            'company_uuid'         => 'company-1',
            'payload_uuid'         => 'payload-1',
            'order_config_uuid'    => 'config-1',
            'tracking_number_uuid' => 'tn-order',
            'driver_assigned_uuid' => 'driver-1',
            'customer_uuid'        => 'contact-1',
            'customer_type'        => Fleetbase\FleetOps\Models\Contact::class,
            'status'               => 'started',
            'started'              => 1,
        ], $order));

        return covActivity_order();
    }

    function covActivity_order(): Order
    {
        return Order::where('uuid', 'order-1')->with(['driverAssigned', 'payload.entities', 'payload.waypointMarkers.place', 'payload.waypointMarkers.trackingNumber.status'])->first();
    }

    function covActivity_config(): OrderConfig
    {
        return OrderConfig::where('uuid', 'config-1')->first();
    }

    /** The organisation's setting key for a notification, as ActivitySteps looks it up. */
    function covActivity_notificationKey(string $notification): string
    {
        return Str::camel(str_replace('\\', '', $notification)) . '__' . Str::camel($notification::$name);
    }

    function covActivity_logger(): covActivity_Log
    {
        return app('log');
    }
}

test('the line of a stop follows the stop where its own step is on the line, and the order where it is not', function () {
    $order = covActivity_world();
    $steps = ActivitySteps::for($order);
    $stop  = $steps->stop(null);

    // The first stop is the current one; nothing has happened there yet, so the order's step stands.
    expect($stop['sequence'])->toBe(1)
        ->and(array_column($steps->line(covActivity_config(), $stop), 'state', 'code'))->toBe(['created' => 'done', 'dispatched' => 'done', 'started' => 'now', 'enroute' => 'ahead', 'completed' => 'ahead']);

    // The stop is on its way: the line says so, though the order itself is only started.
    covOrders_insert('tracking_statuses', ['uuid' => 'ts-w1', 'public_id' => 'ts_w1', 'company_uuid' => 'company-1', 'tracking_number_uuid' => 'tn-w1', 'code' => 'ENROUTE', 'status' => 'On the way', 'complete' => 0]);
    Illuminate\Database\Eloquent\Model::resolveConnection()->table('tracking_numbers')->where('uuid', 'tn-w1')->update(['status_uuid' => 'ts-w1']);
    $order = covActivity_order();
    $stop  = ActivitySteps::for($order)->stop('waypoint_one');
    expect(array_column(ActivitySteps::for($order)->line(covActivity_config(), $stop), 'state', 'code'))->toBe(['created' => 'done', 'dispatched' => 'done', 'started' => 'done', 'enroute' => 'now', 'completed' => 'ahead']);
});

test('an order at a step that is not on its line stands where its start puts it, or at the end once finished', function () {
    // A failed attempt is not on the line: a started order stands at started.
    $order = covActivity_world(['status' => 'attempt_failed']);
    expect(array_column(ActivitySteps::for($order)->line(covActivity_config()), 'state', 'code'))->toBe(['created' => 'done', 'dispatched' => 'done', 'started' => 'now', 'enroute' => 'ahead', 'completed' => 'ahead']);

    // One not started yet stands at the beginning.
    $order = covActivity_world(['status' => 'attempt_failed', 'started' => 0]);
    expect(array_column(ActivitySteps::for($order)->line(covActivity_config()), 'state', 'code'))->toBe(['created' => 'now', 'dispatched' => 'ahead', 'started' => 'ahead', 'enroute' => 'ahead', 'completed' => 'ahead']);

    // Expired is finished, though not on the line: it stands at the last step, which is done.
    $order = covActivity_world(['status' => 'expired']);
    expect(array_column(ActivitySteps::for($order)->line(covActivity_config()), 'state', 'code'))->toBe(['created' => 'done', 'dispatched' => 'done', 'started' => 'done', 'enroute' => 'done', 'completed' => 'done']);
});

test('finishing a stop tells who the step\'s actions name, makes its items delivered and sends the driver on', function () {
    $order = covActivity_world();
    $steps = ActivitySteps::for($order);
    $done  = new Activity(['key' => 'stop_done', 'code' => 'completed', 'status' => 'Delivered', 'complete' => true, 'actions' => [
        ['action' => 'notify_customer'],
        ['action' => 'notify_driver'],
        ['action' => 'log_it'],
        'notify_customer',
    ]], []);

    // At the first stop: one item there, and the second stop still to go.
    expect($steps->effects($done, $steps->stop('waypoint_one')))->toBe([
        ['icon' => 'bell', 'text' => 'Cara Customer is told.'],
        ['icon' => 'bell', 'text' => 'Dee Driver is told.'],
        ['icon' => 'box', 'text' => '1 item becomes delivered.'],
        ['icon' => 'route', 'text' => 'Dee Driver is sent on to 2 Second Street.'],
    ]);

    // At the second stop the driver goes back to the first, still open: the place's street when it has no name.
    $effects = $steps->effects($done, $steps->stop('waypoint_two'));
    expect($effects[2])->toBe(['icon' => 'box', 'text' => '2 items become delivered.'])
        ->and($effects[3])->toBe(['icon' => 'route', 'text' => 'Dee Driver is sent on to First Stop.']);

    // The first stop done, the second is the last: it finishes the order and frees the driver.
    covOrders_insert('tracking_statuses', ['uuid' => 'ts-w1', 'public_id' => 'ts_w1', 'company_uuid' => 'company-1', 'tracking_number_uuid' => 'tn-w1', 'code' => 'COMPLETED', 'status' => 'Delivered', 'complete' => 1]);
    Illuminate\Database\Eloquent\Model::resolveConnection()->table('tracking_numbers')->where('uuid', 'tn-w1')->update(['status_uuid' => 'ts-w1']);
    $order   = covActivity_order();
    $steps   = ActivitySteps::for($order);
    $effects = $steps->effects($done, $steps->stop('waypoint_two'));
    expect($effects)->toContain(['icon' => 'flag-checkered', 'text' => 'The order is finished, and Dee Driver is free for the next one.'])
        ->and(collect($effects)->where('icon', 'route')->all())->toBe([]);

    // Sent on to a place that is not a place, or one with neither name nor street.
    $place = new Fleetbase\FleetOps\Models\Place(['name' => null, 'street1' => null]);
    expect(covOrders_call($steps, 'placeName', ['place' => null]))->toBe('the next stop')
        ->and(covOrders_call($steps, 'placeName', ['place' => $place]))->toBe('the next stop');
});

test('a step that neither finishes, dispatches nor cancels works the arrival times out again; canceling stops the order', function () {
    $order = covActivity_world();
    $steps = ActivitySteps::for($order);

    $onTheWay = covActivity_config()->getActivityByCode('enroute');
    expect($steps->effects($onTheWay))->toBe([['icon' => 'clock', 'text' => 'Arrival times are worked out again.']]);

    // Canceled, with the organisation's notification set to reach the driver, the customer, a named list and nobody at all.
    Illuminate\Database\Eloquent\Model::resolveConnection()->table('settings')->insert(['key' => 'company.company-1.notification_settings', 'value' => json_encode([
        covActivity_notificationKey(Fleetbase\FleetOps\Notifications\OrderCanceled::class) => ['notifiables' => [
            ['definition' => 'dynamic:driverAssigned', 'label' => 'Driver'],
            ['definition' => 'dynamic:customer', 'label' => 'Customer'],
            ['definition' => 'user:user-1', 'label' => 'Ops team'],
            ['definition' => 'dynamic:facilitator', 'label' => 'Facilitator'],
            ['definition' => 'group:none'],
        ]],
    ])]);
    $canceled = covActivity_config()->getActivityByCode('canceled');
    expect(ActivitySteps::for(covActivity_order())->effects($canceled))->toBe([
        ['icon' => 'bell', 'text' => 'Dee Driver is told.'],
        ['icon' => 'bell', 'text' => 'Cara Customer is told.'],
        ['icon' => 'bell', 'text' => 'Ops team is told.'],
        ['icon' => 'ban', 'text' => 'The order stops here, and it leaves Dee Driver’s list.'],
    ]);

    // A person the order knows but who has no name is named by their part.
    $nameless = new Fleetbase\FleetOps\Models\Contact(['name' => '']);
    $order    = covActivity_order();
    $order->setRelation('facilitator', $nameless);
    expect(covOrders_call(ActivitySteps::for($order), 'person', 'facilitator'))->toBe('the facilitator');
});

test('a finished order put back to an earlier step: written down, the last stop open again, the driver told and the reason kept', function () {
    $order = covActivity_world(['status' => 'completed']);
    session(['user' => 'user-1']);
    $config = covActivity_config();
    $steps  = ActivitySteps::for($order);

    expect(array_column($steps->corrections($config), 'code'))->toBe(['enroute', 'started', 'canceled']);

    $back = $steps->correct($config, 'started', 'Delivered to the wrong house');
    $db   = Illuminate\Database\Eloquent\Model::resolveConnection();

    expect($back->status)->toBe('started')
        ->and($db->table('orders')->where('uuid', 'order-1')->value('status'))->toBe('started')
        // On the order's history, said to be a correction and by whom.
        ->and($db->table('tracking_statuses')->where('tracking_number_uuid', 'tn-order')->value('details'))->toBe('Corrected by Dana Dispatch, it was completed.')
        // The last stop is the current one again, and its own history has the step.
        ->and($db->table('payloads')->where('uuid', 'payload-1')->value('current_waypoint_uuid'))->toBe('place-2')
        ->and($db->table('tracking_statuses')->where('tracking_number_uuid', 'tn-w2')->value('code'))->toBe('STARTED');

    $comment = Comment::where('subject_uuid', 'order-1')->first();
    expect($comment->content)->toBe('Delivered to the wrong house')
        ->and($comment->subject_type)->toBe(Order::class)
        ->and($comment->author_uuid)->toBe('user-1');

    $told = collect(covOrders_Recorder::$notifications)->first(fn ($sent) => $sent['notification'] instanceof OrderChanged);
    expect($told['to']->uuid)->toBe('driver-1');
});

test('a finished order canceled after all: by nobody named, the stops left alone, and a driver who cannot be told is logged', function () {
    $order = covActivity_world(['status' => 'completed']);
    session(['user' => null]);
    app()->instance(Illuminate\Contracts\Notifications\Dispatcher::class, new class implements Illuminate\Contracts\Notifications\Dispatcher {
        public function send($notifiables, $notification)
        {
            throw new RuntimeException('push down');
        }

        public function sendNow($notifiables, $notification, ?array $channels = null)
        {
            throw new RuntimeException('push down');
        }
    });

    $back = ActivitySteps::for($order)->correct(covActivity_config(), 'canceled', '   ');
    $db   = Illuminate\Database\Eloquent\Model::resolveConnection();

    expect($back->status)->toBe('canceled')
        ->and($db->table('tracking_statuses')->where('tracking_number_uuid', 'tn-order')->value('details'))->toBe('Corrected, it was completed.')
        ->and($db->table('payloads')->where('uuid', 'payload-1')->value('current_waypoint_uuid'))->toBe('place-1')
        ->and($db->table('tracking_statuses')->where('tracking_number_uuid', 'tn-w2')->count())->toBe(0)
        // A reason of only spaces is no comment.
        ->and(Comment::query()->count())->toBe(0)
        ->and(ActivitySteps::note($back, null))->toBeNull()
        ->and(collect(covActivity_logger()->records)->firstWhere('message', 'Unable to tell the driver of a corrected order')['context'])->toBe(['order' => 'order_one', 'error' => 'push down']);

    // The harness's own notifications again, for whatever runs next.
    covOrders_db();
});

test('finishing an order tells whom the organisation set its completed notification to reach', function () {
    covActivity_world();
    Illuminate\Database\Eloquent\Model::resolveConnection()->table('settings')->insert(['key' => 'company.company-1.notification_settings', 'value' => json_encode([
        covActivity_notificationKey(OrderCompleted::class) => ['notifiables' => [['definition' => 'dynamic:customer'], ['label' => 'Ops team']]],
    ])]);

    $order = covActivity_order();
    $done  = covActivity_config()->getActivityByCode('completed');

    expect(ActivitySteps::for($order)->effects($done))->toBe([
        ['icon' => 'bell', 'text' => 'Cara Customer is told.'],
        ['icon' => 'bell', 'text' => 'Ops team is told.'],
        ['icon' => 'flag-checkered', 'text' => 'The order is finished, and Dee Driver is free for the next one.'],
    ]);
});
