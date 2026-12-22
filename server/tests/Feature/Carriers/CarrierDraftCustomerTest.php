<?php

require_once __DIR__ . '/../../Support/CarrierLab.php';

use Fleetbase\FleetOps\Models\Contact;
use Fleetbase\FleetOps\Models\Vendor;
use Fleetbase\FleetOps\Support\CarrierDispatch;
use Illuminate\Support\Carbon;

/*
 * A draft order's customer, found as a contact or a vendor of the organization, and the
 * numbers a driver calls when the order's customer cannot be read.
 */
beforeEach(function () {
    fleetopsCarrierBoot();
    fleetopsCarrierSeededOrder();
    $db = Illuminate\Support\Facades\DB::connection();
    foreach (['contacts', 'vendors'] as $table) {
        $db->getSchemaBuilder()->create($table, function ($blueprint) {
            $blueprint->increments('id');
            foreach (['uuid', 'public_id', 'company_uuid', 'name', 'phone', 'type'] as $column) {
                $blueprint->string($column)->nullable();
            }
            $blueprint->timestamps();
            $blueprint->timestamp('deleted_at')->nullable();
        });
    }
    $db->table('contacts')->insert([
        ['uuid' => 'contact-1', 'public_id' => 'contact_one', 'company_uuid' => 'company-1', 'name' => 'Mei', 'phone' => '+6591110000', 'type' => 'customer'],
        ['uuid' => 'contact-9', 'public_id' => 'contact_nine', 'company_uuid' => 'company-2', 'name' => 'Elsewhere', 'phone' => '+6599990000', 'type' => 'customer'],
    ]);
    $db->table('vendors')->insert(['uuid' => 'vendor-1', 'public_id' => 'vendor_one', 'company_uuid' => 'company-1', 'name' => 'Wholesale', 'phone' => '+6562220000']);
});
afterEach(fn () => Carbon::setTestNow());

test('a draft order\'s customer is the organization\'s contact, else its vendor, by uuid or public id', function () {
    $byContact = CarrierDispatch::draft(['customer' => 'contact_one', 'pickup' => 'place-a', 'dropoff' => 'place_b']);
    $byVendor  = CarrierDispatch::draft(['customer' => 'vendor-1', 'pickup' => 'place-a', 'dropoff' => 'place_b']);
    $elsewhere = CarrierDispatch::draft(['customer' => 'contact_nine', 'pickup' => 'place-a', 'dropoff' => 'place_b']);
    $nobody    = CarrierDispatch::draft(['customer' => 42, 'pickup' => 'place-a', 'dropoff' => 'place_b']);

    expect($byContact->customer)->toBeInstanceOf(Contact::class)
        ->and($byContact->customer->uuid)->toBe('contact-1')
        ->and(CarrierDispatch::phones($byContact))->toBe([null, '+6591110000'])
        ->and($byVendor->customer)->toBeInstanceOf(Vendor::class)
        ->and($byVendor->customer->public_id)->toBe('vendor_one')
        ->and(CarrierDispatch::phones($byVendor))->toBe([null, '+6562220000'])
        // another organization's contact is not this draft's customer
        ->and($elsewhere->customer)->toBeNull()
        ->and($nobody->customer)->toBeNull();
});

test('a customer of a kind that cannot be read leaves the organization\'s number and no customer number', function () {
    $order = fleetopsCarrierOrder();
    $order->setRelation('company', (new Fleetbase\Models\Company())->forceFill(['uuid' => 'company-1', 'phone' => '+6561110000']));
    $order->setRawAttributes(array_merge($order->getAttributes(), ['customer_type' => 'Fleetbase\\Uninstalled\\Models\\Client', 'customer_uuid' => 'client-1']));

    expect(fn () => $order->customer)->toThrow(Error::class, 'not found')
        ->and(CarrierDispatch::phones($order))->toBe(['+6561110000', null]);
});
