<?php

require_once __DIR__ . '/../OrdersDelivery/covOrdersHarness.php';

use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Support\OrderThreads;
use Fleetbase\Models\ChatChannel;
use Fleetbase\Models\ChatMessage;
use Fleetbase\Models\ChatParticipant;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\LockTimeoutException;

/**
 * An order's chat threads where the lock against two at once is not had in time, where nobody
 * but the one looking could have written, and a driver who joined without a role.
 */
if (!function_exists('covAssign_threadsWorld')) {
    /** An order with a customer who has an account and a driver. */
    function covAssign_threadsWorld(array $order = []): Order
    {
        covOrders_db(['contacts' => ['user_uuid', 'type']]);
        app()->instance('cache', new Repository(new ArrayStore()));
        Illuminate\Support\Facades\Cache::clearResolvedInstances();
        session(['company' => 'company-1', 'user' => 'user-dispatch']);
        covOrders_insert('companies', ['uuid' => 'company-1', 'public_id' => 'company_1', 'name' => 'Company 1', 'owner_uuid' => 'user-dispatch']);
        foreach (['dispatch' => 'user', 'customer' => 'customer', 'driver' => 'driver'] as $name => $type) {
            covOrders_insert('users', ['uuid' => 'user-' . $name, 'public_id' => 'user_' . $name, 'company_uuid' => 'company-1', 'name' => ucfirst($name), 'type' => $type]);
        }
        covOrders_insert('drivers', ['uuid' => 'driver-1', 'public_id' => 'driver_one', 'company_uuid' => 'company-1', 'user_uuid' => 'user-driver']);
        covOrders_insert('contacts', ['uuid' => 'contact-1', 'public_id' => 'contact_one', 'company_uuid' => 'company-1', 'user_uuid' => 'user-customer', 'name' => 'Cora Customer']);
        covOrders_insert('orders', [
            'uuid'                 => 'order-1',
            'public_id'            => 'order_one',
            'company_uuid'         => 'company-1',
            'driver_assigned_uuid' => 'driver-1',
            'customer_uuid'        => 'contact-1',
            'customer_type'        => Fleetbase\FleetOps\Models\Contact::class,
            'status'               => 'started',
            ...$order,
        ]);

        return Order::where('uuid', 'order-1')->with(['customer', 'driverAssigned'])->first();
    }

    /** A thread of the order, made as the app makes it. */
    function covAssign_thread(string $kind): ChatChannel
    {
        return ChatChannel::create(['company_uuid' => 'company-1', 'name' => 'Order order_one', 'meta' => ['order_public_id' => 'order_one', 'order_uuid' => 'order-1', 'kind' => $kind]]);
    }
}

test('the customer thread is still opened when the lock against opening two is not had in time', function () {
    $order = covAssign_threadsWorld();
    $locks = new class(new ArrayStore()) extends Repository {
        public array $asked = [];

        public function lock($name, $seconds = 0, $owner = null)
        {
            $this->asked[] = [$name, $seconds];

            return new class {
                public function block($seconds, $callback = null)
                {
                    throw new LockTimeoutException();
                }
            };
        }
    };
    app()->instance('cache', $locks);
    Illuminate\Support\Facades\Cache::clearResolvedInstances();

    try {
        $message = OrderThreads::send($order, OrderThreads::CUSTOMER, 'user-dispatch', 'On its way');
    } finally {
        app()->instance('cache', new Repository(new ArrayStore()));
        Illuminate\Support\Facades\Cache::clearResolvedInstances();
    }

    $channel = ChatChannel::first();
    $in      = ChatParticipant::where('chat_channel_uuid', $channel->uuid)->pluck('user_uuid')->sort()->values()->all();
    expect($locks->asked)->toBe([['fleetops:order-customer-chat:order-1', 15]])
        ->and($message->content)->toBe('On its way')
        ->and(ChatChannel::query()->count())->toBe(1)
        ->and(data_get($channel->meta, 'kind'))->toBe('customer')
        ->and($in)->toBe(['user-customer', 'user-dispatch']);
});

test('nothing is unread when nobody but the one looking could have written', function () {
    $nobody  = covAssign_threadsWorld(['customer_uuid' => null, 'driver_assigned_uuid' => null]);
    $channel = covAssign_thread(OrderThreads::GROUP);
    $sender  = ChatParticipant::create(['company_uuid' => 'company-1', 'chat_channel_uuid' => $channel->uuid, 'user_uuid' => 'user-dispatch']);
    ChatMessage::create(['company_uuid' => 'company-1', 'chat_channel_uuid' => $channel->uuid, 'sender_uuid' => $sender->uuid, 'content' => 'Anyone?']);

    expect(OrderThreads::unread($nobody, $channel, 'user-dispatch'))->toBe(0);

    // The driver looking at the thread with the driver: nobody else is in it to have written.
    $driverOnly = covAssign_threadsWorld(['customer_uuid' => null]);
    $dispatch   = covAssign_thread('driver');
    $driver     = ChatParticipant::create(['company_uuid' => 'company-1', 'chat_channel_uuid' => $dispatch->uuid, 'user_uuid' => 'user-driver']);
    ChatMessage::create(['company_uuid' => 'company-1', 'chat_channel_uuid' => $dispatch->uuid, 'sender_uuid' => $driver->uuid, 'content' => 'Here']);

    expect(OrderThreads::unread($driverOnly, $dispatch, 'user-driver'))->toBe(0)
        ->and(OrderThreads::unread($driverOnly, $dispatch, 'user-dispatch'))->toBe(1);
});

test('who a participant is: their recorded role, else the customer or the driver of the order, else the store', function () {
    $order = covAssign_threadsWorld();
    $in    = fn (?string $user, array $meta = []) => new ChatParticipant(['user_uuid' => $user, 'meta' => $meta]);

    expect(OrderThreads::roleOf($order, $in('user-driver')))->toBe('driver')
        ->and(OrderThreads::roleOf($order, $in('user-customer')))->toBe('customer')
        ->and(OrderThreads::roleOf($order, $in('user-driver', ['role' => 'system'])))->toBe('system')
        ->and(OrderThreads::roleOf($order, $in('user-dispatch', ['role' => 'boss'])))->toBe('store')
        ->and(OrderThreads::roleOf($order, null))->toBe('store');
});
