<?php

require_once __DIR__ . '/covOrdersHarness.php';

use Fleetbase\FleetOps\Http\Controllers\Internal\v1\OrderChatController;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Support\OrderChat;
use Fleetbase\FleetOps\Support\OrderThreads;
use Fleetbase\Models\ChatChannel;
use Fleetbase\Models\ChatMessage;
use Fleetbase\Models\ChatParticipant;
use Fleetbase\Models\ChatReceipt;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Http\Request;

if (!function_exists('covOrders_otWorld')) {
    /** An order with a customer who has an account and a driver, and another organisation's order. */
    function covOrders_otWorld(array $order = []): Order
    {
        covOrders_db(['contacts' => ['user_uuid', 'type']]);
        app()->instance('cache', new Repository(new ArrayStore()));
        Illuminate\Support\Facades\Cache::clearResolvedInstances();
        session(['company' => 'company-1', 'user' => 'user-dispatch']);
        foreach (['1', '2'] as $id) {
            covOrders_insert('companies', ['uuid' => 'company-' . $id, 'public_id' => 'company_' . $id, 'name' => 'Company ' . $id, 'owner_uuid' => 'user-dispatch']);
        }
        foreach (['dispatch' => 'user', 'other' => 'user', 'customer' => 'customer', 'driver' => 'driver'] as $name => $type) {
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
            'created_by_uuid'      => 'user-dispatch',
            'status'               => 'started',
            ...$order,
        ]);
        covOrders_insert('orders', ['uuid' => 'order-9', 'public_id' => 'order_nine', 'company_uuid' => 'company-2', 'status' => 'started']);

        return covOrders_otOrder();
    }

    function covOrders_otOrder(): Order
    {
        return Order::where('uuid', 'order-1')->with(['customer', 'driverAssigned'])->first();
    }

    /** The status and body of a call to the console's order chat. */
    function covOrders_otAsk(string $method, string $id, ?string $kind = null, array $input = []): array
    {
        $controller = new OrderChatController();
        $response   = match ($method) {
            'summary' => $controller->summary($id),
            'send'    => $controller->send(Request::create('/', 'POST', $input), $id, $kind),
            default   => $controller->{$method}($id, $kind),
        };

        return [$response->getStatusCode(), $response->getData(true)];
    }

    /** A message from someone, as their app sends it. */
    function covOrders_otSays(ChatChannel $channel, string $user, string $text): void
    {
        $sender = ChatParticipant::firstOrCreate(['chat_channel_uuid' => $channel->uuid, 'user_uuid' => $user], ['company_uuid' => 'company-1']);
        ChatMessage::create(['company_uuid' => 'company-1', 'chat_channel_uuid' => $channel->uuid, 'sender_uuid' => $sender->uuid, 'content' => $text]);
    }
}

test('looking at an order\'s chats starts none', function () {
    covOrders_otWorld();

    expect(covOrders_otAsk('summary', 'order_one'))->toBe([200, [
        'unread'        => ['customer' => 0, 'dispatch' => 0, 'group' => 0],
        'unread_total'  => 0,
        'threads'       => ['customer' => false, 'dispatch' => false, 'group' => false],
        'channels'      => ['customer' => null, 'dispatch' => null, 'group' => null],
        'last_messages' => ['customer' => null, 'dispatch' => null, 'group' => null],
    ]]);
    foreach (OrderThreads::KINDS as $kind) {
        expect(covOrders_otAsk('show', 'order_one', $kind))->toBe([200, ['chat' => null, 'reason' => 'not_started', 'can_write' => true]])
            ->and(covOrders_otAsk('read', 'order_one', $kind))->toBe([200, ['read' => 0]]);
    }
    expect(ChatChannel::query()->count())->toBe(0);
});

test('the first message starts a thread, the next ones go in it', function (string $kind, string $tag, array $people) {
    covOrders_otWorld();

    [$status, $body] = covOrders_otAsk('send', 'order_one', $kind, ['content' => '  On its way  ']);
    expect($status)->toBe(200)
        ->and($body['message']['content'])->toBe('On its way')
        ->and($body['message']['is_mine'])->toBeTrue()
        ->and($body['message']['sender']['role'])->toBe('store');

    session(['user' => 'user-other']);
    expect(covOrders_otAsk('send', 'order_one', $kind, ['content' => 'Again'])[0])->toBe(200)
        ->and(ChatChannel::query()->count())->toBe(1);

    $channel = ChatChannel::first();
    $in      = ChatParticipant::where('chat_channel_uuid', $channel->uuid)->get()->mapWithKeys(fn ($participant) => [$participant->user_uuid => data_get($participant->meta, 'role')])->sortKeys()->all();
    expect(data_get($channel->meta, 'kind'))->toBe($tag)
        ->and(data_get($channel->meta, 'order_public_id'))->toBe('order_one')
        ->and($in)->toBe([...$people, 'user-other' => 'store']);

    [, $body] = covOrders_otAsk('show', 'order_one', $kind);
    expect(array_column($body['chat']['messages'], 'content'))->toBe(['On its way', 'Again'])
        ->and(array_column($body['chat']['messages'], 'is_mine'))->toBe([false, true])
        ->and($body['chat']['kind'])->toBe($kind)
        ->and($body['chat']['unread_count'])->toBe(0);
})->with([
    'customer' => ['customer', 'customer', ['user-customer' => 'customer', 'user-dispatch' => 'store']],
    'dispatch' => ['dispatch', 'driver', ['user-dispatch' => 'store', 'user-driver' => 'driver']],
    // The customer makes this one, and whoever makes a channel is in it without a role.
    'group'    => ['group', 'group', ['user-customer' => null, 'user-dispatch' => 'store', 'user-driver' => 'driver']],
]);

test('threads Storefront started are the order\'s own, also for the customer and driver later', function () {
    $order = covOrders_otWorld();
    foreach (['customer' => 'customer', 'dispatch' => 'driver', 'group' => null] as $kind => $tag) {
        covOrders_insert('chat_channels', ['uuid' => 'sf-' . $kind, 'public_id' => 'chat_' . $kind, 'company_uuid' => 'company-1', 'name' => $kind, 'meta' => json_encode(array_filter(['storefront_order_uuid' => 'order-1', 'kind' => $tag]))]);
    }

    expect(array_map(fn ($channel) => $channel->uuid, OrderThreads::channels($order)))->toBe(['customer' => 'sf-customer', 'dispatch' => 'sf-dispatch', 'group' => 'sf-group']);

    covOrders_otAsk('send', 'order_one', 'customer', ['content' => 'Hi']);
    expect(OrderChat::open($order)->uuid)->toBe('sf-group')
        ->and($order->chat_channel_uuid)->toBe('sf-group')
        ->and(ChatChannel::query()->count())->toBe(3);
});

test('a storefront order\'s threads with its customer are marked so that Storefront reaches them, the driver\'s is not', function () {
    covOrders_otWorld(['meta' => json_encode(['storefront_id' => 'store_one'])]);
    foreach (OrderThreads::KINDS as $kind) {
        covOrders_otAsk('send', 'order_one', $kind, ['content' => 'Hi']);
    }

    $channels = OrderThreads::channels(covOrders_otOrder());
    $mark     = ['storefront_order_uuid' => 'order-1', 'storefront_order_id' => 'order_one'];
    expect($channels['customer']->meta)->toMatchArray([...$mark, 'order_public_id' => 'order_one', 'kind' => 'customer'])
        ->and($channels['group']->meta)->toMatchArray([...$mark, 'order_public_id' => 'order_one', 'kind' => 'group'])
        ->and($channels['dispatch']->meta)->not->toHaveKey('storefront_order_uuid');
});

test('what the customer and driver wrote is unread until someone from the organisation reads it', function () {
    $order   = covOrders_otWorld();
    $channel = OrderChat::open($order);
    covOrders_otSays($channel, 'user-customer', 'Where is it?');
    covOrders_otSays($channel, 'user-driver', 'Two minutes');

    [, $summary] = covOrders_otAsk('summary', 'order_one');
    expect($summary['unread'])->toBe(['customer' => 0, 'dispatch' => 0, 'group' => 2])
        ->and($summary['unread_total'])->toBe(2)
        ->and($summary['channels']['group']['uuid'])->toBe($channel->uuid)
        ->and($summary['last_messages']['group'])->not->toBeNull();

    // The driver reading the customer's message does not read it for the organisation.
    $driver = ChatParticipant::where('user_uuid', 'user-driver')->first();
    ChatReceipt::create(['company_uuid' => 'company-1', 'chat_message_uuid' => ChatMessage::where('content', 'Where is it?')->first()->uuid, 'participant_uuid' => $driver->uuid]);
    expect(OrderThreads::unread($order, $channel, 'user-dispatch'))->toBe(2);

    // One of the organisation reads for all of it.
    expect(covOrders_otAsk('read', 'order_one', 'group'))->toBe([200, ['read' => 2]])
        ->and(covOrders_otAsk('read', 'order_one', 'group'))->toBe([200, ['read' => 0]])
        ->and(OrderThreads::unread($order, $channel, 'user-other'))->toBe(0);
});

test('nobody to write to, or an order that is over, says so', function () {
    covOrders_otWorld(['driver_assigned_uuid' => null]);
    expect(covOrders_otAsk('show', 'order_one', 'dispatch')[1])->toBe(['chat' => null, 'reason' => 'driver_not_assigned', 'can_write' => false])
        ->and(covOrders_otAsk('send', 'order_one', 'dispatch', ['content' => 'Hi'])[0])->toBe(409)
        ->and(covOrders_otAsk('send', 'order_one', 'group', ['content' => 'Hi'])[0])->toBe(409)
        ->and(covOrders_otAsk('show', 'order_one', 'customer')[1]['can_write'])->toBeTrue();

    covOrders_otWorld(['customer_uuid' => null]);
    expect(covOrders_otAsk('show', 'order_one', 'customer')[1]['reason'])->toBe('no_customer')
        ->and(covOrders_otAsk('send', 'order_one', 'customer', ['content' => 'Hi'])[0])->toBe(409);

    $order = covOrders_otWorld();
    covOrders_otAsk('send', 'order_one', 'customer', ['content' => 'Hi']);
    $order->forceFill(['status' => 'completed'])->saveQuietly();
    [, $body] = covOrders_otAsk('show', 'order_one', 'customer');
    expect($body['can_write'])->toBeFalse()
        ->and($body['reason'])->toBe('closed')
        ->and($body['chat']['messages'])->toHaveCount(1)
        ->and(covOrders_otAsk('send', 'order_one', 'customer', ['content' => 'Hi'])[0])->toBe(423)
        ->and(ChatMessage::query()->count())->toBe(1);
});

test('another organisation\'s order, an unknown thread and an empty or overlong message get nowhere', function () {
    covOrders_otWorld();

    expect(covOrders_otAsk('summary', 'order_nine')[0])->toBe(404)
        ->and(covOrders_otAsk('show', 'order_nine', 'customer')[0])->toBe(404)
        ->and(covOrders_otAsk('send', 'order_nine', 'customer', ['content' => 'Hi'])[0])->toBe(404)
        ->and(covOrders_otAsk('read', 'order_nine', 'customer'))->toBe([200, ['read' => 0]])
        ->and(covOrders_otAsk('show', 'order_one', 'driver')[0])->toBe(404)
        ->and(covOrders_otAsk('send', 'order_one', 'customer', ['content' => '   '])[0])->toBe(422)
        ->and(covOrders_otAsk('send', 'order_one', 'customer', ['content' => str_repeat('a', 2001)])[0])->toBe(422)
        ->and(ChatChannel::query()->count())->toBe(0);

    session(['company' => null]);
    expect(covOrders_otAsk('summary', 'order_one')[0])->toBe(404);
});

test('each other customer the stops are for has a thread of their own', function () {
    covOrders_otWorld(['payload_uuid' => 'payload-1']);
    covOrders_insert('users', ['uuid' => 'user-second', 'public_id' => 'user_second', 'company_uuid' => 'company-1', 'name' => 'Second', 'type' => 'customer']);
    covOrders_insert('contacts', ['uuid' => 'contact-2', 'public_id' => 'contact_two', 'company_uuid' => 'company-1', 'user_uuid' => 'user-second', 'name' => 'Sam Second']);
    covOrders_insert('contacts', ['uuid' => 'contact-3', 'public_id' => 'contact_three', 'company_uuid' => 'company-1', 'user_uuid' => null, 'name' => 'Noor Noaccount']);
    foreach (['contact-1', 'contact-2', 'contact-3', 'contact-2', null] as $index => $customer) {
        covOrders_insert('waypoints', ['uuid' => 'waypoint-' . $index, 'public_id' => 'waypoint_' . $index, 'company_uuid' => 'company-1', 'payload_uuid' => 'payload-1', 'customer_uuid' => $customer, 'order' => $index]);
    }

    [, $summary] = covOrders_otAsk('summary', 'order_one');
    expect($summary['customers'])->toBe([
        ['kind' => 'customer-contact-2', 'id' => 'contact-2', 'name' => 'Sam Second'],
        ['kind' => 'customer-contact-3', 'id' => 'contact-3', 'name' => 'Noor Noaccount'],
    ])->and($summary['threads'])->toBe(['customer' => false, 'dispatch' => false, 'group' => false, 'customer-contact-2' => false, 'customer-contact-3' => false]);

    expect(covOrders_otAsk('send', 'order_one', 'customer-contact-2', ['content' => 'Your stop is next'])[0])->toBe(200)
        ->and(covOrders_otAsk('send', 'order_one', 'customer-contact-3', ['content' => 'Hi'])[0])->toBe(409)
        ->and(covOrders_otAsk('send', 'order_one', 'customer-contact-9', ['content' => 'Hi'])[0])->toBe(404);

    // Nobody else's thread: not the order's customer's, nor the one the driver is in.
    $channel = ChatChannel::first();
    $in      = ChatParticipant::where('chat_channel_uuid', $channel->uuid)->pluck('user_uuid')->sort()->values()->all();
    expect(ChatChannel::query()->count())->toBe(1)
        ->and($in)->toBe(['user-dispatch', 'user-second'])
        ->and($channel->meta)->not->toHaveKey('storefront_order_uuid')
        ->and(covOrders_otAsk('show', 'order_one', 'customer')[1]['chat'])->toBeNull()
        ->and(covOrders_otAsk('show', 'order_one', 'group')[1]['chat'])->toBeNull();

    covOrders_otSays($channel, 'user-second', 'Thanks');
    expect(covOrders_otAsk('summary', 'order_one')[1]['unread']['customer-contact-2'])->toBe(1)
        ->and(covOrders_otAsk('read', 'order_one', 'customer-contact-2'))->toBe([200, ['read' => 1]])
        ->and(covOrders_otAsk('summary', 'order_one')[1]['unread_total'])->toBe(0);
});
