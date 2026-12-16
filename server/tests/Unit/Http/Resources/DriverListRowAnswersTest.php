<?php

use Fleetbase\FleetOps\Http\Resources\v1\Driver as DriverResource;
use Fleetbase\FleetOps\Http\Resources\v1\Index\Driver as DriverIndexResource;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\TrackingNumber;
use Fleetbase\FleetOps\Models\Vendor;

// Driver lists load what each row reads with the drivers (DriverFilter: withCount
// and eager loads), so a row answers from those loads without a query of its own.
// No database is bound here: a row that queried would throw.

function fleetopsDriverListRowCall(object $resource, string $method): mixed
{
    return Closure::bind(fn () => $this->{$method}(), $resource, $resource::class)();
}

test('a listed driver reads its assigned orders count from the loaded count', function (string $resourceClass) {
    $driver = new Driver();
    $driver->setRawAttributes(['uuid' => 'driver-1', 'orders_count' => '3'], true);

    expect(fleetopsDriverListRowCall(new $resourceClass($driver), 'assignedOrdersCount'))->toBe(3);
})->with([
    'driver resource'       => [DriverResource::class],
    'driver index resource' => [DriverIndexResource::class],
]);

test('a listed driver reads its current job tracking number from the loaded current order', function () {
    $tracking = new TrackingNumber();
    $tracking->setRawAttributes(['tracking_number' => 'TRK-LIST-1'], true);
    $order = new Order();
    $order->setRawAttributes(['uuid' => 'order-1'], true);
    $order->setRelation('trackingNumber', $tracking);

    $driver = new Driver();
    $driver->setRawAttributes(['uuid' => 'driver-1'], true);
    $driver->setRelation('currentOrder', $order);

    expect(fleetopsDriverListRowCall(new DriverResource($driver), 'currentJobTracking'))->toBe('TRK-LIST-1');

    // A loaded current job still wins
    $job = new Order();
    $job->setRawAttributes(['uuid' => 'order-2'], true);
    $jobTracking = new TrackingNumber();
    $jobTracking->setRawAttributes(['tracking_number' => 'TRK-JOB-2'], true);
    $job->setRelation('trackingNumber', $jobTracking);
    $driver->setRelation('currentJob', $job);

    expect(fleetopsDriverListRowCall(new DriverResource($driver), 'currentJobTracking'))->toBe('TRK-JOB-2');
});

test('a driver with a loaded vendor reads the vendor id and name from it', function () {
    $vendor = new Vendor();
    $vendor->setRawAttributes(['uuid' => 'vendor-1', 'public_id' => 'vendor_public', 'name' => 'Vendor One'], true);
    $driver = new Driver();
    $driver->setRawAttributes(['uuid' => 'driver-1', 'vendor_uuid' => 'vendor-1'], true);
    $driver->setRelation('vendor', $vendor);

    $orphan = new Driver();
    $orphan->setRawAttributes(['uuid' => 'driver-2', 'vendor_uuid' => 'vendor-gone'], true);
    $orphan->setRelation('vendor', null);

    expect($driver->getVendorIdAttribute())->toBe('vendor_public')
        ->and($driver->getVendorNameAttribute())->toBe('Vendor One')
        ->and($orphan->getVendorIdAttribute())->toBeNull()
        ->and($orphan->getVendorNameAttribute())->toBeNull();
});
