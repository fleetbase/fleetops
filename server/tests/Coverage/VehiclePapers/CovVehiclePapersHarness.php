<?php

/*
 * Shared harness for the vehicle papers tests in this directory: the driver time
 * harness's in-memory database, with vehicle types, the organisation's country,
 * and roles.
 *
 * Every declaration is guarded: the test runner loads each .php file under
 * server/tests, and the tests here load this file too.
 */

require_once __DIR__ . '/../DriverTime/CovDriverTimeHarness.php';

use Fleetbase\FleetOps\Models\Vehicle;
use Fleetbase\FleetOps\Support\VehiclePaperKinds;
use Illuminate\Support\Carbon;

// Core's Setting forgets its cache entry on save, through its own namespace's cache().
if (!function_exists('Fleetbase\\Models\\cache')) {
    eval('namespace Fleetbase\\Models; function cache($key = null, $default = null) { return new class { public function forget($k) { return true; } public function __call($m, $a) { return null; } }; }');
}

if (!function_exists('covPapers_boot')) {
    /** Acme Haulage (GB), owned by owner-1, signed in as the owner. Today is Wed 2 Dec 2026. */
    function covPapers_boot(string $now = '2026-12-02 10:00:00'): Illuminate\Database\SQLiteConnection
    {
        $db = covDriverTime_Db::boot();
        Carbon::setTestNow(Carbon::parse($now));
        config(['filesystems.default' => 'public', 'filesystems.disks.public' => ['driver' => 'local', 'root' => sys_get_temp_dir(), 'url' => 'https://files.test/storage']]);
        $manager = new Illuminate\Filesystem\FilesystemManager(app());
        app()->instance('filesystem', $manager);
        Illuminate\Support\Facades\Storage::clearResolvedInstances();
        Illuminate\Support\Facades\Storage::swap($manager);

        $schema = $db->getSchemaBuilder();
        $schema->table('vehicles', fn ($table) => $table->string('type')->nullable());
        $schema->table('companies', fn ($table) => $table->string('country')->nullable());
        $schema->create('roles', function ($table) {
            $table->string('id');
            $table->string('name')->nullable();
            $table->string('company_uuid')->nullable();
            $table->string('guard_name')->nullable();
            $table->timestamps();
        });
        $schema->create('model_has_roles', function ($table) {
            $table->string('role_id');
            $table->string('model_type')->nullable();
            $table->string('model_uuid');
        });

        covDriverTime_Db::insert('companies', ['uuid' => 'company-1', 'public_id' => 'company_one', 'name' => 'Acme Haulage', 'timezone' => 'Europe/London', 'country' => 'GB', 'owner_uuid' => 'owner-1']);
        covDriverTime_Db::insert('users', ['uuid' => 'owner-1', 'public_id' => 'user_owner', 'company_uuid' => 'company-1', 'name' => 'Olu Owner', 'email' => 'olu@example.com', 'type' => 'user']);
        covDriverTime_Db::insert('company_users', ['uuid' => 'cu-owner', 'company_uuid' => 'company-1', 'user_uuid' => 'owner-1', 'status' => 'active']);
        session(['company' => 'company-1', 'user' => 'owner-1']);

        return $db;
    }

    function covPapers_vehicle(string $key, array $row = []): Vehicle
    {
        covDriverTime_Db::insert('vehicles', array_merge(['uuid' => 'vehicle-' . $key, 'public_id' => 'vehicle_' . $key, 'company_uuid' => 'company-1', 'name' => ucfirst(str_replace('-', ' ', $key))], $row));

        return Vehicle::where('uuid', 'vehicle-' . $key)->first();
    }

    function covPapers_paper(string $key, string $vehicle, array $meta, array $row = []): void
    {
        covDriverTime_Db::insert('files', array_merge([
            'uuid'         => $key,
            'public_id'    => 'file_' . $key,
            'company_uuid' => 'company-1',
            'subject_uuid' => 'vehicle-' . $vehicle,
            'type'         => 'vehicle_document',
            'disk'         => 'public',
            'path'         => 'papers/' . $key . '.pdf',
            'meta'         => json_encode($meta),
            'created_at'   => '2026-01-01 00:00:00',
            'updated_at'   => '2026-01-02 00:00:00',
        ], $row));
    }

    /** Kinds saved as the console saves them, with known ids. */
    function covPapers_kinds(array $kinds, array $notify = [], array $extra = []): void
    {
        covDriverTime_Db::$connection->table('settings')->where('key', VehiclePaperKinds::SETTINGS_PREFIX . 'company-1')->delete();
        covDriverTime_Db::insert('settings', ['key' => VehiclePaperKinds::SETTINGS_PREFIX . 'company-1', 'value' => json_encode(array_merge(['kinds' => $kinds, 'notify' => $notify, 'configured' => true], $extra))]);
    }

    /** The GB fleet: insurance (all, 30 days), MOT (all, 45 days), V5C (all, office only, no end), operator disc (types van and truck). */
    function covPapers_gbKinds(array $notify = []): void
    {
        covPapers_kinds([
            ['id' => 'kind_ins', 'name' => 'Insurance certificate', 'number_label' => 'Policy number', 'ends' => true, 'warn_days' => 30, 'needed_by' => 'all', 'vehicle_types' => [], 'driver_carries' => true],
            ['id' => 'kind_mot', 'name' => 'MOT certificate', 'number_label' => 'Test number', 'ends' => true, 'warn_days' => 45, 'needed_by' => 'all', 'vehicle_types' => [], 'driver_carries' => true],
            ['id' => 'kind_v5c', 'name' => 'V5C logbook', 'number_label' => 'Document reference', 'ends' => false, 'warn_days' => 30, 'needed_by' => 'all', 'vehicle_types' => [], 'driver_carries' => false],
            ['id' => 'kind_disc', 'name' => 'Operator licence disc', 'number_label' => 'Licence number', 'ends' => true, 'warn_days' => 60, 'needed_by' => 'types', 'vehicle_types' => ['Van', 'truck'], 'driver_carries' => true],
            ['id' => 'kind_lez', 'name' => 'Low emission permit', 'number_label' => null, 'ends' => true, 'warn_days' => 30, 'needed_by' => 'none', 'vehicle_types' => [], 'driver_carries' => true],
        ], $notify);
    }

    function covPapers_json($response): array
    {
        return json_decode($response->getContent(), true);
    }
}

if (!function_exists('covPapers_fleetWorld')) {
    /**
     * Wed 2 Dec 2026, the GB kinds.
     *
     *   Van 12 (van)    insurance ends 14 Dec, renewed from 15 Dec (not started); MOT ends in 39 days
     *                   (amber at 45); a V5C with no end; no operator disc; a low emission permit
     *                   (needed by nobody) and an old permit of a type no kind is made from
     *   Truck 5 (truck) insurance renewed (the old one is history); MOT ended 28 Nov, and an
     *                   older MOT not linked to it; V5C; disc valid
     *   Car 1, Car 2    every paper in order, ending on the same days
     *   Bus 1, Bus 2    nothing on file
     */
    function covPapers_fleetWorld(): void
    {
        covPapers_boot();
        covPapers_gbKinds();
        covPapers_vehicle('van-12', ['type' => 'van', 'plate_number' => 'WD68 KXR', 'created_at' => '2026-01-01 00:00:01']);
        covPapers_vehicle('truck-5', ['type' => 'truck', 'plate_number' => 'PO67 WNE', 'created_at' => '2026-01-01 00:00:02']);
        covPapers_vehicle('car-1', ['created_at' => '2026-01-01 00:00:03', 'internal_id' => 'FLEET-7']);
        covPapers_vehicle('car-2', ['created_at' => '2026-01-01 00:00:04']);
        covPapers_vehicle('bus-1', ['type' => 'bus', 'created_at' => '2026-01-01 00:00:05']);
        covPapers_vehicle('bus-2', ['type' => 'bus', 'created_at' => '2026-01-01 00:00:06']);

        covPapers_paper('ins-old', 'van-12', ['kind_id' => 'kind_ins', 'number' => 'FS-22-0091843', 'issued_at' => '2025-12-15', 'expires_at' => '2026-12-14']);
        covPapers_paper('ins-new', 'van-12', ['kind_id' => 'kind_ins', 'replaces' => 'file_ins-old', 'number' => 'FS-23-0104772', 'issued_at' => '2026-12-15', 'expires_at' => '2027-12-14'], ['created_at' => '2026-11-30 00:00:00']);
        covPapers_paper('mot-12', 'van-12', ['kind_id' => 'kind_mot', 'expires_at' => '2027-01-10']);
        covPapers_paper('v5c-12', 'van-12', ['kind_id' => 'kind_v5c', 'title' => 'Logbook', 'expires_at' => '2030-01-01']);
        covPapers_paper('lez-12', 'van-12', ['kind_id' => 'kind_lez', 'expires_at' => '2027-03-01']);
        covPapers_paper('permit-12', 'van-12', ['document_type' => 'permit'], ['caption' => 'Clean air permit']);

        covPapers_paper('ins-t5-old', 'truck-5', ['kind_id' => 'kind_ins', 'issued_at' => '2024-07-01', 'expires_at' => '2025-06-30']);
        covPapers_paper('ins-t5', 'truck-5', ['kind_id' => 'kind_ins', 'replaces' => 'file_ins-t5-old', 'expires_at' => '2027-06-30']);
        covPapers_paper('mot-t5', 'truck-5', ['kind_id' => 'kind_mot', 'expires_at' => '2026-11-28'], ['created_at' => '2026-02-01 00:00:00']);
        covPapers_paper('mot-t5-older', 'truck-5', ['kind_id' => 'kind_mot', 'expires_at' => '2025-11-28']);
        covPapers_paper('v5c-t5', 'truck-5', ['kind_id' => 'kind_v5c']);
        covPapers_paper('disc-t5', 'truck-5', ['kind_id' => 'kind_disc', 'expires_at' => '2028-01-31']);

        foreach (['car-1', 'car-2'] as $car) {
            covPapers_paper('ins-' . $car, $car, ['kind_id' => 'kind_ins', 'expires_at' => '2027-08-06']);
            covPapers_paper('mot-' . $car, $car, ['kind_id' => 'kind_mot', 'expires_at' => '2027-03-19']);
            // Two V5Cs with no end: the newer fills the slot.
            covPapers_paper('v5c-' . $car, $car, ['kind_id' => 'kind_v5c'], ['created_at' => '2026-03-01 00:00:00']);
            covPapers_paper('v5c-old-' . $car, $car, ['kind_id' => 'kind_v5c']);
        }
        // Another organisation's vehicle and paper are not counted.
        covPapers_vehicle('elsewhere', ['company_uuid' => 'company-2']);
        covPapers_paper('elsewhere', 'elsewhere', ['kind_id' => 'kind_ins', 'expires_at' => '2020-01-01'], ['company_uuid' => 'company-2']);
    }

    function covPapers_v(string $key): Vehicle
    {
        return Vehicle::where('uuid', 'vehicle-' . $key)->first();
    }
}
