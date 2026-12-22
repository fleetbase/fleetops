<?php

use Fleetbase\FleetOps\Http\Filter\ContactFilter;
use Fleetbase\FleetOps\Http\Resources\v1\Orchestrator\Order as OrchestratorOrderResource;
use Fleetbase\FleetOps\Models\Contact;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\Vendor;
use Fleetbase\Http\Filter\Filter;
use Fleetbase\Models\User;
use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\Eloquent\Model as EloquentModel;
use Illuminate\Database\SQLiteConnection;

/*
 * Contacts without customers, a contact's vendor memberships, a driver's custom avatar and
 * vendor id read without the vendor loaded, and the orchestrator card's customer type.
 */

afterEach(function () {
    EloquentModel::unsetConnectionResolver();
});

function covBackfillContactBoot(): SQLiteConnection
{
    $connection = new SQLiteConnection(new PDO('sqlite::memory:'));
    $resolver   = new ConnectionResolver(['default' => $connection, 'mysql' => $connection]);
    $resolver->setDefaultConnection('mysql');
    EloquentModel::setConnectionResolver($resolver);

    $tables = [
        'contacts'          => ['public_id', 'name', 'type'],
        'vendors'           => ['public_id', 'name', 'type'],
        'vendor_personnels' => ['vendor_uuid', 'contact_uuid', 'role', 'status'],
        'drivers'           => ['public_id', 'user_uuid', 'vendor_uuid'],
        'files'             => ['public_id', 'type', 'original_filename', 'path', 'disk'],
    ];
    foreach ($tables as $table => $columns) {
        $connection->getSchemaBuilder()->create($table, function ($blueprint) use ($columns) {
            $blueprint->increments('id');
            foreach (array_merge(['uuid', 'company_uuid'], $columns) as $column) {
                $blueprint->string($column)->nullable();
            }
            $blueprint->timestamps();
            $blueprint->timestamp('deleted_at')->nullable();
        });
    }

    $connection->table('contacts')->insert([
        ['uuid' => 'contact-1', 'company_uuid' => 'co-1', 'name' => 'Untyped', 'type' => null],
        ['uuid' => 'contact-2', 'company_uuid' => 'co-1', 'name' => 'Customer', 'type' => 'customer'],
        ['uuid' => 'contact-3', 'company_uuid' => 'co-1', 'name' => 'Agent', 'type' => 'contact'],
    ]);
    $connection->table('vendors')->insert([
        ['uuid' => 'vendor-1', 'public_id' => 'vendor_one', 'company_uuid' => 'co-1', 'name' => 'Haulers', 'type' => 'carrier'],
        ['uuid' => 'vendor-2', 'public_id' => 'vendor_two', 'company_uuid' => 'co-1', 'name' => 'Movers', 'type' => null],
    ]);

    return $connection;
}

function covBackfillContactFilter($builder): ContactFilter
{
    $filter   = (new ReflectionClass(ContactFilter::class))->newInstanceWithoutConstructor();
    $property = new ReflectionProperty(Filter::class, 'builder');
    $property->setValue($filter, $builder);

    return $filter;
}

test('without_customers lists everyone but customers, untyped contacts included', function () {
    covBackfillContactBoot();

    $without = Contact::query()->orderBy('id');
    covBackfillContactFilter($without)->withoutCustomers('1');

    $all = Contact::query()->orderBy('id');
    covBackfillContactFilter($all)->withoutCustomers('0');

    expect($without->pluck('uuid')->all())->toBe(['contact-1', 'contact-3'])
        ->and($all->pluck('uuid')->all())->toBe(['contact-1', 'contact-2', 'contact-3']);
});

test('a contact\'s vendor memberships are its personnel rows', function () {
    $db = covBackfillContactBoot();
    $db->table('vendor_personnels')->insert([
        ['uuid' => 'vp-1', 'vendor_uuid' => 'vendor-1', 'contact_uuid' => 'contact-3', 'role' => 'dispatcher', 'status' => null],
        ['uuid' => 'vp-2', 'vendor_uuid' => 'vendor-2', 'contact_uuid' => 'contact-3', 'role' => 'billing', 'status' => null],
        ['uuid' => 'vp-3', 'vendor_uuid' => 'vendor-1', 'contact_uuid' => 'contact-1', 'role' => 'driver', 'status' => null],
    ]);

    $contact = Contact::where('uuid', 'contact-3')->first();

    expect($contact->vendorMemberships()->orderBy('id')->pluck('vendor_uuid')->all())->toBe(['vendor-1', 'vendor-2'])
        ->and($contact->vendorMemberships->pluck('role')->sort()->values()->all())->toBe(['billing', 'dispatcher']);
});

test('a driver\'s vendor id is read from the vendor when it is not loaded', function () {
    $db = covBackfillContactBoot();
    $db->table('drivers')->insert(['uuid' => 'driver-1', 'public_id' => 'driver_one', 'company_uuid' => 'co-1', 'vendor_uuid' => 'vendor-2']);

    $driver = Driver::withoutGlobalScopes()->where('uuid', 'driver-1')->first();

    expect($driver->relationLoaded('vendor'))->toBeFalse()
        ->and($driver->vendor_id)->toBe('vendor_two')
        ->and($driver->relationLoaded('vendor'))->toBeFalse();
});

test('a custom driver avatar key reads the uploaded driver avatars', function () {
    $db = covBackfillContactBoot();
    $db->table('files')->insert([
        ['uuid' => '55555555-5555-4555-8555-555555555555', 'company_uuid' => 'co-1', 'type' => 'driver-avatar', 'original_filename' => 'courier.png'],
        ['uuid' => '44444444-4444-4444-8444-444444444444', 'company_uuid' => 'co-1', 'type' => 'vehicle-avatar', 'original_filename' => 'courier-van.png'],
    ]);

    expect(Driver::getAvatar('Custom: courier'))->toBe('55555555-5555-4555-8555-555555555555')
        ->and(Driver::getAvatar('Custom: courier-van'))->toBeNull();
});

test('the orchestrator card names a vendor customer, and any other customer by its model', function () {
    $summary = fn (Order $order) => Closure::bind(fn () => $this->customerSummary(), new OrchestratorOrderResource($order), OrchestratorOrderResource::class)();

    $vendor = new Vendor();
    $vendor->setRawAttributes(['uuid' => 'vendor-1', 'public_id' => 'vendor_one', 'name' => 'Haulers']);
    $byVendor = (new Order())->setRelation('customer', $vendor);

    $user = new User();
    $user->setRawAttributes(['uuid' => 'user-1', 'name' => 'Walk-in']);
    $byUser = (new Order())->setRelation('customer', $user);

    expect($summary($byVendor))->toBe(['id' => 'vendor_one', 'name' => 'Haulers', 'type' => 'vendor'])
        ->and($summary($byUser))->toBe(['id' => 'user-1', 'name' => 'Walk-in', 'type' => 'user'])
        ->and($summary(new Order()))->toBeNull();
});

test('the contact\'s vendors endpoint lists the vendors it is personnel of, newest first, with its role there', function () {
    $db = covBackfillContactBoot();
    $db->table('vendor_personnels')->insert([
        ['uuid' => 'vp-1', 'vendor_uuid' => 'vendor-1', 'contact_uuid' => 'contact-3', 'role' => 'dispatcher', 'status' => 'invited', 'created_at' => '2026-12-01 08:00:00'],
        ['uuid' => 'vp-2', 'vendor_uuid' => 'vendor-2', 'contact_uuid' => 'contact-3', 'role' => null, 'status' => null, 'created_at' => '2026-12-10 08:00:00'],
        // a vendor that was removed is left out
        ['uuid' => 'vp-3', 'vendor_uuid' => 'vendor-gone', 'contact_uuid' => 'contact-3', 'role' => 'billing', 'status' => null, 'created_at' => '2026-12-05 08:00:00'],
    ]);
    $db->table('contacts')->where('uuid', 'contact-3')->update(['public_id' => 'contact_agent']);
    $db->table('contacts')->insert(['uuid' => 'contact-x', 'public_id' => 'contact_x', 'company_uuid' => 'co-2', 'name' => 'Other org', 'type' => null]);
    session(['company' => 'co-1']);
    $controller = (new ReflectionClass(Fleetbase\FleetOps\Http\Controllers\Internal\v1\ContactController::class))->newInstanceWithoutConstructor();

    $listed = $controller->vendors('contact_agent');
    $byUuid = $controller->vendors('contact-3');
    $other  = $controller->vendors('contact_x');

    expect($listed->getStatusCode())->toBe(200)
        ->and($listed->getData(true))->toBe(['vendors' => [
            ['id' => 'vendor-2', 'public_id' => 'vendor_two', 'name' => 'Movers', 'type' => null, 'role' => 'member', 'status' => 'active'],
            ['id' => 'vendor-1', 'public_id' => 'vendor_one', 'name' => 'Haulers', 'type' => 'carrier', 'role' => 'dispatcher', 'status' => 'invited'],
        ]])
        ->and($byUuid->getData(true))->toBe($listed->getData(true))
        ->and($other->getStatusCode())->toBe(404)
        ->and($other->getData(true))->toBe(['error' => 'Contact not found.']);
});
