<?php

if (!class_exists('FleetOpsFireOrderEventsRecorder', false)) {
    class FleetOpsFireOrderEventsRecorder
    {
        public static array $events = [];
    }
}

if (!function_exists('Fleetbase\FleetOps\Jobs\event')) {
    eval('namespace Fleetbase\FleetOps\Jobs; function event($event = null) { \FleetOpsFireOrderEventsRecorder::$events[] = $event; return $event; }');
}

// The events' own broadcasting payloads are covered by the event tests; here only what
// the jobs hand them matters.
if (!class_exists('Fleetbase\FleetOps\Events\OrderDispatched', false)) {
    eval('namespace Fleetbase\FleetOps\Events; class OrderDispatched { public function __construct(public $order) {} }');
}

if (!class_exists('Fleetbase\FleetOps\Events\OrderCanceled', false)) {
    eval('namespace Fleetbase\FleetOps\Events; class OrderCanceled { public $activity = null; public function __construct(public $order) {} }');
}

use Fleetbase\FleetOps\Events\OrderCanceled;
use Fleetbase\FleetOps\Events\OrderDispatched;
use Fleetbase\FleetOps\Flow\Activity;
use Fleetbase\FleetOps\Jobs\FireOrderCanceled;
use Fleetbase\FleetOps\Jobs\FireOrderDispatched;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\Eloquent\Model as EloquentModel;
use Illuminate\Database\SQLiteConnection;

/*
 * The order dispatched and canceled events are queued as named jobs holding the
 * order's uuid and connection (not closures over the order), so a deploy between
 * dispatch and run cannot break them; the job reads the order again on the
 * connection it was written on, and skips an order that is gone.
 */

/** A live and a sandbox database, each with its own orders. */
function fleetopsFireOrderEventsDatabases(): array
{
    $connections = [];
    foreach (['mysql' => 'live-order', 'sandbox' => 'sandbox-order'] as $name => $uuid) {
        $connection = new SQLiteConnection(new PDO('sqlite::memory:'), ':memory:', '', ['name' => $name]);
        $connection->getSchemaBuilder()->create('orders', function ($table) {
            $table->increments('id');
            $table->string('uuid');
            $table->string('company_uuid')->nullable();
            $table->string('status')->nullable();
            $table->timestamps();
            $table->timestamp('deleted_at')->nullable();
        });
        $connection->table('orders')->insert(['uuid' => $uuid, 'company_uuid' => 'company-1', 'status' => 'dispatched']);
        $connections[$name] = $connection;
    }

    $resolver = new ConnectionResolver($connections);
    $resolver->setDefaultConnection('mysql');
    EloquentModel::setConnectionResolver($resolver);

    return $connections;
}

beforeEach(function () {
    FleetOpsFireOrderEventsRecorder::$events = [];
    fleetopsFireOrderEventsDatabases();
});

test('the dispatched job fires OrderDispatched for the order read again on its own connection', function () {
    (new FireOrderDispatched('sandbox-order', 'sandbox'))->handle();
    (new FireOrderDispatched('live-order'))->handle();

    [$sandbox, $live] = FleetOpsFireOrderEventsRecorder::$events;

    expect(new FireOrderDispatched('live-order'))->toBeInstanceOf(ShouldQueue::class)
        ->and(FleetOpsFireOrderEventsRecorder::$events)->toHaveCount(2)
        ->and($sandbox)->toBeInstanceOf(OrderDispatched::class)
        ->and($sandbox->order->uuid)->toBe('sandbox-order')
        ->and($sandbox->order->getConnectionName())->toBe('sandbox')
        ->and($live->order->uuid)->toBe('live-order');
});

test('the canceled job fires OrderCanceled with the reason activity it carries', function () {
    $activity = new Activity(['code' => 'canceled', 'details' => 'Customer moved house']);

    (new FireOrderCanceled('live-order', 'mysql', $activity))->handle();
    (new FireOrderCanceled('sandbox-order', 'sandbox'))->handle();

    [$withReason, $withoutReason] = FleetOpsFireOrderEventsRecorder::$events;

    expect($withReason)->toBeInstanceOf(OrderCanceled::class)
        ->and($withReason->order->uuid)->toBe('live-order')
        ->and($withReason->activity->get('details'))->toBe('Customer moved house')
        ->and($withoutReason->order->uuid)->toBe('sandbox-order')
        ->and($withoutReason->activity)->toBeNull();
});

test('an order deleted before the job runs fires nothing', function () {
    (new FireOrderDispatched('missing-order', 'mysql'))->handle();
    (new FireOrderCanceled('sandbox-order', 'mysql'))->handle();

    expect(FleetOpsFireOrderEventsRecorder::$events)->toBe([]);
});

test('the jobs serialize as plain data, with no closure or order model in the payload', function () {
    $activity = new Activity(['code' => 'canceled', 'details' => 'Wrong address']);

    $dispatched = unserialize(serialize(new FireOrderDispatched('live-order', 'sandbox')));
    $canceled   = unserialize(serialize(new FireOrderCanceled('live-order', 'sandbox', $activity)));

    expect($dispatched->orderUuid)->toBe('live-order')
        ->and($dispatched->database)->toBe('sandbox')
        ->and($canceled->orderUuid)->toBe('live-order')
        ->and($canceled->database)->toBe('sandbox')
        ->and($canceled->activity)->toBeInstanceOf(Activity::class)
        ->and($canceled->activity->get('details'))->toBe('Wrong address')
        ->and(serialize(new FireOrderCanceled('live-order', null, $activity)))->not->toContain('Closure');
});
