<?php

require_once __DIR__ . '/CovVehiclePapersHarness.php';

use Fleetbase\FleetOps\Support\VehiclePaperKinds;
use Fleetbase\Models\Company;

afterEach(fn () => covDriverTime_Db::reset());

test('before any kinds are saved, they are read from the old types the papers use, needed by nobody', function () {
    covPapers_boot();
    covPapers_vehicle('van-1');
    covPapers_paper('a', 'van-1', ['document_type' => 'roadworthiness']);
    covPapers_paper('b', 'van-1', ['document_type' => 'insurance']);
    covPapers_paper('c', 'van-1', ['document_type' => 'made-up']);
    covPapers_paper('d', 'van-1', ['document_type' => 'insurance']);
    // Another organisation's paper, and a file that is not a paper, do not count.
    covPapers_paper('e', 'van-1', ['document_type' => 'tax'], ['company_uuid' => 'company-2']);
    covPapers_paper('f', 'van-1', ['document_type' => 'permit'], ['type' => 'image']);

    $settings = VehiclePaperKinds::settings('company-1');
    expect($settings['configured'])->toBeFalse()
        ->and(array_column($settings['kinds'], 'id'))->toBe(['kind_insurance', 'kind_roadworthiness', 'kind_other'])
        ->and($settings['kinds'][0])->toBe([
            'id'             => 'kind_insurance',
            'name'           => 'Insurance certificate',
            'number_label'   => 'Number',
            'ends'           => true,
            'warn_days'      => 30,
            'needed_by'      => 'none',
            'vehicle_types'  => [],
            'driver_carries' => true,
        ])
        ->and($settings['kinds'][2]['name'])->toBe('Document')
        ->and($settings['notify'])->toBe(['enabled' => true, 'roles' => [], 'people' => [], 'email' => true, 'weekly_summary' => true])
        ->and(VehiclePaperKinds::stored('company-1'))->toBeNull()
        ->and(VehiclePaperKinds::settings('company-9')['kinds'])->toBe([]);
});

test('the console reads the settings with a starter set for the organisation\'s country and its vehicle types', function () {
    covPapers_boot();
    covPapers_vehicle('van-1', ['type' => 'van']);
    covPapers_vehicle('truck-1', ['type' => 'truck']);
    covPapers_vehicle('van-2', ['type' => 'van']);
    covPapers_vehicle('car-1', ['type' => '']);
    covPapers_vehicle('car-2');
    covPapers_vehicle('other', ['type' => 'bus', 'company_uuid' => 'company-2']);

    $console = VehiclePaperKinds::forConsole('company-1');
    expect($console['country'])->toBe('GB')
        ->and($console['vehicle_types'])->toBe(['truck', 'van'])
        ->and(array_column($console['starter'], 'name'))->toBe(['Insurance certificate', 'MOT certificate', 'Vehicle tax', 'V5C logbook', 'Operator licence disc'])
        ->and($console['starter'][3])->toMatchArray(['id' => null, 'number_label' => 'Document reference', 'ends' => false, 'driver_carries' => false, 'needed_by' => 'all'])
        ->and($console['starter'][2]['number_label'])->toBeNull()
        ->and($console['starter'][4])->toMatchArray(['needed_by' => 'types', 'vehicle_types' => ['van', 'truck'], 'warn_days' => 30])
        ->and($console)->toHaveKeys(['kinds', 'notify', 'configured']);

    // Another country's set on request, and the ways a country is written.
    expect(array_column(VehiclePaperKinds::forConsole('company-1', 'ke')['starter'], 'name'))->toBe(['Insurance sticker', 'Logbook', 'Inspection certificate', 'Road service licence'])
        ->and(array_column(VehiclePaperKinds::forConsole('company-1', 'USA')['starter'], 'name'))->toBe(['Insurance card', 'Registration', 'State inspection', 'DOT inspection', 'IFTA licence'])
        ->and(VehiclePaperKinds::forConsole('company-1', 'FR'))->toMatchArray(['country' => 'FR'])
        ->and(array_column(VehiclePaperKinds::starter('FR'), 'name'))->toBe(['Insurance', 'Registration', 'Roadworthiness certificate'])
        ->and(VehiclePaperKinds::country(' uk '))->toBe('GB')
        ->and(VehiclePaperKinds::country(null))->toBeNull()
        ->and(VehiclePaperKinds::country(''))->toBeNull()
        ->and(VehiclePaperKinds::forConsole('company-none')['country'])->toBeNull();
});

test('saving kinds gives new ones lasting ids, keeps known ids, retires removed ones and keeps who is told', function () {
    covPapers_boot();
    covPapers_vehicle('van-1');
    covPapers_paper('a', 'van-1', ['document_type' => 'insurance']);

    $saved = VehiclePaperKinds::save('company-1', [
        ['id' => 'kind_insurance', 'name' => '  Insurance certificate ', 'number_label' => 'Policy number', 'warn_days' => '45', 'needed_by' => 'all'],
        ['id' => 'kind_made_up', 'name' => 'MOT certificate', 'number_label' => '', 'ends' => 'true', 'needed_by' => 'types', 'vehicle_types' => ['van', ' ', 'van', 'truck', ['x']]],
        ['name' => 'V5C logbook', 'ends' => false, 'warn_days' => 'never', 'driver_carries' => false, 'needed_by' => 'none', 'vehicle_types' => ['van']],
    ], ['enabled' => '1', 'roles' => ['Fleet managers', ''], 'people' => 'nobody', 'email' => false]);

    $ids = array_column($saved['kinds'], 'id');
    expect($saved['configured'])->toBeTrue()
        ->and($ids[0])->toBe('kind_insurance')
        ->and($ids[1])->toMatch('/^kind_[a-z0-9]{6}$/')
        ->and($ids[2])->toMatch('/^kind_[a-z0-9]{6}$/')
        ->and($ids[1])->not->toBe($ids[2])
        ->and($saved['kinds'][0])->toMatchArray(['name' => 'Insurance certificate', 'warn_days' => 45, 'ends' => true, 'driver_carries' => true])
        ->and($saved['kinds'][1])->toMatchArray(['number_label' => null, 'needed_by' => 'types', 'vehicle_types' => ['van', 'truck'], 'warn_days' => 30])
        ->and($saved['kinds'][2])->toMatchArray(['ends' => false, 'warn_days' => 30, 'driver_carries' => false, 'vehicle_types' => []])
        ->and($saved['notify'])->toBe(['enabled' => true, 'roles' => ['Fleet managers'], 'people' => [], 'email' => false, 'weekly_summary' => true]);

    // Saved again in another order, one removed, no notify sent: who is told is kept,
    // and the removed id is never given again; an id sent twice is new the second time.
    VehiclePaperKinds::remember('company-1', 'summary_sent_on', '2026-11-30');
    $again = VehiclePaperKinds::save('company-1', [
        ['id' => $ids[2], 'name' => 'V5C logbook', 'ends' => false],
        ['id' => $ids[2], 'name' => 'Vehicle tax'],
        ['id' => 'kind_insurance', 'name' => 'Insurance'],
    ]);
    $stored = VehiclePaperKinds::stored('company-1');
    expect(array_column($again['kinds'], 'name'))->toBe(['V5C logbook', 'Vehicle tax', 'Insurance'])
        ->and($again['kinds'][0]['id'])->toBe($ids[2])
        ->and($again['kinds'][1]['id'])->not->toBeIn($ids)
        ->and($again['kinds'][2]['id'])->toBe('kind_insurance')
        ->and($again['notify']['roles'])->toBe(['Fleet managers'])
        ->and($stored['retired'])->toBe([$ids[1]])
        ->and($stored['summary_sent_on'])->toBe('2026-11-30');

    // The retired id sent back is a new kind.
    $revived = VehiclePaperKinds::save('company-1', [['id' => $ids[1], 'name' => 'MOT certificate']], []);
    expect($revived['kinds'][0]['id'])->not->toBe($ids[1])
        ->and($revived['notify']['roles'])->toBe([])
        ->and(VehiclePaperKinds::stored('company-1')['retired'])->toContain($ids[1], $ids[2], 'kind_insurance');
});

test('kinds are checked, and what is wrong is said in plain words', function () {
    covPapers_boot();
    $refused = fn ($kinds) => covDriverTime_Db::attempt(fn () => VehiclePaperKinds::save('company-1', $kinds))->getMessage();

    expect($refused('insurance'))->toBe('Send the kinds of paper as a list.')
        ->and($refused(['a' => ['name' => 'x']]))->toBe('Send the kinds of paper as a list.')
        ->and($refused(array_fill(0, 51, ['name' => 'x'])))->toBe('Keep to 50 kinds of paper.')
        ->and($refused(['Insurance']))->toBe('Give each kind of paper a name.')
        ->and($refused([['name' => '   ']]))->toBe('Give each kind of paper a name.')
        ->and($refused([['name' => ['x']]]))->toBe('Give each kind of paper a name.')
        ->and($refused([['name' => str_repeat('n', 81)]]))->toBe('Keep the name of a kind of paper to 80 characters.')
        ->and($refused([['name' => 'MOT'], ['name' => 'mot ']]))->toBe('Two kinds of paper are called mot. Give each its own name.')
        ->and($refused([['name' => 'MOT', 'number_label' => str_repeat('n', 81)]]))->toBe('Keep what the number on MOT is called to 80 characters.')
        ->and($refused([['name' => 'MOT', 'warn_days' => 0]]))->toBe('Warn between 1 and 365 days before MOT ends.')
        ->and($refused([['name' => 'MOT', 'warn_days' => 366]]))->toBe('Warn between 1 and 365 days before MOT ends.')
        ->and($refused([['name' => 'MOT', 'warn_days' => 'soon']]))->toBe('Warn between 1 and 365 days before MOT ends.')
        ->and($refused([['name' => 'MOT', 'needed_by' => 'some']]))->toBe('Say which vehicles need MOT.')
        ->and($refused([['name' => 'MOT', 'needed_by' => 'types', 'vehicle_types' => []]]))->toBe('Choose the vehicle types that need MOT.')
        ->and($refused([['name' => 'MOT', 'needed_by' => 'types']]))->toBe('Choose the vehicle types that need MOT.')
        ->and(VehiclePaperKinds::stored('company-1'))->toBeNull();

    // A blank warning is the default; an empty list is no kinds at all.
    expect(VehiclePaperKinds::save('company-1', [['name' => 'MOT', 'warn_days' => '']])['kinds'][0]['warn_days'])->toBe(30)
        ->and(VehiclePaperKinds::save('company-1', [])['kinds'])->toBe([])
        ->and(VehiclePaperKinds::settings('company-1')['configured'])->toBeTrue();
});

test('a stored kind is read in full, whatever is missing from it', function () {
    covPapers_boot();
    covPapers_kinds([['id' => 'kind_x', 'name' => 'Permit', 'needed_by' => 'sometimes', 'vehicle_types' => ['van']], 'not a kind', ['id' => 'kind_y', 'needed_by' => 'types', 'vehicle_types' => 'van']]);

    $kinds = VehiclePaperKinds::settings('company-1')['kinds'];
    expect($kinds)->toHaveCount(2)
        ->and($kinds[0])->toBe(['id' => 'kind_x', 'name' => 'Permit', 'number_label' => null, 'ends' => true, 'warn_days' => 30, 'needed_by' => 'all', 'vehicle_types' => [], 'driver_carries' => true])
        ->and($kinds[1])->toMatchArray(['name' => '', 'needed_by' => 'types', 'vehicle_types' => []])
        ->and(VehiclePaperKinds::find($kinds, 'kind_y')['id'])->toBe('kind_y')
        ->and(VehiclePaperKinds::find($kinds, 'kind_z'))->toBeNull()
        ->and(VehiclePaperKinds::find($kinds, null))->toBeNull();

    // A setting that is not a list of settings is read as none saved.
    covDriverTime_Db::$connection->table('settings')->update(['value' => json_encode('nonsense')]);
    expect(VehiclePaperKinds::stored('company-1'))->toBeNull();
});

test('a vehicle needs the kinds needed by every vehicle and by its type, in kind order', function () {
    $kinds = [
        VehiclePaperKinds::kind(['id' => 'a', 'name' => 'A', 'needed_by' => 'all']),
        VehiclePaperKinds::kind(['id' => 'b', 'name' => 'B', 'needed_by' => 'types', 'vehicle_types' => ['Van', 'truck']]),
        VehiclePaperKinds::kind(['id' => 'c', 'name' => 'C', 'needed_by' => 'none']),
    ];

    expect(array_column(VehiclePaperKinds::neededFor($kinds, ' van '), 'id'))->toBe(['a', 'b'])
        ->and(array_column(VehiclePaperKinds::neededFor($kinds, 'bus'), 'id'))->toBe(['a'])
        ->and(array_column(VehiclePaperKinds::neededFor($kinds, null), 'id'))->toBe(['a']);
});

test('dispatch is the chosen roles and people, or the owner and administrators when nobody is chosen', function () {
    covPapers_boot();
    $user = function (string $key, string $company = 'company-1') {
        covDriverTime_Db::insert('users', ['uuid' => $key, 'public_id' => 'user_' . $key, 'company_uuid' => $company, 'name' => ucfirst($key), 'email' => $key . '@example.com']);
        covDriverTime_Db::insert('company_users', ['uuid' => 'cu-' . $key, 'company_uuid' => $company, 'user_uuid' => $key, 'status' => 'active']);
    };
    $user('ana');
    $user('ben');
    $user('cy');
    $user('dee', 'company-2');
    covDriverTime_Db::insert('roles', ['id' => 'role-admin', 'name' => 'Administrator']);
    covDriverTime_Db::insert('roles', ['id' => 'role-fm', 'name' => 'Fleet managers']);
    covDriverTime_Db::insert('model_has_roles', ['role_id' => 'role-admin', 'model_uuid' => 'cu-ana']);
    covDriverTime_Db::insert('model_has_roles', ['role_id' => 'role-fm', 'model_uuid' => 'ben']);
    covDriverTime_Db::insert('model_has_roles', ['role_id' => 'role-fm', 'model_uuid' => 'cu-dee']);
    $company = Company::where('uuid', 'company-1')->first();
    $told    = fn (array $notify) => VehiclePaperKinds::recipients($company, VehiclePaperKinds::notify($notify))->pluck('uuid')->sort()->values()->all();

    expect($told([]))->toBe(['ana', 'owner-1'])
        ->and($told(['roles' => ['Fleet managers']]))->toBe(['ben'])
        ->and($told(['roles' => ['role-admin']]))->toBe(['ana'])
        // People are found by public id, and only among the organisation's members.
        ->and($told(['people' => ['user_cy', 'user_dee']]))->toBe(['cy'])
        ->and($told(['roles' => ['role-fm'], 'people' => ['user_cy']]))->toBe(['ben', 'cy']);
});
