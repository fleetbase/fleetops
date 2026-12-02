<?php

require_once __DIR__ . '/CovPaySupport.php';

use Fleetbase\FleetOps\Http\Controllers\Internal\v1\DriverController;
use Fleetbase\FleetOps\Notifications\DriverMessage;
use Fleetbase\FleetOps\Support\DriverOnboarding;
use Illuminate\Http\Request;
use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Support\Carbon;

// The platform's report(), which this package's test bootstrap does not define.
if (!function_exists('Fleetbase\FleetOps\Http\Controllers\Internal\v1\report')) {
    eval('namespace Fleetbase\FleetOps\Http\Controllers\Internal\v1; function report($exception) { if (function_exists("report")) { return \report($exception); } app(\Illuminate\Contracts\Debug\ExceptionHandler::class)->report($exception); }');
}

if (!class_exists('covPay_DevicePush')) {
    /** Sends a driver's message: every device can be made to fail, or the send itself to throw. */
    class covPay_DevicePush implements Illuminate\Contracts\Notifications\Dispatcher
    {
        public array $sent       = [];
        public array $failing    = [];
        public ?Throwable $throw = null;

        public function send($notifiables, $notification)
        {
            $this->sendNow($notifiables, $notification);
        }

        public function sendNow($notifiables, $notification, ?array $channels = null)
        {
            if ($this->throw) {
                throw $this->throw;
            }
            foreach (Illuminate\Support\Arr::wrap($notifiables) as $notifiable) {
                foreach ($notifiable->devices as $device) {
                    $this->sent[] = [$device->public_id, $notification];
                    if (array_key_exists($device->public_id, $this->failing)) {
                        app('events')->dispatch(new NotificationFailed($notifiable, $notification, 'fcm', ['error' => $this->failing[$device->public_id]]));
                    }
                }
            }
        }
    }
}

if (!function_exists('covPay_debugContainer')) {
    /**
     * Swap in a container that can say whether debug mode is on (the plain container cannot),
     * and return the one it replaced so the test can put it back.
     */
    function covPay_debugContainer(bool $debug): Illuminate\Container\Container
    {
        $current     = Illuminate\Container\Container::getInstance();
        $replacement = new class extends Illuminate\Container\Container {
            public bool $covPayDebug = false;

            public function hasDebugModeEnabled()
            {
                return $this->covPayDebug;
            }
        };
        $replacement->covPayDebug = $debug;
        foreach (['bindings', 'instances', 'aliases', 'abstractAliases', 'resolved', 'extenders', 'tags', 'contextual', 'scopedInstances', 'reboundCallbacks', 'globalBeforeResolvingCallbacks', 'globalResolvingCallbacks', 'globalAfterResolvingCallbacks', 'beforeResolvingCallbacks', 'resolvingCallbacks', 'afterResolvingCallbacks'] as $property) {
            if (!property_exists(Illuminate\Container\Container::class, $property)) {
                continue;
            }
            $reflection = new ReflectionProperty(Illuminate\Container\Container::class, $property);
            if ($reflection->isInitialized($current)) {
                $reflection->setValue($replacement, $reflection->getValue($current));
            }
        }
        Illuminate\Container\Container::setInstance($replacement);
        Illuminate\Support\Facades\Facade::setFacadeApplication($replacement);
        Illuminate\Support\Facades\Facade::clearResolvedInstances();

        return $current;
    }
}

if (!function_exists('covPay_consoleDriverWorld')) {
    function covPay_consoleDriverWorld(): Illuminate\Database\SQLiteConnection
    {
        Carbon::setTestNow(Carbon::parse('2026-12-02 12:00:00', 'UTC'));
        $db = covPay_boot([
            'user_devices' => ['public_id', 'company_uuid', 'user_uuid', 'platform', 'name', 'model', 'manufacturer', 'os_version', 'app_version', 'app_build', 'environment', 'locale', 'timezone', 'status', 'token', 'last_seen_at', 'signed_out_at', 'push_provider', 'push_app_uuid', 'app_identifier'],
        ]);
        covPay_driver($db, 'ann', ['status' => 'pending']);
        covPay_driver($db, 'bob');
        $db->table('users')->insert(['uuid' => 'user-sam', 'public_id' => 'user_sam', 'company_uuid' => covPay_COMPANY, 'name' => 'Sam Reyes', 'type' => 'user']);
        $db->table('settings')->insert(['key' => DriverOnboarding::SETTINGS_PREFIX . covPay_COMPANY, 'value' => json_encode([
            'enableDriverOnboardFromApp'        => true,
            'driverMustProvideOnboardDocuments' => true,
            'requiredOnboardDocuments'          => ['Driving licence', 'Insurance', ' '],
        ])]);
        $db->table('files')->insert([
            'uuid' => 'file-licence', 'public_id' => 'file_licence', 'company_uuid' => covPay_COMPANY, 'subject_uuid' => 'driver-ann', 'subject_type' => 'fleet-ops:driver',
            'type' => 'driver_document', 'original_filename' => 'licence.jpg', 'content_type' => 'image/jpeg', 'path' => 'drivers/licence.jpg', 'disk' => 'public', 'size' => '2048',
            'meta' => json_encode(['document_key' => 'driving-licence']), 'created_at' => '2026-12-01 09:00:00',
        ]);
        $db->table('user_devices')->insert([
            ['uuid' => 'device-old', 'public_id' => 'device_old', 'user_uuid' => 'user-ann', 'platform' => 'android', 'name' => 'Old Pixel', 'model' => 'Pixel 6', 'manufacturer' => 'Google', 'os_version' => '14', 'app_version' => '2.0.12', 'app_build' => '200', 'environment' => 'production', 'locale' => 'en', 'timezone' => 'UTC', 'status' => 'signed_out', 'token' => 'tok-old', 'last_seen_at' => null, 'signed_out_at' => '2026-11-20 08:00:00', 'created_at' => '2026-10-01 08:00:00', 'updated_at' => '2026-11-20 08:00:00'],
            ['uuid' => 'device-iphone', 'public_id' => 'device_iphone', 'user_uuid' => 'user-ann', 'platform' => 'ios', 'name' => 'Ann\'s iPhone', 'model' => 'iPhone 16', 'manufacturer' => 'Apple', 'os_version' => '19.1', 'app_version' => '3.0.0', 'app_build' => '300', 'environment' => 'production', 'locale' => 'en-SG', 'timezone' => 'Asia/Singapore', 'status' => 'active', 'token' => 'tok-iphone', 'last_seen_at' => '2026-12-02 11:00:00', 'signed_out_at' => null, 'created_at' => '2026-11-01 08:00:00', 'updated_at' => '2026-12-01 08:00:00'],
            ['uuid' => 'device-tablet', 'public_id' => 'device_tablet', 'user_uuid' => 'user-ann', 'platform' => 'android', 'name' => 'Van tablet', 'model' => 'Tab S9', 'manufacturer' => 'Samsung', 'os_version' => '15', 'app_version' => '3.0.0', 'app_build' => '300', 'environment' => 'production', 'locale' => 'en', 'timezone' => 'UTC', 'status' => 'active', 'token' => null, 'last_seen_at' => '2026-12-02 10:00:00', 'signed_out_at' => null, 'created_at' => null, 'updated_at' => '2026-12-02 10:00:00'],
        ]);

        config([
            'filesystems.default'      => 'public',
            'filesystems.disks.public' => ['driver' => 'local', 'root' => sys_get_temp_dir() . '/covpay-documents', 'url' => 'https://files.test/storage', 'visibility' => 'public'],
        ]);
        $manager = new Illuminate\Filesystem\FilesystemManager(app());
        app()->instance('filesystem', $manager);
        app()->instance(Illuminate\Contracts\Filesystem\Factory::class, $manager);
        Illuminate\Support\Facades\Storage::clearResolvedInstances();
        Illuminate\Support\Facades\Storage::swap($manager);

        if (!app()->bound('events')) {
            app()->instance('events', new Illuminate\Events\Dispatcher(app()));
        }
        $push = new covPay_DevicePush();
        app()->instance(Illuminate\Contracts\Notifications\Dispatcher::class, $push);
        app()->instance('covpay.push', $push);

        return $db;
    }
}

beforeEach(function () {
    $this->covPayContainer = null;
    $this->covPayEvents    = app()->bound('events') ? app('events') : null;
});

afterEach(function () {
    if ($this->covPayContainer) {
        Illuminate\Container\Container::setInstance($this->covPayContainer);
        Illuminate\Support\Facades\Facade::setFacadeApplication($this->covPayContainer);
        Illuminate\Support\Facades\Facade::clearResolvedInstances();
    }
    if ($this->covPayEvents) {
        app()->instance('events', $this->covPayEvents);
    } else {
        app()->offsetUnset('events');
    }
    Illuminate\Support\Facades\Event::clearResolvedInstance('events');
    covPay_events(false);
    Carbon::setTestNow();
    app()->instance('request', Request::create('/'));
});

test('the console sees the documents asked of a driver and where each stands', function () {
    covPay_consoleDriverWorld();

    $body = covPay_json((new DriverController())->documents('driver_ann'));
    expect($body['status'])->toBe('pending')
        ->and(array_map(fn ($d) => [$d['key'], $d['status']], $body['documents']))->toBe([['driving-licence', 'submitted'], ['insurance', 'missing']])
        ->and($body['documents'][0]['file'])->toMatchArray(['id' => 'file_licence', 'original_filename' => 'licence.jpg', 'content_type' => 'image/jpeg'])
        ->and($body['summary'])->toMatchArray(['state' => 'needed', 'required' => 2, 'approved' => 0, 'submitted' => 1, 'missing' => 1, 'complete' => false, 'held' => true]);
});

test('a document is approved, or refused with a reason the driver can act on', function () {
    $db = covPay_consoleDriverWorld();
    session(['user' => 'user-sam']);

    $refused = (new DriverController())->reviewDocument(Request::create('/', 'POST', ['document' => 'Driving licence', 'decision' => 'rejected']), 'driver-ann');
    expect($refused->getStatusCode())->toBe(422)
        ->and(covPay_json($refused))->toBe(['error' => 'Say what is wrong with the document so the driver can send it again.']);

    $approved = covPay_json((new DriverController())->reviewDocument(Request::create('/', 'POST', ['document' => 'driving-licence', 'decision' => 'approved']), 'driver_ann'));
    expect($approved['released'])->toBeFalse()
        ->and($approved['status'])->toBe('pending')
        ->and($approved['summary'])->toMatchArray(['approved' => 1, 'missing' => 1, 'state' => 'needed'])
        ->and(json_decode($db->table('files')->where('uuid', 'file-licence')->value('meta'), true))->toMatchArray(['status' => 'approved', 'reviewed_by' => 'user-sam', 'reviewed_by_name' => 'Sam Reyes'])
        // The driver is told on their phones.
        ->and(array_map(fn ($sent) => get_class($sent[1]), app('covpay.push')->sent))->each->toBe(Fleetbase\FleetOps\Notifications\DriverDocumentReviewed::class)
        ->and(app('covpay.push')->sent)->not->toBeEmpty();
});

test('the console lists the phones a driver has used, newest first', function () {
    covPay_consoleDriverWorld();

    $devices = covPay_json((new DriverController())->devices('driver_ann'))['devices'];
    expect(array_column($devices, 'id'))->toBe(['device_iphone', 'device_tablet', 'device_old'])
        ->and($devices[0])->toBe([
            'id'            => 'device_iphone',
            'platform'      => 'ios',
            'name'          => 'Ann\'s iPhone',
            'model'         => 'iPhone 16',
            'manufacturer'  => 'Apple',
            'os_version'    => '19.1',
            'app_version'   => '3.0.0',
            'app_build'     => '300',
            'environment'   => 'production',
            'locale'        => 'en-SG',
            'timezone'      => 'Asia/Singapore',
            'status'        => 'active',
            'signed_in'     => true,
            'can_push'      => true,
            'last_seen_at'  => '2026-12-02T11:00:00.000000Z',
            'signed_out_at' => null,
            'registered_at' => '2026-11-01T08:00:00.000000Z',
        ])
        ->and($devices[1])->toMatchArray(['status' => 'active', 'signed_in' => true, 'can_push' => false, 'registered_at' => null])
        ->and($devices[2])->toMatchArray(['status' => 'signed_out', 'signed_in' => false, 'can_push' => false, 'last_seen_at' => '2026-11-20T08:00:00.000000Z', 'signed_out_at' => '2026-11-20T08:00:00.000000Z']);

    expect(covPay_json((new DriverController())->devices('driver_bob'))['devices'])->toBe([]);
});

test('a message written in the console goes to the driver\'s signed-in phones, or the one chosen', function () {
    covPay_consoleDriverWorld();
    session(['user' => 'user-sam']);
    $send = fn (array $input, string $driver = 'driver_ann') => (new DriverController())->sendNotification(Request::create('/', 'POST', $input), $driver);

    expect(covPay_json($send(['title' => ' ', 'message' => 'Hello'])))->toBe(['error' => 'Write a title and a message.'])
        ->and($send(['title' => 'Hi', 'message' => ' '])->getStatusCode())->toBe(422)
        ->and(covPay_json($send(['title' => 'Hi', 'message' => 'Hello'], 'driver_bob')))->toBe(['error' => 'This driver has no phone signed in to send to.'])
        ->and(covPay_json($send(['title' => 'Hi', 'message' => 'Hello', 'device' => 'device_old'])))->toBe(['error' => 'This driver has no phone signed in to send to.']);

    // Both signed-in phones; the long title and message are cut to fit.
    $response = $send(['title' => str_repeat('T', 130), 'message' => 'The gate code is 4512.']);
    $body     = covPay_json($response);
    $sent     = app('covpay.push')->sent;
    expect($response->getStatusCode())->toBe(200)
        ->and($body)->toMatchArray(['status' => 'ok', 'sent_to' => 2, 'failures' => []])
        ->and(array_column($body['devices'], 'id'))->toBe(['device_iphone', 'device_tablet', 'device_old'])
        ->and(array_column($sent, 0))->toBe(['device_iphone', 'device_tablet'])
        ->and($sent[0][1])->toBeInstanceOf(DriverMessage::class)
        ->and($sent[0][1]->title)->toBe(str_repeat('T', 120))
        ->and($sent[0][1]->data['sent_by'])->toBe('Sam Reyes');

    // Only the phone chosen, by its id or its uuid; one of two failing is still sent.
    app('covpay.push')->sent    = [];
    app('covpay.push')->failing = ['device_iphone' => 'Unregistered'];
    expect(covPay_json($send(['title' => 'Hi', 'message' => 'Hello', 'device' => 'device-iphone'])))->toMatchArray(['status' => 'failed', 'sent_to' => 1, 'failures' => ['Unregistered']])
        ->and($send(['title' => 'Hi', 'message' => 'Hello', 'device' => 'device_iphone'])->getStatusCode())->toBe(422)
        ->and(array_column(app('covpay.push')->sent, 0))->toBe(['device_iphone', 'device_iphone']);
    $partly = $send(['title' => 'Hi', 'message' => 'Hello']);
    expect($partly->getStatusCode())->toBe(200)
        ->and(covPay_json($partly))->toMatchArray(['status' => 'ok', 'sent_to' => 2, 'failures' => ['Unregistered']]);

    // A failure without a reason still counts.
    app('covpay.push')->failing = ['device_iphone' => null, 'device_tablet' => ''];
    expect(covPay_json($send(['title' => 'Hi', 'message' => 'Hello'])))->toMatchArray(['status' => 'failed', 'failures' => ['failed']]);
});

test('a message that cannot be sent at all says why, in debug mode only', function () {
    $reported      = new class implements Illuminate\Contracts\Debug\ExceptionHandler {
        public array $reports = [];

        public function report(Throwable $e)
        {
            $this->reports[] = $e->getMessage();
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
    $this->covPayContainer = covPay_debugContainer(false);
    covPay_consoleDriverWorld();
    app()->instance(Illuminate\Contracts\Debug\ExceptionHandler::class, $reported);
    app('covpay.push')->throw = new RuntimeException('FCM credentials are missing');
    $send                     = fn () => (new DriverController())->sendNotification(Request::create('/', 'POST', ['title' => 'Hi', 'message' => 'Hello']), 'driver_ann');

    $quiet = $send();
    expect($quiet->getStatusCode())->toBe(422)
        ->and(covPay_json($quiet))->toBe(['error' => 'The notification could not be sent. Check the push settings.']);
    // Reported: to the exception handler, unless the platform's own report() is defined and takes it.
    if (!function_exists('report')) {
        expect($reported->reports)->toBe(['FCM credentials are missing']);
    }

    app()->covPayDebug = true;
    expect(covPay_json($send()))->toBe(['error' => 'FCM credentials are missing']);
});
