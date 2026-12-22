<?php

require_once __DIR__ . '/covAssignActivityHarness.php';

use Fleetbase\FleetOps\Http\Controllers\Internal\v1\OrderController;
use Fleetbase\FleetOps\Http\Resources\v1\Order as OrderResource;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Http\Request;

/**
 * What an operator says happened to an order from the console: with a note for the team, at
 * the stop the driver is at while another is still open, for an order with no config at all,
 * and a finished order put back to an earlier step.
 */
if (!function_exists('covAssign_activityExtras')) {
    /** The settings, comments and log the steps read and write beyond the activity world. */
    function covAssign_activityExtras(SQLiteConnection $connection): void
    {
        $schema = $connection->getSchemaBuilder();
        $schema->create('settings', function ($table) {
            $table->increments('id');
            $table->string('key')->nullable();
            $table->text('value')->nullable();
        });
        $schema->create('comments', function ($table) {
            $table->increments('id');
            foreach (['uuid', 'public_id', 'company_uuid', 'author_uuid', 'parent_comment_uuid', 'subject_uuid', 'subject_type', 'content', 'tags', 'meta'] as $column) {
                $table->text($column)->nullable();
            }
            $table->timestamps();
            $table->timestamp('deleted_at')->nullable();
        });
        app()->instance('log', new Psr\Log\NullLogger());
        Illuminate\Support\Facades\Log::clearResolvedInstance('log');
    }

    function covAssign_activityCompleted(): array
    {
        return ['key' => 'order_completed', 'code' => 'completed', 'status' => 'Completed', 'details' => 'Order completed', 'complete' => true];
    }
}

test('a note sent with an activity is kept on the order for the team', function () {
    $connection = covAssign_activityBoot();
    covAssign_activityExtras($connection);
    covAssign_activitySeedOrder($connection, ['driver_assigned_uuid' => 'driver-1', 'started' => 1, 'status' => 'started']);
    session(['user' => 'user-1']);

    $response = (new OrderController())->updateActivity('order_internal', Request::create('/x', 'POST', ['activity' => covAssign_activityCompleted(), 'bypass_proof' => 1, 'note' => '  Left with the porter  ']));

    $comment = $connection->table('comments')->first();
    expect($response)->toBeInstanceOf(OrderResource::class)
        ->and($connection->table('orders')->value('status'))->toBe('completed')
        ->and($comment->content)->toBe('Left with the porter')
        ->and($comment->subject_uuid)->toBe('order-1')
        ->and(json_decode($comment->meta, true)['visibility'] ?? null)->toBe('internal');

    // A blank note is no note.
    $connection->table('orders')->update(['status' => 'started']);
    (new OrderController())->updateActivity('order_internal', Request::create('/x', 'POST', ['activity' => covAssign_activityCompleted(), 'bypass_proof' => 1]));
    expect($connection->table('comments')->count())->toBe(1);
});

test('completing the stop the driver is at sends the driver on to the next stop still open', function () {
    $connection = covAssign_activityBoot();
    covAssign_activityExtras($connection);
    covAssign_activitySeedOrder($connection, ['driver_assigned_uuid' => 'driver-1', 'started' => 1, 'status' => 'started']);
    covAssign_activitySeedWaypoints($connection);
    $connection->table('payloads')->where('uuid', 'payload-1')->update(['pickup_uuid' => null, 'dropoff_uuid' => null, 'current_waypoint_uuid' => 'place-w1']);
    $connection->table('places')->update(['location' => pack('V', 0) . pack('C', 1) . pack('V', 1) . pack('d', 103.8) . pack('d', 1.3)]);

    (new OrderController())->updateActivity('order_internal', Request::create('/x', 'POST', ['activity' => covAssign_activityCompleted(), 'bypass_proof' => 1, 'waypoint' => 'waypoint_stopone']));

    expect($connection->table('tracking_statuses')->where('tracking_number_uuid', 'tn-w1')->value('code'))->toBe('COMPLETED')
        ->and($connection->table('payloads')->value('current_waypoint_uuid'))->toBe('place-w2')
        ->and($connection->table('orders')->value('status'))->toBe('started');
});

test('an order with no config of its own and no company default has no steps to show', function () {
    $connection = covAssign_activityBoot();
    covAssign_activityExtras($connection);
    covAssign_activitySeedOrder($connection, ['order_config_uuid' => null]);
    $connection->table('order_configs')->delete();
    $connection->table('companies')->delete();

    $response = (new OrderController())->activitySteps('order_internal', Request::create('/x', 'GET'));

    expect(json_encode($response->getData(true)))->toContain('No order config found for order.')
        ->and($connection->table('order_configs')->count())->toBe(0);
});

test('a finished order is put back to an earlier step with the reason why', function () {
    $connection = covAssign_activityBoot();
    covAssign_activityExtras($connection);
    covAssign_activitySeedOrder($connection, ['driver_assigned_uuid' => 'driver-1', 'started' => 1, 'status' => 'completed']);
    session(['user' => 'user-1']);
    $controller = new OrderController();

    $missing = $controller->correctActivity('order_missing', Request::create('/x', 'POST', ['code' => 'started', 'reason' => 'By mistake']));
    expect($missing->getStatusCode())->toBe(404)
        ->and(json_encode($missing->getData(true)))->toContain('No order found.');

    $response = $controller->correctActivity('order_internal', Request::create('/x', 'POST', ['code' => 'started', 'reason' => 'Marked done by mistake']));

    expect($response)->toBeInstanceOf(OrderResource::class)
        ->and($response->resource->status)->toBe('started')
        ->and($connection->table('orders')->value('status'))->toBe('started')
        ->and($connection->table('tracking_statuses')->where('tracking_number_uuid', 'tn-1')->pluck('details')->all())->toContain('Corrected by Driver One, it was completed.')
        ->and($connection->table('comments')->value('content'))->toBe('Marked done by mistake');
});
