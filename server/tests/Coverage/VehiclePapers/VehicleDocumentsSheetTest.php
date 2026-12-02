<?php

require_once __DIR__ . '/CovVehiclePapersHarness.php';

use Fleetbase\FleetOps\Support\VehicleDocuments;
use Fleetbase\Models\File;

afterEach(fn () => covDriverTime_Db::reset());

test('a vehicle\'s papers fill a slot per needed kind, in kind order; the rest are other papers; renewals wait or become history', function () {
    covPapers_fleetWorld();
    $sheet = VehicleDocuments::sheet(covPapers_v('van-12'));

    expect(array_map(fn ($slot) => [$slot['kind']['id'], $slot['status'], $slot['paper']['id'] ?? null, $slot['next']['id'] ?? null], $sheet['slots']))->toBe([
        ['kind_ins', 'expiring', 'file_ins-old', 'file_ins-new'],
        ['kind_mot', 'expiring', 'file_mot-12', null],
        ['kind_v5c', 'no_expiry', 'file_v5c-12', null],
        ['kind_disc', 'missing', null, null],
    ])
        ->and($sheet['slots'][0]['kind'])->toBe(['id' => 'kind_ins', 'name' => 'Insurance certificate', 'number_label' => 'Policy number', 'ends' => true, 'warn_days' => 30, 'driver_carries' => true])
        ->and(array_column($sheet['other'], 'id'))->toBe(['file_lez-12', 'file_permit-12'])
        ->and($sheet['history'])->toBe([])
        ->and(array_column($sheet['documents'], 'id'))->toBe(['file_ins-old', 'file_mot-12', 'file_lez-12', 'file_ins-new', 'file_v5c-12', 'file_permit-12'])
        ->and($sheet['configured'])->toBeTrue()
        ->and(array_column($sheet['kinds'], 'id'))->toBe(['kind_ins', 'kind_mot', 'kind_v5c', 'kind_disc', 'kind_lez'])
        ->and($sheet['summary'])->toMatchArray(['total' => 6, 'expired' => 0, 'expiring' => 2, 'missing' => 1]);

    $papers = array_column($sheet['documents'], null, 'id');
    expect($papers['file_ins-old'])->toMatchArray(['kind_id' => 'kind_ins', 'kind_name' => 'Insurance certificate', 'number_label' => 'Policy number', 'title' => 'Insurance certificate', 'days_left' => 12, 'warn_days' => 30, 'type' => 'other', 'replaces' => null])
        ->and($papers['file_ins-new']['replaces'])->toBe('file_ins-old')
        // A kind's own warning days: 39 days out is amber at 45.
        ->and($papers['file_mot-12'])->toMatchArray(['status' => 'expiring', 'days_left' => 39, 'warn_days' => 45])
        // A kind that does not end has no end, whatever date is written on the paper.
        ->and($papers['file_v5c-12'])->toMatchArray(['status' => 'no_expiry', 'days_left' => null, 'expires_at' => '2030-01-01', 'title' => 'Logbook', 'kind_name' => 'V5C logbook'])
        // An old paper of a type no kind is made from keeps its name and is an other paper.
        ->and($papers['file_permit-12'])->toMatchArray(['kind_id' => 'kind_permit', 'kind_name' => 'Clean air permit', 'number_label' => null, 'warn_days' => 30, 'type' => 'permit']);

    $truck = VehicleDocuments::sheet(covPapers_v('truck-5'));
    expect(array_column($truck['slots'], 'status'))->toBe(['valid', 'expired', 'no_expiry', 'valid'])
        ->and($truck['slots'][1]['paper']['id'])->toBe('file_mot-t5')
        ->and(array_column($truck['history'], 'id'))->toBe(['file_ins-t5-old'])
        ->and(array_column($truck['other'], 'id'))->toBe(['file_mot-t5-older'])
        ->and(array_column(VehicleDocuments::sheet(covPapers_v('car-1'))['slots'], 'paper'))->toHaveCount(3)
        ->and(VehicleDocuments::sheet(covPapers_v('car-1'))['slots'][2]['paper']['id'])->toBe('file_v5c-car-1')
        ->and(VehicleDocuments::forVehicle(covPapers_v('truck-5')))->toHaveCount(5);
});

test('history comes latest end first, and a renewal with no start date counts at once', function () {
    covPapers_fleetWorld();
    covPapers_paper('ins-t5-oldest', 'truck-5', ['kind_id' => 'kind_ins', 'expires_at' => '2024-06-30']);
    covDriverTime_Db::$connection->table('files')->where('uuid', 'ins-t5-old')->update(['meta' => json_encode(['kind_id' => 'kind_ins', 'replaces' => 'file_ins-t5-oldest', 'expires_at' => '2025-06-30'])]);
    // A paper that names itself, or a paper not on the vehicle, renews nothing.
    covPapers_paper('self', 'truck-5', ['kind_id' => 'kind_lez', 'replaces' => 'file_self']);
    covPapers_paper('stray', 'truck-5', ['kind_id' => 'kind_lez', 'replaces' => 'file_ins-car-1']);

    $truck = VehicleDocuments::sheet(covPapers_v('truck-5'));
    expect(array_column($truck['history'], 'id'))->toBe(['file_ins-t5-old', 'file_ins-t5-oldest'])
        ->and(array_column($truck['other'], 'id'))->toContain('file_self', 'file_stray');
});

test('the driver reads only the current papers they carry, with what is missing that they carry', function () {
    covPapers_fleetWorld();
    $van = VehicleDocuments::forDriver(covPapers_v('van-12'));

    // No office-only V5C and no renewal that has not started.
    expect(array_column($van['documents'], 'id'))->toBe(['file_ins-old', 'file_mot-12', 'file_lez-12', 'file_permit-12'])
        ->and($van['missing'])->toBe([['kind_id' => 'kind_disc', 'name' => 'Operator licence disc']])
        ->and($van['summary'])->toMatchArray(['total' => 4, 'expiring' => 2, 'missing' => 1])
        ->and($van['documents'][0])->toHaveKeys(['id', 'type', 'title', 'number', 'issuer', 'holder', 'issued_at', 'expires_at', 'status', 'days_left', 'notes', 'file', 'kind_id', 'kind_name', 'number_label', 'warn_days'])
        ->and($van)->not->toHaveKey('history');

    $bus = VehicleDocuments::forDriver(covPapers_v('bus-1'));
    // The office-only V5C is not called missing to the driver.
    expect(array_column($bus['missing'], 'name'))->toBe(['Insurance certificate', 'MOT certificate'])
        ->and($bus['summary'])->toBe(['total' => 0, 'expired' => 0, 'expiring' => 0, 'missing' => 2, 'next' => null]);
});

test('the fleet page lists every vehicle against the needed kinds, worst first, with counts, filters, search and pages', function () {
    covPapers_fleetWorld();
    $all = VehicleDocuments::overview('company-1');

    expect(array_column($all['kinds'], 'id'))->toBe(['kind_ins', 'kind_mot', 'kind_v5c', 'kind_disc'])
        ->and(array_column($all['vehicles'], 'public_id'))->toBe(['vehicle_truck-5', 'vehicle_van-12', 'vehicle_bus-1', 'vehicle_bus-2', 'vehicle_car-1', 'vehicle_car-2'])
        ->and(array_column($all['vehicles'], 'worst'))->toBe(['expired', 'missing', 'missing', 'missing', 'valid', 'valid'])
        ->and($all['counts'])->toBe(['ended' => 1, 'missing' => 7, 'ending' => 2, 'valid' => 2, 'attention' => 4, 'total_vehicles' => 6])
        ->and($all['meta'])->toBe(['total' => 6, 'page' => 1, 'limit' => 25, 'last_page' => 1])
        ->and($all['configured'])->toBeTrue();

    $van = $all['vehicles'][1];
    expect($van)->toMatchArray(['id' => 'vehicle-van-12', 'name' => 'Van 12', 'plate_number' => 'WD68 KXR', 'type' => 'van'])
        ->and($van)->not->toHaveKeys(['soonest', 'internal_id'])
        ->and((array) $van['cells'])->toBe([
            'kind_ins'  => ['status' => 'expiring', 'paper_id' => 'file_ins-old', 'expires_at' => '2026-12-14', 'days_left' => 12],
            'kind_mot'  => ['status' => 'expiring', 'paper_id' => 'file_mot-12', 'expires_at' => '2027-01-10', 'days_left' => 39],
            'kind_v5c'  => ['status' => 'no_expiry', 'paper_id' => 'file_v5c-12', 'expires_at' => '2030-01-01', 'days_left' => null],
            'kind_disc' => ['status' => 'missing', 'paper_id' => null, 'expires_at' => null, 'days_left' => null],
        ])
        ->and((array) $all['vehicles'][4]['cells'])->toMatchArray(['kind_disc' => ['status' => 'not_needed']]);

    $ids = fn (array $overview) => array_column($overview['vehicles'], 'public_id');
    expect($ids(VehicleDocuments::overview('company-1', 'ended')))->toBe(['vehicle_truck-5'])
        ->and($ids(VehicleDocuments::overview('company-1', 'missing')))->toBe(['vehicle_van-12', 'vehicle_bus-1', 'vehicle_bus-2'])
        ->and($ids(VehicleDocuments::overview('company-1', 'ending')))->toBe(['vehicle_van-12'])
        ->and($ids(VehicleDocuments::overview('company-1', 'attention')))->toHaveCount(4)
        ->and($ids(VehicleDocuments::overview('company-1', 'valid')))->toBe(['vehicle_car-1', 'vehicle_car-2'])
        ->and($ids(VehicleDocuments::overview('company-1', 'whatever')))->toHaveCount(6)
        ->and($ids(VehicleDocuments::overview('company-1', null)))->toHaveCount(6)
        ->and($ids(VehicleDocuments::overview('company-1', 'all', ' kxr ')))->toBe(['vehicle_van-12'])
        ->and($ids(VehicleDocuments::overview('company-1', 'all', 'fleet-7')))->toBe(['vehicle_car-1'])
        ->and($ids(VehicleDocuments::overview('company-1', 'all', 'BUS')))->toBe(['vehicle_bus-1', 'vehicle_bus-2'])
        // Counts stay the whole fleet's whatever the filter.
        ->and(VehicleDocuments::overview('company-1', 'ended')['counts']['total_vehicles'])->toBe(6);

    $paged = VehicleDocuments::overview('company-1', 'all', null, 2, 4);
    expect($ids($paged))->toBe(['vehicle_car-1', 'vehicle_car-2'])
        ->and($paged['meta'])->toBe(['total' => 6, 'page' => 2, 'limit' => 4, 'last_page' => 2])
        ->and(VehicleDocuments::overview('company-1', 'all', null, 0, 500)['meta'])->toMatchArray(['page' => 1, 'limit' => 100])
        ->and(VehicleDocuments::attentionCount('company-1'))->toBe(8);
});

test('before kinds are saved the fleet page has nothing to compare against, and nothing is missing', function () {
    covPapers_boot();
    covPapers_vehicle('van-1');
    covPapers_paper('a', 'van-1', ['document_type' => 'insurance', 'expires_at' => '2020-01-01']);

    $overview = VehicleDocuments::overview('company-1');
    expect($overview['kinds'])->toBe([])
        ->and($overview['configured'])->toBeFalse()
        ->and($overview['vehicles'][0]['worst'])->toBe('valid')
        ->and(json_encode($overview['vehicles'][0]['cells']))->toBe('{}')
        ->and(VehicleDocuments::attentionCount('company-1'))->toBe(0)
        ->and(VehicleDocuments::sheet(covPapers_v('van-1'))['slots'])->toBe([])
        ->and(VehicleDocuments::overview('company-9')['vehicles'])->toBe([]);
});

test('every ended, missing and ending needed paper, worst first then soonest to end', function () {
    covPapers_fleetWorld();
    $problems = VehicleDocuments::problems(VehicleDocuments::fleet('company-1'));

    expect(array_map(fn ($p) => [$p['status'], $p['kind_name'], $p['vehicle']], $problems))->toBe([
        ['expired', 'MOT certificate', 'Truck 5'],
        ['missing', 'Operator licence disc', 'Van 12'],
        ['missing', 'Insurance certificate', 'Bus 1'],
        ['missing', 'MOT certificate', 'Bus 1'],
        ['missing', 'V5C logbook', 'Bus 1'],
        ['missing', 'Insurance certificate', 'Bus 2'],
        ['missing', 'MOT certificate', 'Bus 2'],
        ['missing', 'V5C logbook', 'Bus 2'],
        ['expiring', 'Insurance certificate', 'Van 12'],
        ['expiring', 'MOT certificate', 'Van 12'],
    ])
        ->and($problems[0])->toBe(['status' => 'expired', 'kind_name' => 'MOT certificate', 'vehicle' => 'Truck 5', 'vehicle_id' => 'vehicle_truck-5', 'plate_number' => 'PO67 WNE', 'expires_at' => '2026-11-28', 'days_left' => -4]);
});

test('a paper is filed under a kind, renews another, and the old fixed types still find their kind', function () {
    covPapers_fleetWorld();
    $van  = covPapers_v('van-12');
    $file = function (string $key) {
        covDriverTime_Db::insert('files', ['uuid' => $key, 'public_id' => 'file_' . $key, 'company_uuid' => 'company-1', 'type' => 'image', 'disk' => 'public', 'path' => $key]);

        return File::where('uuid', $key)->first();
    };

    // A kind made since the old types: its paper's old type is `other`; no title, so the caption is the kind's name.
    $disc = VehicleDocuments::describe($van, $file('disc'), ['kind_id' => 'kind_disc', 'title' => ['not', 'text'], 'expires_at' => '2027-12-01']);
    expect($disc->meta)->toMatchArray(['kind_id' => 'kind_disc', 'document_type' => 'other', 'title' => null])
        ->and($disc->caption)->toBe('Operator licence disc')
        ->and(VehicleDocuments::sheet($van)['slots'][3]['status'])->toBe('valid');

    // Renewing: the new paper takes the old one's kind, and the old one is history once it has started.
    $renewal = VehicleDocuments::describe($van, $file('mot-new'), ['replaces' => 'mot-12', 'expires_at' => '2028-01-10']);
    $sheet   = VehicleDocuments::sheet($van);
    expect($renewal->meta)->toMatchArray(['replaces' => 'file_mot-12', 'kind_id' => 'kind_mot', 'document_type' => 'other'])
        ->and($renewal->caption)->toBe('MOT certificate')
        ->and($sheet['slots'][1]['paper']['id'])->toBe('file_mot-new')
        ->and(array_column($sheet['history'], 'id'))->toBe(['file_mot-12']);

    // A kind given with the renewal wins; a blank `replaces` renews nothing.
    $other = VehicleDocuments::describe($van, $file('lez-new'), ['replaces' => 'file_lez-12', 'kind_id' => 'kind_lez']);
    expect($other->meta['kind_id'])->toBe('kind_lez')
        ->and(VehicleDocuments::describe($van, $other, ['replaces' => ''])->meta['replaces'])->toBeNull();

    // An old client's type: the kind made from it, else the kind named as it was, else its own id.
    $old = VehicleDocuments::describe($van, $file('old'), ['document_type' => 'insurance']);
    expect($old->meta)->toMatchArray(['kind_id' => 'kind_ins', 'document_type' => 'insurance'])
        ->and(VehicleDocuments::describe($van, $old, ['document_type' => 'tax'])->meta['kind_id'])->toBe('kind_tax')
        ->and(VehicleDocuments::describe($van, $old, ['document_type' => 'tax'])->caption)->toBe('Road tax');

    $refused = fn (File $f, array $attributes) => covDriverTime_Db::attempt(fn () => VehicleDocuments::describe($van, $f, $attributes))->getMessage();
    expect($refused($old, ['kind_id' => 'kind_nope']))->toBe('Choose what kind of paper this is.')
        ->and($refused($old, ['replaces' => 'file_ins-car-1']))->toBe('The paper this renews is not on this vehicle.')
        ->and($refused($old, ['replaces' => 'file_old']))->toBe('A paper cannot renew itself, or a paper that renewed it.')
        // mot-new renewed mot-12: mot-12 cannot renew mot-new.
        ->and($refused(File::where('uuid', 'mot-12')->first(), ['replaces' => 'mot-new']))->toBe('A paper cannot renew itself, or a paper that renewed it.');
});

test('a paper read without its kinds reads them from its organisation, and the old default warning applies to a paper with no kind', function () {
    covPapers_fleetWorld();
    $paper = VehicleDocuments::present(File::where('uuid', 'mot-12')->first());

    expect($paper)->toMatchArray(['kind_name' => 'MOT certificate', 'warn_days' => 45])
        ->and(VehicleDocuments::statusOf('2026-12-20'))->toBe('expiring')
        ->and(VehicleDocuments::statusOf('2026-12-20', 10))->toBe('valid')
        ->and(VehicleDocuments::statusOf('2026-12-20', 30, false))->toBe('no_expiry')
        ->and(VehicleDocuments::kindIdOf(['kind_id' => '', 'document_type' => 'tax']))->toBe('kind_tax');
});
