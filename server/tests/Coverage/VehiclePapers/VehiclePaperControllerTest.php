<?php

require_once __DIR__ . '/CovVehiclePapersHarness.php';

use Fleetbase\FleetOps\Http\Controllers\Api\v1\VehicleDocumentController;
use Fleetbase\FleetOps\Http\Controllers\Internal\v1\VehicleController;
use Fleetbase\FleetOps\Http\Controllers\Internal\v1\VehiclePaperController;
use Illuminate\Http\Request;

afterEach(fn () => covDriverTime_Db::reset());

if (!function_exists('covPapers_controllerWorld')) {
    /** Van 12 with its insurance (ends in 12 days) and V5C (office only); no MOT, and its driver Dana. */
    function covPapers_controllerWorld(): void
    {
        covPapers_boot();
        covPapers_gbKinds();
        covDriverTime_Db::insert('users', ['uuid' => 'user-1', 'public_id' => 'user_one', 'company_uuid' => 'company-1', 'name' => 'Dana Driver', 'type' => 'driver']);
        covDriverTime_Db::insert('drivers', ['uuid' => 'driver-1', 'public_id' => 'driver_one', 'company_uuid' => 'company-1', 'user_uuid' => 'user-1', 'vehicle_uuid' => 'vehicle-van-12', 'status' => 'active']);
        covPapers_vehicle('van-12', ['type' => 'van', 'plate_number' => 'WD68 KXR']);
        covPapers_paper('ins', 'van-12', ['kind_id' => 'kind_ins', 'number' => 'FS-22-0091843', 'expires_at' => '2026-12-14']);
        covPapers_paper('v5c', 'van-12', ['kind_id' => 'kind_v5c']);
        covDriverTime_Db::insert('files', ['uuid' => 'upload', 'public_id' => 'file_upload', 'company_uuid' => 'company-1', 'type' => 'image', 'disk' => 'public', 'path' => 'u.pdf']);
    }
}

test('the settings page reads and saves the kinds, and says what is wrong', function () {
    covPapers_controllerWorld();
    $controller = new VehiclePaperController();

    $read = covPapers_json($controller->getSettings(Request::create('/', 'GET')));
    expect($read)->toHaveKeys(['kinds', 'notify', 'configured', 'starter', 'country', 'vehicle_types'])
        ->and($read['country'])->toBe('GB')
        ->and($read['vehicle_types'])->toBe(['van'])
        ->and(covPapers_json($controller->getSettings(Request::create('/', 'GET', ['country' => 'KE'])))['starter'][0]['name'])->toBe('Insurance sticker');

    $saved = covPapers_json($controller->saveSettings(Request::create('/', 'POST', [
        'kinds'  => [['id' => 'kind_mot', 'name' => 'MOT certificate', 'warn_days' => 60], ['name' => 'Tachograph calibration', 'needed_by' => 'types', 'vehicle_types' => ['truck']]],
        'notify' => ['email' => false],
    ])));
    expect(array_column($saved['kinds'], 'name'))->toBe(['MOT certificate', 'Tachograph calibration'])
        ->and($saved['kinds'][0])->toMatchArray(['id' => 'kind_mot', 'warn_days' => 60])
        ->and($saved['notify']['email'])->toBeFalse()
        ->and($saved['starter'])->toHaveCount(5);

    $refused = $controller->saveSettings(Request::create('/', 'POST', ['kinds' => [['name' => '']]]));
    expect($refused->getStatusCode())->toBe(422)
        ->and(covPapers_json($refused)['error'])->toBe('Give each kind of paper a name.')
        ->and(covPapers_json($controller->saveSettings(Request::create('/', 'POST', [])))['error'])->toBe('Send the kinds of paper as a list.');
});

test('the fleet page and the sidebar count', function () {
    covPapers_controllerWorld();
    $controller = new VehiclePaperController();

    $overview = covPapers_json($controller->overview(Request::create('/', 'GET', ['filter' => 'missing', 'query' => 'kxr', 'page' => 1, 'limit' => 10])));
    expect(array_column($overview['kinds'], 'id'))->toBe(['kind_ins', 'kind_mot', 'kind_v5c', 'kind_disc'])
        ->and($overview['vehicles'][0])->toMatchArray(['public_id' => 'vehicle_van-12', 'worst' => 'missing'])
        ->and($overview['vehicles'][0]['cells']['kind_ins'])->toBe(['status' => 'expiring', 'paper_id' => 'file_ins', 'expires_at' => '2026-12-14', 'days_left' => 12])
        ->and($overview['counts'])->toBe(['ended' => 0, 'missing' => 2, 'ending' => 1, 'valid' => 0, 'attention' => 1, 'total_vehicles' => 1])
        ->and($overview['meta'])->toBe(['total' => 1, 'page' => 1, 'limit' => 10, 'last_page' => 1])
        ->and(covPapers_json($controller->overview(Request::create('/', 'GET')))['meta']['limit'])->toBe(25)
        ->and(covPapers_json($controller->count()))->toBe(['count' => 2]);
});

test('a vehicle\'s papers in the console come with slots, other papers, history and the kinds; a renewal keeps the old paper as history', function () {
    covPapers_controllerWorld();
    $controller = new VehicleController();

    $body = covPapers_json($controller->documents('vehicle_van-12'));
    expect($body)->toHaveKeys(['documents', 'slots', 'other', 'history', 'kinds', 'configured', 'summary'])
        ->and(array_column($body['slots'], 'status'))->toBe(['expiring', 'missing', 'no_expiry', 'missing'])
        ->and($body['summary']['missing'])->toBe(2)
        ->and($controller->documents('vehicle_none')->getStatusCode())->toBe(404);

    $renewed = covPapers_json($controller->storeDocument(Request::create('/', 'POST', ['file' => 'file_upload', 'replaces' => 'file_ins', 'number' => 'FS-23-0104772', 'expires_at' => '2027-12-14']), 'vehicle_van-12'));
    expect($renewed['slots'][0])->toMatchArray(['status' => 'valid'])
        ->and($renewed['slots'][0]['paper'])->toMatchArray(['id' => 'file_upload', 'kind_id' => 'kind_ins', 'replaces' => 'file_ins', 'number' => 'FS-23-0104772'])
        ->and(array_column($renewed['history'], 'id'))->toBe(['file_ins'])
        ->and(array_column($renewed['documents'], 'id'))->toBe(['file_upload', 'file_v5c']);

    $changed = covPapers_json($controller->updateDocument(Request::create('/', 'PUT', ['kind_id' => 'kind_mot']), 'vehicle_van-12', 'file_v5c'));
    expect($changed['slots'][1]['paper']['id'])->toBe('file_v5c')
        ->and($controller->updateDocument(Request::create('/', 'PUT', ['kind_id' => 'kind_nope']), 'vehicle_van-12', 'file_v5c')->getStatusCode())->toBe(422)
        ->and($controller->storeDocument(Request::create('/', 'POST', ['file' => 'file_upload', 'replaces' => 'file_nope']), 'vehicle_van-12')->getStatusCode())->toBe(422);
});

test('the driver\'s papers keep every old field, add the kind, the warning days and what is missing, and leave out office-only papers', function () {
    covPapers_controllerWorld();
    $controller = new VehicleDocumentController();

    $body = covDriverTime_Db::asPerson(fn () => covPapers_json($controller->index('vehicle_van-12')));
    expect(array_column($body['documents'], 'id'))->toBe(['file_ins'])
        ->and($body['documents'][0])->toMatchArray(['type' => 'other', 'title' => 'Insurance certificate', 'kind_id' => 'kind_ins', 'kind_name' => 'Insurance certificate', 'number_label' => 'Policy number', 'warn_days' => 30, 'status' => 'expiring', 'days_left' => 12])
        ->and($body['documents'][0])->not->toHaveKey('uuid')
        ->and($body['summary'])->toMatchArray(['total' => 1, 'expiring' => 1, 'missing' => 2])
        ->and($body['summary']['total'])->toBe(count($body['documents']))
        ->and($body['missing'])->toBe([['kind_id' => 'kind_mot', 'name' => 'MOT certificate'], ['kind_id' => 'kind_disc', 'name' => 'Operator licence disc']])
        ->and($body)->not->toHaveKeys(['history', 'slots'])
        ->and($controller->index('vehicle_none')->getStatusCode())->toBe(404);
});
