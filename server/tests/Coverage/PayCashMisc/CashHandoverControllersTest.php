<?php

require_once __DIR__ . '/CovPaySupport.php';

use Fleetbase\FleetOps\Http\Controllers\Api\v1\CashHandoverController;
use Fleetbase\FleetOps\Http\Controllers\Internal\v1\CashHandoverController as DeskController;
use Fleetbase\FleetOps\Notifications\CashHandoverConfirmed;
use Fleetbase\FleetOps\Support\CashHandovers;
use Fleetbase\FleetOps\Support\DriverPay;
use Fleetbase\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

// The platform's report(), which this package's test bootstrap does not define.
if (!function_exists('Fleetbase\FleetOps\Http\Controllers\Internal\v1\report')) {
    eval('namespace Fleetbase\FleetOps\Http\Controllers\Internal\v1; function report($exception) { if (function_exists("report")) { return \report($exception); } app(\Illuminate\Contracts\Debug\ExceptionHandler::class)->report($exception); }');
}

afterEach(function () {
    covPay_events(false);
    Carbon::setTestNow();
});

if (!class_exists('covPay_NotificationRecorder')) {
    class covPay_NotificationRecorder implements Illuminate\Contracts\Notifications\Dispatcher
    {
        public array $sent         = [];
        public ?Throwable $failure = null;

        public function send($notifiables, $notification)
        {
            if ($this->failure) {
                throw $this->failure;
            }
            $this->sent[] = [$notifiables, $notification];
        }

        public function sendNow($notifiables, $notification, ?array $channels = null)
        {
            $this->send($notifiables, $notification);
        }
    }
}

if (!function_exists('covPay_handoverWorld')) {
    /** Ann holds 1800 USD (completed COD) and 2500 SGD (recorded); Wei Ling is at the desk. */
    function covPay_handoverWorld(): Illuminate\Database\SQLiteConnection
    {
        Carbon::setTestNow(Carbon::parse('2026-12-02 12:00:00', 'UTC'));
        $db = covPay_boot();
        covPay_driver($db, 'ann');
        covPay_driver($db, 'bob');
        $db->table('users')->insert(['uuid' => 'user-desk', 'public_id' => 'user_desk', 'company_uuid' => covPay_COMPANY, 'name' => 'Wei Ling', 'type' => 'user']);
        $db->table('company_users')->insert(['company_uuid' => covPay_COMPANY, 'user_uuid' => 'user-desk', 'status' => 'active']);
        $db->table('payloads')->insert([
            ['uuid' => 'payload-cod', 'cod_amount' => '1800', 'cod_currency' => 'USD', 'cod_payment_method' => 'cash'],
            ['uuid' => 'payload-sgd', 'cod_amount' => null, 'cod_currency' => 'SGD', 'cod_payment_method' => null],
        ]);
        $db->table('orders')->insert([
            ['uuid' => 'order-cod', 'public_id' => 'order_cod', 'company_uuid' => covPay_COMPANY, 'driver_assigned_uuid' => 'driver-ann', 'payload_uuid' => 'payload-cod', 'status' => 'completed', 'meta' => json_encode(['keep' => true]), 'updated_at' => '2026-12-02 10:00:00'],
            ['uuid' => 'order-sgd', 'public_id' => 'order_sgd', 'company_uuid' => covPay_COMPANY, 'driver_assigned_uuid' => 'driver-ann', 'payload_uuid' => 'payload-sgd', 'status' => 'started', 'meta' => json_encode(['cash_collected' => ['amount' => 2500, 'currency' => 'SGD', 'at' => '2026-12-02T09:00:00.000000Z']]), 'updated_at' => '2026-12-02 09:00:00'],
        ]);

        config([
            'api.cache.enabled'        => false,
            'filesystems.default'      => 'public',
            'filesystems.disks.public' => ['driver' => 'local', 'root' => sys_get_temp_dir() . '/covpay-signatures-' . bin2hex(random_bytes(4)), 'url' => 'https://files.test/storage', 'visibility' => 'public'],
        ]);
        $manager = new Illuminate\Filesystem\FilesystemManager(app());
        app()->instance('filesystem', $manager);
        app()->instance(Illuminate\Contracts\Filesystem\Factory::class, $manager);
        Illuminate\Support\Facades\Storage::clearResolvedInstances();
        Illuminate\Support\Facades\Storage::swap($manager);

        $notifications = new covPay_NotificationRecorder();
        app()->instance(Illuminate\Contracts\Notifications\Dispatcher::class, $notifications);
        app()->instance('covpay.notifications', $notifications);

        return $db;
    }
}

if (!function_exists('covPay_signature')) {
    function covPay_signature(): string
    {
        return 'data:image/png;base64,' . base64_encode(str_repeat("\x89PNG-signature-strokes", 10));
    }
}

if (!function_exists('covPay_desk')) {
    function covPay_desk(): User
    {
        return User::where('uuid', 'user-desk')->first();
    }
}

test('cash, receivers, earnings and payouts are the driver\'s own', function () {
    $db         = covPay_handoverWorld();
    $controller = new CashHandoverController();
    $db->table('settings')->insert(['key' => DriverPay::PREFIX . covPay_COMPANY, 'value' => json_encode(['showPayToDrivers' => true])]);

    expect($controller->cash('driver_nobody')->getStatusCode())->toBe(404)
        ->and($controller->receivers('driver_nobody')->getStatusCode())->toBe(404)
        ->and($controller->earnings('driver_nobody', Request::create('/'))->getStatusCode())->toBe(404)
        ->and($controller->payouts('driver_nobody', Request::create('/'))->getStatusCode())->toBe(404);

    $cash = covPay_json($controller->cash('driver_ann'));
    expect($cash['held'])->toBe([['currency' => 'SGD', 'amount' => 2500, 'orders' => 1], ['currency' => 'USD', 'amount' => 1800, 'orders' => 1]])
        ->and($cash['waiting'])->toBe([]);

    expect(covPay_json($controller->receivers('driver_ann'))['receivers'][0])->toMatchArray(['id' => 'user_desk', 'name' => 'Wei Ling', 'at_desk' => false]);

    expect(covPay_json($controller->earnings('driver_ann', Request::create('/', 'GET', ['period' => 'year'])))['error'])->toBe('The period must be one of: today, week, last_week, month.')
        ->and($controller->earnings('driver_ann', Request::create('/', 'GET', ['timezone' => 'Mars/Base']))->getStatusCode())->toBe(422)
        ->and(covPay_json($controller->earnings('driver_ann', Request::create('/', 'GET', ['period' => 'today', 'timezone' => 'Asia/Singapore'])))['timezone'])->toBe('Asia/Singapore');

    expect($controller->payouts('driver_ann', Request::create('/', 'GET', ['timezone' => 'Mars/Base']))->getStatusCode())->toBe(422)
        ->and(covPay_json($controller->payouts('driver_ann', Request::create('/')))['payouts'])->toHaveCount(8);

    // Another organization's driver, or another person's driver with their own token: not found.
    $db->table('drivers')->where('uuid', 'driver-bob')->update(['company_uuid' => 'other-co']);
    expect($controller->cash('driver_bob')->getStatusCode())->toBe(404);

    covPay_personRequest();
    session(['user' => 'user-ann']);
    expect($controller->cash('driver_ann')->getStatusCode())->toBe(200);
    session(['user' => 'user-someone']);
    expect($controller->cash('driver_ann')->getStatusCode())->toBe(404);
});

test('a driver hands cash in with the depot person\'s code', function () {
    $db         = covPay_handoverWorld();
    $controller = new CashHandoverController();
    $code       = CashHandovers::codeFor(covPay_COMPANY, 'user-desk')['code'];
    $wrong      = $code === '0000' ? '1111' : '0000';

    expect(covPay_json($controller->create(Request::create('/', 'POST', ['driver' => 'driver_nobody'])))['error'])->toBe('Name the driver handing the cash in.')
        ->and(covPay_json($controller->create(Request::create('/', 'POST', ['driver' => 'driver_ann', 'method' => 'pigeon'])))['error'])->toBe('The method must be one of: code, signature, console.')
        ->and(covPay_json($controller->create(Request::create('/', 'POST', ['driver' => 'driver_ann'])))['error'])->toBe('Choose who at the depot is taking the cash.');

    $notHeld = $controller->create(Request::create('/', 'POST', ['driver' => 'driver_ann', 'received_by' => 'user_desk', 'orders' => ['order_cod', ['id' => 'order_other']]]));
    expect($notHeld->getStatusCode())->toBe(422)
        ->and(covPay_json($notHeld))->toBe(['error' => 'Some of these orders are not cash you hold, or were handed in already.', 'code' => 'orders_not_held', 'orders' => ['order_other']]);

    expect(covPay_json($controller->create(Request::create('/', 'POST', ['driver' => 'driver_ann', 'received_by' => 'user_desk'])))['error'])->toBe('Hand in one currency at a time: name the currency.');

    $wrongCode = $controller->create(Request::create('/', 'POST', ['driver' => 'driver_ann', 'received_by' => 'user_desk', 'currency' => 'USD', 'code' => $wrong]));
    expect(covPay_json($wrongCode))->toBe(['error' => "That is not Wei Ling's code. Ask them for the code on their cash screen.", 'code' => 'wrong_code']);

    // The depot counted less: back to the driver to send with a note or count again.
    CashHandovers::recordCount(covPay_COMPANY, 'driver-ann', 1700, covPay_desk());
    $differs = $controller->create(Request::create('/', 'POST', ['driver' => 'driver_ann', 'received_by' => 'user_desk', 'currency' => 'USD', 'code' => $code]));
    expect($differs->getStatusCode())->toBe(409)
        ->and(covPay_json($differs))->toBe(['error' => 'The depot counted a different amount.', 'code' => 'count_differs', 'amount_expected' => 1800, 'amount_counted' => 1700, 'difference' => -100, 'currency' => 'USD', 'counted_by' => 'Wei Ling']);

    $made = $controller->create(Request::create('/', 'POST', ['driver' => 'driver_ann', 'received_by' => 'user_desk', 'currency' => 'USD', 'code' => $code, 'accept_difference' => 'true', 'note' => 'Coins missing', 'handed_at' => '2026-12-02 11:30:00']));
    $body = covPay_json($made);
    expect($made->getStatusCode())->toBe(201)
        ->and($body)->toMatchArray(['status' => 'short', 'method' => 'code', 'currency' => 'USD', 'amount_expected' => 1800, 'amount_counted' => 1700, 'difference' => -100, 'note' => 'Coins missing', 'handed_at' => '2026-12-02T11:30:00.000000Z', 'confirmed_at' => '2026-12-02T12:00:00.000000Z'])
        ->and($body['received_by'])->toBe(['id' => 'user_desk', 'name' => 'Wei Ling'])
        ->and($body['orders'])->toBe([['id' => 'order_cod', 'tracking_number' => null, 'place' => null, 'amount' => 1800, 'currency' => 'USD', 'collected_at' => '2026-12-02T10:00:00.000000Z']])
        ->and(CashHandovers::countFor(covPay_COMPANY, 'driver-ann'))->toBeNull();

    // The order says where its cash went.
    $meta = json_decode($db->table('orders')->where('uuid', 'order-cod')->value('meta'), true);
    expect($meta['keep'])->toBeTrue()
        ->and($meta['cash_handover'])->toBe(['id' => $body['id'], 'status' => 'short', 'at' => '2026-12-02T12:00:00.000000Z']);

    // What is left is one currency; the next hand-in finds it, an exact count confirmed.
    $code = CashHandovers::codeFor(covPay_COMPANY, 'user-desk')['code'];
    $next = covPay_json($controller->create(Request::create('/', 'POST', ['driver' => 'driver_ann', 'received_by' => 'user_desk', 'code' => $code, 'amount_counted' => '25.00'])));
    expect($next)->toMatchArray(['status' => 'confirmed', 'currency' => 'SGD', 'amount_expected' => 2500, 'amount_counted' => 2500, 'difference' => 0]);

    expect(covPay_json($controller->create(Request::create('/', 'POST', ['driver' => 'driver_ann', 'received_by' => 'user_desk'])))['error'])->toBe('There is no cash to hand in.');
});

test('a hand-over can be signed for, or left for the console', function () {
    $db         = covPay_handoverWorld();
    $controller = new CashHandoverController();
    session(['user' => 'user-ann']);

    expect(covPay_json($controller->create(Request::create('/', 'POST', ['driver' => 'driver_ann', 'received_by' => 'user_desk', 'method' => 'signature', 'currency' => 'USD', 'signature' => 'data:image/png;base64,' . base64_encode('tiny')])))['error'])->toBe('Ask them to sign on your phone first.');

    $signed = covPay_json($controller->create(Request::create('/', 'POST', ['driver' => 'driver_ann', 'received_by' => 'user_desk', 'method' => 'signature', 'currency' => 'USD', 'orders' => ['order_cod'], 'signature' => covPay_signature()])));
    $file   = $db->table('files')->first();
    expect($signed['status'])->toBe('confirmed')
        ->and($signed['method'])->toBe('signature')
        ->and($file->type)->toBe('signature')
        ->and($file->content_type)->toBe('image/png')
        ->and($file->uploader_uuid)->toBe('user-ann')
        ->and($file->path)->toStartWith('uploads/' . covPay_COMPANY . '/cash-handovers/')
        ->and(Illuminate\Support\Facades\Storage::disk('public')->get($file->path))->toBe(str_repeat("\x89PNG-signature-strokes", 10))
        ->and($signed['signature_url'])->toBe('https://files.test/storage/' . $file->path);

    // Left for the console: waiting, nothing counted, the code untouched.
    $console = covPay_json($controller->create(Request::create('/', 'POST', ['driver' => 'driver_ann', 'method' => 'console', 'currency' => 'SGD'])));
    expect($console)->toMatchArray(['status' => 'waiting', 'method' => 'console', 'amount_expected' => 2500, 'amount_counted' => null, 'difference' => null, 'confirmed_at' => null, 'received_by' => null]);
});

test('a driver\'s own token hands in and lists only their own hand-overs', function () {
    $db         = covPay_handoverWorld();
    $controller = new CashHandoverController();
    $db->table('cash_handovers')->insert([
        ['uuid' => 'ho-ann', 'public_id' => 'cash_handover_ann', 'company_uuid' => covPay_COMPANY, 'driver_uuid' => 'driver-ann', 'status' => 'waiting', 'orders' => '[]', 'amount_expected' => '100', 'created_at' => '2026-12-02 08:00:00'],
        ['uuid' => 'ho-ann2', 'public_id' => 'cash_handover_ann2', 'company_uuid' => covPay_COMPANY, 'driver_uuid' => 'driver-ann', 'status' => 'confirmed', 'orders' => '[]', 'amount_expected' => '200', 'created_at' => '2026-12-02 09:00:00'],
        ['uuid' => 'ho-bob', 'public_id' => 'cash_handover_bob', 'company_uuid' => covPay_COMPANY, 'driver_uuid' => 'driver-bob', 'status' => 'waiting', 'orders' => '[]', 'amount_expected' => '300', 'created_at' => '2026-12-02 10:00:00'],
    ]);

    // An organization's key lists them all, by driver, by status, and finds any.
    expect(array_column(covPay_json($controller->query(Request::create('/')))['cash_handovers'], 'id'))->toBe(['cash_handover_bob', 'cash_handover_ann2', 'cash_handover_ann'])
        ->and(array_column(covPay_json($controller->query(Request::create('/', 'GET', ['driver' => 'driver_ann', 'status' => 'waiting,bogus', 'limit' => 0])))['cash_handovers'], 'id'))->toBe(['cash_handover_ann'])
        ->and($controller->query(Request::create('/', 'GET', ['driver' => 'driver_nobody']))->getStatusCode())->toBe(404)
        ->and($controller->find('cash_handover_nope')->getStatusCode())->toBe(404)
        ->and(covPay_json($controller->find('ho-bob'))['id'])->toBe('cash_handover_bob');

    // Ann's own token: hers only.
    covPay_personRequest();
    session(['user' => 'user-ann']);
    expect(array_column(covPay_json($controller->query(Request::create('/')))['cash_handovers'], 'id'))->toBe(['cash_handover_ann2', 'cash_handover_ann'])
        ->and($controller->find('cash_handover_bob')->getStatusCode())->toBe(404)
        ->and(covPay_json($controller->find('cash_handover_ann'))['id'])->toBe('cash_handover_ann');

    $own = covPay_json($controller->create(Request::create('/', 'POST', ['method' => 'console', 'currency' => 'USD'])));
    expect($own)->toMatchArray(['status' => 'waiting', 'driver' => ['id' => 'driver_ann', 'name' => 'Driver Ann']]);

    // A person who is no driver here names no driver.
    session(['user' => 'user-desk']);
    covPay_personRequest();
    expect(covPay_json($controller->create(Request::create('/', 'POST', ['method' => 'console'])))['error'])->toBe('Name the driver handing the cash in.');
});

test('a waiting hand-over is confirmed on the phone with the code or a signature', function () {
    $db         = covPay_handoverWorld();
    $controller = new CashHandoverController();
    $db->table('cash_handovers')->insert([
        ['uuid' => 'ho-wait', 'public_id' => 'cash_handover_wait', 'company_uuid' => covPay_COMPANY, 'driver_uuid' => 'driver-ann', 'status' => 'waiting', 'method' => 'console', 'currency' => 'USD', 'amount_expected' => '1800', 'received_by_uuid' => null, 'received_by_name' => null, 'note' => 'At the gate', 'orders' => json_encode([['uuid' => 'order-cod', 'id' => 'order_cod', 'amount' => 1800]]), 'created_at' => '2026-12-02 08:00:00'],
        ['uuid' => 'ho-sign', 'public_id' => 'cash_handover_sign', 'company_uuid' => covPay_COMPANY, 'driver_uuid' => 'driver-ann', 'status' => 'waiting', 'method' => 'console', 'currency' => 'USD', 'amount_expected' => '500', 'received_by_uuid' => 'user-desk', 'received_by_name' => 'Wei Ling', 'note' => null, 'orders' => '[]', 'created_at' => '2026-12-02 08:00:00'],
        ['uuid' => 'ho-done', 'public_id' => 'cash_handover_done', 'company_uuid' => covPay_COMPANY, 'driver_uuid' => 'driver-ann', 'status' => 'confirmed', 'method' => 'code', 'currency' => 'USD', 'amount_expected' => '100', 'received_by_uuid' => null, 'received_by_name' => null, 'note' => null, 'orders' => '[]', 'created_at' => '2026-12-02 08:00:00'],
    ]);
    $code  = CashHandovers::codeFor(covPay_COMPANY, 'user-desk')['code'];
    $wrong = $code === '0000' ? '1111' : '0000';

    expect($controller->confirm('cash_handover_nope', Request::create('/'))->getStatusCode())->toBe(404)
        ->and(covPay_json($controller->confirm('cash_handover_done', Request::create('/')))['status'])->toBe('confirmed')
        ->and(covPay_json($controller->confirm('cash_handover_wait', Request::create('/')))['error'])->toBe('Choose who at the depot is taking the cash.')
        ->and(covPay_json($controller->confirm('cash_handover_wait', Request::create('/', 'POST', ['received_by' => 'user_desk', 'code' => $wrong])))['code'])->toBe('wrong_code');

    CashHandovers::recordCount(covPay_COMPANY, 'driver-ann', 1900, covPay_desk());
    $differs = $controller->confirm('cash_handover_wait', Request::create('/', 'POST', ['received_by' => 'user_desk', 'code' => $code]));
    expect($differs->getStatusCode())->toBe(409)
        ->and(covPay_json($differs))->toMatchArray(['amount_expected' => 1800, 'amount_counted' => 1900, 'difference' => 100, 'counted_by' => 'Wei Ling']);

    $confirmed = covPay_json($controller->confirm('cash_handover_wait', Request::create('/', 'POST', ['received_by' => 'user_desk', 'code' => $code, 'accept_difference' => '1', 'note' => 'Extra tip in the bag'])));
    expect($confirmed)->toMatchArray(['status' => 'over', 'method' => 'code', 'amount_counted' => 1900, 'difference' => 100, 'note' => "At the gate\nExtra tip in the bag", 'received_by' => ['id' => 'user_desk', 'name' => 'Wei Ling']])
        ->and(CashHandovers::countFor(covPay_COMPANY, 'driver-ann'))->toBeNull()
        ->and(json_decode($db->table('orders')->where('uuid', 'order-cod')->value('meta'), true)['cash_handover']['status'])->toBe('over');

    // The one with its receiver named already: signed for on the phone (the method from the signature).
    expect(covPay_json($controller->confirm('cash_handover_sign', Request::create('/', 'POST', ['signature' => 'not-an-image'])))['error'])->toBe('Ask them to sign on your phone first.');
    $signed = covPay_json($controller->confirm('cash_handover_sign', Request::create('/', 'POST', ['signature' => covPay_signature(), 'amount_counted' => '500', 'note' => 'Signed'])));
    expect($signed)->toMatchArray(['status' => 'confirmed', 'method' => 'signature', 'amount_counted' => 500, 'difference' => 0, 'note' => 'Signed'])
        ->and($signed['signature_url'])->toStartWith('https://files.test/storage/uploads/');
});

test('the cash desk shows my code, who holds cash, and what waits', function () {
    $db   = covPay_handoverWorld();
    $desk = new DeskController();
    covPay_driver($db, 'cat');
    $db->table('orders')->insert(['uuid' => 'order-cat', 'public_id' => 'order_cat', 'company_uuid' => covPay_COMPANY, 'driver_assigned_uuid' => 'driver-cat', 'payload_uuid' => 'payload-none', 'status' => 'completed', 'updated_at' => '2026-12-02 10:00:00']);
    $db->table('cash_handovers')->insert([
        ['uuid' => 'ho-wait', 'public_id' => 'cash_handover_wait', 'company_uuid' => covPay_COMPANY, 'driver_uuid' => 'driver-bob', 'status' => 'waiting', 'orders' => '[]', 'amount_expected' => '100', 'created_at' => '2026-12-02 08:00:00'],
        ['uuid' => 'ho-done', 'public_id' => 'cash_handover_done', 'company_uuid' => covPay_COMPANY, 'driver_uuid' => 'driver-bob', 'status' => 'confirmed', 'orders' => '[]', 'amount_expected' => '200', 'created_at' => '2026-12-02 09:00:00'],
    ]);

    // Signed out: no code, no me.
    $anonymous = covPay_json($desk->desk(Request::create('/')));
    expect($anonymous['code'])->toBeNull()
        ->and($anonymous['me'])->toBeNull()
        ->and($desk->rotateCode()->getStatusCode())->toBe(401);

    session(['user' => 'user-desk']);
    CashHandovers::recordCount(covPay_COMPANY, 'driver-ann', 4300, covPay_desk());
    $body = covPay_json($desk->desk(Request::create('/')));
    expect($body['code']['code'])->toMatch('/^\d{4}$/')
        ->and($body['me'])->toBe(['id' => 'user_desk', 'name' => 'Wei Ling'])
        ->and($body['holding'])->toHaveCount(1)
        ->and($body['holding'][0])->toMatchArray(['id' => 'driver_ann', 'name' => 'Driver Ann', 'held' => [['currency' => 'SGD', 'amount' => 2500, 'orders' => 1], ['currency' => 'USD', 'amount' => 1800, 'orders' => 1]]])
        ->and($body['holding'][0]['count']['amount'])->toBe(4300)
        ->and(array_column($body['waiting'], 'id'))->toBe(['cash_handover_wait'])
        ->and(array_column($body['recent'], 'id'))->toBe(['cash_handover_done']);

    $rotated = covPay_json($desk->rotateCode());
    expect($rotated['code']['code'])->toMatch('/^\d{4}$/')
        ->and(CashHandovers::checkCode(covPay_COMPANY, 'user-desk', $rotated['code']['code']))->toBeTrue();
});

test('the desk records or clears a count for a driver', function () {
    covPay_handoverWorld();
    $desk = new DeskController();

    expect($desk->count(Request::create('/', 'POST', ['driver' => 'driver_ann', 'amount' => 10]))->getStatusCode())->toBe(404);

    session(['user' => 'user-desk']);
    expect($desk->count(Request::create('/', 'POST', ['driver' => 'driver_nobody']))->getStatusCode())->toBe(404);

    $count = covPay_json($desk->count(Request::create('/', 'POST', ['driver' => 'driver-ann', 'amount' => '$43.00'])));
    expect($count['count'])->toMatchArray(['amount' => 4300, 'by_uuid' => 'user-desk', 'by_name' => 'Wei Ling'])
        ->and(CashHandovers::countFor(covPay_COMPANY, 'driver-ann')['amount'])->toBe(4300);

    expect(covPay_json($desk->count(Request::create('/', 'POST', ['driver' => 'driver_ann']))))->toBe(['count' => null])
        ->and(CashHandovers::countFor(covPay_COMPANY, 'driver-ann'))->toBeNull();
});

test('the desk confirms or questions a hand-over and tells the driver', function () {
    $db   = covPay_handoverWorld();
    $desk = new DeskController();
    session(['user' => 'user-desk']);
    $db->table('cash_handovers')->insert([
        ['uuid' => 'ho-wait', 'public_id' => 'cash_handover_wait', 'company_uuid' => covPay_COMPANY, 'driver_uuid' => 'driver-ann', 'status' => 'waiting', 'currency' => null, 'orders' => json_encode([['uuid' => 'order-cod']]), 'amount_expected' => '1800', 'depot_note' => null, 'created_at' => '2026-12-02 08:00:00'],
        ['uuid' => 'ho-wait2', 'public_id' => 'cash_handover_wait2', 'company_uuid' => covPay_COMPANY, 'driver_uuid' => 'driver-ann', 'status' => 'waiting', 'currency' => 'USD', 'orders' => '[]', 'amount_expected' => '700', 'depot_note' => 'Kept', 'created_at' => '2026-12-02 08:00:00'],
        ['uuid' => 'ho-ghost', 'public_id' => 'cash_handover_ghost', 'company_uuid' => covPay_COMPANY, 'driver_uuid' => 'driver-gone', 'status' => 'waiting', 'currency' => 'USD', 'orders' => '[]', 'amount_expected' => '100', 'depot_note' => null, 'created_at' => '2026-12-02 08:00:00'],
    ]);
    $sent = app('covpay.notifications');

    expect($desk->confirm('cash_handover_nope', Request::create('/'))->getStatusCode())->toBe(404)
        ->and($desk->dispute('cash_handover_nope', Request::create('/'))->getStatusCode())->toBe(404);

    $confirmed = covPay_json($desk->confirm('cash_handover_wait', Request::create('/', 'POST', ['amount_counted' => '17.50', 'depot_note' => 'Short 50c'])));
    expect($confirmed)->toMatchArray(['status' => 'short', 'amount_counted' => 1750, 'difference' => -50, 'depot_note' => 'Short 50c', 'received_by' => ['id' => 'user_desk', 'name' => 'Wei Ling']])
        ->and($confirmed['confirmed_at'])->toBe('2026-12-02T12:00:00.000000Z')
        ->and(json_decode($db->table('orders')->where('uuid', 'order-cod')->value('meta'), true)['cash_handover']['status'])->toBe('short')
        ->and($sent->sent)->toHaveCount(1)
        ->and($sent->sent[0][1])->toBeInstanceOf(CashHandoverConfirmed::class)
        ->and($sent->sent[0][1]->title)->toBe('Wei Ling counted a different amount')
        ->and($sent->sent[0][1]->message)->toBe('You handed over $17.50. The difference is on the record.');

    expect(covPay_json($desk->confirm('cash_handover_wait', Request::create('/')))['error'])->toBe('This hand-over was confirmed already.');

    // Counted as expected when no count is given; the depot's note kept.
    $exact = covPay_json($desk->confirm('cash_handover_wait2', Request::create('/')));
    expect($exact)->toMatchArray(['status' => 'confirmed', 'amount_counted' => 700, 'difference' => 0, 'depot_note' => 'Kept'])
        ->and($sent->sent[1][1]->title)->toBe('Wei Ling confirmed $7.00');

    $disputed = covPay_json($desk->dispute('cash_handover_wait2', Request::create('/', 'POST', ['depot_note' => 'Bag torn'])));
    expect($disputed)->toMatchArray(['status' => 'disputed', 'depot_note' => 'Bag torn'])
        ->and($sent->sent[2][1]->title)->toBe('Cash hand-over questioned');

    // A hand-over whose driver is gone tells no one.
    expect(covPay_json($desk->confirm('cash_handover_ghost', Request::create('/')))['status'])->toBe('confirmed')
        ->and($sent->sent)->toHaveCount(3);

    // A notification that cannot be sent is reported, and the confirmation still stands.
    $reported = new class implements Illuminate\Contracts\Debug\ExceptionHandler {
        public array $reported = [];

        public function report(Throwable $e)
        {
            $this->reported[] = $e;
        }

        public function shouldReport(Throwable $e)
        {
            return true;
        }

        public function render($request, Throwable $e)
        {
        }

        public function renderForConsole($output, Throwable $e)
        {
        }
    };
    app()->instance(Illuminate\Contracts\Debug\ExceptionHandler::class, $reported);
    $sent->failure = new RuntimeException('push is down');
    expect(covPay_json($desk->dispute('cash_handover_wait', Request::create('/')))['status'])->toBe('disputed')
        ->and($db->table('cash_handovers')->where('uuid', 'ho-wait')->value('status'))->toBe('disputed');
});

test('the driver pay settings are read and saved for the organization', function () {
    $db   = covPay_handoverWorld();
    $desk = new DeskController();

    expect(covPay_json($desk->getPaySettings())['driverPaySettings'])->toBe(DriverPay::DEFAULTS);

    $saved = covPay_json($desk->savePaySettings(Request::create('/', 'POST', ['driverPaySettings' => ['showPayToDrivers' => true, 'basePerJob' => 650, 'payoutWeekday' => 5]])));
    expect($saved['driverPaySettings'])->toMatchArray(['showPayToDrivers' => true, 'basePerJob' => 650, 'payoutWeekday' => 5])
        ->and(covPay_json($desk->getPaySettings())['driverPaySettings']['basePerJob'])->toBe(650)
        ->and($db->table('settings')->count())->toBe(1);
});
