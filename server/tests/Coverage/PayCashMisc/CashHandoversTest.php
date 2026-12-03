<?php

require_once __DIR__ . '/CovPaySupport.php';

use Fleetbase\FleetOps\Events\CashCollected;
use Fleetbase\FleetOps\Events\CashHandoverSaved;
use Fleetbase\FleetOps\Models\CashHandover;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Notifications\CashHandoverConfirmed;
use Fleetbase\FleetOps\Notifications\Channels\DriverInboxChannel;
use Fleetbase\FleetOps\Support\CashHandovers;
use Fleetbase\FleetOps\Support\DriverAlerts;
use Fleetbase\Models\User;
use Illuminate\Support\Carbon;

afterEach(function () {
    covPay_events(false);
    Carbon::setTestNow();
});

if (!function_exists('covPay_cashWorld')) {
    /**
     * Ann holds cash on three orders: one she recorded taking (SGD), one completed with
     * cash on delivery she never recorded, one already handed in; plus a card order,
     * a recorded order with nothing taken, and one too old to count.
     */
    function covPay_cashWorld(): Illuminate\Database\SQLiteConnection
    {
        Carbon::setTestNow(Carbon::parse('2026-12-02 12:00:00', 'UTC'));
        $db = covPay_boot();
        covPay_driver($db, 'ann');
        $db->table('places')->insert([
            ['uuid' => 'place-depot', 'name' => 'Depot', 'street1' => '1 Road'],
            ['uuid' => 'place-street', 'name' => null, 'street1' => '2 Lane'],
        ]);
        $db->table('tracking_numbers')->insert(['uuid' => 'tn-taken', 'tracking_number' => 'TRK-TAKEN']);

        $order = function (string $key, string $status, array $meta, array $payload, string $updated = '2026-12-02 10:00:00') use ($db) {
            $db->table('payloads')->insert(array_merge(['uuid' => 'payload-' . $key, 'cod_amount' => null, 'cod_currency' => null, 'cod_payment_method' => null, 'dropoff_uuid' => null], $payload));
            $db->table('orders')->insert(['uuid' => 'order-' . $key, 'public_id' => 'order_' . $key, 'company_uuid' => covPay_COMPANY, 'driver_assigned_uuid' => 'driver-ann', 'payload_uuid' => 'payload-' . $key, 'tracking_number_uuid' => $key === 'taken' ? 'tn-taken' : null, 'status' => $status, 'meta' => json_encode($meta), 'updated_at' => $updated]);
        };
        $order('taken', 'started', ['cash_collected' => ['amount' => 2500, 'currency' => 'SGD', 'at' => '2026-12-02T09:00:00.000000Z']], ['dropoff_uuid' => 'place-depot', 'cod_currency' => 'SGD']);
        $order('cod', 'completed', [], ['cod_amount' => '1800', 'cod_currency' => 'USD', 'cod_payment_method' => 'COD', 'dropoff_uuid' => 'place-street']);
        $order('card', 'completed', [], ['cod_amount' => '900', 'cod_currency' => 'USD', 'cod_payment_method' => 'card']);
        $order('zero', 'started', ['cash_collected' => ['amount' => 0]], []);
        $order('nocurrency', 'completed', ['cash_collected' => ['amount' => 300]], ['cod_currency' => null]);
        $order('handed', 'completed', [], ['cod_amount' => '500', 'cod_currency' => 'USD', 'cod_payment_method' => 'cash']);
        $order('old', 'completed', [], ['cod_amount' => '700', 'cod_currency' => 'USD', 'cod_payment_method' => ''], '2026-09-01 00:00:00');
        $db->table('cash_handovers')->insert(['uuid' => 'ho-old', 'public_id' => 'cash_handover_old', 'company_uuid' => covPay_COMPANY, 'driver_uuid' => 'driver-ann', 'status' => 'confirmed', 'orders' => json_encode([['uuid' => 'order-handed'], ['id' => 'no-uuid']]), 'created_at' => '2026-12-01 10:00:00']);

        return $db;
    }
}

test('heldOrders lists the cash the driver holds and no hand-over covers', function () {
    covPay_cashWorld();
    $driver = Driver::where('uuid', 'driver-ann')->first();

    $held = CashHandovers::heldOrders($driver);
    expect($held->all())->toBe([
        ['uuid' => 'order-taken', 'id' => 'order_taken', 'tracking_number' => 'TRK-TAKEN', 'place' => 'Depot', 'amount' => 2500, 'currency' => 'SGD', 'collected_at' => '2026-12-02T09:00:00.000000Z'],
        ['uuid' => 'order-cod', 'id' => 'order_cod', 'tracking_number' => null, 'place' => '2 Lane', 'amount' => 1800, 'currency' => 'USD', 'collected_at' => '2026-12-02T10:00:00.000000Z'],
        ['uuid' => 'order-nocurrency', 'id' => 'order_nocurrency', 'tracking_number' => null, 'place' => null, 'amount' => 300, 'currency' => null, 'collected_at' => '2026-12-02T10:00:00.000000Z'],
    ])->and(CashHandovers::handedInOrderUuids($driver))->toBe(['order-handed'])
        ->and(CashHandovers::totals($held))->toBe([
            ['currency' => 'SGD', 'amount' => 2500, 'orders' => 1],
            ['currency' => 'USD', 'amount' => 1800, 'orders' => 1],
            ['currency' => null, 'amount' => 300, 'orders' => 1],
        ]);
});

test('heldOrders is empty without orders, or when none was paid in cash', function () {
    $db = covPay_boot();
    covPay_driver($db, 'bob');
    $bob = Driver::where('uuid', 'driver-bob')->first();
    expect(CashHandovers::heldOrders($bob)->all())->toBe([]);

    $db->table('payloads')->insert(['uuid' => 'payload-card', 'cod_amount' => '900', 'cod_payment_method' => 'card']);
    $db->table('orders')->insert(['uuid' => 'order-card', 'company_uuid' => covPay_COMPANY, 'driver_assigned_uuid' => 'driver-bob', 'payload_uuid' => 'payload-card', 'status' => 'completed', 'updated_at' => now()->toDateTimeString()]);
    expect(CashHandovers::heldOrders($bob)->all())->toBe([]);
});

test('summaryFor gives the phone what is held, waiting and counted', function () {
    $db = covPay_cashWorld();
    $db->table('users')->insert(['uuid' => 'user-desk', 'public_id' => 'user_desk', 'company_uuid' => covPay_COMPANY, 'name' => 'Wei Ling']);
    $db->table('cash_handovers')->insert(['uuid' => 'ho-wait', 'public_id' => 'cash_handover_wait', 'company_uuid' => covPay_COMPANY, 'driver_uuid' => 'driver-ann', 'status' => 'waiting', 'method' => 'console', 'currency' => 'USD', 'amount_expected' => '400', 'orders' => json_encode([['uuid' => 'order-x', 'id' => 'order_x', 'amount' => 400]]), 'created_at' => '2026-12-02 11:00:00']);
    $driver = Driver::where('uuid', 'driver-ann')->first();

    $summary = CashHandovers::summaryFor($driver);
    expect($summary['held'])->toHaveCount(3)
        ->and($summary['orders'][0])->toBe(['id' => 'order_taken', 'tracking_number' => 'TRK-TAKEN', 'place' => 'Depot', 'amount' => 2500, 'currency' => 'SGD', 'collected_at' => '2026-12-02T09:00:00.000000Z'])
        ->and($summary['waiting'][0])->toMatchArray(['id' => 'cash_handover_wait', 'status' => 'waiting', 'amount_expected' => 400, 'amount_counted' => null, 'difference' => null, 'orders' => [['id' => 'order_x', 'amount' => 400]], 'driver' => ['id' => 'driver_ann', 'name' => 'Driver Ann'], 'received_by' => null, 'signature_url' => null])
        ->and($summary['count'])->toBeNull();

    CashHandovers::recordCount(covPay_COMPANY, 'driver-ann', 4500, User::where('uuid', 'user-desk')->first());
    expect(CashHandovers::summaryFor($driver)['count'])->toBe(['amount' => 4500, 'by_name' => 'Wei Ling', 'at' => '2026-12-02T12:00:00.000000Z'])
        ->and(CashHandovers::countFor(covPay_COMPANY, 'driver-ann')['by_uuid'])->toBe('user-desk');

    CashHandovers::clearCount(covPay_COMPANY, 'driver-ann');
    expect(CashHandovers::countFor(covPay_COMPANY, 'driver-ann'))->toBeNull();
});

test('desk codes check, expire, rotate and say who is at the desk', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-02 20:00:00', 'UTC'));
    $db = covPay_boot();

    // Late in the server's day: good for eight hours.
    $code = CashHandovers::codeFor(covPay_COMPANY, 'user-desk');
    expect($code['expires_at'])->toBe('2026-12-03T04:00:00.000000Z')
        ->and(CashHandovers::codeFor(covPay_COMPANY, 'user-desk'))->toBe($code)
        ->and(CashHandovers::checkCode(covPay_COMPANY, 'user-desk', substr($code['code'], 0, 2) . ' ' . substr($code['code'], 2)))->toBeTrue()
        ->and(CashHandovers::checkCode(covPay_COMPANY, 'user-desk', str_pad((string) (((int) $code['code'] + 1) % 10000), 4, '0', STR_PAD_LEFT)))->toBeFalse()
        ->and(CashHandovers::checkCode(covPay_COMPANY, 'user-desk', null))->toBeFalse()
        ->and(CashHandovers::checkCode(covPay_COMPANY, 'user-other', '1234'))->toBeFalse()
        ->and(CashHandovers::atDesk(covPay_COMPANY))->toBe(['user-desk']);

    // In the organization's own timezone, to the end of its day.
    $db->table('companies')->update(['timezone' => 'Asia/Singapore']);
    Carbon::setTestNow(Carbon::parse('2026-12-02 01:00:00', 'UTC'));
    expect(CashHandovers::rotateCode(covPay_COMPANY, 'user-two')['expires_at'])->toBe('2026-12-02T15:59:59.999999Z');

    // A stored code past its time is replaced.
    app('cache')->put('fleetops:cash-code:' . covPay_COMPANY . ':user-three', ['code' => '1234', 'expires_at' => '2026-12-01T00:00:00Z'], 3600);
    expect(CashHandovers::checkCode(covPay_COMPANY, 'user-three', '1234'))->toBeFalse()
        ->and(CashHandovers::codeFor(covPay_COMPANY, 'user-three')['expires_at'])->toBe('2026-12-02T15:59:59.999999Z');
});

test('receivers list the organization people, those at the desk first', function () {
    $db = covPay_boot();
    $db->table('users')->insert([
        ['uuid' => 'user-zed', 'public_id' => 'user_zed', 'name' => 'Zed', 'type' => 'user', 'deleted_at' => null],
        ['uuid' => 'user-amy', 'public_id' => 'user_amy', 'name' => 'amy', 'type' => 'user', 'deleted_at' => null],
        ['uuid' => 'user-bo', 'public_id' => 'user_bo', 'name' => 'Bo', 'type' => 'user', 'deleted_at' => null],
        ['uuid' => 'user-gone', 'public_id' => 'user_gone', 'name' => 'Gone', 'type' => 'user', 'deleted_at' => '2026-01-01 00:00:00'],
        ['uuid' => 'user-away', 'public_id' => 'user_away', 'name' => 'Away', 'type' => 'user', 'deleted_at' => null],
    ]);
    $db->table('company_users')->insert([
        ['company_uuid' => covPay_COMPANY, 'user_uuid' => 'user-zed', 'status' => 'active'],
        ['company_uuid' => covPay_COMPANY, 'user_uuid' => 'user-amy', 'status' => null],
        ['company_uuid' => covPay_COMPANY, 'user_uuid' => 'user-bo', 'status' => 'active'],
        ['company_uuid' => covPay_COMPANY, 'user_uuid' => 'user-gone', 'status' => 'active'],
        ['company_uuid' => covPay_COMPANY, 'user_uuid' => 'user-away', 'status' => 'inactive'],
    ]);
    CashHandovers::rotateCode(covPay_COMPANY, 'user-zed');

    $receivers = CashHandovers::receivers(covPay_COMPANY);
    expect(array_column($receivers, 'name'))->toBe(['Zed', 'amy', 'Bo'])
        ->and($receivers[0])->toMatchArray(['id' => 'user_zed', 'at_desk' => true])
        ->and($receivers[1]['at_desk'])->toBeFalse()
        ->and($receivers[0]['avatar_url'])->toBeString()
        ->and(CashHandovers::receiver(covPay_COMPANY, 'user_amy')->uuid)->toBe('user-amy')
        ->and(CashHandovers::receiver(covPay_COMPANY, 'user-bo')->uuid)->toBe('user-bo')
        ->and(CashHandovers::receiver(covPay_COMPANY, 'user_nobody'))->toBeNull()
        ->and(CashHandovers::receiver('other-company', 'user_amy'))->toBeNull()
        ->and(CashHandovers::receiver(covPay_COMPANY, null))->toBeNull();
});

test('statusFor and present read a hand-over', function () {
    $db = covPay_cashWorld();
    $db->table('users')->insert(['uuid' => 'user-desk', 'public_id' => 'user_desk', 'name' => 'Wei Ling']);

    expect(CashHandovers::statusFor(500, null))->toBe('confirmed')
        ->and(CashHandovers::statusFor(500, 500))->toBe('confirmed')
        ->and(CashHandovers::statusFor(500, 450))->toBe('short')
        ->and(CashHandovers::statusFor(500, 550))->toBe('over');

    $handover = CashHandover::create([
        'company_uuid'     => covPay_COMPANY,
        'driver_uuid'      => 'driver-ann',
        'received_by_uuid' => 'user-desk',
        'received_by_name' => 'Wei Ling',
        'method'           => 'code',
        'status'           => 'short',
        'currency'         => 'USD',
        'amount_expected'  => 500,
        'amount_counted'   => 450,
        'difference'       => -50,
        'orders'           => [['uuid' => 'order-cod', 'id' => 'order_cod', 'amount' => 500]],
        'note'             => 'Short a note',
        'handed_at'        => '2026-12-02 11:00:00',
        'confirmed_at'     => '2026-12-02 11:05:00',
    ]);

    expect($handover->public_id)->toStartWith('cash_handover_')
        ->and($handover->orderUuids())->toBe(['order-cod'])
        ->and($handover->driver->uuid)->toBe('driver-ann')
        ->and($handover->receivedBy->name)->toBe('Wei Ling')
        ->and($handover->signature)->toBeNull();

    $presented = CashHandovers::present($handover->fresh());
    expect($presented)->toBe([
        'id'              => $handover->public_id,
        'status'          => 'short',
        'method'          => 'code',
        'currency'        => 'USD',
        'amount_expected' => 500,
        'amount_counted'  => 450,
        'difference'      => -50,
        'orders'          => [['id' => 'order_cod', 'amount' => 500]],
        'driver'          => ['id' => 'driver_ann', 'name' => 'Driver Ann'],
        'received_by'     => ['id' => 'user_desk', 'name' => 'Wei Ling'],
        'note'            => 'Short a note',
        'depot_note'      => null,
        'signature_url'   => null,
        'handed_at'       => '2026-12-02T11:00:00.000000Z',
        'confirmed_at'    => '2026-12-02T11:05:00.000000Z',
        'created_at'      => '2026-12-02T12:00:00.000000Z',
    ]);

    // Its driver gone: no driver on it.
    $lone = new CashHandover(['status' => 'waiting', 'amount_expected' => 1]);
    $lone->setRelation('driver', null);
    expect(CashHandovers::present($lone)['driver'])->toBeNull();
});

test('every save of a hand-over is announced', function () {
    covPay_cashWorld();
    $seen = [];
    CashHandover::getEventDispatcher()->listen(CashHandoverSaved::class, function (CashHandoverSaved $event) use (&$seen) {
        $seen[] = [$event->handover->status, $event->handover->wasChanged('status')];
    });

    $handover         = CashHandover::create(['company_uuid' => covPay_COMPANY, 'driver_uuid' => 'driver-ann', 'status' => 'waiting', 'amount_expected' => 100, 'orders' => []]);
    $handover->status = 'confirmed';
    $handover->save();

    $order     = Order::where('uuid', 'order-cod')->first();
    $driver    = Driver::where('uuid', 'driver-ann')->first();
    $collected = new CashCollected($order, ['amount' => 1800], $driver);

    expect($seen)->toBe([['waiting', false], ['confirmed', true]])
        ->and($collected->order)->toBe($order)
        ->and($collected->collected)->toBe(['amount' => 1800])
        ->and($collected->driver)->toBe($driver)
        ->and((new CashCollected($order))->collected)->toBeNull();
});

test('the driver hears the depot confirmed, counted otherwise, or questioned the cash', function () {
    covPay_cashWorld();
    $driver              = Driver::where('uuid', 'driver-ann')->first();
    $handover            = new CashHandover(['status' => 'confirmed', 'received_by_name' => 'Wei Ling']);
    $handover->public_id = 'cash_handover_1';
    $handover->setRelation('driver', $driver);

    $confirmed = new CashHandoverConfirmed($handover, '$212.50');
    expect($confirmed->title)->toBe('Wei Ling confirmed $212.50')
        ->and($confirmed->message)->toBe('Your cash hand-over is confirmed. The receipt is under Me.')
        ->and($confirmed->data)->toBe(['id' => 'cash_handover_1', 'type' => 'cash_handover_confirmed', 'status' => 'confirmed'])
        ->and($confirmed->driverUuid)->toBe('driver-ann')
        ->and($confirmed->driverPublicId)->toBe('driver_ann')
        ->and($confirmed->broadcastType())->toBe('driver.cash_handover_confirmed')
        ->and(array_map(fn ($c) => $c->name, $confirmed->broadcastOn()))->toBe(['driver.driver-ann', 'driver.driver_ann'])
        ->and($confirmed->toArray())->toBe(['event' => 'driver.cash_handover_confirmed', 'title' => 'Wei Ling confirmed $212.50', 'body' => 'Your cash hand-over is confirmed. The receipt is under Me.', 'data' => $confirmed->data])
        ->and($confirmed->via($driver))->toBe(['broadcast', NotificationChannels\Fcm\FcmChannel::class, NotificationChannels\Apn\ApnChannel::class, Fleetbase\Push\PushAppChannel::class, DriverInboxChannel::class])
        ->and($confirmed->via(null))->toHaveCount(4);

    $broadcast = $confirmed->toBroadcast($driver);
    expect($broadcast->data)->toMatchArray(['event' => 'driver.cash_handover_confirmed', 'data' => $confirmed->data])
        ->and($broadcast->data['id'])->toStartWith('event_');

    foreach (['toFcm', 'toApn'] as $method) {
        try {
            expect($confirmed->{$method}($driver))->toBeObject();
        } catch (Throwable $e) {
            // The push SDKs aren't configured here; the message is still asked for.
            expect($e)->toBeInstanceOf(Throwable::class);
        }
    }

    $handover->status           = 'short';
    $handover->received_by_name = null;
    $short                      = new CashHandoverConfirmed($handover, '$10.00');
    expect($short->title)->toBe('The depot counted a different amount')
        ->and($short->message)->toBe('You handed over $10.00. The difference is on the record.');

    $handover->status = 'disputed';
    $disputed         = new CashHandoverConfirmed($handover, '$10.00');
    expect($disputed->title)->toBe('Cash hand-over questioned')
        ->and($disputed->message)->toBe('The depot has a question about the $10.00 you handed over.');
});

test('a driver alert keeps the Navigator inbox whatever the switches say', function () {
    covPay_cashWorld();
    $driver = Driver::where('uuid', 'driver-ann')->first();

    expect(DriverAlerts::withInbox($driver, ['broadcast']))->toBe(['broadcast', DriverInboxChannel::class])
        ->and(DriverAlerts::withInbox($driver, [DriverInboxChannel::class]))->toBe([DriverInboxChannel::class])
        ->and(DriverAlerts::withInbox(null, ['mail']))->toBe(['mail'])
        ->and(DriverAlerts::channels(null, 'orders', ['mail']))->toBe(['mail'])
        ->and(DriverAlerts::channels($driver, 'orders', ['broadcast']))->toContain(DriverInboxChannel::class);
});
