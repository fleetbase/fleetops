<?php

require_once __DIR__ . '/covOrdersHarness.php';

use Fleetbase\FleetOps\Http\Controllers\Api\v1\NavigatorCustomerController;
use Fleetbase\FleetOps\Models\Contact;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Vendor;
use Fleetbase\FleetOps\Support\NavigatorSettings;
use Fleetbase\Models\Setting;
use Illuminate\Http\Request;

if (!function_exists('covOrders_ncWorld')) {
    /**
     * The organisation's customers (contacts, one of them a driver's own record, and vendors),
     * and the driver's latest orders with their customers and their waypoints' customers.
     */
    function covOrders_ncWorld(bool $allowed = true): Driver
    {
        covOrders_db(['waypoints' => ['order', 'customer_uuid', 'customer_type']]);
        Setting::withoutEvents(fn () => NavigatorSettings::save('company-1', ['allowDriverCreateOrders' => $allowed]));
        covOrders_insert('users', ['uuid' => 'user-driver', 'public_id' => 'user_driver', 'company_uuid' => 'company-1', 'name' => 'Jamie Driver', 'type' => 'driver']);
        covOrders_insert('drivers', ['uuid' => 'driver-1', 'public_id' => 'driver_one', 'company_uuid' => 'company-1', 'user_uuid' => 'user-driver']);

        $contact = fn (string $id, string $name, array $more = []) => covOrders_insert('contacts', array_merge(['uuid' => $id, 'public_id' => str_replace('-', '_', $id), 'company_uuid' => 'company-1', 'name' => $name, 'type' => 'customer'], $more));
        $contact('contact-sam', 'Sam Smith', ['phone' => '+447700900111', 'email' => 'sam@example.test']);
        $contact('contact-alex', 'alex Jones', ['phone' => '', 'email' => '', 'type' => '']);
        $contact('contact-pct', 'Pat 100%', ['email' => 'pat@example.test']);
        $contact('contact-driver', 'Jamie Driver', ['user_uuid' => 'user-driver']);
        $contact('contact-gone', 'Sam Gone', ['deleted_at' => '2026-11-01 00:00:00']);
        $contact('contact-theirs', 'Sam Theirs', ['company_uuid' => 'company-2']);
        covOrders_insert('vendors', ['uuid' => 'vendor-smiths', 'public_id' => 'vendor_smiths', 'company_uuid' => 'company-1', 'name' => 'Smiths Hardware', 'phone' => '+441202000000', 'email' => 'shop@smiths.test']);
        covOrders_insert('vendors', ['uuid' => 'vendor-bay', 'public_id' => 'vendor_bay', 'company_uuid' => 'company-1', 'name' => 'Bay Supplies']);

        covOrders_insert('orders', ['uuid' => 'order-1', 'company_uuid' => 'company-1', 'driver_assigned_uuid' => 'driver-1', 'payload_uuid' => 'payload-1', 'customer_uuid' => 'contact-alex', 'customer_type' => 'fleet-ops:contact', 'created_at' => '2026-12-01 10:00:00']);
        covOrders_insert('orders', ['uuid' => 'order-2', 'company_uuid' => 'company-1', 'payload_uuid' => 'payload-2', 'customer_uuid' => 'vendor-bay', 'customer_type' => Vendor::class, 'meta' => json_encode(['created_by_driver' => 'driver_one']), 'created_at' => '2026-12-02 10:00:00']);
        covOrders_insert('orders', ['uuid' => 'order-3', 'company_uuid' => 'company-1', 'driver_assigned_uuid' => 'driver-2', 'customer_uuid' => 'contact-pct', 'customer_type' => Contact::class, 'created_at' => '2026-12-02 11:00:00']);
        covOrders_insert('orders', ['uuid' => 'order-4', 'company_uuid' => 'company-1', 'driver_assigned_uuid' => 'driver-1', 'customer_uuid' => 'contact-alex', 'customer_type' => Contact::class, 'deleted_at' => '2026-12-02 00:00:00', 'created_at' => '2026-12-02 12:00:00']);
        covOrders_insert('orders', ['uuid' => 'order-5', 'company_uuid' => 'company-1', 'driver_assigned_uuid' => 'driver-1', 'customer_uuid' => 'someone', 'customer_type' => 'Fleetbase\\Models\\User', 'created_at' => '2026-11-30 10:00:00']);
        covOrders_insert('waypoints', ['uuid' => 'wp-1', 'payload_uuid' => 'payload-2', 'order' => 1, 'customer_uuid' => 'contact-sam', 'customer_type' => Contact::class]);
        covOrders_insert('waypoints', ['uuid' => 'wp-2', 'payload_uuid' => 'payload-2', 'order' => 0, 'customer_uuid' => 'vendor-bay', 'customer_type' => Vendor::class]);
        covOrders_insert('waypoints', ['uuid' => 'wp-3', 'payload_uuid' => 'payload-1', 'order' => 0, 'customer_uuid' => 'contact-gone', 'customer_type' => Contact::class]);
        covOrders_insert('waypoints', ['uuid' => 'wp-4', 'payload_uuid' => 'payload-1', 'order' => 1, 'customer_uuid' => 'user-1', 'customer_type' => 'Fleetbase\\Models\\User']);

        return Driver::where('uuid', 'driver-1')->first();
    }
}

if (!function_exists('covOrders_ncSearch')) {
    function covOrders_ncSearch(array $input, ?Driver $driver = null): array
    {
        $request = Request::create('/v1/navigator/customers', 'GET', $input);
        $request->attributes->set('fleetops.person_token', $driver !== null);
        $request->attributes->set('fleetops.token_driver', $driver ?: false);
        $response = (new NavigatorCustomerController())->search($request);

        return [$response->getStatusCode(), covOrders_apiBody($response)];
    }
}

test('without an organisation, or for a driver who may not create orders, nothing is listed', function () {
    $driver = covOrders_ncWorld(false);

    [$status, $body] = covOrders_ncSearch(['query' => 'sam'], $driver);
    expect($status)->toBe(403)
        ->and($body['error'])->toBe('Your organisation creates orders for you. Drivers can\'t create orders.');

    session(['company' => null]);
    expect(covOrders_ncSearch(['query' => 'sam']))->toBe([401, ['error' => 'No organisation.']]);
});

test('a query finds contacts and vendors by name, phone or email, by name, never a driver\'s own record', function () {
    $driver = covOrders_ncWorld();

    [$status, $body] = covOrders_ncSearch(['query' => 'SAM'], $driver);
    expect($status)->toBe(200)
        ->and($body['data'])->toBe([['id' => 'contact_sam', 'name' => 'Sam Smith', 'phone' => '+447700900111', 'email' => 'sam@example.test', 'kind' => 'contact', 'type' => 'customer']]);

    [, $body] = covOrders_ncSearch(['query' => 'smith']);
    expect(array_column($body['data'], 'id'))->toBe(['contact_sam', 'vendor_smiths'])
        ->and($body['data'][1])->toBe(['id' => 'vendor_smiths', 'name' => 'Smiths Hardware', 'phone' => '+441202000000', 'email' => 'shop@smiths.test', 'kind' => 'vendor']);

    // Found by phone, or by any part of the name.
    expect(array_column(covOrders_ncSearch(['query' => '1202'])[1]['data'], 'id'))->toBe(['vendor_smiths'])
        ->and(array_column(covOrders_ncSearch(['query' => '100'])[1]['data'], 'id'))->toBe(['contact_pct'])
        ->and(covOrders_ncSearch(['query' => 'jamie'])[1]['data'])->toBe([])
        // At most the limit, a-z by name across both.
        ->and(array_column(covOrders_ncSearch(['query' => 's', 'limit' => 50])[1]['data'], 'id'))->toBe([])
        ->and(array_column(covOrders_ncSearch(['query' => 'es', 'limit' => 2])[1]['data'], 'name'))->toHaveCount(2);

    $names  = array_column(covOrders_ncSearch(['query' => 'es', 'limit' => 20])[1]['data'], 'name');
    $sorted = $names;
    usort($sorted, fn ($a, $b) => strcmp(mb_strtolower($a), mb_strtolower($b)));
    expect($names)->toBe($sorted)->and($names)->toContain('Bay Supplies', 'alex Jones');
});

test('without a query a driver sees the customers of their latest orders, most recent first', function () {
    $driver = covOrders_ncWorld();

    [$status, $body] = covOrders_ncSearch(['query' => 'a'], $driver);
    expect($status)->toBe(200)
        // order-2 (created by the driver): its customer, then its waypoints' in order; then order-1's.
        ->and(array_column($body['data'], 'id'))->toBe(['vendor_bay', 'contact_sam', 'contact_alex'])
        ->and($body['data'][2])->toBe(['id' => 'contact_alex', 'name' => 'alex Jones', 'phone' => null, 'email' => null, 'kind' => 'contact', 'type' => null]);

    expect(array_column(covOrders_ncSearch(['limit' => 1], $driver)[1]['data'], 'id'))->toBe(['vendor_bay'])
        // Dispatch's key: no driver, no recent customers.
        ->and(covOrders_ncSearch([]))->toBe([200, ['data' => []]]);
});

test('a driver with no orders, or orders of no known customer, has no recent customers', function () {
    $driver = covOrders_ncWorld();
    covOrders_insert('drivers', ['uuid' => 'driver-new', 'public_id' => 'driver_new', 'company_uuid' => 'company-1', 'user_uuid' => 'user-driver']);
    covOrders_insert('drivers', ['uuid' => 'driver-odd', 'public_id' => 'driver_odd', 'company_uuid' => 'company-1', 'user_uuid' => 'user-driver']);
    covOrders_insert('orders', ['uuid' => 'order-odd', 'company_uuid' => 'company-1', 'driver_assigned_uuid' => 'driver-odd', 'customer_uuid' => 'someone', 'customer_type' => 'Fleetbase\\Models\\User']);

    expect(covOrders_ncSearch([], Driver::where('uuid', 'driver-new')->first()))->toBe([200, ['data' => []]])
        ->and(covOrders_ncSearch([], Driver::where('uuid', 'driver-odd')->first()))->toBe([200, ['data' => []]]);
});
