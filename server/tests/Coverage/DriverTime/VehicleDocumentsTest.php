<?php

require_once __DIR__ . '/CovDriverTimeHarness.php';

use Fleetbase\FleetOps\Http\Controllers\Api\v1\VehicleDocumentController;
use Fleetbase\FleetOps\Models\Vehicle;
use Fleetbase\FleetOps\Support\VehicleDocuments;
use Fleetbase\Models\File;
use Illuminate\Support\Carbon;

afterEach(fn () => covDriverTime_Db::reset());

if (!function_exists('covDriverTime_papersWorld')) {
    /** A van with four papers: one expired, one ending soon, one valid, one with no end. */
    function covDriverTime_papersWorld(): Vehicle
    {
        covDriverTime_Db::boot();
        Carbon::setTestNow(Carbon::parse('2026-06-03 10:00:00'));
        config(['filesystems.default' => 'public', 'filesystems.disks.public' => ['driver' => 'local', 'root' => sys_get_temp_dir(), 'url' => 'https://files.test/storage']]);
        $manager = new Illuminate\Filesystem\FilesystemManager(app());
        app()->instance('filesystem', $manager);
        Illuminate\Support\Facades\Storage::clearResolvedInstances();
        Illuminate\Support\Facades\Storage::swap($manager);

        covDriverTime_Db::seedDriver(['vehicle_uuid' => 'vehicle-1']);
        covDriverTime_Db::insert('vehicles', ['uuid' => 'vehicle-1', 'public_id' => 'vehicle_one', 'company_uuid' => 'company-1', 'name' => 'Van 7']);
        covDriverTime_Db::insert('vehicles', ['uuid' => 'vehicle-2', 'public_id' => 'vehicle_two', 'company_uuid' => 'company-1', 'name' => 'Van 8']);

        $paper = fn (string $uuid, array $meta, array $row = []) => covDriverTime_Db::insert('files', array_merge([
            'uuid'         => $uuid,
            'public_id'    => 'file_' . $uuid,
            'company_uuid' => 'company-1',
            'subject_uuid' => 'vehicle-1',
            'type'         => 'vehicle_document',
            'disk'         => 'public',
            'path'         => 'papers/' . $uuid . '.pdf',
            'meta'         => json_encode($meta),
            'created_at'   => '2026-01-01 00:00:00',
            'updated_at'   => '2026-01-02 00:00:00',
        ], $row));
        $paper('insurance', ['document_type' => 'insurance', 'title' => 'Fleet cover', 'number' => 'INS-1', 'issuer' => 'Acme Mutual', 'holder' => 'Acme Haulage', 'issued_at' => '2025-06-20', 'expires_at' => '2026-06-20', 'notes' => 'Keep in the cab']);
        $paper('mot', ['document_type' => 'roadworthiness', 'expires_at' => '2026-05-01']);
        $paper('tax', ['document_type' => 'tax', 'expires_at' => '2027-01-01', 'issued_at' => 'whenever']);
        $paper('permit', ['document_type' => 'made-up'], ['caption' => 'Low emission permit']);
        $paper('logbook', [], ['caption' => null]);
        // Another vehicle's paper, and a driver document, are not this van's papers.
        $paper('other', ['document_type' => 'tax'], ['subject_uuid' => 'vehicle-2']);
        $paper('licence', ['document_key' => 'licence'], ['type' => 'driver_document']);

        return Vehicle::where('uuid', 'vehicle-1')->first();
    }
}

test('a vehicle\'s papers are listed soonest to end first, with where each stands and the one ending soonest', function () {
    $vehicle   = covDriverTime_papersWorld();
    $documents = VehicleDocuments::forVehicle($vehicle);

    expect(array_column($documents, 'id'))->toBe(['file_mot', 'file_insurance', 'file_tax', 'file_logbook', 'file_permit'])
        ->and(array_column($documents, 'status'))->toBe(['expired', 'expiring', 'valid', 'no_expiry', 'no_expiry'])
        ->and($documents[1])->toMatchArray([
            'type'       => 'insurance',
            'title'      => 'Fleet cover',
            'number'     => 'INS-1',
            'issuer'     => 'Acme Mutual',
            'holder'     => 'Acme Haulage',
            'issued_at'  => '2025-06-20',
            'expires_at' => '2026-06-20',
            'days_left'  => 17,
            'notes'      => 'Keep in the cab',
            'updated_at' => '2026-01-02T00:00:00.000000Z',
            'created_at' => '2026-01-01T00:00:00.000000Z',
        ])
        ->and($documents[1]['file']['url'])->toBe('https://files.test/storage/papers/insurance.pdf')
        ->and($documents[0])->toMatchArray(['title' => 'Roadworthiness certificate', 'days_left' => -33, 'number' => null])
        // A date that is not a date is not read.
        ->and($documents[2]['issued_at'])->toBeNull()
        ->and($documents[3])->toMatchArray(['type' => 'other', 'title' => 'Document', 'days_left' => null])
        ->and($documents[4])->toMatchArray(['type' => 'other', 'title' => 'Low emission permit']);

    expect(VehicleDocuments::summary($documents))->toBe([
        'total'    => 5,
        'expired'  => 1,
        'expiring' => 1,
        // Before the organisation saves its kinds no vehicle needs any, so nothing is missing.
        'missing'  => 0,
        'next'     => ['id' => 'file_mot', 'title' => 'Roadworthiness certificate', 'type' => 'roadworthiness', 'expires_at' => '2026-05-01', 'status' => 'expired'],
    ])->and(VehicleDocuments::summary([]))->toBe(['total' => 0, 'expired' => 0, 'expiring' => 0, 'missing' => 0, 'next' => null]);
});

test('two papers ending the same day are ordered by title, and one with no end goes after one with an end', function () {
    covDriverTime_papersWorld();
    $vehicle = Vehicle::where('uuid', 'vehicle-2')->first();
    covDriverTime_Db::insert('files', ['uuid' => 'b', 'public_id' => 'file_b', 'subject_uuid' => 'vehicle-2', 'type' => 'vehicle_document', 'disk' => 'public', 'path' => 'b', 'meta' => json_encode(['title' => 'B', 'expires_at' => '2026-09-01'])]);
    covDriverTime_Db::insert('files', ['uuid' => 'a', 'public_id' => 'file_a', 'subject_uuid' => 'vehicle-2', 'type' => 'vehicle_document', 'disk' => 'public', 'path' => 'a', 'meta' => json_encode(['title' => 'A', 'expires_at' => '2026-09-01'])]);
    covDriverTime_Db::insert('files', ['uuid' => 'c', 'public_id' => 'file_c', 'subject_uuid' => 'vehicle-2', 'type' => 'vehicle_document', 'disk' => 'public', 'path' => 'c', 'meta' => json_encode(['title' => 'C'])]);
    covDriverTime_Db::insert('files', ['uuid' => 'd', 'public_id' => 'file_d', 'subject_uuid' => 'vehicle-2', 'type' => 'vehicle_document', 'disk' => 'public', 'path' => 'd', 'meta' => json_encode(['title' => 'D', 'expires_at' => '2026-10-01'])]);

    expect(array_column(VehicleDocuments::forVehicle($vehicle), 'title'))->toBe(['A', 'B', 'D', 'C', 'Road tax']);
});

test('describing a paper writes what it says onto its file, clears blanks, and refuses an unknown kind or a bad date', function () {
    $vehicle = covDriverTime_papersWorld();
    covDriverTime_Db::insert('files', ['uuid' => 'upload', 'public_id' => 'file_upload', 'subject_uuid' => 'somewhere', 'type' => 'image', 'disk' => 'public', 'path' => 'u']);
    $file = File::where('uuid', 'upload')->first();

    $described = VehicleDocuments::describe($vehicle, $file, [
        'document_type' => 'permit',
        'title'         => '  Clean air zone permit  ',
        'number'        => '',
        'notes'         => str_repeat('n', 1200),
        'issued_at'     => '2026-06-01 13:00',
        'expires_at'    => '',
    ]);

    expect($described->subject_uuid)->toBe('vehicle-1')
        ->and($described->subject_type)->toBe(Vehicle::class)
        ->and($described->type)->toBe('vehicle_document')
        ->and($described->company_uuid)->toBe('company-1')
        ->and($described->caption)->toBe('Clean air zone permit')
        ->and($described->meta['document_type'])->toBe('permit')
        ->and($described->meta['number'])->toBeNull()
        ->and(strlen($described->meta['notes']))->toBe(1000)
        ->and($described->meta['issued_at'])->toBe('2026-06-01')
        ->and($described->meta['expires_at'])->toBeNull()
        ->and(VehicleDocuments::find($vehicle, 'file_upload')->uuid)->toBe('upload')
        ->and(VehicleDocuments::find($vehicle, 'upload')->public_id)->toBe('file_upload')
        ->and(VehicleDocuments::find($vehicle, 'file_other'))->toBeNull();

    // No title: the caption is the kind of paper; a blank kind is "other".
    $retitled = VehicleDocuments::describe($vehicle, $described, ['title' => '', 'document_type' => '']);
    expect($retitled->caption)->toBe('Document')
        ->and($retitled->company_uuid)->toBe('company-1');

    expect(fn () => VehicleDocuments::describe($vehicle, $described, ['document_type' => 'passport']))->toThrow(InvalidArgumentException::class, 'Choose what kind of paper this is.')
        ->and(fn () => VehicleDocuments::describe($vehicle, $described, ['expires_at' => 'the twelfth of never']))->toThrow(InvalidArgumentException::class, 'That is not a date.');
});

test('the papers endpoint reads any of the organization\'s vehicles, and a driver only their own', function () {
    covDriverTime_papersWorld();
    $controller = new VehicleDocumentController();

    $response = $controller->index('vehicle_one');
    expect($response->getStatusCode())->toBe(200)
        ->and($response->getData(true)['summary']['total'])->toBe(5)
        ->and($controller->index('vehicle_none')->getStatusCode())->toBe(404)
        ->and($controller->index('vehicle_two')->getStatusCode())->toBe(200)
        ->and(covDriverTime_Db::asPerson(fn () => $controller->index('vehicle_two')->getStatusCode()))->toBe(404)
        ->and(covDriverTime_Db::asPerson(fn () => $controller->index('vehicle-1')->getStatusCode()))->toBe(200);
});
