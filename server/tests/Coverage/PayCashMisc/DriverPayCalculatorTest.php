<?php

require_once __DIR__ . '/CovPaySupport.php';

use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Support\DriverPayCalculator;
use Fleetbase\FleetOps\Support\DriverPayPlans;
use Fleetbase\Models\User;
use Illuminate\Support\Carbon;

afterEach(function () {
    covPay_events(false);
    Carbon::setTestNow();
});

if (!function_exists('covPay_calcFacts')) {
    function covPay_calcFacts(array $facts = []): array
    {
        return array_merge([
            'failed'          => false,
            'fee'             => 4000,
            'fee_with_tax'    => 4400,
            'order_total'     => 5000,
            'fee_currency'    => 'USD',
            'distance_m'      => 12400,
            'extra_waypoints' => 2,
            'items'           => 3,
            'started_at'      => Carbon::parse('2026-12-02 09:00:00', 'UTC'),
            'finished_at'     => Carbon::parse('2026-12-02 10:30:00', 'UTC'),
            'tip'             => 0,
            'waits'           => [],
            'set'             => [],
        ], $facts);
    }
}

if (!function_exists('covPay_lineKeys')) {
    function covPay_lineKeys(array $result): array
    {
        return array_column($result['lines'], 'amount', 'key');
    }
}

if (!function_exists('covPay_seedPlan')) {
    function covPay_seedPlan($db, array $rule, array $plan = []): void
    {
        $db->table('driver_pay_plans')->insert(array_merge([
            'uuid'         => 'plan-default',
            'public_id'    => 'pay_plan_default',
            'company_uuid' => covPay_COMPANY,
            'name'         => 'Standard',
            'is_default'   => 1,
            'pays_per_job' => 1,
            'shows_pay'    => 1,
            'rule'         => json_encode($rule),
        ], $plan));
    }
}

if (!function_exists('covPay_seedOrder')) {
    /** An order with its payload, tracking number and finishing status; returns its uuid. */
    function covPay_seedOrder($db, string $key, array $order = [], ?string $finishedAt = '2026-12-02 10:30:00'): string
    {
        $db->table('tracking_numbers')->insert(['uuid' => 'tn-' . $key, 'company_uuid' => covPay_COMPANY, 'tracking_number' => 'TRK-' . strtoupper($key), 'owner_uuid' => 'order-' . $key]);
        $db->table('payloads')->insert(['uuid' => 'payload-' . $key, 'company_uuid' => covPay_COMPANY, 'pickup_uuid' => 'place-pick', 'dropoff_uuid' => 'place-drop']);
        if ($finishedAt) {
            $db->table('tracking_statuses')->insert(['uuid' => 'ts-' . $key, 'tracking_number_uuid' => 'tn-' . $key, 'code' => 'COMPLETED', 'created_at' => $finishedAt]);
        }
        $db->table('orders')->insert(array_merge([
            'uuid'                 => 'order-' . $key,
            'public_id'            => 'order_' . $key,
            'company_uuid'         => covPay_COMPANY,
            'driver_assigned_uuid' => 'driver-ann',
            'payload_uuid'         => 'payload-' . $key,
            'tracking_number_uuid' => 'tn-' . $key,
            'status'               => 'completed',
            'distance'             => '5000',
            'updated_at'           => $finishedAt ?? '2026-12-02 10:30:00',
        ], $order));

        return 'order-' . $key;
    }
}

test('compute pays a fixed job with every extra, the minimum and bonuses', function () {
    $rule = [
        'base'    => ['type' => 'fixed', 'amount' => 500],
        'extras'  => [
            'per_km'       => ['on' => true, 'amount' => 30],
            'per_waypoint' => ['on' => true, 'amount' => 50],
            'per_item'     => ['on' => true, 'amount' => 10],
            'waiting'      => ['on' => true, 'amount_per_min' => 5, 'free_minutes' => 10],
        ],
        'limits'  => ['min' => 2000],
        'bonuses' => [
            ['id' => 'night', 'type' => 'time_window', 'name' => 'Late', 'amount' => 100, 'from' => '10:00', 'to' => '11:00', 'days' => [3]],
            ['id' => 'overnight', 'type' => 'time_window', 'name' => 'Overnight', 'amount' => 70, 'from' => '22:00', 'to' => '11:00'],
            ['id' => 'monday', 'type' => 'time_window', 'name' => 'Monday only', 'amount' => 999, 'days' => [1]],
            ['id' => 'off', 'type' => 'time_window', 'name' => 'Off', 'amount' => 999, 'on' => false],
            ['id' => 'wk', 'type' => 'weekly_target', 'name' => 'Weekly', 'amount' => 1500, 'jobs' => 20],
            ['id' => 'wk2', 'type' => 'weekly_target', 'name' => 'Other weekly', 'amount' => 1500, 'jobs' => 30],
        ],
    ];

    $result = DriverPayCalculator::compute($rule, covPay_calcFacts(['waits' => [25, 4], 'tip' => 300]), ['weekly_bonuses' => ['wk'], 'adjustment' => ['amount' => -50, 'reason' => 'Late start', 'by' => 'Dispatch']]);

    expect(covPay_lineKeys($result))->toBe([
        'base'            => 500,
        'per_km'          => 372,
        'per_waypoint'    => 100,
        'per_item'        => 30,
        'waiting'         => 75,
        'min'             => 923,
        'bonus:night'     => 100,
        'bonus:overnight' => 70,
        'bonus:wk'        => 1500,
        'tip'             => 300,
        'adjustment'      => -50,
    ])->and($result['total'])->toBe(3920)
        ->and($result['pay'])->toBe(3620)
        ->and($result['tip'])->toBe(300)
        ->and($result['notes'])->toBe([])
        ->and($result['lines'][1]['label'])->toBe('12.4 km × $0.30')
        ->and($result['lines'][2]['label'])->toBe('2 extra waypoints × $0.50')
        ->and($result['lines'][3]['label'])->toBe('3 items × $0.10')
        ->and($result['lines'][4]['detail'])->toBe('15 min × $0.05 after the first 10 min')
        ->and($result['lines'][5]['label'])->toBe('Raised to the $20.00 minimum')
        ->and($result['lines'][8]['label'])->toBe('Weekly: 20 jobs this week')
        ->and($result['lines'][10]['label'])->toBe('Adjusted −$0.50 by Dispatch: Late start');
});

test('compute reports a met minimum, a cap, singular counts and dispatch-set parts', function () {
    $rule = [
        'base'   => ['type' => 'fixed', 'amount' => 5000],
        'extras' => [
            'per_waypoint' => ['on' => true, 'amount' => 50],
            'per_item'     => ['on' => true, 'amount' => 10],
            'per_km'       => ['on' => true, 'amount' => 30],
            'tips'         => ['on' => false],
        ],
        'limits' => ['min' => 100, 'max' => 3000],
    ];

    $met = DriverPayCalculator::compute($rule, covPay_calcFacts(['extra_waypoints' => 1, 'items' => 1, 'distance_m' => null, 'tip' => 200]));
    expect(covPay_lineKeys($met))->toMatchArray(['base' => 5000, 'per_km' => 0, 'per_waypoint' => 50, 'per_item' => 10, 'min' => 0, 'max' => -2060])
        ->and($met['lines'][2]['label'])->toBe('1 extra waypoint × $0.50')
        ->and($met['lines'][3]['label'])->toBe('1 item × $0.10')
        ->and($met['lines'][4]['label'])->toBe('At least $1.00 met')
        ->and($met['total'])->toBe(3000)
        ->and($met['notes'])->toBe(['no_distance', 'tips_off']);

    $set = DriverPayCalculator::compute($rule, covPay_calcFacts(['set' => ['base' => '700', 'extra' => 'x5']]));
    expect($set['lines'][0])->toBe(['key' => 'base', 'label' => 'Set by dispatch', 'amount' => 700, 'title' => 'Base pay', 'detail' => 'Set by dispatch']);

    $setExtra = DriverPayCalculator::compute(['extras' => ['per_waypoint' => ['on' => true, 'amount' => 50]]], covPay_calcFacts(['set' => ['extra' => 125]]));
    expect(covPay_lineKeys($setExtra))->toBe(['base' => 0, 'per_waypoint' => 125]);
});

test('compute shares the fee on each basis and says when there is none', function () {
    $share = fn (string $basis, array $facts = []) => DriverPayCalculator::compute(['base' => ['type' => 'fee_share', 'percent' => 25, 'fee_basis' => $basis]], covPay_calcFacts($facts), ['currency' => 'usd']);

    $fee = $share('delivery_fee');
    expect($fee['lines'][0])->toBe(['key' => 'base', 'label' => '25% of $40.00 fee', 'amount' => 1000, 'title' => '25% of the delivery fee', 'detail' => '$40.00 fee · your rate']);

    expect($share('delivery_fee_with_tax')['lines'][0]['amount'])->toBe(1100)
        ->and($share('order_total')['lines'][0]['title'])->toBe('25% of the order total');

    $other = $share('delivery_fee', ['fee_currency' => 'GBP']);
    expect($other['notes'])->toBe(['fee_currency_differs'])
        ->and($other['lines'][0]['label'])->toBe('25% of £40.00 fee');

    $none = $share('order_total', ['order_total' => null]);
    expect($none['notes'])->toBe(['no_fee'])
        ->and($none['lines'][0]['amount'])->toBe(0)
        ->and($none['lines'][0]['detail'])->toBe('No order total on this order');

    expect($share('delivery_fee', ['fee' => null])['lines'][0]['detail'])->toBe('No delivery fee on this order');
});

test('compute pays hourly on the job, on shift, and falls back when there is no time', function () {
    $hourly = fn (string $basis, array $facts = [], array $context = []) => DriverPayCalculator::compute(['base' => ['type' => 'hourly', 'amount' => 1500, 'hourly_basis' => $basis]], covPay_calcFacts($facts), $context);

    $job = $hourly('on_job');
    expect($job['lines'][0])->toBe(['key' => 'base', 'label' => '1 h 30 min × $15.00/h', 'amount' => 2250, 'title' => 'Time on the job', 'detail' => '1 h 30 min × $15.00/h']);

    $shift = $hourly('shift', [], ['shift_seconds' => 7200]);
    expect($shift['lines'][0]['label'])->toBe('2 h × $15.00/h')
        ->and($shift['lines'][0]['title'])->toBe('Time on shift')
        ->and($shift['lines'][0]['amount'])->toBe(3000);

    $fallback = $hourly('shift', ['started_at' => Carbon::parse('2026-12-02 10:00:00'), 'finished_at' => Carbon::parse('2026-12-02 10:45:00')]);
    expect($fallback['notes'])->toBe(['shift_fallback'])
        ->and($fallback['lines'][0]['label'])->toBe('45 min × $15.00/h');

    $none = $hourly('on_job', ['started_at' => null]);
    expect($none['notes'])->toBe(['no_time'])
        ->and($none['lines'][0]['amount'])->toBe(0)
        ->and($none['lines'][0]['label'])->toBe('0 min × $15.00/h');

    // No base at all, and no finish time: bonuses are read against now.
    Carbon::setTestNow(Carbon::parse('2026-12-02 10:15:00', 'UTC'));
    $nobase = DriverPayCalculator::compute(['base' => ['type' => 'none'], 'bonuses' => [['id' => 'now', 'type' => 'time_window', 'amount' => 10, 'from' => '10:00', 'to' => '10:30']]], covPay_calcFacts(['finished_at' => null]));
    expect(covPay_lineKeys($nobase))->toBe(['bonus:now' => 10]);
});

test('compute pays a failed attempt only, and nothing per job when salaried', function () {
    $rule = ['base' => ['amount' => 500], 'extras' => ['attempt' => ['on' => true, 'amount' => 200]], 'limits' => ['min' => 1000]];

    $failed = DriverPayCalculator::compute($rule, covPay_calcFacts(['failed' => true, 'tip' => 100]));
    expect(covPay_lineKeys($failed))->toBe(['attempt' => 200, 'tip' => 100])
        ->and($failed['lines'][0]['title'])->toBe("Couldn't deliver");

    $setAttempt = DriverPayCalculator::compute($rule, covPay_calcFacts(['failed' => true, 'set' => ['attempt' => 350]]));
    expect($setAttempt['lines'][0])->toMatchArray(['key' => 'attempt', 'label' => 'Set by dispatch', 'amount' => 350]);

    expect(DriverPayCalculator::compute(['base' => ['amount' => 500]], covPay_calcFacts(['failed' => true]))['lines'])->toBe([]);

    $salaried = DriverPayCalculator::compute($rule, covPay_calcFacts(['tip' => 100]), ['pays_per_job' => false, 'adjustment' => ['amount' => 250]]);
    expect(covPay_lineKeys($salaried))->toBe(['tip' => 100, 'adjustment' => 250])
        ->and($salaried['notes'])->toBe(['salaried'])
        ->and($salaried['lines'][1]['label'])->toBe('Adjusted +$2.50');

    // The older switch still reads the same when the newer one is absent.
    expect(DriverPayCalculator::compute($rule, covPay_calcFacts(), ['shows_pay' => false])['notes'])->toBe(['salaried'])
        ->and(DriverPayCalculator::compute($rule, covPay_calcFacts(), ['adjustment' => ['amount' => 0]])['lines'])->toHaveCount(2);
});

test('console and app lines keep their own shapes', function () {
    $lines = [
        ['key' => 'base', 'label' => 'Base pay', 'title' => 'Base', 'detail' => 'd', 'amount' => '500'],
        ['key' => 'tip', 'label' => 'Tip', 'amount' => 100],
        ['key' => 'adjustment', 'label' => 'Adjusted', 'amount' => -20],
        ['label' => 'Odd'],
    ];

    expect(DriverPayCalculator::consoleLines($lines))->toBe([
        ['key' => 'base', 'label' => 'Base pay', 'amount' => 500],
        ['key' => 'tip', 'label' => 'Tip', 'amount' => 100],
        ['key' => 'adjustment', 'label' => 'Adjusted', 'amount' => -20],
        ['key' => null, 'label' => 'Odd', 'amount' => 0],
    ])->and(DriverPayCalculator::appLines($lines))->toBe([
        ['key' => 'base', 'label' => 'Base', 'detail' => 'd', 'amount' => 500],
        ['key' => null, 'label' => 'Odd', 'detail' => null, 'amount' => 0],
    ]);
});

test('stored reads the pay of an order, its meta or its JSON', function () {
    $pay   = ['lines' => [['key' => 'base', 'amount' => 1]], 'total' => 1];
    $order = new Order();
    $order->setRawAttributes(['meta' => json_encode(['driver_pay' => $pay])]);

    expect(DriverPayCalculator::stored($order))->toBe($pay)
        ->and(DriverPayCalculator::stored(json_encode(['driver_pay' => $pay])))->toBe($pay)
        ->and(DriverPayCalculator::stored(['driver_pay' => ['base' => 500]]))->toBeNull()
        ->and(DriverPayCalculator::stored('not json'))->toBeNull()
        ->and(DriverPayCalculator::stored(null))->toBeNull();
});

test('facts read the fee, waypoints, items, waits and finish time from the order', function () {
    $db = covPay_boot();
    covPay_seedOrder($db, 'one', [
        'purchase_rate_uuid' => 'rate-1',
        'meta'               => json_encode(['tip' => 250, 'driver_pay' => ['base' => 900, 'hold' => true]]),
        'started_at'         => '2026-12-02 09:00:00',
        'distance'           => '12345.6',
    ], null);
    $db->table('purchase_rates')->insert(['uuid' => 'rate-1', 'service_quote_uuid' => 'quote-1', 'transaction_uuid' => 'tx-1']);
    $db->table('service_quotes')->insert(['uuid' => 'quote-1', 'amount' => '4000', 'currency' => 'sgd']);
    $db->table('transactions')->insert(['uuid' => 'tx-1', 'amount' => '4600', 'tax_amount' => '320', 'currency' => 'usd']);
    $db->table('waypoints')->insert([
        ['uuid' => 'wp-1', 'payload_uuid' => 'payload-one', 'type' => 'pickup', 'tracking_number_uuid' => 'tn-wp1', 'deleted_at' => null],
        ['uuid' => 'wp-2', 'payload_uuid' => 'payload-one', 'type' => 'dropoff', 'tracking_number_uuid' => 'tn-wp2', 'deleted_at' => null],
        ['uuid' => 'wp-3', 'payload_uuid' => 'payload-one', 'type' => 'dropoff', 'tracking_number_uuid' => null, 'deleted_at' => null],
        ['uuid' => 'wp-4', 'payload_uuid' => 'payload-one', 'type' => 'dropoff', 'tracking_number_uuid' => null, 'deleted_at' => '2026-12-01 00:00:00'],
    ]);
    $db->table('entities')->insert([
        ['uuid' => 'en-1', 'payload_uuid' => 'payload-one'],
        ['uuid' => 'en-2', 'payload_uuid' => 'payload-one'],
    ]);
    $db->table('tracking_statuses')->insert([
        ['uuid' => 's1', 'tracking_number_uuid' => 'tn-wp1', 'code' => 'ARRIVED', 'created_at' => '2026-12-02 09:10:00'],
        ['uuid' => 's2', 'tracking_number_uuid' => 'tn-wp1', 'code' => 'PICKED_UP', 'created_at' => '2026-12-02 09:32:30'],
        ['uuid' => 's3', 'tracking_number_uuid' => 'tn-wp2', 'code' => 'provider_arrived', 'created_at' => '2026-12-02 10:00:00'],
        ['uuid' => 's4', 'tracking_number_uuid' => 'tn-wp2', 'code' => 'DROPPED', 'created_at' => '2026-12-02 10:00:30'],
        ['uuid' => 's5', 'tracking_number_uuid' => 'tn-one', 'code' => 'ARRIVED', 'created_at' => '2026-12-02 10:20:00'],
        ['uuid' => 's6', 'tracking_number_uuid' => 'tn-one', 'code' => 'COMPLETED', 'created_at' => '2026-12-02 10:45:00'],
    ]);

    $facts = DriverPayCalculator::facts(Order::where('uuid', 'order-one')->first());

    expect($facts)->toMatchArray([
        'order_uuid'      => 'order-one',
        'id'              => 'order_one',
        'tracking_number' => 'TRK-ONE',
        'status'          => 'completed',
        'failed'          => false,
        'fee'             => 4000,
        'fee_with_tax'    => 4320,
        'order_total'     => 4600,
        'fee_currency'    => 'SGD',
        'distance_m'      => 12346,
        'waypoints'       => 5,
        'extra_waypoints' => 2,
        'items'           => 2,
        'tip'             => 250,
        'waits'           => [22, 25],
        'set'             => ['base' => 900],
    ])->and($facts['started_at']->toDateTimeString())->toBe('2026-12-02 09:00:00')
        ->and($facts['finished_at']->toDateTimeString())->toBe('2026-12-02 10:45:00');

    // Asked with a finish time, that time; with nothing to go on, nothing.
    $at = Carbon::parse('2026-12-03 08:00:00', 'Asia/Singapore');
    expect(DriverPayCalculator::facts(Order::where('uuid', 'order-one')->first(), $at)['finished_at']->toIso8601String())->toBe('2026-12-03T00:00:00+00:00');
});

test('facts fall back to the order transaction, and survive missing tables', function () {
    $db = covPay_boot();
    covPay_seedOrder($db, 'two', ['transaction_uuid' => 'tx-2', 'payload_uuid' => null, 'tracking_number_uuid' => null, 'distance' => null, 'status' => 'failed', 'meta' => json_encode(['driver_pay' => ['tip' => 'lots']])], null);
    $db->table('transactions')->insert(['uuid' => 'tx-2', 'amount' => '0', 'tax_amount' => '-5', 'currency' => 'eur']);

    $facts = DriverPayCalculator::facts(Order::where('uuid', 'order-two')->first());
    expect($facts)->toMatchArray(['fee' => null, 'fee_with_tax' => null, 'order_total' => null, 'fee_currency' => 'EUR', 'distance_m' => null, 'waypoints' => 0, 'extra_waypoints' => 0, 'items' => 0, 'tip' => 0, 'waits' => [], 'failed' => true, 'finished_at' => null, 'started_at' => null, 'tracking_number' => null]);

    // A quote with no amount, and a transaction without currency: no fee and no currency.
    covPay_seedOrder($db, 'three', ['purchase_rate_uuid' => 'rate-3'], null);
    $db->table('purchase_rates')->insert(['uuid' => 'rate-3', 'service_quote_uuid' => 'quote-3', 'transaction_uuid' => 'tx-3']);
    $db->table('service_quotes')->insert(['uuid' => 'quote-3', 'amount' => '0', 'currency' => null]);
    $db->table('transactions')->insert(['uuid' => 'tx-3', 'amount' => '100', 'tax_amount' => '10', 'currency' => null]);
    expect(DriverPayCalculator::facts(Order::where('uuid', 'order-three')->first()))->toMatchArray(['fee' => null, 'fee_currency' => null, 'order_total' => 100]);

    // A quote with an amount but no currency.
    $db->table('service_quotes')->where('uuid', 'quote-3')->update(['amount' => '700']);
    expect(DriverPayCalculator::facts(Order::where('uuid', 'order-three')->first()))->toMatchArray(['fee' => 700, 'fee_currency' => null]);

    // An order under way, its statuses unreadable: no waits and no finish time.
    $db->table('orders')->where('uuid', 'order-three')->update(['status' => 'started']);
    $db->getSchemaBuilder()->drop('purchase_rates');
    $db->getSchemaBuilder()->drop('tracking_statuses');
    expect(DriverPayCalculator::facts(Order::where('uuid', 'order-three')->first()))->toMatchArray(['fee' => null, 'waits' => [], 'finished_at' => null]);
});

test('record works out and keeps a finished job once, and adjust changes it', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-02 11:00:00', 'UTC'));
    $db = covPay_boot();
    $db->table('settings')->insert(['key' => 'fleet-ops.driver-pay-settings.' . covPay_COMPANY, 'value' => json_encode(['currency' => 'usd'])]);
    covPay_driver($db, 'ann', [], ['timezone' => 'Asia/Singapore']);
    covPay_seedPlan($db, [
        'base'    => ['amount' => 500],
        'bonuses' => [['id' => 'wk', 'type' => 'weekly_target', 'name' => 'Weekly', 'amount' => 1000, 'jobs' => 2]],
    ]);
    covPay_seedOrder($db, 'earlier', ['meta' => json_encode(['driver_pay' => ['lines' => [['key' => 'base', 'amount' => 500]]]])], '2026-12-01 10:00:00');
    covPay_seedOrder($db, 'now', ['meta' => json_encode(['tip' => 150])], '2026-12-02 10:30:00');
    $db->table('users')->insert(['uuid' => 'user-boss', 'public_id' => 'user_boss', 'company_uuid' => covPay_COMPANY, 'name' => 'Boss']);

    $order = Order::where('uuid', 'order-now')->first();
    $pay   = DriverPayCalculator::record($order);

    expect(array_column($pay['lines'], 'amount', 'key'))->toBe(['base' => 500, 'bonus:wk' => 1000, 'tip' => 150])
        ->and($pay)->toMatchArray(['total' => 1650, 'pay' => 1500, 'tip' => 150, 'currency' => 'USD', 'plan_id' => 'pay_plan_default', 'plan_name' => 'Standard', 'outcome' => 'completed', 'distance_m' => 5000, 'waypoints' => 2])
        ->and($pay['finished_at'])->toBe('2026-12-02T11:00:00.000000Z')
        ->and(DriverPayCalculator::stored($db->table('orders')->where('uuid', 'order-now')->value('meta'))['total'])->toBe(1650)
        ->and($order->meta['driver_pay']['total'])->toBe(1650)
        ->and($order->isDirty('meta'))->toBeFalse();

    // Recorded already: kept as it was.
    $db->table('driver_pay_plans')->update(['rule' => json_encode(['base' => ['amount' => 9999]])]);
    expect(DriverPayCalculator::record(Order::where('uuid', 'order-now')->first())['total'])->toBe(1650);

    // Adjusted by dispatch, then the adjustment survives a forced recount, then is cleared.
    $boss     = User::where('uuid', 'user-boss')->first();
    $adjusted = DriverPayCalculator::adjust(Order::where('uuid', 'order-now')->first(), -200, 'Damaged box', $boss);
    expect($adjusted['adjustment'])->toMatchArray(['amount' => -200, 'reason' => 'Damaged box', 'by' => 'Boss', 'by_uuid' => 'user-boss'])
        ->and($adjusted['total'])->toBe(1450)
        ->and($adjusted['pay'])->toBe(1300)
        ->and(end($adjusted['lines'])['label'])->toBe('Adjusted −$2.00 by Boss: Damaged box');

    $forced = DriverPayCalculator::record(Order::where('uuid', 'order-now')->first(), true);
    expect(array_column($forced['lines'], 'amount', 'key'))->toBe(['base' => 9999, 'tip' => 150, 'adjustment' => -200])
        ->and($forced['adjustment']['amount'])->toBe(-200)
        ->and($forced['finished_at'])->toBe('2026-12-02T10:30:00.000000Z');

    $cleared = DriverPayCalculator::adjust(Order::where('uuid', 'order-now')->first(), 0, null, null);
    expect($cleared)->not->toHaveKey('adjustment')
        ->and(array_column($cleared['lines'], 'key'))->toBe(['base', 'tip'])
        ->and($cleared['total'])->toBe(10149);
});

test('record leaves unfinished, unassigned and driverless orders alone', function () {
    $db = covPay_boot();
    covPay_seedPlan($db, ['base' => ['amount' => 500]]);
    covPay_seedOrder($db, 'open', ['status' => 'started']);
    covPay_seedOrder($db, 'nobody', ['driver_assigned_uuid' => null]);
    covPay_seedOrder($db, 'ghost', ['driver_assigned_uuid' => 'driver-gone']);

    expect(DriverPayCalculator::record(Order::where('uuid', 'order-open')->first()))->toBeNull()
        ->and(DriverPayCalculator::record(Order::where('uuid', 'order-nobody')->first()))->toBeNull()
        ->and(DriverPayCalculator::record(Order::where('uuid', 'order-ghost')->first()))->toBeNull()
        ->and(DriverPayCalculator::adjust(Order::where('uuid', 'order-ghost')->first(), 100, 'x', null))->toBeNull();
});

test('a failed job on shift pay records the attempt and its shift time', function () {
    $db = covPay_boot();
    covPay_driver($db, 'ann');
    covPay_seedPlan($db, ['base' => ['type' => 'hourly', 'amount' => 3600, 'hourly_basis' => 'shift'], 'extras' => ['attempt' => ['on' => true, 'amount' => 250]]]);
    covPay_seedOrder($db, 'fail', ['status' => 'failed'], '2026-12-02 12:00:00');

    $pay = DriverPayCalculator::record(Order::where('uuid', 'order-fail')->first(), true);
    expect($pay['outcome'])->toBe('attempt_failed')
        ->and(array_column($pay['lines'], 'amount', 'key'))->toBe(['attempt' => 250]);
});

test('shiftSeconds counts from the duty start or the previous job in it', function () {
    $db = covPay_boot();
    covPay_driver($db, 'ann');
    $driver      = Driver::where('uuid', 'driver-ann')->first();
    $order       = new Order(['status' => 'completed']);
    $order->uuid = 'order-this';
    $finished    = Carbon::parse('2026-12-02 12:00:00', 'UTC');
    $shift       = new ReflectionMethod(DriverPayCalculator::class, 'shiftSeconds');

    expect($shift->invoke(null, $driver, $order, $finished))->toBeNull();

    $db->table('driver_duty_periods')->insert(['uuid' => 'duty-1', 'driver_uuid' => 'driver-ann', 'started_at' => '2026-12-02 08:00:00', 'ended_at' => null]);
    expect($shift->invoke(null, $driver, $order, $finished))->toBe(4 * 3600);

    $db->table('orders')->insert(['uuid' => 'order-prev', 'company_uuid' => covPay_COMPANY, 'driver_assigned_uuid' => 'driver-ann', 'status' => 'completed', 'updated_at' => '2026-12-02 11:15:00']);
    expect($shift->invoke(null, $driver, $order, $finished))->toBe(45 * 60);

    $db->getSchemaBuilder()->drop('driver_duty_periods');
    expect($shift->invoke(null, $driver, $order, $finished))->toBeNull();
});

test('the weekly target counts completed jobs this week and pays once', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-03 12:00:00', 'UTC'));
    $db = covPay_boot();
    covPay_driver($db, 'ann');
    covPay_seedPlan($db, ['bonuses' => [
        ['id' => 'off', 'type' => 'weekly_target', 'name' => 'Off', 'on' => false, 'jobs' => 1],
        ['id' => 'wk', 'type' => 'weekly_target', 'name' => 'Ten a week', 'amount' => 1000, 'jobs' => 2],
        ['id' => 'wk3', 'type' => 'weekly_target', 'name' => 'Three', 'amount' => 500, 'jobs' => 3],
    ]]);
    covPay_seedOrder($db, 'a', ['meta' => json_encode(['driver_pay' => ['lines' => [['key' => 'bonus:wk', 'amount' => 1000]]]])], '2026-12-01 10:00:00');
    covPay_seedOrder($db, 'b', [], '2026-12-02 10:00:00');
    covPay_seedOrder($db, 'c', ['status' => 'failed'], '2026-12-02 11:00:00');
    covPay_seedOrder($db, 'old', [], '2026-11-20 10:00:00');

    $driver = Driver::where('uuid', 'driver-ann')->first();
    $rule   = DriverPayPlans::effectiveRule($driver);
    $reach  = new ReflectionMethod(DriverPayCalculator::class, 'weeklyBonusesReached');

    expect(DriverPayCalculator::completedThisWeek($driver, 'UTC'))->toBe(2)
        ->and($reach->invoke(null, $driver, Order::where('uuid', 'order-b')->first(), $rule, 'UTC', Carbon::now()))->toBe([])
        ->and($reach->invoke(null, $driver, new Order(), $rule, 'UTC', Carbon::now()))->toBe(['wk3'])
        ->and($reach->invoke(null, $driver, new Order(), DriverPayPlans::defaultRule(), 'UTC', Carbon::now()))->toBe([]);

    $target = DriverPayCalculator::weeklyTarget($driver);
    expect($target)->toBe(['name' => 'Ten a week', 'done' => 2, 'goal' => 2, 'bonus' => 1000, 'currency' => 'USD', 'ends_at' => '2026-12-06T23:59:59+00:00'])
        ->and(DriverPayCalculator::weeklyTarget($driver, DriverPayPlans::defaultRule(), 'UTC'))->toBeNull();
});

test('preview works a rule out on an order, or says there is none', function () {
    $db = covPay_boot();
    $db->table('companies')->where('uuid', covPay_COMPANY)->update(['timezone' => 'Not/AZone']);
    covPay_seedOrder($db, 'p', ['meta' => json_encode(['tip' => 100])], '2026-12-02 10:30:00');

    expect(DriverPayCalculator::preview([], null, covPay_COMPANY))->toBe(['order' => null, 'lines' => [], 'total' => 0, 'notes' => ['no_order']]);

    $preview = DriverPayCalculator::preview(['base' => ['amount' => 450]], Order::where('uuid', 'order-p')->first(), covPay_COMPANY);
    expect($preview)->toBe([
        'order' => ['id' => 'order_p', 'tracking_number' => 'TRK-P', 'fee' => null, 'currency' => 'USD', 'distance_m' => 5000, 'waypoints' => 2, 'items' => 0, 'finished_at' => '2026-12-02T10:30:00.000000Z'],
        'lines' => [['key' => 'base', 'label' => 'Base pay', 'amount' => 450], ['key' => 'tip', 'label' => 'Tip', 'amount' => 100]],
        'total' => 550,
        'notes' => [],
    ]);

    expect(DriverPayCalculator::preview(['base' => ['amount' => 450]], Order::where('uuid', 'order-p')->first(), covPay_COMPANY, false)['notes'])->toBe(['salaried']);

    $db->getSchemaBuilder()->drop('companies');
    expect(DriverPayCalculator::preview(['base' => ['amount' => 1]], Order::where('uuid', 'order-p')->first(), covPay_COMPANY)['total'])->toBe(101);
});

test('the in-memory order copy is left alone when it cannot take the pay', function () {
    $order = new class extends Order {
        public function syncOriginalAttribute($attribute)
        {
            throw new RuntimeException('read only');
        }
    };
    $sync = new ReflectionMethod(DriverPayCalculator::class, 'syncModel');
    $sync->invoke(null, $order, ['total' => 5]);

    expect($order->meta['driver_pay'])->toBe(['total' => 5]);
});
