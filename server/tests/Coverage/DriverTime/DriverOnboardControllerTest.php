<?php

require_once __DIR__ . '/CovDriverTimeHarness.php';

use Fleetbase\Exceptions\SmsBlockedException;
use Fleetbase\FleetOps\Http\Controllers\Api\v1\DriverOnboardController;
use Fleetbase\FleetOps\Http\Resources\v1\Driver as DriverResource;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Support\DriverOnboarding;
use Fleetbase\Models\VerificationCode;
use Fleetbase\Support\Sms\SmsGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

defined('covDriverTime_ONBOARD_COMPANY') || define('covDriverTime_ONBOARD_COMPANY', '9a3f2b1c-4d5e-4f60-8a7b-0c1d2e3f4a5b');
defined('covDriverTime_ONBOARD_OTHER') || define('covDriverTime_ONBOARD_OTHER', '1b2c3d4e-5f60-4a7b-8c9d-0e1f2a3b4c5d');
defined('covDriverTime_ONBOARD_CODE') || define('covDriverTime_ONBOARD_CODE', 'ABCD2345');
// A number reserved for fiction: the code is saved, nothing is texted.
defined('covDriverTime_ONBOARD_PHONE') || define('covDriverTime_ONBOARD_PHONE', '+12025550123');

if (!class_exists('covDriverTime_OnboardFlags')) {
    class covDriverTime_OnboardFlags
    {
        /** Soft-delete the account as the driver is made, so it cannot be signed in. */
        public static bool $deleteUser = false;
    }
}

afterEach(function () {
    app()->forgetInstance(SmsGuard::class);
    app()->forgetInstance('sentry');
    covDriverTime_OnboardFlags::$deleteUser = false;
    covDriverTime_Db::reset();
});

if (!function_exists('covDriverTime_onboardWorld')) {
    function covDriverTime_onboardWorld(array $onboard = ['enableDriverOnboardFromApp' => true, 'driverOnboardAppMethod' => 'button']): DriverOnboardController
    {
        $connection = covDriverTime_Db::boot();
        Carbon::setTestNow(Carbon::parse('2026-06-03 10:00:00'));
        config(['app.key' => 'base64:' . base64_encode(str_repeat('k', 32))]);
        $connection->getSchemaBuilder()->create('personal_access_tokens', function ($table) {
            $table->increments('id');
            foreach (['tokenable_type', 'tokenable_id', 'name', 'token', 'abilities', 'last_used_at', 'expires_at'] as $column) {
                $table->string($column)->nullable();
            }
            $table->timestamps();
        });

        covDriverTime_Db::insert('companies', ['uuid' => covDriverTime_ONBOARD_COMPANY, 'public_id' => 'company_join', 'name' => 'Join Freight']);
        covDriverTime_Db::insert('companies', ['uuid' => covDriverTime_ONBOARD_OTHER, 'public_id' => 'company_other', 'name' => 'Other Freight']);
        covDriverTime_Db::insert('settings', ['key' => DriverOnboarding::SETTINGS_PREFIX . covDriverTime_ONBOARD_COMPANY, 'value' => json_encode(array_merge($onboard, ['joinCode' => covDriverTime_ONBOARD_CODE]))]);
        covDriverTime_Db::insert('settings', ['key' => DriverOnboarding::CODE_PREFIX . covDriverTime_ONBOARD_CODE, 'value' => json_encode(covDriverTime_ONBOARD_COMPANY)]);

        Driver::getEventDispatcher()->listen('eloquent.created: ' . Driver::class, function (Driver $driver) {
            if (covDriverTime_OnboardFlags::$deleteUser) {
                covDriverTime_Db::$connection->table('users')->where('uuid', $driver->user_uuid)->update(['deleted_at' => '2026-06-03 10:00:00']);
            }
        });

        return new DriverOnboardController();
    }

    /** A live hashed code for the fictional number, issued to the organization named. */
    function covDriverTime_onboardCode(string $plain = '424242', string $company = covDriverTime_ONBOARD_COMPANY): void
    {
        covDriverTime_Db::insert('verification_codes', [
            'uuid'       => 'code-' . $plain . '-' . substr($company, 0, 4),
            'for'        => DriverOnboardController::VERIFICATION_PURPOSE,
            'code'       => VerificationCode::hashCode($plain),
            'status'     => 'active',
            'meta'       => json_encode(['identity' => covDriverTime_ONBOARD_PHONE, 'company' => $company, 'hashed' => true, 'attempts' => 0]),
            'expires_at' => '2026-06-03 10:10:00',
            'created_at' => '2026-06-03 10:00:00',
        ]);
    }

    /** Runs the call on a copy of the container that says whether debug mode is on, then puts the old one back. */
    function covDriverTime_withDebug(bool $debug, callable $call): mixed
    {
        $current     = Illuminate\Container\Container::getInstance();
        $replacement = new class extends Illuminate\Container\Container {
            public bool $debug = false;

            public function hasDebugModeEnabled()
            {
                return $this->debug;
            }
        };
        $replacement->debug = $debug;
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
        try {
            return $call();
        } finally {
            Illuminate\Container\Container::setInstance($current);
            Illuminate\Support\Facades\Facade::setFacadeApplication($current);
        }
    }
}

test('a join code names its organization only while self sign-up is on', function () {
    $controller = covDriverTime_onboardWorld();

    $join = $controller->join('abcd-2345')->getData(true);
    expect($join['onboarding']['organization'])->toMatchArray(['id' => 'company_join', 'name' => 'Join Freight'])
        ->and($join['onboarding']['self_sign_up'])->toBeTrue();

    $unknown = $controller->join('ZZZZ-9999');
    expect($unknown->getStatusCode())->toBe(404)
        ->and($unknown->getData(true)['error'])->toBe('That join code is not in use. Check it with your organization.')
        ->and($controller->requestCode(new Request(['join_code' => ['ABCD2345']]))->getStatusCode())->toBe(404)
        ->and($controller->create(new Request(['join_code' => 'nope']))->getStatusCode())->toBe(404);

    $invite = covDriverTime_onboardWorld(['enableDriverOnboardFromApp' => true, 'driverOnboardAppMethod' => 'invite']);
    expect($invite->join(covDriverTime_ONBOARD_CODE)->getStatusCode())->toBe(404);
});

test('asking for a code checks the number, refuses one that already drives here, and saves a hashed code', function () {
    $controller = covDriverTime_onboardWorld();

    $short = $controller->requestCode(new Request(['join_code' => covDriverTime_ONBOARD_CODE, 'phone' => '12345']));
    expect($short->getStatusCode())->toBe(422)
        ->and($short->getData(true)['error'])->toBe('Enter a phone number with its country code.')
        ->and($controller->requestCode(new Request(['join_code' => covDriverTime_ONBOARD_CODE]))->getStatusCode())->toBe(422);

    // A brand new person: an unsaved account carries the name for the message.
    $sent = $controller->requestCode(new Request(['join_code' => covDriverTime_ONBOARD_CODE, 'phone' => '1 (202) 555-0123', 'name' => ' Sam New ']));
    expect($sent->getData(true))->toBe(['status' => 'ok', 'method' => 'sms']);
    $code = covDriverTime_Db::$connection->table('verification_codes')->first();
    expect($code->for)->toBe(DriverOnboardController::VERIFICATION_PURPOSE)
        ->and($code->status)->toBe('active')
        ->and(strlen($code->code))->toBe(64)
        ->and(json_decode($code->meta, true))->toMatchArray(['identity' => covDriverTime_ONBOARD_PHONE, 'company' => covDriverTime_ONBOARD_COMPANY, 'hashed' => true])
        ->and(covDriverTime_Db::$connection->table('users')->count())->toBe(0);

    // Someone who already has an account: it is the code's subject as it stands.
    covDriverTime_Db::insert('users', ['uuid' => 'user-sam', 'public_id' => 'user_sam', 'name' => 'Sam Staff', 'phone' => covDriverTime_ONBOARD_PHONE, 'company_uuid' => covDriverTime_ONBOARD_COMPANY]);
    expect($controller->requestCode(new Request(['join_code' => covDriverTime_ONBOARD_CODE, 'phone' => covDriverTime_ONBOARD_PHONE]))->getStatusCode())->toBe(200)
        ->and(covDriverTime_Db::$connection->table('verification_codes')->where('subject_uuid', 'user-sam')->count())->toBe(1);

    covDriverTime_Db::insert('drivers', ['uuid' => 'driver-sam', 'public_id' => 'driver_sam', 'company_uuid' => covDriverTime_ONBOARD_COMPANY, 'user_uuid' => 'user-sam']);
    $taken = $controller->requestCode(new Request(['join_code' => covDriverTime_ONBOARD_CODE, 'phone' => covDriverTime_ONBOARD_PHONE]));
    expect($taken->getStatusCode())->toBe(409)
        ->and($taken->getData(true)['error'])->toBe('This number already has a driver account with Join Freight. Sign in instead.');
});

test('a refused or failed send answers the caller, with the wait and the error reported', function () {
    $controller = covDriverTime_onboardWorld();
    $request    = new Request(['join_code' => covDriverTime_ONBOARD_CODE, 'phone' => '+447700900123']);

    app()->instance(SmsGuard::class, new class extends SmsGuard {
        public function __construct()
        {
        }

        public function reserve(Fleetbase\Support\Sms\SmsContext $context): Fleetbase\Support\Sms\SmsReservation
        {
            throw SmsBlockedException::limited('too_many', 42);
        }
    });
    $limited = $controller->requestCode($request);
    expect($limited->getStatusCode())->toBe(429)
        ->and($limited->getData(true)['error'])->toBe('Unable to send a verification code right now. Try again in a minute.')
        ->and($limited->headers->get('Retry-After'))->toBe('42');

    $sentry = new class {
        public array $captured = [];

        public function captureException(Throwable $e): void
        {
            $this->captured[] = $e->getMessage();
        }
    };
    app()->instance('sentry', $sentry);
    app()->instance(SmsGuard::class, new class extends SmsGuard {
        public function __construct()
        {
        }

        public function reserve(Fleetbase\Support\Sms\SmsContext $context): Fleetbase\Support\Sms\SmsReservation
        {
            throw new RuntimeException('provider down');
        }
    });
    $failed = covDriverTime_withDebug(false, fn () => $controller->requestCode($request));
    expect($failed->getStatusCode())->toBe(400)
        ->and($failed->getData(true)['error'])->toBe('The verification code could not be sent.')
        ->and($sentry->captured)->toBe(['provider down']);

    app()->forgetInstance('sentry');
    expect(covDriverTime_withDebug(true, fn () => $controller->requestCode($request))->getData(true)['error'])->toBe('provider down');
});

test('creating a driver needs a name, a good email and the code sent for this organization', function () {
    $controller = covDriverTime_onboardWorld();
    $ask        = fn (array $input) => $controller->create(new Request(array_merge(['join_code' => covDriverTime_ONBOARD_CODE, 'phone' => covDriverTime_ONBOARD_PHONE, 'name' => 'Sam New', 'code' => '424242'], $input)));

    expect($ask(['name' => '  '])->getData(true)['error'])->toBe('Enter your name.')
        ->and($ask(['email' => 'not-an-email'])->getData(true)['error'])->toBe('That email address does not look right.')
        ->and($ask([])->getData(true)['error'])->toBe('That code is not right, or it has expired.');

    covDriverTime_onboardCode('424242', covDriverTime_ONBOARD_OTHER);
    expect($ask([])->getStatusCode())->toBe(422);

    covDriverTime_Db::$connection->table('verification_codes')->delete();
    covDriverTime_onboardCode();
    $wrong = $ask(['code' => '111111']);
    expect($wrong->getStatusCode())->toBe(422)
        ->and(json_decode(covDriverTime_Db::$connection->table('verification_codes')->value('meta'), true)['attempts'])->toBe(1);
});

test('the right code makes a driver held back for documents, signs them in, and refuses a number already driving', function () {
    $controller = covDriverTime_onboardWorld(['enableDriverOnboardFromApp' => true, 'driverOnboardAppMethod' => 'button', 'driverMustProvideOnboardDocuments' => true, 'requiredOnboardDocuments' => ['Licence']]);
    covDriverTime_Db::insert('users', ['uuid' => 'user-sam', 'public_id' => 'user_sam', 'name' => 'Sam Staff', 'phone' => covDriverTime_ONBOARD_PHONE, 'company_uuid' => covDriverTime_ONBOARD_COMPANY, 'type' => 'user']);
    covDriverTime_onboardCode();

    $created = $controller->create(new Request(['join_code' => covDriverTime_ONBOARD_CODE, 'phone' => covDriverTime_ONBOARD_PHONE, 'name' => 'Sam Staff', 'email' => '', 'code' => '424242']));
    expect($created)->toBeInstanceOf(DriverResource::class);

    $driver = $created->resource;
    $row    = covDriverTime_Db::$connection->table('drivers')->where('uuid', $driver->uuid)->first();
    expect($driver->user_uuid)->toBe('user-sam')
        ->and($row->status)->toBe('pending')
        ->and($row->company_uuid)->toBe(covDriverTime_ONBOARD_COMPANY)
        ->and(json_decode($row->meta, true)['onboarded_from'])->toBe('navigator')
        ->and($row->auth_token)->toBe($driver->token)
        ->and($driver->token)->toMatch('/^\d+\|/')
        ->and($driver->relationLoaded('user'))->toBeTrue()
        ->and(covDriverTime_Db::$connection->table('verification_codes')->value('status'))->toBe(VerificationCode::STATUS_USED)
        ->and(covDriverTime_Db::$connection->table('personal_access_tokens')->value('name'))->toBe($driver->uuid);

    // The code is used, and the number now drives here.
    covDriverTime_onboardCode('515151');
    $again = $controller->create(new Request(['join_code' => covDriverTime_ONBOARD_CODE, 'phone' => covDriverTime_ONBOARD_PHONE, 'name' => 'Sam Staff', 'code' => '515151']));
    expect($again->getStatusCode())->toBe(409);
});

test('a driver with no documents to show starts available; another organization\'s account or a vanished one is refused', function () {
    $controller = covDriverTime_onboardWorld();
    $ask        = fn () => $controller->create(new Request(['join_code' => covDriverTime_ONBOARD_CODE, 'phone' => covDriverTime_ONBOARD_PHONE, 'name' => 'Sam', 'code' => '424242']));

    // The number belongs to someone at another organization.
    covDriverTime_Db::insert('users', ['uuid' => 'user-sam', 'public_id' => 'user_sam', 'name' => 'Sam', 'phone' => covDriverTime_ONBOARD_PHONE, 'company_uuid' => covDriverTime_ONBOARD_OTHER, 'type' => 'user']);
    covDriverTime_onboardCode();
    $conflict = $ask();
    expect($conflict->getStatusCode())->toBe(422)
        ->and($conflict->getData(true)['error'])->not->toBe('That code is not right, or it has expired.')
        ->and(covDriverTime_Db::$connection->table('drivers')->count())->toBe(0);

    // The account is this organization's, but is gone by the time the driver is made.
    covDriverTime_Db::$connection->table('users')->update(['company_uuid' => covDriverTime_ONBOARD_COMPANY]);
    covDriverTime_onboardCode('515151');
    covDriverTime_OnboardFlags::$deleteUser = true;
    $gone                                   = $controller->create(new Request(['join_code' => covDriverTime_ONBOARD_CODE, 'phone' => covDriverTime_ONBOARD_PHONE, 'name' => 'Sam', 'code' => '515151']));
    expect($gone->getStatusCode())->toBe(400)
        ->and($gone->getData(true)['error'])->toBe('Unable to authenticate driver.')
        ->and(covDriverTime_Db::$connection->table('drivers')->value('status'))->toBe('available');
});
