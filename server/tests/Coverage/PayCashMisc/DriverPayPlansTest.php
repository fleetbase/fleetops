<?php

require_once __DIR__ . '/CovPaySupport.php';

use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\DriverPayPlan;
use Fleetbase\FleetOps\Support\DriverPay;
use Fleetbase\FleetOps\Support\DriverPayPlans;
use Fleetbase\Models\User;
use Illuminate\Support\Carbon;

afterEach(function () {
    covPay_events(false);
    Carbon::setTestNow();
});

test('normalizeRule fills every key and keeps only what is valid', function () {
    $rule = DriverPayPlans::normalizeRule([
        'base'    => ['type' => 'fee_share', 'amount' => '250.4', 'percent' => 140, 'fee_basis' => 'order_total', 'hourly_basis' => 'shift'],
        'extras'  => [
            'per_km'  => ['on' => 'yes', 'amount' => 30],
            'waiting' => ['on' => true, 'amount_per_min' => 5, 'free_minutes' => 'x'],
            'tips'    => ['on' => 'false'],
        ],
        'limits'  => ['min' => '600', 'max' => 'none'],
        'bonuses' => [
            ['type' => 'time_window', 'amount' => 100, 'from' => '7:05', 'to' => '25:00', 'days' => [9, 3, 3, 1]],
            ['type' => 'weekly_target', 'id' => 'wk', 'amount' => 1000, 'jobs' => 0, 'on' => false],
            ['type' => 'time_window', 'days' => [0]],
            ['type' => 'mystery'],
        ],
    ]);

    expect($rule['base'])->toBe(['type' => 'fee_share', 'amount' => 250, 'percent' => 100.0, 'fee_basis' => 'order_total', 'hourly_basis' => 'shift'])
        ->and($rule['extras']['per_km'])->toBe(['on' => true, 'amount' => 30])
        ->and($rule['extras']['per_item'])->toBe(['on' => false, 'amount' => 0])
        ->and($rule['extras']['waiting'])->toBe(['on' => true, 'amount_per_min' => 5, 'free_minutes' => 10])
        ->and($rule['extras']['tips'])->toBe(['on' => false])
        ->and($rule['limits'])->toBe(['min' => 600, 'max' => null])
        ->and($rule['bonuses'])->toHaveCount(3)
        ->and($rule['bonuses'][0])->toBe(['id' => 'b1', 'type' => 'time_window', 'name' => 'Bonus', 'on' => true, 'amount' => 100, 'from' => '07:05', 'to' => '23:59', 'days' => [1, 3]])
        ->and($rule['bonuses'][1])->toBe(['id' => 'wk', 'type' => 'weekly_target', 'name' => 'Weekly target', 'on' => false, 'amount' => 1000, 'jobs' => 1])
        ->and($rule['bonuses'][2]['days'])->toBe([1, 2, 3, 4, 5, 6, 7])
        ->and($rule['bonuses'][2]['from'])->toBe('00:00')
        ->and(DriverPayPlans::normalizeRule('nonsense'))->toEqual(DriverPayPlans::defaultRule());
});

test('ruleErrors names each bad field and passes a null or partial rule', function () {
    expect(DriverPayPlans::ruleErrors(null))->toBe([])
        ->and(DriverPayPlans::ruleErrors('x', 'override'))->toBe(['override' => 'The pay rule must be an object.'])
        ->and(DriverPayPlans::ruleErrors(['base' => ['amount' => '']]))->toBe([]);

    $errors = DriverPayPlans::ruleErrors([
        'base'    => ['type' => 'salary', 'amount' => -1, 'percent' => 101, 'fee_basis' => 'tips', 'hourly_basis' => 'day'],
        'extras'  => ['per_km' => ['amount' => 'abc'], 'waiting' => ['amount_per_min' => -2, 'free_minutes' => -1], 'tips' => 'on'],
        'limits'  => ['min' => -5, 'max' => 'lots'],
        'bonuses' => ['skip', ['type' => 'party', 'amount' => -1, 'from' => '9am', 'to' => '24:00'], ['type' => 'weekly_target', 'jobs' => 0]],
    ]);

    expect($errors)->toBe([
        'rule.base.type'                     => 'Base pay must be fixed, a share of the fee, hourly or none.',
        'rule.base.amount'                   => 'The base amount must be an amount of 0 or more.',
        'rule.base.percent'                  => 'The share of the fee must be between 0 and 100%.',
        'rule.base.fee_basis'                => 'Pick which fee the share is of.',
        'rule.base.hourly_basis'             => 'Hourly pay counts time on the job or on shift.',
        'rule.extras.per_km.amount'          => 'An extra must be an amount of 0 or more.',
        'rule.extras.waiting.amount_per_min' => 'Waiting pay must be an amount of 0 or more.',
        'rule.extras.waiting.free_minutes'   => 'Free waiting minutes must be an amount of 0 or more.',
        'rule.limits.min'                    => '"At least" must be an amount of 0 or more.',
        'rule.limits.max'                    => '"At most" must be an amount of 0 or more.',
        'rule.bonuses.1.type'                => 'A bonus is for a time window or a weekly target.',
        'rule.bonuses.1.amount'              => 'A bonus must be an amount of 0 or more.',
        'rule.bonuses.1.from'                => 'Times are written as 20:00.',
        'rule.bonuses.1.to'                  => 'Times are written as 20:00.',
        'rule.bonuses.2.jobs'                => 'A weekly target is at least 1 job.',
    ]);
});

test('limitErrors, merge and diff work on full rules', function () {
    $rule = DriverPayPlans::normalizeRule(['base' => ['amount' => 500], 'limits' => ['min' => 800, 'max' => 300]]);

    expect(DriverPayPlans::limitErrors($rule, 'USD', 'override'))->toBe(['override.limits.max' => '"At most" ($3.00) is less than "at least" ($8.00). Raise the maximum or lower the minimum to save.'])
        ->and(DriverPayPlans::limitErrors(DriverPayPlans::defaultRule()))->toBe([]);

    $merged = DriverPayPlans::merge(['base' => ['type' => 'fixed', 'amount' => 500], 'bonuses' => [['type' => 'weekly_target', 'jobs' => 5]]], [
        'base'    => ['amount' => 700],
        'extras'  => ['per_km' => ['on' => true, 'amount' => 20]],
        'limits'  => 'ignored',
        'bonuses' => [],
    ]);
    expect($merged['base']['amount'])->toBe(700)
        ->and($merged['extras']['per_km'])->toBe(['on' => true, 'amount' => 20])
        ->and($merged['bonuses'])->toBe([])
        ->and(DriverPayPlans::merge(['base' => ['amount' => 1]], null)['base']['amount'])->toBe(1);

    $diff = DriverPayPlans::diff(['base' => ['amount' => 500]], [
        'base'    => ['amount' => 600],
        'limits'  => ['max' => 900],
        'extras'  => ['tips' => ['on' => false]],
        'bonuses' => [['type' => 'weekly_target', 'jobs' => 3, 'amount' => 50]],
    ]);
    expect($diff)->toBe([
        'base'    => ['amount' => 600],
        'limits'  => ['max' => 900],
        'extras'  => ['tips' => ['on' => false]],
        'bonuses' => [['id' => 'b1', 'type' => 'weekly_target', 'name' => 'Weekly target', 'on' => true, 'amount' => 50, 'jobs' => 3]],
    ])->and(DriverPayPlans::diff(['base' => ['amount' => 500]], ['base' => ['amount' => 500]]))->toBeNull();
});

test('summary describes each kind of base and every extra', function () {
    $rule = DriverPayPlans::normalizeRule([
        'base'    => ['type' => 'fee_share', 'percent' => 25, 'fee_basis' => 'delivery_fee_with_tax'],
        'extras'  => [
            'per_km'       => ['on' => true, 'amount' => 30],
            'per_waypoint' => ['on' => true, 'amount' => 50],
            'per_item'     => ['on' => true, 'amount' => 10],
            'attempt'      => ['on' => true, 'amount' => 200],
            'waiting'      => ['on' => true, 'amount_per_min' => 5, 'free_minutes' => 10],
        ],
        'limits'  => ['min' => 600, 'max' => 5000],
        'bonuses' => [
            ['type' => 'weekly_target', 'jobs' => 20, 'amount' => 2000],
            ['type' => 'time_window', 'from' => '20:00', 'to' => '06:00', 'amount' => 100],
            ['type' => 'time_window', 'on' => false],
        ],
    ]);

    expect(DriverPayPlans::summary($rule, true, true, 'USD'))->toBe('25% of the delivery fee (with tax), at least $6, at most $50 · + $0.30/km · + $0.50 per extra waypoint · + $0.10 an item · $2 a failed attempt · + $0.05/min waiting after 10 min · + $20 for 20 jobs a week · + $1 a job 20:00–06:00')
        ->and(DriverPayPlans::summary(DriverPayPlans::normalizeRule(['base' => ['type' => 'fee_share', 'percent' => 10, 'fee_basis' => 'order_total']]), true, false, 'USD'))->toBe('10% of the order total · hidden from drivers')
        ->and(DriverPayPlans::summary(DriverPayPlans::normalizeRule(['base' => ['type' => 'fee_share', 'percent' => 12.5]]), true, true, 'USD'))->toBe('12.5% of the delivery fee')
        ->and(DriverPayPlans::summary(DriverPayPlans::normalizeRule(['base' => ['type' => 'hourly', 'amount' => 1500, 'hourly_basis' => 'shift']]), true, true, 'USD'))->toBe('$15 an hour on shift')
        ->and(DriverPayPlans::summary(DriverPayPlans::normalizeRule(['base' => ['type' => 'hourly', 'amount' => 1550]]), true, true, 'USD'))->toBe('$15.50 an hour on the job')
        ->and(DriverPayPlans::summary(DriverPayPlans::normalizeRule(['base' => ['type' => 'none']]), true, true, 'USD'))->toBe('No base pay')
        ->and(DriverPayPlans::summary(DriverPayPlans::normalizeRule(['base' => ['amount' => 600]]), true, true, 'USD'))->toBe('$6 a job')
        ->and(DriverPayPlans::summary($rule, false, true, 'USD'))->toBe('No pay per job')
        ->and(DriverPayPlans::summary($rule, false, false, 'USD'))->toBe("No pay per job · drivers don't see pay in the app");
});

test('money, number, time and weekStart format values', function () {
    expect(DriverPayPlans::money(-1250, 'usd'))->toBe('−$12.50')
        ->and(DriverPayPlans::money(600, null, true))->toBe('$6')
        ->and(DriverPayPlans::money(600, 'ZZZ'))->toBe('ZZZ 6.00')
        ->and(DriverPayPlans::number(12.50))->toBe('12.5')
        ->and(DriverPayPlans::number('40'))->toBe('40')
        ->and(DriverPayPlans::time(' 9:30 '))->toBe('09:30')
        ->and(DriverPayPlans::time('23:60'))->toBeNull()
        ->and(DriverPayPlans::time(930))->toBeNull();

    $start = DriverPayPlans::weekStart('Asia/Singapore', Carbon::parse('2026-12-02 20:00:00', 'UTC'));
    expect($start->toDateTimeString())->toBe('2026-11-30 00:00:00')
        ->and($start->getTimezone()->getName())->toBe('Asia/Singapore');

    Carbon::setTestNow(Carbon::parse('2026-12-06 12:00:00', 'UTC'));
    expect(DriverPayPlans::weekStart('UTC')->toDateString())->toBe('2026-11-30');
});

test('the default plan is made from the earlier settings, once', function () {
    $db = covPay_boot();
    $db->table('settings')->insert(['key' => DriverPay::PREFIX . covPay_COMPANY, 'value' => json_encode(['showPayToDrivers' => true, 'basePerJob' => 450, 'perExtraWaypoint' => 75, 'attemptPay' => 0, 'currency' => 'gbp'])]);

    $plans = DriverPayPlans::all(covPay_COMPANY);
    expect($plans)->toHaveCount(1);
    $default = $plans->first();
    expect($default->name)->toBe('Standard')
        ->and($default->is_default)->toBeTrue()
        ->and($default->pays_per_job)->toBeTrue()
        ->and($default->shows_pay)->toBeTrue()
        ->and($default->rule['base'])->toMatchArray(['type' => 'fixed', 'amount' => 450])
        ->and($default->rule['extras']['per_waypoint'])->toBe(['on' => true, 'amount' => 75])
        ->and($default->rule['extras']['attempt'])->toBe(['on' => false, 'amount' => 0]);

    // Asked again, the same plan, nothing new.
    expect(DriverPayPlans::ensureDefault(covPay_COMPANY)->uuid)->toBe($default->uuid)
        ->and($db->table('driver_pay_plans')->count())->toBe(1)
        ->and(DriverPayPlans::currency(covPay_COMPANY))->toBe('GBP');

    // Presented: the console's shape.
    $presented = DriverPayPlans::present($default);
    expect($presented)->toMatchArray(['name' => 'Standard', 'description' => 'Made from your earlier driver pay settings.', 'is_default' => true, 'pays_per_job' => true, 'shows_pay' => true, 'driver_count' => 0, 'summary' => '£4.50 a job · + £0.75 per extra waypoint'])
        ->and($presented['id'])->toBe($default->public_id)
        ->and($presented['updated_at'])->toBeString()
        ->and(DriverPayPlans::present($default, 7)['driver_count'])->toBe(7);
});

test('plans without a default make the oldest the default, also without the cache lock', function () {
    $db = covPay_boot();
    $db->table('driver_pay_plans')->insert([
        ['uuid' => 'plan-old', 'public_id' => 'pay_plan_old', 'company_uuid' => covPay_COMPANY, 'name' => 'Old', 'is_default' => 0, 'rule' => '{}', 'created_at' => '2026-01-01 00:00:00'],
        ['uuid' => 'plan-new', 'public_id' => 'pay_plan_new', 'company_uuid' => covPay_COMPANY, 'name' => 'New', 'is_default' => 0, 'rule' => '{}', 'created_at' => '2026-02-01 00:00:00'],
    ]);

    expect(DriverPayPlans::ensureDefault(covPay_COMPANY)->uuid)->toBe('plan-old')
        ->and((int) $db->table('driver_pay_plans')->where('uuid', 'plan-old')->value('is_default'))->toBe(1);

    // A cache that cannot lock: the plan is still found (the default made just above).
    app()->instance('cache', new class(new Illuminate\Cache\ArrayStore()) extends Illuminate\Cache\Repository {
        public function lock(...$arguments)
        {
            throw new RuntimeException('no locks here');
        }
    });
    Illuminate\Support\Facades\Cache::clearResolvedInstance('cache');
    $db->table('driver_pay_plans')->update(['is_default' => 0]);
    expect(DriverPayPlans::ensureDefault(covPay_COMPANY)->uuid)->toBe('plan-old');

    // And a default made in the lock's wait by someone else is the one returned.
    $db->table('driver_pay_plans')->update(['is_default' => 0]);
    $db->table('driver_pay_plans')->where('uuid', 'plan-new')->update(['is_default' => 1]);
    expect(DriverPayPlans::ensureDefault(covPay_COMPANY)->uuid)->toBe('plan-new');
});

test('a default made while waiting for the lock is used', function () {
    $db = covPay_boot();
    app()->instance('cache', new class($db) extends Illuminate\Cache\Repository {
        public function __construct(public $db)
        {
            parent::__construct(new Illuminate\Cache\ArrayStore());
        }

        public function lock(...$arguments)
        {
            $db = $this->db;

            return new class($db) {
                public function __construct(public $db)
                {
                }

                public function block($seconds, $callback)
                {
                    $this->db->table('driver_pay_plans')->insert(['uuid' => 'plan-race', 'public_id' => 'pay_plan_race', 'company_uuid' => covPay_COMPANY, 'name' => 'Race', 'is_default' => 1, 'rule' => '{}']);

                    return $callback();
                }
            };
        }
    });
    Illuminate\Support\Facades\Cache::clearResolvedInstance('cache');

    expect(DriverPayPlans::ensureDefault(covPay_COMPANY)->uuid)->toBe('plan-race')
        ->and($db->table('driver_pay_plans')->count())->toBe(1);
});

test('drivers are found on their plan, the default, and with their override', function () {
    $db = covPay_boot();
    $db->table('driver_pay_plans')->insert([
        ['uuid' => 'plan-default', 'public_id' => 'pay_plan_default', 'company_uuid' => covPay_COMPANY, 'name' => 'Default', 'is_default' => 1, 'shows_pay' => 1, 'pays_per_job' => 1, 'rule' => json_encode(['base' => ['amount' => 500]])],
        ['uuid' => 'plan-hourly', 'public_id' => 'pay_plan_hourly', 'company_uuid' => covPay_COMPANY, 'name' => 'Hourly', 'is_default' => 0, 'shows_pay' => 0, 'pays_per_job' => 1, 'rule' => json_encode(['base' => ['type' => 'hourly', 'amount' => 1500]])],
    ]);
    covPay_driver($db, 'ann', ['driver_pay_plan_uuid' => 'plan-hourly', 'meta' => json_encode(['pay_override' => ['rule' => ['base' => ['amount' => 1800]], 'by_name' => 'Dispatch']])]);
    covPay_driver($db, 'bob', ['driver_pay_plan_uuid' => 'plan-deleted']);
    covPay_driver($db, 'cat', ['driver_pay_plan_uuid' => 'plan-default', 'meta' => json_encode(['pay_override' => ['rule' => []]])]);
    covPay_driver($db, 'dan');

    $ann = Driver::where('uuid', 'driver-ann')->first();
    $bob = Driver::where('uuid', 'driver-bob')->first();
    $cat = Driver::where('uuid', 'driver-cat')->first();
    $dan = Driver::where('uuid', 'driver-dan')->first();

    expect(DriverPayPlans::assignedPlan($ann)->uuid)->toBe('plan-hourly')
        ->and(DriverPayPlans::assignedPlan($bob))->toBeNull()
        ->and(DriverPayPlans::assignedPlan($cat))->toBeNull()
        ->and(DriverPayPlans::assignedPlan($dan))->toBeNull()
        ->and(DriverPayPlans::effectivePlan($bob)->uuid)->toBe('plan-default')
        ->and(DriverPayPlans::override($ann)['by_name'])->toBe('Dispatch')
        ->and(DriverPayPlans::override($cat))->toBeNull()
        ->and(DriverPayPlans::effectiveRule($ann)['base'])->toMatchArray(['type' => 'hourly', 'amount' => 1800])
        ->and(DriverPayPlans::effectiveRule($dan)['base'])->toMatchArray(['type' => 'fixed', 'amount' => 500])
        ->and(DriverPayPlans::showsPay($ann))->toBeFalse()
        ->and(DriverPayPlans::showsPay($dan))->toBeTrue();

    $default = DriverPayPlan::where('uuid', 'plan-default')->first();
    $hourly  = DriverPayPlan::where('uuid', 'plan-hourly')->first();
    expect(DriverPayPlans::driverCount($hourly))->toBe(1)
        ->and(DriverPayPlans::driversQuery($default)->pluck('uuid')->sort()->values()->all())->toBe(['driver-bob', 'driver-cat', 'driver-dan'])
        ->and(DriverPayPlans::find(covPay_COMPANY, 'pay_plan_hourly')->uuid)->toBe('plan-hourly')
        ->and(DriverPayPlans::find(covPay_COMPANY, 'plan-default')->uuid)->toBe('plan-default')
        ->and(DriverPayPlans::find(covPay_COMPANY, null))->toBeNull()
        ->and($hourly->drivers()->pluck('uuid')->all())->toBe(['driver-ann']);

    DriverPayPlans::setDriverPlan([], 'plan-hourly');
    DriverPayPlans::setDriverPlan(['driver-dan'], 'plan-hourly');
    expect($db->table('drivers')->where('uuid', 'driver-dan')->value('driver_pay_plan_uuid'))->toBe('plan-hourly');
});

test('showsPay falls back to the company switch when plans cannot be read', function () {
    $db = covPay_boot();
    covPay_driver($db, 'eve');
    $eve = Driver::where('uuid', 'driver-eve')->first();
    $db->table('settings')->insert(['key' => DriverPay::PREFIX . covPay_COMPANY, 'value' => json_encode(['showPayToDrivers' => true])]);
    $db->getSchemaBuilder()->drop('driver_pay_plans');

    expect(DriverPayPlans::showsPay($eve))->toBeTrue();
});

test('saveOverride writes and removes the override with who changed it', function () {
    $db = covPay_boot();
    covPay_driver($db, 'fay', ['meta' => json_encode(['keep' => 1])]);
    $db->table('users')->insert(['uuid' => 'user-boss', 'public_id' => 'user_boss', 'company_uuid' => covPay_COMPANY, 'name' => 'Boss']);
    $fay  = Driver::where('uuid', 'driver-fay')->first();
    $boss = User::where('uuid', 'user-boss')->first();

    $fresh = DriverPayPlans::saveOverride($fay, ['base' => ['amount' => 900]], $boss);
    $meta  = json_decode($db->table('drivers')->where('uuid', 'driver-fay')->value('meta'), true);
    expect($fresh)->toBeInstanceOf(Driver::class)
        ->and($meta['keep'])->toBe(1)
        ->and($meta['pay_override'])->toMatchArray(['rule' => ['base' => ['amount' => 900]], 'by_uuid' => 'user-boss', 'by_name' => 'Boss'])
        ->and($meta['pay_override']['at'])->toBeString();

    DriverPayPlans::saveOverride($fay, null, null);
    expect(json_decode($db->table('drivers')->where('uuid', 'driver-fay')->value('meta'), true))->toBe(['keep' => 1]);

    covPay_driver($db, 'gus');
    DriverPayPlans::saveOverride(Driver::where('uuid', 'driver-gus')->first(), null, null);
    expect($db->table('drivers')->where('uuid', 'driver-gus')->value('meta'))->toBe('{}');
});

test('currency falls back to the company and then to USD', function () {
    $db = covPay_boot();
    $db->table('companies')->where('uuid', covPay_COMPANY)->update(['currency' => 'sgd']);

    expect(DriverPayPlans::currency(covPay_COMPANY))->toBe('SGD')
        ->and(DriverPayPlans::currency(null))->toBe('USD');

    $db->getSchemaBuilder()->drop('companies');
    expect(DriverPayPlans::currency(covPay_COMPANY))->toBe('USD');
});
