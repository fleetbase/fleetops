<?php

require_once __DIR__ . '/covOrdersHarness.php';

use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Support\OrderChat;
use Fleetbase\Models\ChatChannel;
use Fleetbase\Models\ChatParticipant;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\LockTimeoutException;

if (!function_exists('covOrders_ocWorld')) {
    /** An order created by a dispatcher, two drivers it was given to in turn, and a customer. */
    function covOrders_ocWorld(): Order
    {
        covOrders_db();
        app()->instance('cache', new Repository(new ArrayStore()));
        Illuminate\Support\Facades\Cache::clearResolvedInstances();
        covOrders_insert('companies', ['uuid' => 'company-1', 'public_id' => 'company_one', 'name' => 'Purbeck Couriers', 'owner_uuid' => 'user-owner']);
        covOrders_insert('users', ['uuid' => 'user-owner', 'public_id' => 'user_owner', 'company_uuid' => 'company-1', 'name' => 'Olive Owner', 'type' => 'admin']);
        covOrders_insert('users', ['uuid' => 'user-dispatch', 'public_id' => 'user_dispatch', 'company_uuid' => 'company-1', 'name' => 'Dee Dispatch', 'type' => 'user']);
        foreach (['a', 'b'] as $id) {
            covOrders_insert('users', ['uuid' => 'user-driver-' . $id, 'public_id' => 'user_driver_' . $id, 'company_uuid' => 'company-1', 'name' => 'Driver ' . $id, 'type' => 'driver']);
            covOrders_insert('drivers', ['uuid' => 'driver-' . $id, 'public_id' => 'driver_' . $id, 'company_uuid' => 'company-1', 'user_uuid' => 'user-driver-' . $id]);
        }
        covOrders_insert('orders', ['uuid' => 'order-1', 'public_id' => 'order_one', 'company_uuid' => 'company-1', 'driver_assigned_uuid' => 'driver-a', 'created_by_uuid' => 'user-dispatch', 'status' => 'started']);

        return Order::where('uuid', 'order-1')->first();
    }
}

if (!function_exists('covOrders_ocPeople')) {
    /** Who is in a channel, by user, with their role. */
    function covOrders_ocPeople(ChatChannel $channel): array
    {
        return ChatParticipant::where('chat_channel_uuid', $channel->uuid)->get()
            ->mapWithKeys(fn ($participant) => [(string) $participant->user_uuid => data_get($participant->meta, 'role')])
            ->sortKeys()
            ->all();
    }
}

test('a reassigned order\'s dispatch thread moves to the new driver and keeps dispatch', function () {
    $order   = covOrders_ocWorld();
    $channel = OrderChat::openDispatch($order, 'user-driver-a');

    expect($channel->meta['kind'])->toBe(OrderChat::KIND_DISPATCH)
        ->and($channel->name)->toBe('Order order_one · Dispatch')
        ->and(covOrders_ocPeople($channel))->toBe(['user-dispatch' => 'store', 'user-driver-a' => 'driver']);

    // Someone with no user (a stray row) is neither a driver nor dispatch, and stays.
    covOrders_insert('chat_participants', ['uuid' => 'participant-stray', 'company_uuid' => 'company-1', 'chat_channel_uuid' => $channel->uuid]);

    $again = OrderChat::openDispatch($order, 'user-driver-b');
    expect($again->uuid)->toBe($channel->uuid)
        ->and(covOrders_ocPeople($again))->toBe(['' => null, 'user-dispatch' => 'store', 'user-driver-b' => 'driver']);
});

test('when the lock cannot be had in time the thread is opened anyway', function () {
    $order = covOrders_ocWorld();
    app()->instance('cache', new class {
        public array $locks = [];

        public Repository $store;

        public function __construct()
        {
            $this->store = new Repository(new ArrayStore());
        }

        public function __call($method, $arguments)
        {
            return $this->store->{$method}(...$arguments);
        }

        public function lock($name, $seconds)
        {
            $this->locks[] = [$name, $seconds];

            return new class {
                public function block($seconds, $callback)
                {
                    throw new LockTimeoutException();
                }
            };
        }
    });
    Illuminate\Support\Facades\Cache::clearResolvedInstances();

    $channel = OrderChat::openDispatch($order, 'user-driver-a');
    expect($channel)->toBeInstanceOf(ChatChannel::class)
        ->and(app('cache')->locks)->toBe([['fleetops:order-dispatch-chat:order-1', 15]])
        ->and(OrderChat::findDispatch($order)->uuid)->toBe($channel->uuid);
    Illuminate\Support\Facades\Cache::clearResolvedInstances();
});

test('dispatch is still the people on the order, or the owner, when roles cannot be read', function () {
    $order = covOrders_ocWorld();
    // A console user whose roles are read from tables this organisation's database lacks.
    covOrders_insert('company_users', ['uuid' => 'cu-1', 'company_uuid' => 'company-1', 'user_uuid' => 'user-dispatch']);

    expect(OrderChat::dispatchStaff($order))->toBe(['user-dispatch'])
        // The one asking is never their own dispatch; then the owner stands in.
        ->and(OrderChat::dispatchStaff($order, 'user-dispatch'))->toBe(['user-owner'])
        ->and(OrderChat::dispatchStaff($order->forceFill(['created_by_uuid' => 'user-driver-b']), 'user-owner'))->toBe([]);
});

test('a finished order\'s chat is marked finished once, and stays open', function () {
    $order = covOrders_ocWorld();
    expect(OrderChat::markFinished($order))->toBeFalse();

    covOrders_insert('chat_channels', ['uuid' => 'channel-1', 'company_uuid' => 'company-1', 'name' => 'Order order_one', 'meta' => json_encode(['order_public_id' => 'order_one', 'kind' => 'group', 'finished_at' => '2026-12-01T09:00:00.000000Z'])]);
    $order->forceFill(['chat_channel_uuid' => 'channel-1', 'status' => 'completed']);

    expect(OrderChat::markFinished($order))->toBeTrue();
    $meta = ChatChannel::where('uuid', 'channel-1')->first()->meta;
    expect($meta['order_status'])->toBe('completed')
        ->and($meta['finished_at'])->toBe('2026-12-01T09:00:00.000000Z')
        ->and($meta)->not->toHaveKey('closed_at');

    // Without a time yet, now.
    covOrders_insert('chat_channels', ['uuid' => 'channel-2', 'company_uuid' => 'company-1', 'name' => 'Order order_one']);
    $order->forceFill(['chat_channel_uuid' => 'channel-2']);
    expect(OrderChat::markFinished($order))->toBeTrue()
        ->and(ChatChannel::where('uuid', 'channel-2')->first()->meta['finished_at'])->toStartWith(now()->format('Y-m-d'));
});
