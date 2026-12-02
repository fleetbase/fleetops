<?php

require_once __DIR__ . '/covOrdersHarness.php';

use Fleetbase\FleetOps\Http\Controllers\Public\NavigatorAppVersionController;
use Fleetbase\FleetOps\Support\NavigatorAppVersion;
use Fleetbase\Models\Setting;
use Illuminate\Http\Request;

if (!function_exists('covOrders_avSave')) {
    function covOrders_avSave(?string $company, array $input): array
    {
        return Setting::withoutEvents(fn () => $company ? NavigatorAppVersion::saveForCompany($company, $input) : NavigatorAppVersion::saveInstance($input));
    }
}

test('only known fields are kept, each valid or nothing', function () {
    covOrders_db();

    $clean = NavigatorAppVersion::sanitize([
        'ios' => [
            'minimum_version' => ' v3.0.0 ',
            'latest_version'  => 3.1,
            'required_from'   => '2026-12-31',
            'store_url'       => 'itms-apps://apps.apple.com/app/id1',
            'install_url'     => 'https://example.test/install',
            'extra'           => 'dropped',
        ],
        'android' => [
            'minimum_version' => '3.0.0-beta',
            'latest_version'  => ['3'],
            'required_from'   => '2026-02-30',
            'store_url'       => 'market://',
            'install_url'     => 'market://details?id=io.navigator',
        ],
        'release_notes' => "  New <b>chat</b>  list \n\n" . str_repeat('x', 200) . "\nThird\nFourth",
    ]);

    expect($clean['ios'])->toBe(['minimum_version' => '3.0.0', 'latest_version' => '3.1', 'required_from' => '2026-12-31', 'store_url' => 'itms-apps://apps.apple.com/app/id1', 'install_url' => 'https://example.test/install'])
        ->and($clean['android'])->toBe(['minimum_version' => null, 'latest_version' => null, 'required_from' => null, 'store_url' => null, 'install_url' => null])
        ->and($clean['release_notes'])->toBe(['New chat list', str_repeat('x', 120), 'Third']);

    expect(NavigatorAppVersion::sanitize('nonsense'))->toBe([
        'ios'           => ['minimum_version' => null, 'latest_version' => null, 'required_from' => null, 'store_url' => null, 'install_url' => null],
        'android'       => ['minimum_version' => null, 'latest_version' => null, 'required_from' => null, 'store_url' => null, 'install_url' => null],
        'release_notes' => [],
    ]);

    $links = NavigatorAppVersion::sanitize(['ios' => ['store_url' => 'https://not a url', 'install_url' => 'https://exa mple'], 'android' => ['store_url' => 'ftp://x.test/app', 'install_url' => 'https://' . str_repeat('a', 2050), 'required_from' => '31/12/2026'], 'release_notes' => [7, '  ', 'Kept']]);
    expect($links['ios']['store_url'])->toBeNull()
        ->and($links['ios']['install_url'])->toBeNull()
        ->and($links['android']['store_url'])->toBeNull()
        ->and($links['android']['install_url'])->toBeNull()
        ->and($links['android']['required_from'])->toBeNull()
        ->and($links['release_notes'])->toBe(['Kept'])
        ->and(NavigatorAppVersion::sanitize(['ios' => ['store_url' => 'https://exa_mple..']])['ios']['store_url'])->toBeNull();
});

test('the app reads the instance\'s versions, with what the organisation filled in over them', function () {
    covOrders_db();
    covOrders_insert('companies', ['uuid' => '0b9c3a8e-1f2d-4c5b-9a7e-6d5c4b3a2f10', 'public_id' => 'company_purbeck', 'name' => 'Purbeck Couriers', 'phone' => '+441202000000']);
    covOrders_insert('companies', ['uuid' => 'company-quiet', 'public_id' => 'company_quiet', 'name' => '', 'phone' => '']);

    $saved = covOrders_avSave(null, ['ios' => ['minimum_version' => '3.0.0', 'latest_version' => '3.2.0', 'store_url' => 'https://apps.apple.com/app/id1'], 'release_notes' => ['Faster maps']]);
    covOrders_avSave('0b9c3a8e-1f2d-4c5b-9a7e-6d5c4b3a2f10', ['ios' => ['minimum_version' => '3.1.0', 'install_url' => 'https://purbeck.test/app'], 'release_notes' => ['Our own notes']]);

    expect($saved['ios']['latest_version'])->toBe('3.2.0')
        ->and(NavigatorAppVersion::instance()['ios']['minimum_version'])->toBe('3.0.0');

    $company = NavigatorAppVersion::findCompany('company_purbeck');
    expect(NavigatorAppVersion::forApp('ios', $company))->toBe([
        'platform'          => 'ios',
        'minimum_version'   => '3.1.0',
        'latest_version'    => '3.2.0',
        'required_from'     => null,
        'store_url'         => 'https://apps.apple.com/app/id1',
        'install_url'       => 'https://purbeck.test/app',
        'release_notes'     => ['Our own notes'],
        'dispatch_phone'    => '+441202000000',
        'organization_name' => 'Purbeck Couriers',
    ]);

    $quiet = NavigatorAppVersion::forApp('android', NavigatorAppVersion::findCompany('company_quiet'));
    expect($quiet['release_notes'])->toBe(['Faster maps'])
        ->and($quiet['dispatch_phone'])->toBeNull()
        ->and($quiet['organization_name'])->toBeNull()
        ->and(NavigatorAppVersion::forApp('ios')['dispatch_phone'])->toBeNull()
        ->and(NavigatorAppVersion::findCompany('0b9c3a8e-1f2d-4c5b-9a7e-6d5c4b3a2f10')->public_id)->toBe('company_purbeck')
        ->and(NavigatorAppVersion::findCompany(['company_purbeck']))->toBeNull()
        ->and(NavigatorAppVersion::findCompany('   '))->toBeNull()
        ->and(NavigatorAppVersion::findCompany(str_repeat('x', 65)))->toBeNull()
        ->and(NavigatorAppVersion::findCompany('company_nobody'))->toBeNull();
});

test('the public endpoint answers one platform, for an organisation when named', function () {
    covOrders_db();
    covOrders_insert('companies', ['uuid' => 'company-1', 'public_id' => 'company_one', 'name' => 'Purbeck Couriers']);
    covOrders_avSave(null, ['android' => ['latest_version' => '3.2.0']]);
    $controller = new NavigatorAppVersionController();

    $refused = $controller->show(Request::create('/', 'GET', ['platform' => 'windows']));
    expect($refused->getStatusCode())->toBe(422)
        ->and($refused->getData(true))->toBe(['error' => 'platform must be ios or android.']);

    $answer = $controller->show(Request::create('/', 'GET', ['platform' => ' Android ', 'organization' => 'company_one']))->getData(true);
    expect($answer['platform'])->toBe('android')
        ->and($answer['latest_version'])->toBe('3.2.0')
        ->and($answer['organization_name'])->toBe('Purbeck Couriers');
});
