<?php

use Fleetbase\FleetOps\Models\Contact;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Equipment;
use Fleetbase\FleetOps\Models\InspectionForm;
use Fleetbase\FleetOps\Models\InspectionSubmission;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\Trailer;
use Fleetbase\FleetOps\Models\Vehicle;
use Fleetbase\FleetOps\Models\Vendor;
use Fleetbase\FleetOps\Providers\FleetOpsServiceProvider;
use Illuminate\Database\Eloquent\Relations\Relation;

/*
 * An Octane worker that had loaded an Equipment wrote a driver as "fleet-ops:driver";
 * a worker that hadn't loaded one could not read it back (Class "fleet-ops:driver" not
 * found, in the console's activity log). Every stored name now resolves from boot.
 */

beforeEach(function () {
    Relation::morphMap([], false);
    (new FleetOpsServiceProvider(app()))->registerMorphMap();
});

test('every name a Fleet-Ops type is stored under resolves from boot, before any order or equipment loads', function () {
    $names = [
        'Fleetbase\\Models\\Vehicle'      => Vehicle::class,
        '\\Fleetbase\\Models\\Vehicle'    => Vehicle::class,
        'fleet-ops:vehicle'               => Vehicle::class,
        'Fleetbase\\Models\\Driver'       => Driver::class,
        '\\Fleetbase\\Models\\Driver'     => Driver::class,
        'fleet-ops:driver'                => Driver::class,
        'Fleetbase\\Models\\Contact'      => Contact::class,
        '\\Fleetbase\\Models\\Contact'    => Contact::class,
        'Fleetbase\\Models\\Vendor'       => Vendor::class,
        '\\Fleetbase\\Models\\Vendor'     => Vendor::class,
        'fleet-ops:trailer'               => Trailer::class,
        'fleet-ops:inspection-submission' => InspectionSubmission::class,
        'fleet-ops:inspection-form'       => InspectionForm::class,
    ];

    foreach ($names as $name => $class) {
        expect(Relation::getMorphedModel($name))->toBe($class);
    }
});

test('a type is written under the same name in every worker, whatever has loaded', function () {
    $written = fn () => [(new Driver())->getMorphClass(), (new Vehicle())->getMorphClass(), (new Contact())->getMorphClass(), (new Vendor())->getMorphClass()];
    $before  = $written();

    new Equipment();
    new Order();

    expect($written())->toBe($before)
        ->and($before)->toBe(['Fleetbase\\Models\\Driver', 'Fleetbase\\Models\\Vehicle', 'Fleetbase\\Models\\Contact', 'Fleetbase\\Models\\Vendor']);
});
