<?php

require_once __DIR__ . '/CovPaySupport.php';

use Fleetbase\FleetOps\Http\Controllers\Api\v1\VehicleActivityController;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

afterEach(function () {
    covPay_events(false);
    Carbon::setTestNow();
    app()->instance('request', Request::create('/'));
});

if (!function_exists('covPay_activityWorld')) {
    function covPay_activityWorld(): Illuminate\Database\SQLiteConnection
    {
        Carbon::setTestNow(Carbon::parse('2026-12-02 12:00:00', 'UTC'));
        $db = covPay_boot([
            'inspection_submissions' => ['public_id', 'company_uuid', 'inspection_form_uuid', 'driver_uuid', 'vehicle_uuid', 'submitted_by_uuid', 'submitted_at', 'has_failures', 'result', 'answers', 'meta'],
            'inspection_forms'       => ['public_id', 'company_uuid', 'name'],
            'fuel_reports'           => ['public_id', 'company_uuid', 'driver_uuid', 'vehicle_uuid', 'reported_by_uuid', 'meta'],
            'issues'                 => ['public_id', 'company_uuid', 'reported_by_uuid', 'driver_uuid', 'vehicle_uuid', 'meta'],
            'work_orders'            => ['public_id', 'company_uuid', 'target_type', 'target_uuid', 'assignee_type', 'assignee_uuid', 'status', 'opened_at', 'created_by_uuid', 'meta'],
            'asset_connections'      => ['public_id', 'company_uuid', 'connector_type', 'connector_uuid', 'connected_type', 'connected_uuid', 'connected_at', 'disconnected_at', 'created_by_uuid', 'updated_by_uuid', 'meta'],
            'categories'             => ['public_id', 'company_uuid', 'owner_uuid', 'owner_type', 'for', 'order', 'name', 'meta'],
            'custom_fields'          => ['public_id', 'company_uuid', 'subject_uuid', 'subject_type', 'category_uuid', 'for', 'order', 'name', 'label', 'type', 'options', 'meta'],
            'vendors'                => ['public_id', 'company_uuid', 'name'],
            'assets'                 => ['public_id', 'company_uuid', 'name', 'asset_class', 'meta'],
            'vehicles'               => ['public_id', 'internal_id', 'company_uuid', 'vendor_uuid', 'photo_uuid', 'avatar_url', 'name', 'plate_number', 'status', 'odometer', 'odometer_unit', 'location', 'online', 'speed', 'heading', 'altitude', 'meta', 'slug', 'make', 'model', 'year', 'trim', 'class', 'color', 'call_sign', 'specs', 'vin_data', 'telematics'],
            'custom_field_values'    => ['company_uuid', 'custom_field_uuid', 'subject_type', 'subject_uuid', 'value'],
        ]);
        covPay_driver($db, 'ann', ['vehicle_uuid' => 'vehicle-1']);
        covPay_driver($db, 'bob');
        $db->table('vehicles')->insert([
            ['uuid' => 'vehicle-1', 'public_id' => 'vehicle_one', 'company_uuid' => covPay_COMPANY],
            ['uuid' => 'vehicle-2', 'public_id' => 'vehicle_two', 'company_uuid' => covPay_COMPANY],
        ]);
        $db->table('inspection_forms')->insert(['uuid' => 'form-1', 'public_id' => 'form_one', 'company_uuid' => covPay_COMPANY, 'name' => 'Pre-trip']);
        $db->table('inspection_submissions')->insert([
            ['uuid' => 'sub-1', 'public_id' => 'sub_pass', 'company_uuid' => covPay_COMPANY, 'inspection_form_uuid' => 'form-1', 'driver_uuid' => 'driver-ann', 'vehicle_uuid' => 'vehicle-1', 'submitted_by_uuid' => 'user-ann', 'submitted_at' => '2026-12-02 08:00:00', 'has_failures' => 0, 'result' => 'passed'],
            ['uuid' => 'sub-2', 'public_id' => 'sub_fail', 'company_uuid' => covPay_COMPANY, 'inspection_form_uuid' => 'form-1', 'driver_uuid' => 'driver-ann', 'vehicle_uuid' => 'vehicle-1', 'submitted_by_uuid' => 'user-bob', 'submitted_at' => '2026-12-01 08:00:00', 'has_failures' => 0, 'result' => 'failed'],
            ['uuid' => 'sub-3', 'public_id' => 'sub_draft', 'company_uuid' => covPay_COMPANY, 'inspection_form_uuid' => 'form-1', 'driver_uuid' => 'driver-ann', 'vehicle_uuid' => 'vehicle-1', 'submitted_by_uuid' => 'user-ann', 'submitted_at' => null, 'has_failures' => 0, 'result' => null],
        ]);
        $db->table('fuel_reports')->insert(['uuid' => 'fuel-1', 'public_id' => 'fuel_one', 'company_uuid' => covPay_COMPANY, 'driver_uuid' => 'driver-ann', 'vehicle_uuid' => 'vehicle-1', 'reported_by_uuid' => 'user-ann', 'created_at' => '2026-12-02 07:00:00']);
        $db->table('issues')->insert(['uuid' => 'issue-1', 'public_id' => 'issue_one', 'company_uuid' => covPay_COMPANY, 'driver_uuid' => 'driver-ann', 'vehicle_uuid' => 'vehicle-1', 'reported_by_uuid' => null, 'created_at' => '2026-12-02 06:00:00']);
        $db->table('work_orders')->insert([
            ['uuid' => 'wo-1', 'public_id' => 'wo_done', 'company_uuid' => covPay_COMPANY, 'target_type' => 'Fleetbase\FleetOps\Models\Vehicle', 'target_uuid' => 'vehicle-1', 'assignee_type' => null, 'assignee_uuid' => null, 'status' => 'completed', 'opened_at' => '2026-12-02 05:00:00', 'created_by_uuid' => 'user-bob', 'created_at' => '2026-11-30 05:00:00'],
            ['uuid' => 'wo-2', 'public_id' => 'wo_open', 'company_uuid' => covPay_COMPANY, 'target_type' => 'Fleetbase\FleetOps\Models\Vehicle', 'target_uuid' => 'vehicle-1', 'assignee_type' => null, 'assignee_uuid' => null, 'status' => 'open', 'opened_at' => null, 'created_by_uuid' => 'user-bob', 'created_at' => '2026-12-02 04:00:00'],
        ]);
        $db->table('assets')->insert(['uuid' => 'trailer-1', 'public_id' => 'trailer_one', 'company_uuid' => covPay_COMPANY, 'name' => 'Reefer', 'asset_class' => 'trailer']);
        $db->table('asset_connections')->insert([
            ['uuid' => 'conn-1', 'public_id' => 'conn_one', 'company_uuid' => covPay_COMPANY, 'connector_type' => 'Fleetbase\FleetOps\Models\Vehicle', 'connector_uuid' => 'vehicle-1', 'connected_type' => 'Fleetbase\FleetOps\Models\Trailer', 'connected_uuid' => 'trailer-1', 'connected_at' => '2026-12-02 03:00:00', 'disconnected_at' => '2026-12-02 09:00:00', 'created_by_uuid' => 'user-ann', 'updated_by_uuid' => 'user-bob'],
            ['uuid' => 'conn-2', 'public_id' => 'conn_two', 'company_uuid' => covPay_COMPANY, 'connector_type' => 'Fleetbase\FleetOps\Models\Vehicle', 'connector_uuid' => 'vehicle-1', 'connected_type' => 'Fleetbase\FleetOps\Models\Trailer', 'connected_uuid' => 'trailer-1', 'connected_at' => null, 'disconnected_at' => null, 'created_by_uuid' => 'user-ann', 'updated_by_uuid' => null],
        ]);

        return $db;
    }
}

if (!function_exists('covPay_activity')) {
    function covPay_activity(array $input = [], string $id = 'vehicle_one', bool $person = false)
    {
        $request = covPay_personRequest('/v1/vehicles/' . $id . '/activity', 'GET', $input, $person);

        return (new VehicleActivityController())->index($request, $id);
    }
}

test('the logbook lists every kind of event newest first, with who did it', function () {
    covPay_activityWorld();
    session(['user' => 'user-ann']);

    $body = covPay_json(covPay_activity());
    $rows = array_map(fn ($e) => [$e['id'], $e['action'], $e['at'], $e['by']], $body['events']);

    expect($rows)->toBe([
        ['trailer:conn_one:detached', 'detached', '2026-12-02T09:00:00.000000Z', ['name' => 'Driver Bob', 'you' => false]],
        ['check:sub_pass', 'passed', '2026-12-02T08:00:00.000000Z', ['name' => 'Driver Ann', 'you' => true]],
        ['fuel:fuel_one', 'filled', '2026-12-02T07:00:00.000000Z', ['name' => 'Driver Ann', 'you' => true]],
        ['issue:issue_one', 'reported', '2026-12-02T06:00:00.000000Z', null],
        ['repair:wo_done', 'completed', '2026-12-02T05:00:00.000000Z', ['name' => 'Driver Bob', 'you' => false]],
        ['repair:wo_open', 'booked', '2026-12-02T04:00:00.000000Z', ['name' => 'Driver Bob', 'you' => false]],
        ['trailer:conn_one:attached', 'attached', '2026-12-02T03:00:00.000000Z', ['name' => 'Driver Ann', 'you' => true]],
        ['check:sub_fail', 'failed', '2026-12-01T08:00:00.000000Z', ['name' => 'Driver Bob', 'you' => false]],
    ])
        ->and($body['next'])->toBeNull()
        ->and($body['events'][1]['record']['id'])->toBe('sub_pass')
        ->and($body['events'][0]['kind'])->toBe('trailer');
});

test('kinds, a page size and a time to read on from narrow the logbook', function () {
    covPay_activityWorld();
    session(['user' => null]);

    // Two of the fill-ups and checks: a full page names where to read on from.
    $page = covPay_json(covPay_activity(['kind' => 'check, fuel, bogus', 'limit' => 2]));
    expect(array_column($page['events'], 'id'))->toBe(['check:sub_pass', 'fuel:fuel_one'])
        ->and($page['next'])->toBe('2026-12-02T07:00:00.000000Z')
        ->and($page['events'][0]['by'])->toBe(['name' => 'Driver Ann', 'you' => false]);

    // Older than 08:30: the detach at 09:00 and the 08:00 check are left out or kept by their times.
    $older = covPay_json(covPay_activity(['before' => '2026-12-02T07:30:00Z']));
    expect(array_column($older['events'], 'id'))->toBe([
        'fuel:fuel_one', 'issue:issue_one', 'repair:wo_done', 'repair:wo_open', 'trailer:conn_one:attached', 'check:sub_fail',
    ]);

    // Between the attach and the detach: only the attach.
    $trailer = covPay_json(covPay_activity(['kind' => 'trailer', 'before' => '2026-12-02T05:00:00Z']));
    expect(array_column($trailer['events'], 'id'))->toBe(['trailer:conn_one:attached']);

    // A limit is kept between 1 and 100.
    expect(covPay_json(covPay_activity(['kind' => 'check', 'limit' => 0]))['next'])->toBe('2026-12-02T08:00:00.000000Z');
});

test('a time that is not a date, an unknown vehicle and someone else\'s vehicle are refused', function () {
    covPay_activityWorld();

    $bad = covPay_activity(['before' => 'not a date at all']);
    expect($bad->getStatusCode())->toBe(422)
        ->and(covPay_json($bad)['errors'][0] ?? covPay_json($bad)['error'] ?? null)->toContain('before');

    expect(covPay_activity([], 'vehicle_nope')->getStatusCode())->toBe(404);

    // Bob's own token reaches no vehicle; Ann's reaches hers.
    session(['user' => 'user-bob']);
    expect(covPay_activity([], 'vehicle_one', true)->getStatusCode())->toBe(404);
    session(['user' => 'user-ann']);
    expect(covPay_activity(['kind' => 'fuel'], 'vehicle_one', true)->getStatusCode())->toBe(200)
        ->and(covPay_activity([], 'vehicle_two', true)->getStatusCode())->toBe(404);
});
