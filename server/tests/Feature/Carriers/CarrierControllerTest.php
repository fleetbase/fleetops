<?php

require_once __DIR__ . '/../../Support/CarrierLab.php';

use Fleetbase\Carriers\CarrierException;
use Fleetbase\Carriers\Tracking;
use Fleetbase\Carriers\TrackingStatus;
use Fleetbase\FleetOps\Http\Controllers\Internal\v1\CarrierController;
use Fleetbase\FleetOps\Models\CarrierBooking;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Support\CarrierDispatch;
use Fleetbase\Models\CarrierAccount;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/*
 * The carrier endpoints, as the console calls them. Orders are found by the
 * controller itself, so the payload it reads is seeded in the database.
 */
function fleetopsCarrierSeededOrder(): void
{
    $db = Illuminate\Support\Facades\DB::connection();
    foreach (['payloads' => ['uuid', 'public_id', 'company_uuid', 'pickup_uuid', 'dropoff_uuid', 'current_waypoint_uuid', 'meta', 'type'], 'places' => ['uuid', 'public_id', 'company_uuid', 'name', 'street1', 'street2', 'city', 'province', 'postal_code', 'country', 'phone', 'location', 'meta'], 'waypoints' => ['uuid', 'public_id', 'company_uuid', 'payload_uuid', 'place_uuid', 'tracking_number_uuid', 'order', 'type'], 'entities' => ['uuid', 'public_id', 'company_uuid', 'payload_uuid', 'name', 'weight', 'weight_unit']] as $table => $columns) {
        $db->getSchemaBuilder()->create($table, function ($blueprint) use ($columns) {
            $blueprint->increments('id');
            foreach ($columns as $column) {
                $blueprint->string($column)->nullable();
            }
            $blueprint->timestamps();
            $blueprint->timestamp('deleted_at')->nullable();
        });
    }
    $db->table('places')->insert([['uuid' => 'place-a', 'company_uuid' => 'company-1', 'public_id' => 'place_a', 'name' => 'Depot', 'street1' => '1 Depot Road', 'country' => 'SG'], ['uuid' => 'place-b', 'company_uuid' => 'company-1', 'public_id' => 'place_b', 'name' => 'Customer', 'street1' => '12 Duxton Road', 'country' => 'SG']]);
    $db->table('payloads')->insert(['uuid' => 'payload-1', 'company_uuid' => 'company-1', 'pickup_uuid' => 'place-a', 'dropoff_uuid' => 'place-b']);
    $db->table('orders')->insert([
        ['uuid' => 'order-1', 'public_id' => 'order_20431', 'company_uuid' => 'company-1', 'payload_uuid' => 'payload-1', 'status' => 'created'],
        ['uuid' => 'order-2', 'public_id' => 'order_other', 'company_uuid' => 'company-2', 'payload_uuid' => 'payload-1', 'status' => 'created'],
    ]);
    // a courier that needs no point on the map, so that places without the spatial column will do
    FleetOpsFakeCourier::$kind = Fleetbase\Carriers\CarrierProfile::PARCEL;
}

function fleetopsCarrierJson($response): array
{
    return [$response->getStatusCode(), $response->getData(true)];
}

beforeEach(function () {
    fleetopsCarrierBoot();
    fleetopsCarrierSeededOrder();
    $this->controller = new CarrierController();
});
afterEach(fn () => Carbon::setTestNow());

test('accounts are connected, changed, tested and removed from the Carriers page', function () {
    [$status, $made] = fleetopsCarrierJson($this->controller->saveAccount(new Request(['account' => ['carrier' => 'fakecourier', 'name' => 'Main', 'fleetops' => ['is_on' => true, 'markup_percent' => '20', 'markup_min' => 300.4]]])));
    $id              = $made['account']['id'];
    expect($status)->toBe(200)->and($made['account']['name'])->toBe('Main')->and($made['account']['status'])->toBe('connected')->and($made['account']['fleetops'])->toBe(['is_on' => true, 'markup_percent' => 20, 'markup_min' => 300])->and($made['account']['is_usable'])->toBeTrue();

    // the form may come unwrapped; switching it off for Fleet-Ops leaves the account itself on
    [, $changed] = fleetopsCarrierJson($this->controller->saveAccount(new Request(['fleetops' => ['is_on' => false], 'modules' => ['pallet' => ['is_on' => false]]]), $id));
    expect($changed['account']['fleetops']['is_on'])->toBeFalse()->and($changed['account']['is_enabled'])->toBeTrue()->and($changed['account']['is_usable'])->toBeFalse()->and((array) $changed['account']['modules'])->not->toHaveKey('pallet');
    [, $plain] = fleetopsCarrierJson($this->controller->saveAccount(new Request(['name' => 'Renamed']), $id));
    expect($plain['account']['name'])->toBe('Renamed')->and($plain['account']['fleetops']['markup_percent'])->toBe(20);

    expect(fleetopsCarrierJson($this->controller->saveAccount(new Request(['fleetops' => ['markup_percent' => 'lots']]), $id)))->toBe([400, ['errors' => ['The markup is a percentage from 0 to 1000.']]])
        ->and(fleetopsCarrierJson($this->controller->saveAccount(new Request(['fleetops' => ['markup_min' => -1]]), $id)))->toBe([400, ['errors' => ['The least to add is an amount of 0 or more.']]])
        ->and(fleetopsCarrierJson($this->controller->saveAccount(new Request(['carrier' => 'nobody'])))[0])->toBe(400)
        ->and(fleetopsCarrierJson($this->controller->saveAccount(new Request(['name' => 'x']), 'missing')))->toBe([404, ['errors' => ['That is not here any more.']]]);

    [, $page] = fleetopsCarrierJson($this->controller->index());
    expect($page['accounts'])->toHaveCount(1)->and($page['carriers'][0]['key'])->toBe('fakecourier');
    [, $tested] = fleetopsCarrierJson($this->controller->testAccount($id));
    expect($tested['account']['status'])->toBe('connected');
    expect(fleetopsCarrierJson($this->controller->removeAccount($id)))->toBe([200, ['status' => 'ok']])->and(CarrierAccount::count())->toBe(0);
});

test('an order is quoted, booked, followed and called off through the endpoints', function () {
    $account = fleetopsCarrierAccount(['modules' => ['fleet-ops' => ['markup_percent' => 20]]]);

    [$status, $quoted] = fleetopsCarrierJson($this->controller->quotes('order_20431'));
    expect($status)->toBe(200)->and($quoted['offers'][0]['rates'][0]['customer_price'])->toBe(2376);
    expect(fleetopsCarrierJson($this->controller->quotes('order_other'))[0])->toBe(404);

    [, $booked] = fleetopsCarrierJson($this->controller->book(new Request(['account' => $account->public_id, 'rate' => $quoted['offers'][0]['rates'][0]]), 'order-1'));
    expect($booked['booking']['reference'])->toBe('LM-88213046')->and($booked['booking']['is_open'])->toBeTrue()
        ->and(fleetopsCarrierJson($this->controller->book(new Request(['account' => $account->public_id]), 'order-1')))->toBe([400, ['errors' => ['The order is with Fake Courier already. Cancel that booking first.']]])
        ->and(Order::where('uuid', 'order-1')->first()->carrierBookings()->count())->toBe(1);

    [, $of] = fleetopsCarrierJson($this->controller->forOrder('order_20431'));
    expect($of['bookings'])->toHaveCount(1);
    $id = $booked['booking']['id'];
    [, $asked] = fleetopsCarrierJson($this->controller->refresh($id));
    expect($asked['booking']['status'])->toBe('in_transit');

    // the carrier's driver is on the map once it says where it is
    expect(fleetopsCarrierJson($this->controller->positions())[1]['positions'])->toBe([]);
    CarrierDispatch::heard('fakecourier', 'company-1', new Tracking(TrackingStatus::IN_TRANSIT, reference: 'LM-88213046', position: ['lat' => 1.31, 'lng' => 103.84]));
    [, $map] = fleetopsCarrierJson($this->controller->positions());
    expect($map['positions'])->toHaveCount(1)->and($map['positions'][0]['order'])->toBe('order_20431')->and($map['positions'][0]['position']['lat'])->toBe(1.31);

    [, $list] = fleetopsCarrierJson($this->controller->bookings(new Request(['status' => 'open', 'ignored' => 1])));
    expect($list['bookings'])->toHaveCount(1)->and($list['summary']['out_now'])->toBe(1);

    FleetOpsFakeCourier::$cancels = CarrierException::refused('Too late.');
    expect(fleetopsCarrierJson($this->controller->cancel(new Request(), $id)))->toBe([400, ['errors' => ['Too late.']]]);
    FleetOpsFakeCourier::$cancels = null;
    [, $off] = fleetopsCarrierJson($this->controller->cancel(new Request(['reason' => 'Wrong address']), $id));
    expect($off['booking']['status'])->toBe('cancelled')->and($off['booking']['status_note'])->toBe('Wrong address')
        ->and(fleetopsCarrierJson($this->controller->cancel(new Request(), 'missing'))[0])->toBe(404);

    // an order that is still being written is quoted from the places it names, and booked later at today's price
    [, $draft] = fleetopsCarrierJson($this->controller->draftQuotes(new Request(['order' => ['pickup' => 'place-a', 'dropoff' => 'place_b', 'waypoints' => ['place-b', 'nowhere', 7], 'entities' => [['name' => 'Carton', 'weight' => 2, 'uuid' => 'ignored'], 'junk'], 'scheduled_at' => '2026-12-21 15:00:00', 'pod_required' => 1]])));
    expect($draft['offers'][0]['rates'][0]['amount'])->toBe(1980)->and(FleetOpsFakeCourier::$asked->number)->toBe('draft')->and(count(FleetOpsFakeCourier::$asked->dropoffs()))->toBe(2)
        ->and(FleetOpsFakeCourier::$asked->parcels[0]->description)->toBe('Carton')->and(FleetOpsFakeCourier::$asked->parcels[0]->weight)->toBe(2.0)->and(FleetOpsFakeCourier::$asked->proof)->toBe('signature')
        ->and(fleetopsCarrierJson($this->controller->draftQuotes(new Request()))[0])->toBe(400);

    [$status, $dearer] = fleetopsCarrierJson($this->controller->book(new Request(['account' => $account->public_id, 'service' => 'car', 'seen' => 1500]), 'order-1'));
    expect($status)->toBe(409)->and($dearer['price_changed'])->toBeTrue()->and($dearer['seen'])->toBe(1500)->and($dearer['offer']['rates'][0]['amount'])->toBe(1980)->and($dearer['errors'][0])->toBe('Fake Courier’s price changed. Nothing was booked.')
        ->and(fleetopsCarrierJson($this->controller->book(new Request(['account' => $account->public_id, 'service' => 'lorry']), 'order-1'))[1]['errors'][0])->toContain('no longer offers that service');
    FleetOpsFakeCourier::$rates = [];
    expect(fleetopsCarrierJson($this->controller->book(new Request(['account' => $account->public_id, 'service' => 'car']), 'order-1'))[1]['errors'][0])->toBe('Fake Courier has no service for this order.');
    FleetOpsFakeCourier::$rates = [new Fleetbase\Carriers\Rate('car', 'Car', 1980, 'SGD')];
    $off                        = fleetopsCarrierAccount(['name' => 'Off', 'modules' => ['fleet-ops' => ['is_on' => false]]]);
    expect(fleetopsCarrierJson($this->controller->book(new Request(['account' => $off->public_id, 'service' => 'car']), 'order-1'))[1]['errors'][0])->toBe('Off is not switched on for Fleet-Ops.');
    FleetOpsFakeCourier::$books = new Fleetbase\Carriers\Booking('LM-9');
    [, $again]                  = fleetopsCarrierJson($this->controller->book(new Request(['account' => $account->public_id, 'service' => 'car', 'seen' => 1980]), 'order-1'));
    expect($again['booking']['reference'])->toBe('LM-9');

    // with the tables gone the map simply has nobody on it
    Illuminate\Support\Facades\Schema::drop('carrier_bookings');
    CarrierDispatch::flush();
    expect(fleetopsCarrierJson($this->controller->positions())[1]['positions'])->toBe([]);
});
