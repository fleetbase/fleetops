<?php

require_once __DIR__ . '/CovPaySupport.php';

use Fleetbase\FleetOps\Contracts\AdhocDispatchStrategy;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Support\AdhocDispatch\AdhocDispatch;
use Fleetbase\FleetOps\Support\AdhocDispatch\SequentialStrategy;
use Illuminate\Support\Carbon;

beforeEach(function () {
    $this->covPayStrategy = app()->bound(SequentialStrategy::class) ? app(SequentialStrategy::class) : null;
});

afterEach(function () {
    if ($this->covPayStrategy) {
        app()->instance(SequentialStrategy::class, $this->covPayStrategy);
    } else {
        app()->offsetUnset(SequentialStrategy::class);
    }
    covPay_events(false);
    Carbon::setTestNow();
});

if (!function_exists('covPay_reofferWorld')) {
    function covPay_reofferWorld(): Illuminate\Database\SQLiteConnection
    {
        Carbon::setTestNow(Carbon::parse('2026-12-02 12:00:00', 'UTC'));
        $db = covPay_boot([
            'orders'       => ['public_id', 'internal_id', 'company_uuid', 'driver_assigned_uuid', 'payload_uuid', 'order_config_uuid', 'status', 'adhoc', 'adhoc_strategy', 'dispatched', 'dispatched_at', 'started', 'meta', 'type'],
            'order_offers' => ['public_id', 'company_uuid', 'order_uuid', 'driver_uuid', 'status', 'distance', 'expires_at', 'responded_at'],
        ]);
        covPay_driver($db, 'ann');
        covPay_driver($db, 'bob');

        // The company's strategy, standing in for the offers it would make: one each to Ann and Bob.
        app()->instance(SequentialStrategy::class, new class implements AdhocDispatchStrategy {
            public array $dispatched = [];

            public function name(): string
            {
                return 'sequential';
            }

            public function label(): string
            {
                return 'One at a time';
            }

            public function description(): string
            {
                return '';
            }

            public function listsOpenly(): bool
            {
                return false;
            }

            public function dispatch(Order $order): void
            {
                $this->dispatched[] = $order->public_id;
                foreach (['driver-ann', 'driver-bob'] as $driver) {
                    Fleetbase\FleetOps\Models\OrderOffer::create(['company_uuid' => $order->company_uuid, 'order_uuid' => $order->uuid, 'driver_uuid' => $driver, 'status' => 'pending']);
                }
            }

            public function redispatch(Order $order, bool $testing = false): int
            {
                return 0;
            }

            public function accept(Order $order, Driver $driver): bool
            {
                return false;
            }

            public function decline(Order $order, Driver $driver): bool
            {
                return false;
            }
        });

        return $db;
    }
}

if (!function_exists('covPay_adhocOrder')) {
    function covPay_adhocOrder(Illuminate\Database\SQLiteConnection $db, string $key, array $values = []): Order
    {
        $db->table('orders')->insert(array_merge([
            'uuid'                 => 'order-' . $key, 'public_id' => 'order_' . $key, 'company_uuid' => covPay_COMPANY, 'status' => 'dispatched', 'adhoc' => 1, 'dispatched' => 1,
            'driver_assigned_uuid' => null, 'started' => 0, 'dispatched_at' => '2026-12-02 10:00:00', 'meta' => json_encode(['dispatch_outcome' => 'no_driver_found', 'keep' => 'me']),
        ], $values));

        return Order::where('uuid', 'order-' . $key)->first();
    }
}

test('an open adhoc order is offered afresh: the earlier round set aside, the outcome cleared, the clock restarted', function () {
    $db    = covPay_reofferWorld();
    $order = covPay_adhocOrder($db, 'open');
    $db->table('order_offers')->insert([
        ['uuid' => 'offer-old', 'public_id' => 'offer_old', 'company_uuid' => covPay_COMPANY, 'order_uuid' => 'order-open', 'driver_uuid' => 'driver-ann', 'status' => 'declined'],
        ['uuid' => 'offer-other', 'public_id' => 'offer_other', 'company_uuid' => covPay_COMPANY, 'order_uuid' => 'order-else', 'driver_uuid' => 'driver-bob', 'status' => 'declined'],
    ]);

    expect(AdhocDispatch::canReoffer($order))->toBeTrue()
        ->and(AdhocDispatch::reoffer($order))->toBe(2);

    $row = $db->table('orders')->where('uuid', 'order-open')->first();
    expect($db->table('order_offers')->where('uuid', 'offer-old')->value('deleted_at'))->not->toBeNull()
        ->and($db->table('order_offers')->where('uuid', 'offer-other')->value('deleted_at'))->toBeNull()
        ->and(json_decode($row->meta, true))->toBe(['dispatch_outcome' => null, 'keep' => 'me'])
        ->and(Carbon::parse($row->dispatched_at)->toDateTimeString())->toBe('2026-12-02 12:00:00')
        ->and(app(SequentialStrategy::class)->dispatched)->toBe(['order_open']);

    // Offered again with no outcome on record: meta is left as it is.
    $clean = covPay_adhocOrder($db, 'clean', ['meta' => json_encode(['keep' => 'me'])]);
    expect(AdhocDispatch::reoffer($clean))->toBe(2)
        ->and(json_decode($db->table('orders')->where('uuid', 'order-clean')->value('meta'), true))->toBe(['keep' => 'me']);
});

test('an order not adhoc, not dispatched, taken, started or ended is not offered again', function () {
    $db = covPay_reofferWorld();

    foreach ([
        'notadhoc'   => ['adhoc' => 0],
        'notsent'    => ['dispatched' => 0],
        'taken'      => ['driver_assigned_uuid' => 'driver-ann'],
        'started'    => ['started' => 1],
        'completed'  => ['status' => 'completed'],
        'canceled'   => ['status' => 'canceled'],
    ] as $key => $values) {
        $order = covPay_adhocOrder($db, $key, $values);
        expect(AdhocDispatch::canReoffer($order))->toBeFalse()
            ->and(AdhocDispatch::reoffer($order))->toBe(0);
    }
    expect(app(SequentialStrategy::class)->dispatched)->toBe([])
        ->and($db->table('order_offers')->count())->toBe(0);
});
