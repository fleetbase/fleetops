<?php

require_once __DIR__ . '/CovDriverTimeHarness.php';

use Fleetbase\FleetOps\Support\DriverOnboarding;

// Setting forgets its cached value when saved; the harness has no global cache() helper.
if (!function_exists('Fleetbase\\Models\\cache')) {
    eval('namespace Fleetbase\\Models; function cache($key = null, $default = null) { $cache = \\Illuminate\\Support\\Facades\\Cache::getFacadeRoot(); return $key === null ? $cache : $cache->get($key, $default); }');
}

defined('covDriverTime_JOIN_COMPANY') || define('covDriverTime_JOIN_COMPANY', '7c6b5a49-3827-4165-9f8e-7d6c5b4a3928');

afterEach(fn () => covDriverTime_Db::reset());

test('settings are saved and read back, and only a self sign-up method that is switched on counts', function () {
    covDriverTime_Db::boot();

    expect(DriverOnboarding::settings(covDriverTime_JOIN_COMPANY))->toBe([])
        ->and(DriverOnboarding::saveSettings(covDriverTime_JOIN_COMPANY, ['enableDriverOnboardFromApp' => true, 'driverOnboardAppMethod' => 'button']))->toBe(['enableDriverOnboardFromApp' => true, 'driverOnboardAppMethod' => 'button'])
        ->and(DriverOnboarding::settings(covDriverTime_JOIN_COMPANY))->toBe(['enableDriverOnboardFromApp' => true, 'driverOnboardAppMethod' => 'button'])
        ->and(DriverOnboarding::allowsSelfSignUp(DriverOnboarding::settings(covDriverTime_JOIN_COMPANY)))->toBeTrue()
        ->and(DriverOnboarding::method(['enableDriverOnboardFromApp' => true, 'driverOnboardAppMethod' => 'invite']))->toBe('invite')
        ->and(DriverOnboarding::method(['enableDriverOnboardFromApp' => false, 'driverOnboardAppMethod' => 'button']))->toBeNull()
        ->and(DriverOnboarding::method(['enableDriverOnboardFromApp' => true, 'driverOnboardAppMethod' => 'magic']))->toBeNull()
        ->and(DriverOnboarding::documents(['enableDriverOnboardFromApp' => true, 'requiredOnboardDocuments' => ['Licence']]))->toBe([])
        ->and(DriverOnboarding::documents(['enableDriverOnboardFromApp' => true, 'driverMustProvideOnboardDocuments' => true, 'requiredOnboardDocuments' => ['Licence', ' ', 3, 'Passport']]))->toBe(['Licence', 'Passport']);
});

test('the summary the app reads says who the organization is and what it asks for', function () {
    covDriverTime_Db::boot();
    covDriverTime_Db::insert('companies', ['uuid' => covDriverTime_JOIN_COMPANY, 'public_id' => 'company_join', 'name' => 'Join Freight']);
    $company = Fleetbase\Models\Company::where('uuid', covDriverTime_JOIN_COMPANY)->first();

    expect(DriverOnboarding::summary($company, ['enableDriverOnboardFromApp' => true, 'driverOnboardAppMethod' => 'invite', 'driverMustProvideOnboardDocuments' => true, 'requiredOnboardDocuments' => ['Licence']]))->toMatchArray([
        'enabled'            => true,
        'method'             => 'invite',
        'self_sign_up'       => false,
        'invite_only'        => true,
        'documents_required' => true,
        'documents'          => ['Licence'],
    ])->and(DriverOnboarding::summary($company))->toMatchArray(['enabled' => false, 'method' => null, 'documents_required' => false, 'documents' => []])
        ->and(DriverOnboarding::summary($company)['organization'])->toMatchArray(['id' => 'company_join', 'name' => 'Join Freight']);
});

test('codes are written as two groups of four from what was typed', function () {
    expect(DriverOnboarding::normalizeCode(' abcd-2345 '))->toBe('ABCD2345')
        ->and(DriverOnboarding::normalizeCode(null))->toBe('')
        ->and(DriverOnboarding::formatCode('abcd2345'))->toBe('ABCD-2345')
        ->and(DriverOnboarding::formatCode('ab-c'))->toBe('ABC');
});

test('a join code is made once, kept, and replaced so the old one stops naming the organization', function () {
    covDriverTime_Db::boot();
    covDriverTime_Db::insert('companies', ['uuid' => covDriverTime_JOIN_COMPANY, 'public_id' => 'company_join', 'name' => 'Join Freight']);

    expect(DriverOnboarding::joinCode(covDriverTime_JOIN_COMPANY))->toBeNull();

    $first = DriverOnboarding::ensureJoinCode(covDriverTime_JOIN_COMPANY);
    expect($first)->toMatch('/^[' . DriverOnboarding::CODE_ALPHABET . ']{4}-[' . DriverOnboarding::CODE_ALPHABET . ']{4}$/')
        ->and(DriverOnboarding::ensureJoinCode(covDriverTime_JOIN_COMPANY))->toBe($first)
        ->and(DriverOnboarding::joinCode(covDriverTime_JOIN_COMPANY))->toBe($first)
        ->and(DriverOnboarding::companyForCode(strtolower($first))->public_id)->toBe('company_join');

    $second = DriverOnboarding::rotateJoinCode(covDriverTime_JOIN_COMPANY);
    expect($second)->not->toBe($first)
        ->and(DriverOnboarding::companyForCode($first))->toBeNull()
        ->and(DriverOnboarding::companyForCode($second)->uuid)->toBe(covDriverTime_JOIN_COMPANY)
        ->and(covDriverTime_Db::$connection->table('settings')->where('key', DriverOnboarding::CODE_PREFIX . DriverOnboarding::normalizeCode($first))->count())->toBe(0)
        ->and(DriverOnboarding::generateCode())->toHaveLength(DriverOnboarding::CODE_LENGTH);
});

test('a code names nobody when it is the wrong length, points at no organization, or is no longer that organization\'s code', function () {
    covDriverTime_Db::boot();
    covDriverTime_Db::insert('companies', ['uuid' => covDriverTime_JOIN_COMPANY, 'public_id' => 'company_join', 'name' => 'Join Freight']);
    covDriverTime_Db::insert('settings', ['key' => DriverOnboarding::CODE_PREFIX . 'NOTAUUID', 'value' => json_encode('company-1')]);
    // A code left pointing at the organization after its join code moved on.
    covDriverTime_Db::insert('settings', ['key' => DriverOnboarding::CODE_PREFIX . 'STALE234', 'value' => json_encode(covDriverTime_JOIN_COMPANY)]);
    DriverOnboarding::saveSettings(covDriverTime_JOIN_COMPANY, ['joinCode' => 'FRESH234']);

    expect(DriverOnboarding::companyForCode('ABC'))->toBeNull()
        ->and(DriverOnboarding::companyForCode('NOTA-UUID'))->toBeNull()
        ->and(DriverOnboarding::companyForCode('ZZZZ-ZZZZ'))->toBeNull()
        ->and(DriverOnboarding::companyForCode('STALE234'))->toBeNull()
        ->and(DriverOnboarding::joinCode(covDriverTime_JOIN_COMPANY))->toBe('FRES-H234');
});
