<?php

require_once __DIR__ . '/covOrdersHarness.php';

use Fleetbase\FleetOps\Http\Controllers\Api\v1\NavigatorController as ApiNavigatorController;
use Fleetbase\FleetOps\Http\Controllers\Internal\v1\NavigatorController;
use Fleetbase\FleetOps\Mail\NavigatorAppLinkMail;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\Services\SmsService;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;

// Setting::system() reads through cache(), a foundation helper: here it reads straight through.
if (!function_exists('Fleetbase\\Models\\cache')) {
    eval('namespace Fleetbase\\Models; function cache($key = null, $default = null) { return new class { public function rememberForever($k, $cb) { return $cb(); } public function remember($k, $ttl, $cb) { return $cb(); } public function get($k, $d = null) { return $d; } public function __call($m, $a) { return null; } }; }');
}

/** The console's Navigator link controller, with the instance's key and address set by the test. */
if (!class_exists('covOrders_NLController', false)) {
    class covOrders_NLController extends NavigatorController
    {
        public ?string $token      = null;
        public ?string $credential = 'org-key';

        protected function platformToken(): ?string
        {
            return $this->token;
        }

        protected function linkCredential(): ?string
        {
            return $this->credential;
        }

        protected function secureRootUrl(): string
        {
            return 'https://fleet.test';
        }

        // The socket address is read from the environment, which this harness does not load.
        protected function socketClusterHost(): string
        {
            return 'socket.fleet.test';
        }

        protected function socketClusterPort(): int|string
        {
            return 8000;
        }

        protected function socketClusterSecure(): bool
        {
            return true;
        }

        // url() is a foundation helper; the signature is the real one.
        public static function signedLinkUrl(int $expires): string
        {
            return 'https://fleet.test/int/v1/fleet-ops/navigator/link-app?' . http_build_query(['expires' => $expires, 'signature' => static::linkSignature($expires)]);
        }

        public function realPlatform(): array
        {
            $token      = new ReflectionMethod(NavigatorController::class, 'platformToken');
            $configured = new ReflectionMethod(NavigatorController::class, 'platformConfigured');

            return [$token->invoke($this), $configured->invoke($this)];
        }
    }
}

if (!function_exists('covOrders_nlWorld')) {
    /** Drivers to send the link to: by email, by text, by a provider that refuses, and by nothing. */
    function covOrders_nlWorld(): object
    {
        covOrders_db(['permissions' => ['name', 'guard_name']]);
        config(['app.key' => 'base64:covorders']);
        $texts = new class {
            public array $sent = [];

            public function send($phone, $message, array $options = [])
            {
                $this->sent[] = [$phone, $message, $options];

                return $phone === '+440000000000' ? ['success' => false, 'error' => 'Number barred.'] : ['success' => true];
            }
        };
        app()->instance(SmsService::class, $texts);

        covOrders_insert('companies', ['uuid' => 'company-1', 'public_id' => 'company_one', 'name' => 'Purbeck Couriers']);
        covOrders_insert('users', ['uuid' => 'user-1', 'public_id' => 'user_one', 'company_uuid' => 'company-1', 'name' => 'Dana Admin', 'type' => 'admin']);
        covOrders_insert('users', ['uuid' => 'user-staff', 'public_id' => 'user_staff', 'company_uuid' => 'company-1', 'name' => 'Sam Staff', 'type' => 'user']);
        $driver = function (string $id, array $user, array $more = []) {
            covOrders_insert('users', array_merge(['uuid' => 'user-' . $id, 'public_id' => 'user_' . $id, 'company_uuid' => 'company-1', 'type' => 'driver'], $user));
            covOrders_insert('drivers', array_merge(['uuid' => 'driver-' . $id, 'public_id' => 'driver_' . $id, 'company_uuid' => 'company-1', 'user_uuid' => 'user-' . $id], $more));
        };
        $driver('mail', ['name' => 'Mel Mail', 'email' => 'mel@example.test']);
        $driver('text', ['name' => 'Tex Text', 'phone' => '+447700900222']);
        $driver('barred', ['name' => 'Bea Barred', 'phone' => '+440000000000']);
        $driver('none', ['name' => 'Ned None']);
        $driver('theirs', ['name' => 'Their Driver', 'email' => 'them@example.test', 'company_uuid' => 'company-2'], ['company_uuid' => 'company-2']);

        return (object) ['texts' => $texts];
    }
}

if (!function_exists('covOrders_nlJson')) {
    function covOrders_nlJson($response): array
    {
        return [$response->getStatusCode(), covOrders_apiBody($response)];
    }
}

test('the link is for system administrators, or the organisation\'s staff once it carries the platform token', function () {
    covOrders_nlWorld();
    $controller = new covOrders_NLController();
    $guard      = $controller->getMiddleware()[0]['middleware'];
    $next       = fn ($request) => 'through';
    $refused    = function () use ($guard, $next) {
        try {
            $guard(Request::create('/'), $next);
        } catch (HttpResponseException $e) {
            return [$e->getResponse()->getStatusCode(), covOrders_apiBody($e->getResponse())];
        }

        return null;
    };

    expect($controller->getMiddleware()[0]['options'])->toBe(['only' => ['getLinkAppUrl', 'shareLink']]);

    // An organisation's API key in the link: administrators only.
    expect($guard(Request::create('/'), $next))->toBe('through');
    session(['user' => 'user-staff']);
    expect($refused())->toBe([401, ['errors' => ['This action requires a system administrator']]]);

    // The platform token in the link: staff who may see Navigator's settings too.
    $controller->token = 'platform-token';
    session(['user' => 'user-1']);
    expect($guard(Request::create('/'), $next))->toBe('through');
    session(['user' => null]);
    expect($refused())->toBe([401, ['errors' => ['This action requires a system administrator']]]);
});

test('no link without a key to put in it; the join link carries the organisation\'s code', function () {
    covOrders_nlWorld();
    $controller = new covOrders_NLController();

    expect($controller->joinLink('JOIN1'))->toBe('flbnavigator://configure?key=org-key&host=https%3A%2F%2Ffleet.test&socketcluster_host=socket.fleet.test&socketcluster_port=8000&socketcluster_secure=true&join=JOIN1')
        ->and($controller->joinLink('JOIN1'))->toEndWith('&join=JOIN1');

    $controller->credential = null;
    expect($controller->joinLink('JOIN1'))->toBeNull()
        ->and(covOrders_nlJson($controller->getLinkAppUrl()))->toBe([500, ['error' => 'Organization for linking not found.']])
        // No platform token kept on this instance.
        ->and($controller->realPlatform())->toBe([null, false]);
});

test('the link is sent to the chosen drivers: by email, else by text, and why not when it cannot be', function () {
    $w          = covOrders_nlWorld();
    $controller = new covOrders_NLController();

    expect(covOrders_nlJson($controller->shareLink(Request::create('/', 'POST', ['drivers' => [7]]))))->toBe([422, ['error' => 'Choose at least one driver to send the link to.']])
        ->and(covOrders_nlJson($controller->shareLink(Request::create('/', 'POST', ['drivers' => ['driver_theirs']]))))->toBe([404, ['error' => 'None of those drivers were found.']]);

    [$status, $body] = covOrders_nlJson($controller->shareLink(Request::create('/', 'POST', ['drivers' => ['driver_mail', 'driver-text', 'driver_barred', 'driver_none']])));
    expect($status)->toBe(200)
        ->and($body['status'])->toBe('ok')
        ->and($body['sent'])->toEqualCanonicalizing([['driver' => 'driver_mail', 'name' => 'Mel Mail', 'via' => 'email'], ['driver' => 'driver_text', 'name' => 'Tex Text', 'via' => 'sms']])
        ->and($body['failed'])->toEqualCanonicalizing([['driver' => 'driver_barred', 'name' => 'Bea Barred', 'reason' => 'Number barred.'], ['driver' => 'driver_none', 'name' => 'Ned None', 'reason' => 'No email or phone number on file.']])
        ->and(covOrders_Recorder::$mails[0]['to'])->toBe(['mel@example.test'])
        ->and(covOrders_Recorder::$mails[0]['mail'])->toBeInstanceOf(NavigatorAppLinkMail::class)
        ->and($w->texts->sent[0][0])->toBe('+447700900222')
        ->and($w->texts->sent[0][1])->toStartWith('Purbeck Couriers: open this on your phone to connect the driver app. https://fleet.test/int/v1/fleet-ops/navigator/link-app?expires=')
        ->and($w->texts->sent[0][2])->toBe(['purpose' => 'navigator_link', 'company_uuid' => 'company-1']);

    // Everyone, and nobody reached.
    [, $body] = covOrders_nlJson($controller->shareLink(Request::create('/', 'POST', ['all' => true])));
    expect(count($body['sent']) + count($body['failed']))->toBe(4);

    [, $body] = covOrders_nlJson($controller->shareLink(Request::create('/', 'POST', ['drivers' => ['driver_none']])));
    expect($body['status'])->toBe('failed')->and($body['sent'])->toBe([]);
});

test('the email that carries the link names the organisation and the driver', function () {
    covOrders_nlWorld();
    $mail = new NavigatorAppLinkMail(Driver::where('uuid', 'driver-mail')->first(), 'https://fleet.test/link', 'Purbeck Couriers');

    expect($mail->envelope()->subject)->toBe('Connect the driver app to Purbeck Couriers')
        ->and($mail->content()->markdown)->toBe('fleetops::mail.navigator-app-link')
        ->and($mail->content()->with['driverName'])->toBe('Mel Mail')
        ->and($mail->content()->with['linkUrl'])->toBe('https://fleet.test/link')
        ->and($mail->content()->with['companyName'])->toBe('Purbeck Couriers');
});

test('the driver app reads its organisation\'s settings', function () {
    covOrders_nlWorld();
    $controller = new ApiNavigatorController();

    [$status, $body] = covOrders_nlJson($controller->getSettings());
    expect($status)->toBe(200)
        ->and($body)->toHaveKey('failed_delivery')
        ->and($body['distance_unit'])->toBe('km');

    session(['company' => '']);
    [$status, $body] = covOrders_nlJson($controller->getSettings());
    expect($status)->toBe(404)
        ->and(json_encode($body))->toContain('Organization not found.');
});
