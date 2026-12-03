<?php

require_once __DIR__ . '/CovPaySupport.php';

use Fleetbase\FleetOps\Http\Controllers\Api\v1\TrailerController;
use Fleetbase\FleetOps\Http\Controllers\Api\v1\VehicleController;
use Fleetbase\FleetOps\Http\Requests\UpdateVehicleRequest;
use Illuminate\Http\Request;

afterEach(function () {
    covPay_events(false);
    app()->instance('request', Request::create('/'));
});

if (!function_exists('covPay_towWorld')) {
    /** Ann drives vehicle one; vehicle two pulls trailer one; trailer two is behind nothing. */
    function covPay_towWorld(): Illuminate\Database\SQLiteConnection
    {
        $db = covPay_boot([
            'assets'            => ['public_id', 'internal_id', 'company_uuid', 'name', 'asset_class', 'meta'],
            'asset_connections' => ['public_id', 'company_uuid', 'connector_type', 'connector_uuid', 'connected_type', 'connected_uuid', 'active_connected_uuid', 'connected_at', 'disconnected_at', 'meta'],
            'vehicles'          => ['public_id', 'internal_id', 'company_uuid', 'vendor_uuid', 'photo_uuid', 'avatar_url', 'name', 'plate_number', 'status', 'odometer', 'odometer_unit', 'location', 'online', 'speed', 'heading', 'altitude', 'meta', 'slug', 'make', 'model', 'year', 'trim', 'class', 'color', 'call_sign', 'specs', 'vin_data', 'telematics'],
        ]);
        covPay_driver($db, 'ann', ['vehicle_uuid' => 'vehicle-1']);
        $db->table('vehicles')->insert([
            ['uuid' => 'vehicle-1', 'public_id' => 'vehicle_one', 'company_uuid' => covPay_COMPANY, 'odometer' => '1000'],
            ['uuid' => 'vehicle-2', 'public_id' => 'vehicle_two', 'company_uuid' => covPay_COMPANY, 'odometer' => '2000'],
        ]);
        $db->table('assets')->insert([
            ['uuid' => 'trailer-1', 'public_id' => 'trailer_one', 'company_uuid' => covPay_COMPANY, 'name' => 'Reefer', 'asset_class' => 'trailer'],
            ['uuid' => 'trailer-2', 'public_id' => 'trailer_two', 'company_uuid' => covPay_COMPANY, 'name' => 'Flatbed', 'asset_class' => 'trailer'],
        ]);
        $db->table('asset_connections')->insert([
            'uuid'           => 'conn-1', 'public_id' => 'conn_one', 'company_uuid' => covPay_COMPANY, 'connector_type' => 'Fleetbase\FleetOps\Models\Vehicle', 'connector_uuid' => 'vehicle-2',
            'connected_type' => 'Fleetbase\FleetOps\Models\Trailer', 'connected_uuid' => 'trailer-1', 'active_connected_uuid' => 'trailer-1', 'connected_at' => '2026-12-02 08:00:00',
        ]);
        session(['user' => 'user-ann']);

        return $db;
    }
}

test('a driver couples and uncouples trailers on their own vehicle only', function () {
    $db = covPay_towWorld();
    covPay_personRequest();

    $attach = (new TrailerController())->attach('trailer_two', Request::create('/v1/trailers/trailer_two/attach', 'POST', ['vehicle' => 'vehicle_two']));
    expect($attach->getStatusCode())->toBe(403)
        ->and(covPay_json($attach))->toBe(['error' => 'A driver can attach a trailer only to the vehicle they are assigned to.']);

    // Trailer one is behind vehicle two, not Ann's.
    $detach = (new TrailerController())->detach('trailer_one', Request::create('/v1/trailers/trailer_one/detach', 'POST'));
    expect($detach->getStatusCode())->toBe(403)
        ->and(covPay_json($detach))->toBe(['error' => 'A driver can detach a trailer only from the vehicle they are assigned to.']);

    // Behind a vehicle that is gone: refused as well.
    $db->table('vehicles')->where('uuid', 'vehicle-2')->update(['deleted_at' => '2026-12-01 00:00:00']);
    expect((new TrailerController())->detach('trailer_one', Request::create('/v1/trailers/trailer_one/detach', 'POST'))->getStatusCode())->toBe(403)
        ->and($db->table('asset_connections')->whereNull('disconnected_at')->count())->toBe(1);
});

test('a driver updates only the odometer of their own vehicle', function () {
    $db     = covPay_towWorld();
    $update = function (string $id, array $input) {
        $request = UpdateVehicleRequest::create('/v1/vehicles/' . $id, 'PUT', $input);
        $request->attributes->set('fleetops.person_token', true);
        app()->instance('request', $request);

        return (new VehicleController())->update($id, $request);
    };

    $theirs = $update('vehicle_two', ['odometer' => 2100]);
    expect($theirs->getStatusCode())->toBe(403)
        ->and(covPay_json($theirs))->toBe(['error' => 'A driver can update only the vehicle they are assigned to.']);

    $beyond = $update('vehicle_one', ['odometer' => 1100, 'plate_number' => 'NEW-1', 'expand' => 'driver']);
    expect($beyond->getStatusCode())->toBe(403)
        ->and(covPay_json($beyond))->toBe(['error' => 'A driver can record the odometer of their vehicle; anything else is for the organization to change.'])
        ->and($db->table('vehicles')->where('uuid', 'vehicle-1')->value('plate_number'))->toBeNull()
        ->and($db->table('vehicles')->where('uuid', 'vehicle-1')->value('odometer'))->toBe('1000');
});
