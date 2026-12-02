<?php

require_once __DIR__ . '/CovPaySupport.php';

use Fleetbase\FleetOps\Http\Controllers\Internal\v1\DriverPayPlanController;
use Fleetbase\FleetOps\Support\DriverPay;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

afterEach(function () {
    covPay_events(false);
    Carbon::setTestNow();
});

if (!function_exists('covPay_planWorld')) {
    function covPay_planWorld(): Illuminate\Database\SQLiteConnection
    {
        Carbon::setTestNow(Carbon::parse('2026-12-03 12:00:00', 'UTC'));
        $db = covPay_boot();
        $db->table('settings')->insert(['key' => DriverPay::PREFIX . covPay_COMPANY, 'value' => json_encode(['showPayToDrivers' => true, 'currency' => 'USD', 'payoutWeekday' => 2])]);
        $db->table('users')->insert(['uuid' => 'user-boss', 'public_id' => 'user_boss', 'company_uuid' => covPay_COMPANY, 'name' => 'Boss']);
        session(['user' => 'user-boss']);
        $db->table('driver_pay_plans')->insert([
            ['uuid' => 'plan-default', 'public_id' => 'pay_plan_default', 'company_uuid' => covPay_COMPANY, 'name' => 'Standard', 'description' => null, 'is_default' => 1, 'pays_per_job' => 1, 'shows_pay' => 1, 'rule' => json_encode(['base' => ['amount' => 500], 'bonuses' => [['type' => 'weekly_target', 'jobs' => 3, 'amount' => 900]]]), 'created_at' => '2026-01-01 00:00:00'],
            ['uuid' => 'plan-km', 'public_id' => 'pay_plan_km', 'company_uuid' => covPay_COMPANY, 'name' => 'Per km', 'description' => 'Long haul', 'is_default' => 0, 'pays_per_job' => 1, 'shows_pay' => 0, 'rule' => json_encode(['base' => ['amount' => 200], 'extras' => ['per_km' => ['on' => true, 'amount' => 40]]]), 'created_at' => '2026-02-01 00:00:00'],
        ]);
        covPay_driver($db, 'ann', ['driver_pay_plan_uuid' => 'plan-km'], ['timezone' => 'UTC']);
        covPay_driver($db, 'bob', [], ['timezone' => 'UTC']);

        return $db;
    }
}

if (!function_exists('covPay_planJob')) {
    function covPay_planJob($db, string $key, string $status, string $at, array $meta = [], string $driver = 'driver-bob'): void
    {
        $db->table('tracking_numbers')->insert(['uuid' => 'tn-' . $key, 'company_uuid' => covPay_COMPANY, 'tracking_number' => 'TRK-' . strtoupper($key), 'owner_uuid' => 'order-' . $key]);
        $db->table('tracking_statuses')->insert(['uuid' => 'ts-' . $key, 'tracking_number_uuid' => 'tn-' . $key, 'code' => 'X', 'created_at' => $at]);
        $db->table('payloads')->insert(['uuid' => 'payload-' . $key, 'pickup_uuid' => 'p1', 'dropoff_uuid' => 'p2']);
        $db->table('orders')->insert(['uuid' => 'order-' . $key, 'public_id' => 'order_' . $key, 'company_uuid' => covPay_COMPANY, 'driver_assigned_uuid' => $driver, 'payload_uuid' => 'payload-' . $key, 'tracking_number_uuid' => 'tn-' . $key, 'status' => $status, 'started' => in_array($status, ['started', 'enroute'], true) ? 1 : 0, 'distance' => '10000', 'meta' => json_encode($meta), 'updated_at' => $at]);
    }
}

test('index lists the plans with the currency and payout day', function () {
    covPay_planWorld();

    $body = covPay_json((new DriverPayPlanController())->index());

    expect($body['currency'])->toBe('USD')
        ->and($body['payout_weekday'])->toBe(2)
        ->and(array_column($body['plans'], 'id'))->toBe(['pay_plan_default', 'pay_plan_km'])
        ->and($body['plans'][0])->toMatchArray(['name' => 'Standard', 'is_default' => true, 'driver_count' => 1, 'description' => ''])
        ->and($body['plans'][1])->toMatchArray(['shows_pay' => false, 'driver_count' => 1, 'summary' => '$2 a job · + $0.40/km · hidden from drivers']);
});

test('create checks the plan, saves it, and can make it the default', function () {
    $db         = covPay_planWorld();
    $controller = new DriverPayPlanController();

    $invalid = $controller->create(Request::create('/', 'POST', ['plan' => ['name' => ' ', 'rule' => ['base' => ['amount' => -1], 'limits' => ['min' => 500, 'max' => 100]]]]));
    expect($invalid->getStatusCode())->toBe(422)
        ->and(covPay_json($invalid)['fields'])->toBe([
            'name'             => 'Give the plan a name.',
            'rule.base.amount' => 'The base amount must be an amount of 0 or more.',
            'rule.limits.max'  => '"At most" ($1.00) is less than "at least" ($5.00). Raise the maximum or lower the minimum to save.',
        ]);

    $made = covPay_json($controller->create(Request::create('/', 'POST', ['name' => ' Salaried ', 'pays_per_job' => 'false', 'shows_pay' => '0', 'rule' => ['base' => ['type' => 'none']]])));
    expect($made['plan'])->toMatchArray(['name' => 'Salaried', 'is_default' => false, 'pays_per_job' => false, 'shows_pay' => false, 'summary' => "No pay per job · drivers don't see pay in the app"])
        ->and($db->table('driver_pay_plans')->where('name', 'Salaried')->value('updated_by_uuid'))->toBe('user-boss');

    $default = covPay_json($controller->create(Request::create('/', 'POST', ['plan' => ['name' => 'New default', 'is_default' => true]])));
    expect($default['plan'])->toMatchArray(['name' => 'New default', 'is_default' => true, 'pays_per_job' => true, 'shows_pay' => true])
        ->and((int) $db->table('driver_pay_plans')->where('uuid', 'plan-default')->value('is_default'))->toBe(0);
});

test('update changes a plan and counts the jobs it touches', function () {
    $db         = covPay_planWorld();
    $controller = new DriverPayPlanController();
    covPay_planJob($db, 'done', 'completed', '2026-12-02 10:00:00', [], 'driver-ann');
    covPay_planJob($db, 'going', 'started', '2026-12-03 10:00:00', [], 'driver-ann');
    covPay_planJob($db, 'old', 'completed', '2026-11-20 10:00:00', [], 'driver-ann');

    expect($controller->update('nope', Request::create('/', 'PUT', []))->getStatusCode())->toBe(404)
        ->and($controller->update('pay_plan_km', Request::create('/', 'PUT', ['name' => '']))->getStatusCode())->toBe(422)
        ->and(covPay_json($controller->update('pay_plan_default', Request::create('/', 'PUT', ['is_default' => false])))['fields'])->toBe(['is_default' => 'Make another plan the default instead: there is always one.']);

    $body = covPay_json($controller->update('pay_plan_km', Request::create('/', 'PUT', ['plan' => ['name' => ' Distance ', 'description' => null, 'pays_per_job' => 'yes', 'shows_pay' => 'true', 'rule' => ['base' => ['amount' => 300]], 'is_default' => true]])));
    expect($body['plan'])->toMatchArray(['name' => 'Distance', 'description' => '', 'shows_pay' => true, 'is_default' => true, 'summary' => '$3 a job'])
        ->and($body['affected'])->toBe(['finished_this_week' => 1, 'in_progress' => 1])
        ->and((int) $db->table('driver_pay_plans')->where('uuid', 'plan-default')->value('is_default'))->toBe(0);

    // A plan no driver is on touches nothing.
    $db->table('drivers')->update(['driver_pay_plan_uuid' => 'plan-km']);
    $db->table('driver_pay_plans')->insert(['uuid' => 'plan-empty', 'public_id' => 'pay_plan_empty', 'company_uuid' => covPay_COMPANY, 'name' => 'Empty', 'is_default' => 0, 'rule' => '{}']);
    expect(covPay_json($controller->update('pay_plan_empty', Request::create('/', 'PUT', ['description' => 'Nobody'])))['affected'])->toBe(['finished_this_week' => 0, 'in_progress' => 0]);
});

test('delete refuses the default and a plan in use, else moves its drivers', function () {
    $db         = covPay_planWorld();
    $controller = new DriverPayPlanController();

    expect($controller->delete('nope', Request::create('/'))->getStatusCode())->toBe(404);

    $default = $controller->delete('pay_plan_default', Request::create('/'));
    expect($default->getStatusCode())->toBe(409)
        ->and(covPay_json($default)['error'])->toBe('Make another plan the default before deleting this one.');

    $inUse = $controller->delete('pay_plan_km', Request::create('/', 'DELETE', ['move_to' => 'pay_plan_km']));
    expect($inUse->getStatusCode())->toBe(409)
        ->and(covPay_json($inUse)['error'])->toBe('1 driver is on this plan. Move them to another plan first.');

    covPay_driver($db, 'cat', ['driver_pay_plan_uuid' => 'plan-km']);
    expect(covPay_json($controller->delete('pay_plan_km', Request::create('/')))['error'])->toBe('2 drivers are on this plan. Move them to another plan first.');

    expect(covPay_json($controller->delete('pay_plan_km', Request::create('/', 'DELETE', ['move_to' => 'pay_plan_default']))))->toBe(['ok' => true])
        ->and($db->table('drivers')->whereNotNull('driver_pay_plan_uuid')->count())->toBe(0)
        ->and($db->table('driver_pay_plans')->where('uuid', 'plan-km')->value('deleted_at'))->not->toBeNull();

    // Moved to a plan that isn't the default, the drivers are named on it; an empty plan just goes.
    $db->table('driver_pay_plans')->insert([
        ['uuid' => 'plan-a', 'public_id' => 'pay_plan_a', 'company_uuid' => covPay_COMPANY, 'name' => 'A', 'is_default' => 0, 'rule' => '{}'],
        ['uuid' => 'plan-b', 'public_id' => 'pay_plan_b', 'company_uuid' => covPay_COMPANY, 'name' => 'B', 'is_default' => 0, 'rule' => '{}'],
    ]);
    $db->table('drivers')->where('uuid', 'driver-cat')->update(['driver_pay_plan_uuid' => 'plan-a']);
    $controller->delete('pay_plan_a', Request::create('/', 'DELETE', ['move_to' => 'plan-b']));
    expect($db->table('drivers')->where('uuid', 'driver-cat')->value('driver_pay_plan_uuid'))->toBe('plan-b');
});

test('setDefault, drivers and assignDrivers manage who is on a plan', function () {
    $db         = covPay_planWorld();
    $controller = new DriverPayPlanController();

    expect($controller->setDefault('nope')->getStatusCode())->toBe(404)
        ->and($controller->drivers('nope')->getStatusCode())->toBe(404)
        ->and($controller->assignDrivers('nope', Request::create('/'))->getStatusCode())->toBe(404);

    expect(covPay_json($controller->drivers('pay_plan_km'))['drivers'])->toBe([['id' => 'driver_ann', 'name' => 'Driver Ann', 'photo_url' => 'https://s3.ap-southeast-1.amazonaws.com/flb-assets/static/no-avatar.png']]);

    expect(covPay_json($controller->assignDrivers('pay_plan_km', Request::create('/', 'POST', ['driver_ids' => [5]])))['fields'])->toBe(['driver_ids' => 'Pick at least one driver.'])
        ->and($controller->assignDrivers('pay_plan_km', Request::create('/', 'POST', ['driver_ids' => ['driver_nobody']]))->getStatusCode())->toBe(404);

    $assigned = covPay_json($controller->assignDrivers('pay_plan_km', Request::create('/', 'POST', ['driver_ids' => ['driver_bob']])));
    expect($assigned['plan']['driver_count'])->toBe(2);

    covPay_json($controller->assignDrivers('pay_plan_default', Request::create('/', 'POST', ['driver_ids' => ['driver-ann']])));
    expect($db->table('drivers')->where('uuid', 'driver-ann')->value('driver_pay_plan_uuid'))->toBeNull();

    $made = covPay_json($controller->setDefault('pay_plan_km'));
    expect($made['plan']['is_default'])->toBeTrue()
        ->and((int) $db->table('driver_pay_plans')->where('uuid', 'plan-default')->value('is_default'))->toBe(0);
});

test('preview works a rule out on a named order, a tracking number, or the latest finished job', function () {
    $db         = covPay_planWorld();
    $controller = new DriverPayPlanController();
    covPay_planJob($db, 'first', 'completed', '2026-12-01 10:00:00', ['tip' => 100]);
    covPay_planJob($db, 'latest', 'failed', '2026-12-02 10:00:00');
    $db->table('tracking_numbers')->insert(['uuid' => 'tn-loose', 'company_uuid' => covPay_COMPANY, 'tracking_number' => 'LOOSE-1', 'owner_uuid' => 'order-first']);

    expect($controller->preview(Request::create('/', 'POST', ['rule' => ['limits' => ['min' => 9, 'max' => 1]]]))->getStatusCode())->toBe(422);

    $named = covPay_json($controller->preview(Request::create('/', 'POST', ['rule' => ['base' => ['amount' => 450]], 'order' => 'order_first'])));
    expect($named['order']['id'])->toBe('order_first')
        ->and($named['total'])->toBe(550);

    $byTracking = covPay_json($controller->preview(Request::create('/', 'POST', ['rule' => ['base' => ['amount' => 450]], 'order' => 'LOOSE-1', 'shows_pay' => 'false'])));
    expect($byTracking['order']['id'])->toBe('order_first')
        ->and($byTracking['notes'])->toBe(['salaried'])
        ->and($byTracking['total'])->toBe(100);

    $latest = covPay_json($controller->preview(Request::create('/', 'POST', ['rule' => ['extras' => ['attempt' => ['on' => true, 'amount' => 125]]], 'pays_per_job' => 'true'])));
    expect($latest['order']['id'])->toBe('order_latest')
        ->and($latest['total'])->toBe(125);

    expect($controller->preview(Request::create('/', 'POST', ['order' => 'ZZZ']))->getStatusCode())->toBe(404);
});

test('a driver\'s pay shows their plan, override, week and jobs, and can be changed', function () {
    $db         = covPay_planWorld();
    $controller = new DriverPayPlanController();
    covPay_planJob($db, 'a', 'completed', '2026-12-01 10:00:00', ['tip' => 100]);
    covPay_planJob($db, 'b', 'completed', '2026-12-02 10:00:00', ['driver_pay' => ['hold' => true]]);

    expect($controller->driver('nope', Request::create('/'))->getStatusCode())->toBe(404)
        ->and($controller->updateDriver('nope', Request::create('/'))->getStatusCode())->toBe(404);

    $bob = covPay_json($controller->driver('driver_bob', Request::create('/')));
    expect($bob['driver'])->toBe(['id' => 'driver_bob', 'name' => 'Driver Bob'])
        ->and($bob['plan'])->toBeNull()
        ->and($bob['effective_plan']['id'])->toBe('pay_plan_default')
        ->and($bob['override'])->toBeNull()
        ->and($bob['week'])->toBe(['from' => '2026-11-30', 'to' => '2026-12-06', 'total' => 100, 'jobs' => 2, 'tips' => 100, 'average' => 50, 'target' => ['done' => 2, 'goal' => 3, 'bonus' => 900]])
        ->and(array_column($bob['jobs'], 'order_id'))->toBe(['order_b', 'order_a'])
        ->and($bob['jobs'][1])->toMatchArray(['tracking_number' => 'TRK-A', 'outcome' => 'completed', 'lines' => [], 'total' => 100, 'adjusted' => null])
        ->and($bob['next_payout'])->toBe(['date' => '2026-12-08', 'amount' => 100]);

    // Errors: an unknown plan, an override that isn't one, limits that cross.
    expect($controller->updateDriver('driver_bob', Request::create('/', 'PUT', ['plan_id' => 'nope']))->getStatusCode())->toBe(404)
        ->and(covPay_json($controller->updateDriver('driver_bob', Request::create('/', 'PUT', ['override' => 'cheap'])))['fields'])->toBe(['override' => 'The override must be an object, or null.'])
        ->and(covPay_json($controller->updateDriver('driver_bob', Request::create('/', 'PUT', ['override' => ['limits' => ['min' => 900, 'max' => 100]]])))['fields'])->toHaveKey('override.limits.max');

    // Onto the km plan with an override: only what differs is kept.
    $moved = covPay_json($controller->updateDriver('driver_bob', Request::create('/', 'PUT', ['plan_id' => 'pay_plan_km', 'override' => ['base' => ['amount' => 350], 'extras' => ['per_km' => ['amount' => 40]]]])));
    expect($moved['plan']['id'])->toBe('pay_plan_km')
        ->and($moved['override'])->toBe(['base' => ['amount' => 350]])
        ->and($moved['override_by'])->toBe('Boss')
        ->and($moved['override_at'])->toBeString()
        ->and($moved['week']['target'])->toBeNull()
        ->and($moved['week']['average'])->toBe(50);

    // Back on the default (null plan id), the override removed.
    $back = covPay_json($controller->updateDriver('driver_bob', Request::create('/', 'PUT', ['plan_id' => null, 'override' => null])));
    expect($back['plan'])->toBeNull()
        ->and($back['override'])->toBeNull()
        ->and($db->table('drivers')->where('uuid', 'driver-bob')->value('driver_pay_plan_uuid'))->toBeNull();

    // Nothing asked: nothing changes.
    expect(covPay_json($controller->updateDriver('driver_ann', Request::create('/', 'PUT', [])))['plan']['id'])->toBe('pay_plan_km');

    // A week with no jobs averages nothing.
    $db->table('orders')->delete();
    expect(covPay_json($controller->driver('driver_bob', Request::create('/')))['week'])->toMatchArray(['jobs' => 0, 'average' => 0]);
});

test('adjust changes one finished job of the driver', function () {
    $db         = covPay_planWorld();
    $controller = new DriverPayPlanController();
    covPay_planJob($db, 'done', 'completed', '2026-12-02 10:00:00');
    covPay_planJob($db, 'going', 'started', '2026-12-03 10:00:00');
    covPay_planJob($db, 'plain', 'failed', '2026-12-03 10:00:00');
    $db->table('orders')->where('uuid', 'order-plain')->update(['tracking_number_uuid' => null]);

    expect($controller->adjust('nope', 'order_done', Request::create('/'))->getStatusCode())->toBe(404)
        ->and($controller->adjust('driver_bob', 'order_nope', Request::create('/'))->getStatusCode())->toBe(404)
        ->and(covPay_json($controller->adjust('driver_bob', 'order_going', Request::create('/')))['fields'])->toBe(['order' => 'Only a finished job can be adjusted.'])
        ->and(covPay_json($controller->adjust('driver_bob', 'order_done', Request::create('/', 'POST', ['amount' => '1.5'])))['fields'])->toHaveKey('amount')
        ->and(covPay_json($controller->adjust('driver_bob', 'order_done', Request::create('/', 'POST', ['amount' => 'x'])))['fields'])->toHaveKey('amount')
        ->and(covPay_json($controller->adjust('driver_bob', 'order_done', Request::create('/', 'POST', ['amount' => 200, 'reason' => ' '])))['fields'])->toBe(['reason' => 'Say why the pay is adjusted.']);

    $row = covPay_json($controller->adjust('driver_bob', 'order_done', Request::create('/', 'POST', ['amount' => '-150', 'reason' => 'Late'])));
    expect($row)->toMatchArray(['order_id' => 'order_done', 'tracking_number' => 'TRK-DONE', 'outcome' => 'completed', 'total' => 350, 'adjusted' => ['amount' => -150, 'reason' => 'Late', 'by' => 'Boss']])
        ->and(array_column($row['lines'], 'key'))->toBe(['base', 'adjustment'])
        ->and($row['finished_at'])->toBeString();

    $plain = covPay_json($controller->adjust('driver_bob', 'order_plain', Request::create('/', 'POST', ['amount' => 0])));
    expect($plain)->toMatchArray(['tracking_number' => null, 'outcome' => 'attempt_failed', 'total' => 0, 'adjusted' => null]);

    // A job whose pay can't be worked out (its driver gone) answers an empty row.
    $db->table('users')->where('uuid', 'user-bob')->update(['deleted_at' => '2026-12-01 00:00:00']);
    $db->table('users')->where('uuid', 'user-bob')->update(['deleted_at' => null]);
    session(['user' => null]);
    $db->table('orders')->where('uuid', 'order-done')->update(['meta' => null]);
    $db->table('driver_pay_plans')->delete();
    expect(covPay_json($controller->adjust('driver_bob', 'order_done', Request::create('/', 'POST', ['amount' => 10, 'reason' => 'x'])))['adjusted'])->toMatchArray(['amount' => 10, 'by' => null]);
});
