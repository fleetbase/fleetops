<?php

require_once __DIR__ . '/CovPaySupport.php';

use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Support\DriverPay;
use Illuminate\Support\Carbon;

afterEach(function () {
    covPay_events(false);
    Carbon::setTestNow();
    config(['app.timezone' => 'UTC']);
});

if (!function_exists('covPay_payWorld')) {
    /**
     * Ann, on a plan that shows pay, with three jobs this week (Mon 30 Nov 2026 - Sun 6 Dec):
     * one recorded under the plan, one finished before plans (paid by the settings),
     * one that couldn't be delivered, and one on hold.
     */
    function covPay_payWorld(array $settings = ['showPayToDrivers' => true, 'basePerJob' => 500, 'perExtraWaypoint' => 100, 'attemptPay' => 150, 'payoutWeekday' => 3]): Illuminate\Database\SQLiteConnection
    {
        $db = covPay_boot();
        if ($settings) {
            $db->table('settings')->insert(['key' => DriverPay::PREFIX . covPay_COMPANY, 'value' => json_encode($settings)]);
        }
        covPay_driver($db, 'ann', ['vehicle_uuid' => null], ['timezone' => 'UTC']);
        $db->table('driver_pay_plans')->insert(['uuid' => 'plan-default', 'public_id' => 'pay_plan_default', 'company_uuid' => covPay_COMPANY, 'name' => 'Standard', 'is_default' => 1, 'pays_per_job' => 1, 'shows_pay' => 1, 'rule' => json_encode(['base' => ['amount' => 500], 'bonuses' => [['type' => 'weekly_target', 'jobs' => 5, 'amount' => 1000]]])]);
        $db->table('places')->insert([
            ['uuid' => 'place-drop', 'name' => 'Depot', 'street1' => '1 Road'],
            ['uuid' => 'place-street', 'name' => '', 'street1' => '2 Lane'],
        ]);

        $job = function (string $key, string $status, string $finishedAt, array $meta, array $payload = []) use ($db) {
            $db->table('tracking_numbers')->insert(['uuid' => 'tn-' . $key, 'tracking_number' => 'TRK-' . strtoupper($key)]);
            $db->table('tracking_statuses')->insert(['uuid' => 'ts-' . $key, 'tracking_number_uuid' => 'tn-' . $key, 'code' => strtoupper($status), 'created_at' => $finishedAt]);
            $db->table('payloads')->insert(array_merge(['uuid' => 'payload-' . $key, 'pickup_uuid' => 'place-pick', 'dropoff_uuid' => 'place-drop', 'cod_amount' => null, 'cod_currency' => null, 'cod_payment_method' => null, 'payment_method' => null], $payload));
            $db->table('orders')->insert([
                'uuid'                 => 'order-' . $key,
                'public_id'            => 'order_' . $key,
                'company_uuid'         => covPay_COMPANY,
                'driver_assigned_uuid' => 'driver-ann',
                'payload_uuid'         => 'payload-' . $key,
                'tracking_number_uuid' => 'tn-' . $key,
                'status'               => $status,
                'adhoc'                => $key === 'legacy' ? 1 : 0,
                'distance'             => '2500',
                'meta'                 => json_encode($meta),
                'updated_at'           => $finishedAt,
            ]);
        };

        $job('planned', 'completed', '2026-12-02 10:00:00', ['driver_pay' => [
            'lines'       => [['key' => 'base', 'label' => 'Base pay', 'title' => 'Base pay', 'amount' => 500], ['key' => 'per_waypoint', 'label' => '2 extra waypoints × $1.00', 'title' => 'Extra waypoints', 'amount' => 200], ['key' => 'tip', 'label' => 'Tip', 'amount' => 50], ['key' => 'adjustment', 'label' => 'Adjusted', 'amount' => 25]],
            'total'       => 775, 'pay' => 725, 'tip' => 50, 'currency' => 'USD', 'plan_name' => 'Standard', 'distance_m' => 2400, 'waypoints' => 4,
            'adjustment'  => ['amount' => 25, 'reason' => 'Bonus', 'by' => 'Boss'],
        ]], ['cod_amount' => '1200', 'cod_currency' => 'USD', 'cod_payment_method' => 'cash']);
        $job('legacy', 'completed', '2026-12-01 09:00:00', ['tip' => 100, 'payment' => ['method' => 'Card']], ['dropoff_uuid' => 'place-street']);
        $job('failed', 'failed', '2026-12-01 15:00:00', ['driver_pay' => ['attempt' => 300]], ['dropoff_uuid' => null]);
        $job('held', 'completed', '2026-12-02 12:00:00', ['driver_pay' => ['hold' => 'true', 'hold_reason' => 'Disputed', 'base' => 900]]);
        $db->table('waypoints')->insert([
            ['uuid' => 'wp-1', 'payload_uuid' => 'payload-legacy', 'type' => 'dropoff'],
            ['uuid' => 'wp-2', 'payload_uuid' => 'payload-legacy', 'type' => 'dropoff'],
        ]);

        return $db;
    }
}

if (!function_exists('covPay_defineLedger')) {
    function covPay_defineLedger(): void
    {
        if (!class_exists('Fleetbase\Ledger\Models\Wallet')) {
            eval('namespace Fleetbase\Ledger\Models; class Wallet extends \Illuminate\Database\Eloquent\Model { protected $table = "covpay_ledger_wallets"; protected $guarded = []; }');
        }
        if (!class_exists('Fleetbase\Ledger\Models\Transaction')) {
            eval('namespace Fleetbase\Ledger\Models; class Transaction extends \Illuminate\Database\Eloquent\Model { protected $table = "covpay_ledger_transactions"; protected $guarded = []; }');
        }
    }
}

test('settings are read, normalized and saved per company', function () {
    $db = covPay_boot();

    expect(DriverPay::settings(null))->toBe(DriverPay::DEFAULTS)
        ->and(DriverPay::settings(covPay_COMPANY))->toBe(DriverPay::DEFAULTS);

    $saved = DriverPay::save(covPay_COMPANY, ['showPayToDrivers' => 'on', 'currency' => ' gbpx ', 'basePerJob' => '-5', 'perExtraWaypoint' => 'x', 'attemptPay' => 120, 'payoutWeekday' => 9]);
    expect($saved)->toBe(['showPayToDrivers' => true, 'currency' => 'GBP', 'basePerJob' => 0, 'perExtraWaypoint' => 0, 'attemptPay' => 120, 'payoutWeekday' => 7])
        ->and(json_decode($db->table('settings')->where('key', DriverPay::PREFIX . covPay_COMPANY)->value('value'), true))->toBe($saved)
        ->and(DriverPay::settings(covPay_COMPANY))->toBe($saved)
        ->and(DriverPay::visible(covPay_COMPANY))->toBeTrue()
        ->and(DriverPay::normalize(['payoutWeekday' => 0, 'currency' => 7])['payoutWeekday'])->toBe(1);

    $db->getSchemaBuilder()->drop('settings');
    expect(DriverPay::settings(covPay_COMPANY))->toBe(DriverPay::DEFAULTS);
});

test('timezoneOf prefers what was asked, then the user, the company, the app', function () {
    $db = covPay_boot();
    covPay_driver($db, 'ann', [], ['timezone' => 'Asia/Tokyo']);
    covPay_driver($db, 'bob', [], ['timezone' => null]);

    $ann = Driver::where('uuid', 'driver-ann')->first();
    $bob = Driver::where('uuid', 'driver-bob')->first();
    expect(DriverPay::timezoneOf($ann, 'Europe/Paris'))->toBe('Europe/Paris')
        ->and(DriverPay::timezoneOf($ann, 'Nowhere/Here'))->toBe('Asia/Tokyo');

    $db->table('companies')->update(['timezone' => 'America/Chicago']);
    expect(DriverPay::timezoneOf($bob))->toBe('America/Chicago');

    $db->table('companies')->update(['timezone' => null]);
    config(['app.timezone' => 'Europe/London']);
    expect(DriverPay::timezoneOf(Driver::where('uuid', 'driver-bob')->first()))->toBe('Europe/London');

    config(['app.timezone' => 'bogus']);
    expect(DriverPay::timezoneOf(Driver::where('uuid', 'driver-bob')->first()))->toBe('UTC');
});

test('periods and payout dates are cut in the timezone', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-02 20:00:00', 'UTC'));

    $range = fn (string $p) => array_map(fn ($d) => $d->toDateTimeString(), DriverPay::period($p, 'Asia/Singapore'));
    expect($range('today'))->toBe(['2026-12-03 00:00:00', '2026-12-04 00:00:00'])
        ->and($range('week'))->toBe(['2026-11-30 00:00:00', '2026-12-07 00:00:00'])
        ->and($range('last_week'))->toBe(['2026-11-23 00:00:00', '2026-11-30 00:00:00'])
        ->and($range('month'))->toBe(['2026-12-01 00:00:00', '2027-01-01 00:00:00'])
        ->and(DriverPay::payoutDateFor(Carbon::parse('2026-11-30'), 1)->toDateString())->toBe('2026-12-07')
        ->and(DriverPay::payoutDateFor(Carbon::parse('2026-11-30'), 5)->toDateString())->toBe('2026-12-11');
});

test('jobs list each finished job with what it pays', function () {
    $db     = covPay_payWorld();
    $driver = Driver::where('uuid', 'driver-ann')->first();
    $from   = Carbon::parse('2026-11-30 00:00:00', 'UTC');
    $to     = Carbon::parse('2026-12-07 00:00:00', 'UTC');

    $jobs = DriverPay::jobs($driver, $from, $to, DriverPay::settings(covPay_COMPANY))->keyBy('id');

    expect($jobs->keys()->all())->toBe(['order_held', 'order_planned', 'order_failed', 'order_legacy'])
        ->and($jobs['order_planned'])->toMatchArray([
            'tracking_number' => 'TRK-PLANNED',
            'place'           => 'Depot',
            'finished_at'     => '2026-12-02T10:00:00.000000Z',
            'status'          => 'completed',
            'hold_reason'     => null,
            'currency'        => 'USD',
            'pay'             => 725,
            'parts'           => ['base' => 500, 'extra' => 200, 'extra_waypoints' => 2],
            'tip'             => 50,
            'payment'         => 'cash',
            'cash_amount'     => 1200,
            'offer'           => false,
            'lines'           => [['key' => 'base', 'label' => 'Base pay', 'detail' => null, 'amount' => 500], ['key' => 'per_waypoint', 'label' => 'Extra waypoints', 'detail' => null, 'amount' => 200]],
            'total'           => 775,
            'plan_name'       => 'Standard',
            'outcome'         => 'completed',
            'distance_m'      => 2400,
            'waypoints'       => 4,
            'adjusted'        => ['amount' => 25, 'reason' => 'Bonus'],
        ])
        ->and($jobs['order_legacy'])->toMatchArray([
            'place'      => '2 Lane',
            'pay'        => 700,
            'parts'      => ['base' => 500, 'extra' => 200, 'extra_waypoints' => 2],
            'tip'        => 100,
            'payment'    => 'card',
            'offer'      => true,
            'lines'      => [],
            'plan_name'  => null,
            'distance_m' => 2500,
            'waypoints'  => 4,
            'adjusted'   => null,
            'currency'   => null,
        ])
        ->and($jobs['order_failed'])->toMatchArray(['status' => 'not_delivered', 'outcome' => 'attempt_failed', 'pay' => 300, 'parts' => ['attempt' => 300], 'place' => null, 'payment' => null, 'waypoints' => 1])
        ->and($jobs['order_held'])->toMatchArray(['status' => 'on_hold', 'hold_reason' => 'Disputed', 'pay' => 900]);

    // The console's lines, with who adjusted.
    $console = DriverPay::jobs($driver, $from, $to, DriverPay::settings(covPay_COMPANY), true)->keyBy('id');
    expect($console['order_planned']['lines'])->toHaveCount(4)
        ->and($console['order_planned']['adjusted'])->toBe(['amount' => 25, 'reason' => 'Bonus', 'by' => 'Boss']);

    // Nothing in another window; and the order's distance when it isn't a number.
    expect(DriverPay::jobs($driver, Carbon::parse('2026-01-01'), Carbon::parse('2026-01-08'), DriverPay::DEFAULTS))->toBeEmpty();
    $db->table('orders')->where('uuid', 'order-legacy')->update(['distance' => 'far']);
    expect(DriverPay::jobs($driver, $from, $to, DriverPay::DEFAULTS)->firstWhere('id', 'order_legacy')['distance_m'])->toBeNull();
});

test('finishedOrders keeps only jobs whose last status falls in the window', function () {
    $db     = covPay_payWorld();
    $driver = Driver::where('uuid', 'driver-ann')->first();
    $db->table('orders')->where('uuid', 'order-held')->update(['updated_at' => '2026-12-09 00:00:00']);
    $db->table('tracking_statuses')->where('tracking_number_uuid', 'tn-held')->delete();

    $orders = DriverPay::finishedOrders($driver, Carbon::parse('2026-12-01 12:00:00'), Carbon::parse('2026-12-03 00:00:00'), false);
    expect($orders->pluck('public_id')->all())->toBe(['order_planned', 'order_failed'])
        ->and(property_exists($orders->first(), 'meta'))->toBeFalse()
        ->and($orders->first()->finished_at->toDateTimeString())->toBe('2026-12-02 10:00:00');
});

test('earnings sum the period per day, with cash held, payout and weekly target', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-03 09:00:00', 'UTC'));
    $db     = covPay_payWorld();
    $db->table('driver_duty_periods')->insert([
        ['uuid' => 'duty-1', 'driver_uuid' => 'driver-ann', 'started_at' => '2026-11-29 22:00:00', 'ended_at' => '2026-11-30 02:00:00'],
        ['uuid' => 'duty-2', 'driver_uuid' => 'driver-ann', 'started_at' => '2026-12-03 08:00:00', 'ended_at' => null],
    ]);
    $driver = Driver::where('uuid', 'driver-ann')->first();

    $week = DriverPay::earnings($driver, 'week', 'UTC');
    expect($week)->toMatchArray([
        'visible'        => true,
        'period'         => 'week',
        'timezone'       => 'UTC',
        'from'           => '2026-11-30',
        'to'             => '2026-12-06',
        'currency'       => 'USD',
        'total'          => 775 + 800 + 300,
        'pay'            => 725 + 700 + 300,
        'tips'           => 150,
        'jobs_count'     => 4,
        'on_hold'        => 900,
        'seconds_online' => 3 * 3600,
        'cash_held'      => [['currency' => 'USD', 'amount' => 1200, 'orders' => 1]],
        'payout_failed'  => null,
        'shows_pay'      => true,
        'target'         => ['name' => 'Weekly target', 'done' => 3, 'goal' => 5, 'bonus' => 1000, 'currency' => 'USD', 'ends_at' => '2026-12-06T23:59:59+00:00'],
        'payout'         => ['date' => '2026-12-09', 'from' => '2026-11-30', 'to' => '2026-12-06', 'jobs' => 3, 'amount' => 1875, 'currency' => 'USD', 'status' => 'upcoming', 'failure_reason' => null],
    ])->and($week['bars'])->toHaveCount(7)
        ->and($week['bars'][1])->toBe(['date' => '2026-12-01', 'amount' => 1100, 'future' => false])
        ->and($week['bars'][2])->toBe(['date' => '2026-12-02', 'amount' => 775, 'future' => false])
        ->and($week['bars'][4]['future'])->toBeTrue()
        ->and(array_column($week['days'], 'date'))->toBe(['2026-12-02', '2026-12-01'])
        ->and($week['days'][0]['jobs'])->toHaveCount(2);

    // No jobs last week; the shift that ran into Monday counts up to midnight.
    $today = DriverPay::earnings(Driver::where('uuid', 'driver-ann')->first(), 'last_week');
    expect($today['jobs_count'])->toBe(0)
        ->and($today['seconds_online'])->toBe(7200)
        ->and($today['currency'])->toBe('USD');

    $db->getSchemaBuilder()->drop('driver_duty_periods');
    expect(DriverPay::earnings(Driver::where('uuid', 'driver-ann')->first(), 'today')['seconds_online'])->toBeNull();
});

test('earnings and payouts are hidden when the plan does not show pay', function () {
    $db = covPay_payWorld();
    $db->table('driver_pay_plans')->update(['shows_pay' => 0]);
    $driver = Driver::where('uuid', 'driver-ann')->first();

    expect(DriverPay::earnings($driver))->toBe(['visible' => false, 'shows_pay' => false, 'target' => null, 'cash_held' => [['currency' => 'USD', 'amount' => 1200, 'orders' => 1]]])
        ->and(DriverPay::payouts($driver))->toBe(['visible' => false, 'payouts' => []])
        ->and(DriverPay::visible(covPay_COMPANY, $driver))->toBeFalse();
});

test('payouts list the pay weeks newest first, with the ledger saying what was paid', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-10 09:00:00', 'UTC'));
    $db     = covPay_payWorld(['showPayToDrivers' => true, 'payoutWeekday' => 2]);
    $driver = Driver::where('uuid', 'driver-ann')->first();

    // Without Ledger installed the past payouts have no status.
    $before = DriverPay::payouts($driver, 'UTC', 2);
    if (!class_exists('Fleetbase\Ledger\Models\Wallet')) {
        expect($before['payouts'][1]['status'])->toBeNull();
    }
    expect($before['payouts'][0])->toMatchArray(['date' => '2026-12-15', 'status' => 'upcoming', 'jobs' => 0, 'amount' => 0])
        ->and($before['payouts'][1])->toMatchArray(['date' => '2026-12-08', 'jobs' => 3, 'amount' => 775 + 100 + 300, 'currency' => 'USD']);

    covPay_defineLedger();
    $schema = $db->getSchemaBuilder();
    $schema->create('covpay_ledger_wallets', function ($t) {
        $t->increments('id');
        $t->string('uuid');
        $t->string('subject_uuid');
        $t->timestamps();
    });
    $schema->create('covpay_ledger_transactions', function ($t) {
        $t->increments('id');
        $t->string('owner_uuid');
        $t->string('type');
        $t->string('status')->nullable();
        $t->integer('amount')->nullable();
        $t->string('currency')->nullable();
        $t->string('failure_reason')->nullable();
        $t->timestamps();
    });

    // A wallet with no payouts yet.
    expect(DriverPay::lastFailedPayout($driver))->toBeNull();
    $db->table('covpay_ledger_wallets')->insert(['uuid' => 'wallet-1', 'subject_uuid' => 'driver-ann']);
    expect(DriverPay::lastFailedPayout($driver))->toBeNull();

    $db->table('covpay_ledger_transactions')->insert([
        ['owner_uuid' => 'wallet-1', 'type' => 'payout', 'status' => 'Completed', 'amount' => -1800, 'currency' => 'USD', 'failure_reason' => null, 'created_at' => '2026-12-08 06:00:00', 'updated_at' => '2026-12-08 06:00:00'],
        ['owner_uuid' => 'wallet-1', 'type' => 'payout', 'status' => 'processing', 'amount' => 500, 'currency' => 'USD', 'failure_reason' => null, 'created_at' => '2026-12-01 06:00:00', 'updated_at' => '2026-12-01 06:00:00'],
        ['owner_uuid' => 'wallet-1', 'type' => 'payout', 'status' => 'declined', 'amount' => 900, 'currency' => 'USD', 'failure_reason' => 'Account closed', 'created_at' => '2026-11-24 06:00:00', 'updated_at' => '2026-11-24 06:00:00'],
    ]);

    $payouts = DriverPay::payouts($driver, 'UTC', 4);
    expect($payouts['visible'])->toBeTrue()
        ->and(array_column($payouts['payouts'], 'status'))->toBe(['upcoming', 'paid', 'upcoming', 'failed'])
        ->and($payouts['payouts'][1])->toMatchArray(['amount' => 1800, 'currency' => 'USD'])
        ->and($payouts['payouts'][3]['failure_reason'])->toBe('Account closed')
        ->and($payouts['payout_failed'])->toBeNull();

    // The newest payout failed: said so until a later one goes through.
    $db->table('covpay_ledger_transactions')->where('status', 'Completed')->update(['status' => 'failed', 'failure_reason' => 'Bank said no']);
    expect(DriverPay::lastFailedPayout($driver))->toMatchArray(['amount' => 1800, 'status' => 'failed', 'failure_reason' => 'Bank said no', 'at' => '2026-12-08T06:00:00.000000Z']);

    // The ledger unreadable: no payouts from it.
    $schema->drop('covpay_ledger_transactions');
    expect(DriverPay::lastFailedPayout($driver))->toBeNull();
});
