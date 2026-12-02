<?php

require_once __DIR__ . '/CovPaySupport.php';

use Fleetbase\FleetOps\Http\Controllers\Internal\v1\NavigatorController;
use Fleetbase\FleetOps\Http\Controllers\Internal\v1\SettingController;
use Fleetbase\FleetOps\Support\DriverOnboarding;
use Fleetbase\FleetOps\Support\NavigatorAppVersion;
use Fleetbase\FleetOps\Support\NavigatorSettings;
use Illuminate\Http\Request;

beforeEach(function () {
    $this->covPayNavigator = app()->bound(NavigatorController::class) ? app(NavigatorController::class) : null;
});

afterEach(function () {
    if ($this->covPayNavigator) {
        app()->instance(NavigatorController::class, $this->covPayNavigator);
    } else {
        app()->offsetUnset(NavigatorController::class);
    }
    covPay_events(false);
    app()->instance('request', Request::create('/'));
});

if (!function_exists('covPay_settingsWorld')) {
    function covPay_settingsWorld(): Illuminate\Database\SQLiteConnection
    {
        $db = covPay_boot();
        // The platform's request macros, as its service provider registers them.
        if (!Request::hasMacro('inputArray')) {
            Request::macro('inputArray', (new Fleetbase\Expansions\Request())->inputArray());
        }
        // The app link needs the instance's credentials; here it is the one the link would carry.
        app()->instance(NavigatorController::class, new class extends NavigatorController {
            public function __construct()
            {
            }

            public function joinLink(string $joinCode): ?string
            {
                return str_replace('-', '', $joinCode) === 'NOLINK' ? null : 'flbnavigator://configure?key=test&join=' . $joinCode;
            }
        });

        return $db;
    }
}

if (!function_exists('covPay_onboard')) {
    function covPay_onboard(): array
    {
        return DriverOnboarding::settings(covPay_COMPANY);
    }
}

test('saving onboarding keeps the server\'s join code and makes one when drivers may sign themselves up', function () {
    $db         = covPay_settingsWorld();
    $controller = new SettingController();
    $save       = fn (array $settings) => covPay_json($controller->savedDriverOnboardSettings(Request::create('/', 'POST', ['driverOnboardSettings' => $settings])))['driverOnboardSettings'];

    // Self sign-up: a code is made, and the form cannot name its own.
    $saved = $save(['enableDriverOnboardFromApp' => true, 'driverOnboardAppMethod' => 'button', 'driverMustProvideOnboardDocuments' => true, 'requiredOnboardDocuments' => [' Licence ', '', 3], 'joinCode' => 'MINE']);
    expect($saved['joinCode'])->toBeString()->not->toBe('MINE')
        ->and($saved['requiredOnboardDocuments'])->toBe(['Licence'])
        ->and(covPay_onboard()['joinCode'])->toBe($saved['joinCode']);

    // Saved again with a code in the form: the stored one stays.
    $again = $save(['enableDriverOnboardFromApp' => true, 'driverOnboardAppMethod' => 'button', 'joinCode' => 'OTHER']);
    expect($again['joinCode'])->toBe($saved['joinCode'])
        ->and($again['driverMustProvideOnboardDocuments'])->toBeFalse()
        ->and($again['requiredOnboardDocuments'])->toBe([]);

    // Invitation only: no sign-up, but the stored code is still kept.
    $invite = $save(['enableDriverOnboardFromApp' => true, 'driverOnboardAppMethod' => 'invite']);
    expect($invite['joinCode'])->toBe($saved['joinCode'])
        ->and($invite['driverOnboardAppMethod'])->toBe('invite');
});

test('the join code, its app link and QR code, and replacing it', function () {
    covPay_settingsWorld();
    $controller = new SettingController();

    // No sign-up and no code: nothing to show.
    expect(covPay_json($controller->getDriverJoinCode()))->toBe(['selfSignUp' => false, 'joinCode' => null, 'joinLink' => null, 'qrCode' => null, 'qrCodeSvg' => null]);

    DriverOnboarding::saveSettings(covPay_COMPANY, ['enableDriverOnboardFromApp' => true, 'driverOnboardAppMethod' => 'button']);
    $first = covPay_json($controller->getDriverJoinCode());
    expect($first['selfSignUp'])->toBeTrue()
        ->and($first['joinCode'])->toBe(DriverOnboarding::joinCode(covPay_COMPANY))
        ->and($first['joinLink'])->toBe('flbnavigator://configure?key=test&join=' . $first['joinCode'])
        ->and($first['qrCode'])->toStartWith('data:image/')
        ->and($first['qrCodeSvg'])->toContain('<svg');

    $rotated = covPay_json($controller->rotateDriverJoinCode());
    expect($rotated['joinCode'])->not->toBe($first['joinCode'])
        ->and($rotated['joinCode'])->toBe(DriverOnboarding::joinCode(covPay_COMPANY));

    // Sign-up turned off: the code that exists is shown, without a link when the app cannot be linked to.
    DriverOnboarding::saveSettings(covPay_COMPANY, ['enableDriverOnboardFromApp' => false, 'joinCode' => 'NOLINK']);
    expect(covPay_json($controller->getDriverJoinCode()))->toMatchArray(['selfSignUp' => false, 'joinCode' => DriverOnboarding::formatCode('NOLINK'), 'joinLink' => null, 'qrCode' => null, 'qrCodeSvg' => null]);
});

test('what the organization shows its drivers in the app, read and saved', function () {
    covPay_settingsWorld();
    $controller = new SettingController();

    expect(covPay_json($controller->getNavigatorAppSettings())['navigatorAppSettings'])->toBe(NavigatorSettings::get(covPay_COMPANY));

    $saved = covPay_json($controller->saveNavigatorAppSettings(Request::create('/', 'POST', ['navigatorAppSettings' => ['allowDriverReorder' => true]])))['navigatorAppSettings'];
    expect($saved)->toBe(NavigatorSettings::get(covPay_COMPANY))
        ->and(covPay_json($controller->getNavigatorAppSettings())['navigatorAppSettings'])->toBe($saved);
});

test('the Navigator app versions, for the instance and an organization\'s own', function () {
    covPay_settingsWorld();
    $controller = new SettingController();
    $versions   = ['ios' => ['minimum_version' => '3.0.0', 'latest_version' => '3.1.0', 'required_from' => '2026-12-15', 'store_url' => 'itms-apps://apps.apple.com/app/id1'], 'android' => ['minimum_version' => 'not a version'], 'release_notes' => "Faster routes\n<b>Cash</b> hand-over"];

    $instance = covPay_json($controller->saveAdminNavigatorAppVersion(Request::create('/', 'POST', ['navigatorAppVersion' => $versions])))['navigatorAppVersion'];
    expect($instance['ios'])->toBe(['minimum_version' => '3.0.0', 'latest_version' => '3.1.0', 'required_from' => '2026-12-15', 'store_url' => 'itms-apps://apps.apple.com/app/id1', 'install_url' => null])
        ->and($instance['android']['minimum_version'])->toBeNull()
        ->and($instance['release_notes'])->toBe(['Faster routes', 'Cash hand-over'])
        ->and(covPay_json($controller->getAdminNavigatorAppVersion())['navigatorAppVersion'])->toBe($instance)
        ->and(NavigatorAppVersion::instance())->toBe($instance);

    $own = covPay_json($controller->saveNavigatorAppVersion(Request::create('/', 'POST', ['navigatorAppVersion' => ['android' => ['minimum_version' => '2.9.1']]])));
    expect($own['navigatorAppVersion']['android']['minimum_version'])->toBe('2.9.1')
        ->and($own['navigatorAppVersion']['ios']['minimum_version'])->toBeNull()
        ->and($own['instance'])->toBe($instance)
        ->and(covPay_json($controller->getNavigatorAppVersion()))->toBe(['navigatorAppVersion' => $own['navigatorAppVersion'], 'instance' => $instance]);
});
