<?php

require_once __DIR__ . '/CovPaySupport.php';

use Fleetbase\FleetOps\Http\Controllers\Internal\v1\VehicleController;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

afterEach(function () {
    covPay_events(false);
    Carbon::setTestNow();
    app()->instance('request', Request::create('/'));
});

if (!function_exists('covPay_papersWorld')) {
    function covPay_papersWorld(): Illuminate\Database\SQLiteConnection
    {
        Carbon::setTestNow(Carbon::parse('2026-12-02 12:00:00', 'UTC'));
        $db = covPay_boot();
        $db->getSchemaBuilder()->table('files', fn ($t) => $t->text('file_size')->nullable());
        $db->table('vehicles')->insert([
            ['uuid' => 'vehicle-1', 'public_id' => 'vehicle_one', 'company_uuid' => covPay_COMPANY],
            ['uuid' => 'vehicle-x', 'public_id' => 'vehicle_x', 'company_uuid' => 'other-co'],
        ]);
        $paper = fn (string $key, array $meta, ?string $subject = 'vehicle-1', ?string $type = 'vehicle_document', ?string $company = covPay_COMPANY) => [
            'uuid' => 'file-' . $key, 'public_id' => 'file_' . $key, 'company_uuid' => $company, 'subject_uuid' => $subject, 'subject_type' => $subject ? 'fleet-ops:vehicle' : null,
            'type' => $type, 'original_filename' => $key . '.pdf', 'content_type' => 'application/pdf', 'path' => 'vehicles/' . $key . '.pdf', 'disk' => 'public', 'caption' => null,
            'meta' => json_encode($meta), 'created_at' => '2026-11-01 08:00:00',
        ];
        $db->table('files')->insert([
            $paper('insurance', ['document_type' => 'insurance', 'expires_at' => '2026-12-20', 'number' => 'POL-1']),
            $paper('registration', ['document_type' => 'registration', 'expires_at' => '2027-06-01']),
            $paper('upload', [], null, 'image', covPay_COMPANY),
            $paper('foreign', [], null, 'image', 'other-co'),
        ]);
        config([
            'filesystems.default'      => 'public',
            'filesystems.disks.public' => ['driver' => 'local', 'root' => sys_get_temp_dir() . '/covpay-papers', 'url' => 'https://files.test/storage', 'visibility' => 'public'],
        ]);
        $manager = new Illuminate\Filesystem\FilesystemManager(app());
        app()->instance('filesystem', $manager);
        app()->instance(Illuminate\Contracts\Filesystem\Factory::class, $manager);
        Illuminate\Support\Facades\Storage::clearResolvedInstances();
        Illuminate\Support\Facades\Storage::swap($manager);

        return $db;
    }
}

test('a vehicle\'s papers come soonest to end first, with a count of those running out', function () {
    covPay_papersWorld();

    $body = covPay_json((new VehicleController())->documents('vehicle_one'));
    expect(array_map(fn ($d) => [$d['id'], $d['status'], $d['days_left']], $body['documents']))->toBe([
        ['file_insurance', 'expiring', 18],
        ['file_registration', 'valid', 181],
    ])
        ->and($body['summary'])->toBe(['total' => 2, 'expired' => 0, 'expiring' => 1, 'missing' => 0, 'next' => ['id' => 'file_insurance', 'title' => 'Insurance certificate', 'type' => 'insurance', 'expires_at' => '2026-12-20', 'status' => 'expiring']])
        ->and((new VehicleController())->documents('vehicle_x')->getStatusCode())->toBe(404);
});

test('an uploaded file is filed on the vehicle as a paper, described, changed and removed', function () {
    $db         = covPay_papersWorld();
    $controller = new VehicleController();

    // Only a file of this organization, already uploaded, and only onto its vehicles.
    expect($controller->storeDocument(Request::create('/', 'POST', ['file' => 'file_upload']), 'vehicle_x')->getStatusCode())->toBe(404)
        ->and($controller->storeDocument(Request::create('/', 'POST', []), 'vehicle_one')->getStatusCode())->toBe(422)
        ->and($controller->storeDocument(Request::create('/', 'POST', ['file' => 'file_foreign']), 'vehicle_one')->getStatusCode())->toBe(422)
        ->and($controller->storeDocument(Request::create('/', 'POST', ['file' => 'file-upload', 'document_type' => 'spaceship']), 'vehicle_one')->getStatusCode())->toBe(422);

    $stored = covPay_json($controller->storeDocument(Request::create('/', 'POST', ['file' => 'file_upload', 'document_type' => 'roadworthiness', 'title' => 'MOT', 'expires_at' => '2026-11-30']), 'vehicle_one'));
    $file   = $db->table('files')->where('uuid', 'file-upload')->first();
    expect(array_column($stored['documents'], 'id'))->toBe(['file_upload', 'file_insurance', 'file_registration'])
        ->and($stored['documents'][0])->toMatchArray(['title' => 'MOT', 'status' => 'expired', 'days_left' => -2])
        ->and($stored['summary']['expired'])->toBe(1)
        ->and($file->subject_uuid)->toBe('vehicle-1')
        ->and($file->type)->toBe('vehicle_document')
        ->and($file->caption)->toBe('MOT');

    // Changing what a paper says.
    expect($controller->updateDocument(Request::create('/', 'PUT', ['title' => 'x']), 'vehicle_x', 'file_upload')->getStatusCode())->toBe(404)
        ->and($controller->updateDocument(Request::create('/', 'PUT', ['title' => 'x']), 'vehicle_one', 'file_nope')->getStatusCode())->toBe(404)
        ->and(covPay_json($controller->updateDocument(Request::create('/', 'PUT', ['expires_at' => 'whenever']), 'vehicle_one', 'file_upload')))->toHaveKey('error');
    $updated = covPay_json($controller->updateDocument(Request::create('/', 'PUT', ['expires_at' => '2027-01-31', 'number' => 'MOT-77']), 'vehicle_one', 'file-upload'));
    expect(array_column($updated['documents'], 'id'))->toBe(['file_insurance', 'file_upload', 'file_registration'])
        ->and($updated['documents'][1])->toMatchArray(['number' => 'MOT-77', 'status' => 'valid']);

    // Removing one.
    expect($controller->deleteDocument('vehicle_one', 'file_nope')->getStatusCode())->toBe(404)
        ->and($controller->deleteDocument('vehicle_x', 'file_upload')->getStatusCode())->toBe(404);
    $left = covPay_json($controller->deleteDocument('vehicle_one', 'file_upload'));
    expect(array_column($left['documents'], 'id'))->toBe(['file_insurance', 'file_registration'])
        ->and($db->table('files')->where('uuid', 'file-upload')->value('deleted_at'))->not->toBeNull();
});
