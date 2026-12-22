<?php

/*
 * PageCounts::forCompany() and GET fleet-ops/page-counts: every page's count in one
 * query, cached per company, and only the pages the user may list.
 */

require_once __DIR__ . '/CovSampleDataHarness.php';

use Fleetbase\FleetOps\Http\Controllers\Internal\v1\PageCountController;
use Fleetbase\FleetOps\Support\PageCounts;
use Fleetbase\FleetOps\Support\SampleData;
use Illuminate\Support\Carbon;

if (!class_exists('covSampleData_PageTables')) {
    /** Builds the table of every counted model the manifest harness does not build. */
    class covSampleData_PageTables extends covManifests_Db
    {
        public static function build(): void
        {
            $schema = static::$connection->getSchemaBuilder();
            foreach (PageCounts::MODELS as [$class]) {
                $model = new $class();
                if (!$schema->hasTable($model->getTable())) {
                    static::createTableFor($schema, $model);
                }
            }
            // Trailers are the assets of their class.
            if (!$schema->hasColumn('assets', 'asset_class')) {
                $schema->table('assets', fn ($table) => $table->text('asset_class')->nullable());
            }
        }
    }
}

beforeEach(function () {
    covSampleData_Db::boot();
    covSampleData_PageTables::build();
    Carbon::setTestNow(Carbon::parse('2026-12-22 09:00:00'));
});

afterEach(function () {
    covManifests_Db::reset();
});

if (!function_exists('covSampleData_pageWorld')) {
    /**
     * company-1 with the sample fleet, a contact who is not a customer, a fleet, a part,
     * an order with nothing to route, and a deleted vehicle; company-2 with a vehicle.
     */
    function covSampleData_pageWorld(): void
    {
        SampleData::forCompany(covSampleData_Db::company())->add();
        covManifests_Db::insert('contacts', ['uuid' => 'contact-1', 'public_id' => 'contact_1', 'company_uuid' => 'company-1', 'name' => 'Pat Supplier', 'type' => 'contact']);
        covManifests_Db::insert('contacts', ['uuid' => 'contact-2', 'public_id' => 'contact_2', 'company_uuid' => 'company-1', 'name' => 'Untyped']);
        covManifests_Db::insert('fleets', ['uuid' => 'fleet-1', 'public_id' => 'fleet_1', 'company_uuid' => 'company-1', 'name' => 'North']);
        covManifests_Db::insert('parts', ['uuid' => 'part-1', 'public_id' => 'part_1', 'company_uuid' => 'company-1', 'name' => 'Brake pad']);
        covManifests_Db::insert('orders', ['uuid' => 'order-bare', 'public_id' => 'order_bare', 'company_uuid' => 'company-1', 'status' => 'created']);
        covManifests_Db::insert('vehicles', ['uuid' => 'vehicle-gone', 'public_id' => 'vehicle_gone', 'company_uuid' => 'company-1', 'deleted_at' => '2026-12-01 00:00:00']);
        covManifests_Db::insert('vehicles', ['uuid' => 'vehicle-other', 'public_id' => 'vehicle_other', 'company_uuid' => 'company-2']);
    }
}

test('every page\'s count is taken in one query, as the pages list them', function () {
    covSampleData_pageWorld();

    $counts = PageCounts::forCompany('company-1');

    expect(array_keys($counts))->toBe(array_keys(PageCounts::MODELS))
        ->and($counts)->toMatchArray([
            // The bare order has no route or tracking: the orders page does not list it.
            'order'        => 6,
            'order-config' => 1,
            'driver'       => 3,
            'vehicle'      => 3,
            'fleet'        => 1,
            'part'         => 1,
            // Customers apart from every other contact.
            'customer'     => 2,
            'contact'      => 2,
            'place'        => 7,
            'issue'        => 0,
            'device-event' => 0,
        ]);
});

test('a company\'s counts are reused until they are forgotten', function () {
    covSampleData_pageWorld();
    expect(PageCounts::forCompany('company-1')['fleet'])->toBe(1);

    covManifests_Db::insert('fleets', ['uuid' => 'fleet-2', 'public_id' => 'fleet_2', 'company_uuid' => 'company-1', 'name' => 'South']);
    expect(PageCounts::forCompany('company-1')['fleet'])->toBe(1);

    PageCounts::forget('company-1');
    expect(PageCounts::forCompany('company-1')['fleet'])->toBe(2);
});

test('with no organization there is nothing to count', function () {
    session(['company' => null, 'user' => null]);

    [$status, $body] = covSampleData_Db::out((new PageCountController())->index(covSampleData_Db::request(null)));

    expect($status)->toBe(200)
        ->and($body)->toBe(['counts' => [], 'ttl' => PageCounts::CACHE_TTL]);
});

test('an administrator is given every page\'s count of the session\'s organization', function () {
    covSampleData_pageWorld();
    covSampleData_Db::user('admin', ['type' => 'admin']);
    session(['company' => 'company-1', 'user' => 'admin']);

    [$status, $body] = covSampleData_Db::out((new PageCountController())->index(covSampleData_Db::request(null)));

    expect($status)->toBe(200)
        ->and($body['ttl'])->toBe(PageCounts::CACHE_TTL)
        ->and(array_keys($body['counts']))->toBe(array_keys(PageCounts::MODELS))
        ->and($body['counts']['order'])->toBe(6)
        ->and($body['counts']['customer'])->toBe(2);
});

test('the organization is the user\'s own when the session has none, and a page the user may not list has no count', function () {
    covSampleData_pageWorld();
    covSampleData_Db::user('member');
    $member = Fleetbase\Models\User::where('uuid', 'member')->first();
    // Nobody is signed in to the session: no page may be listed.
    session(['company' => null, 'user' => null]);

    [$status, $body] = covSampleData_Db::out((new PageCountController())->index(covSampleData_Db::request($member)));

    expect($status)->toBe(200)
        ->and($body)->toBe(['counts' => [], 'ttl' => PageCounts::CACHE_TTL]);
});
