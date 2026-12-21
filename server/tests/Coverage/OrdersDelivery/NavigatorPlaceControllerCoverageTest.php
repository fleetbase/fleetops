<?php

require_once __DIR__ . '/covOrdersHarness.php';

use Fleetbase\FleetOps\Http\Controllers\Api\v1\NavigatorPlaceController;
use Fleetbase\FleetOps\Models\Contact;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\LaravelMysqlSpatial\Types\Point;
use Geocoder\Model\AddressCollection;
use Geocoder\Provider\GoogleMaps\Model\GoogleAddress;
use Illuminate\Http\Request;

if (!function_exists('covOrders_npPoint')) {
    /** [lng, lat] of a point stored as the harness stores it (srid, order, type, x, y). */
    function covOrders_npPoint($blob): ?array
    {
        if (!is_string($blob) || strlen($blob) < 25) {
            return null;
        }
        $pair = unpack('dx/dy', substr($blob, 9, 16));

        return [$pair['x'], $pair['y']];
    }
}

if (!function_exists('covOrders_npWorld')) {
    /**
     * Saved places of the organisation around Poole, some of them nobody may pick (a customer's,
     * another driver's, an order's), and a geocoder that answers with what the test gives it.
     */
    function covOrders_npWorld(array $geocoded = [], bool $google = true): object
    {
        $connection = covOrders_db();
        $pdo        = $connection->getPdo();
        $pdo->sqliteCreateFunction('ST_X', fn ($blob) => covOrders_npPoint($blob)[0] ?? null);
        $pdo->sqliteCreateFunction('ST_Y', fn ($blob) => covOrders_npPoint($blob)[1] ?? null);
        $pdo->sqliteCreateFunction('ST_Equals', fn ($a, $b) => (int) (covOrders_npPoint($a) !== null && covOrders_npPoint($a) === covOrders_npPoint($b)));
        $pdo->sqliteCreateFunction('st_distance_sphere', function ($a, $b) {
            [$a, $b] = [covOrders_npPoint($a), covOrders_npPoint($b)];
            if (!$a || !$b) {
                return null;
            }

            return hypot($a[0] - $b[0], $a[1] - $b[1]);
        });
        config(['services.google_maps.api_key' => $google ? 'key' : null]);
        $geocoder = new class($geocoded) {
            public array $asked = [];

            public function __construct(public array $results)
            {
            }

            public function geocodeQuery($query)
            {
                $this->asked[] = ['geocode', $query->getText()];

                return new AddressCollection($this->results);
            }

            public function reverseQuery($query)
            {
                $this->asked[] = ['reverse', $query->getCoordinates()->getLatitude()];

                return new AddressCollection($this->results);
            }
        };
        // No geocoder at all without Google: a bound one answers whether or not a key is set.
        $google ? app()->instance('fleetops.geocoder', $geocoder) : app()->forgetInstance('fleetops.geocoder');
        // A place made from a geocoder's address reads the shared lookup cache.
        app()->instance('redis', new class {
            public function connection(): self
            {
                return $this;
            }

            public function __call(string $method, array $arguments): mixed
            {
                return null;
            }
        });

        covOrders_insert('users', ['uuid' => 'user-driver', 'public_id' => 'user_driver', 'company_uuid' => 'company-1', 'name' => 'Jamie Driver', 'type' => 'driver']);
        covOrders_insert('drivers', ['uuid' => 'driver-1', 'public_id' => 'driver_one', 'company_uuid' => 'company-1', 'user_uuid' => 'user-driver']);
        $place = fn (string $id, string $name, ?Point $at, array $more = []) => covOrders_place(array_merge(['uuid' => $id, 'public_id' => 'place_' . $id, 'company_uuid' => 'company-1', 'name' => $name, 'street1' => $name . ' Road', 'location' => $at], $more));
        $place('depot', 'DEPOT', new Point(50.7150, -1.9870), ['street1' => '9 Depot Way']);
        $place('yard', 'Yard', new Point(50.7300, -1.9500));
        $place('nowhere', 'Nowhere', null);
        $place('home', 'Home', new Point(50.7151, -1.9871), ['owner_uuid' => 'contact-1', 'owner_type' => Contact::class]);
        $place('mine', 'My lunch spot', new Point(50.7160, -1.9880), ['owner_uuid' => 'driver-1', 'owner_type' => Driver::class]);
        $place('theirs', 'Their lunch spot', new Point(50.7161, -1.9881), ['owner_uuid' => 'driver-2', 'owner_type' => Driver::class]);
        $place('drop', 'Drop', new Point(50.7170, -1.9890));
        $place('stop', 'Stop', new Point(50.7180, -1.9900));
        $place('far', 'Far', new Point(51.5000, -0.1200), ['company_uuid' => 'company-2']);
        covOrders_insert('payloads', ['uuid' => 'payload-1', 'company_uuid' => 'company-1', 'dropoff_uuid' => 'drop']);
        covOrders_insert('waypoints', ['uuid' => 'waypoint-1', 'payload_uuid' => 'payload-1', 'place_uuid' => 'stop']);

        return (object) ['geocoder' => $geocoder, 'driver' => Driver::where('uuid', 'driver-1')->first()];
    }
}

if (!function_exists('covOrders_npAsk')) {
    function covOrders_npAsk(string $method, array $input, ?Driver $driver = null): array
    {
        $request = Request::create('/v1/navigator/places', 'GET', $input);
        $request->attributes->set('fleetops.person_token', $driver !== null);
        $request->attributes->set('fleetops.token_driver', $driver ?: false);
        app()->instance('request', $request);
        $response = (new NavigatorPlaceController())->{$method}($request);

        return [$response->getStatusCode(), covOrders_apiBody($response)];
    }
}

if (!function_exists('covOrders_npAddress')) {
    function covOrders_npAddress(array $parts): GoogleAddress
    {
        return GoogleAddress::createFromArray(array_merge(['locality' => 'Poole', 'country' => 'United Kingdom', 'countryCode' => 'GB'], $parts));
    }
}

test('nothing is searched without an organisation, a query or a point', function () {
    covOrders_npWorld([], false);

    session(['company' => null]);
    expect(covOrders_npAsk('search', ['query' => 'depot']))->toBe([401, ['error' => 'No organisation.']])
        ->and(covOrders_npAsk('reverse', ['near' => '50.7,-1.9']))->toBe([401, ['error' => 'No organisation.']]);

    session(['company' => 'company-1']);
    expect(covOrders_npAsk('search', ['query' => '   ']))->toBe([200, ['data' => [], 'geocoder' => null]])
        ->and(covOrders_npAsk('search', ['latitude' => 'north', 'longitude' => 2]))->toBe([200, ['data' => [], 'geocoder' => null]])
        ->and(covOrders_npAsk('search', ['near' => '95,10']))->toBe([200, ['data' => [], 'geocoder' => null]]);
});

test('near a point: the organisation\'s own places a driver may pick, nearest first, with distances', function () {
    $w = covOrders_npWorld([], false);

    [$status, $body] = covOrders_npAsk('search', ['near' => '50.7150, -1.9870'], $w->driver);
    expect($status)->toBe(200)
        ->and($body['geocoder'])->toBeNull()
        ->and(array_column($body['data'], 'id'))->toBe(['place_depot', 'place_mine', 'place_yard'])
        ->and($body['data'][0])->toBe(['id' => 'place_depot', 'name' => 'DEPOT', 'address' => '9 DEPOT WAY', 'latitude' => 50.715, 'longitude' => -1.987, 'distance_m' => 0, 'source' => 'saved'])
        ->and($body['data'][2]['distance_m'])->toBeGreaterThan(2000);

    // Dispatch's key: no driver's own places.
    [, $body] = covOrders_npAsk('search', ['latitude' => 50.7150, 'longitude' => -1.9870, 'limit' => 1]);
    expect(array_column($body['data'], 'id'))->toBe(['place_depot']);
});

test('by name: saved places first, then the geocoder\'s, the same spot once', function () {
    $w = covOrders_npWorld([
        covOrders_npAddress(['streetNumber' => '9', 'streetName' => 'Depot Way', 'latitude' => 50.71501, 'longitude' => -1.98701]),
        covOrders_npAddress(['streetNumber' => '1', 'streetName' => 'Depot Lane', 'latitude' => 50.7400, 'longitude' => -1.9000]),
    ]);

    [$status, $body] = covOrders_npAsk('search', ['query' => 'depot'], $w->driver);
    expect($status)->toBe(200)
        ->and($body['geocoder'])->toBe('custom')
        ->and(array_column($body['data'], 'source'))->toBe(['saved', 'geocoded'])
        ->and($body['data'][1]['id'])->toBeNull()
        ->and($body['data'][1]['distance_m'])->toBeNull()
        ->and($body['data'][1]['latitude'])->toBe(50.74)
        ->and($w->geocoder->asked[0])->toBe(['geocode', 'depot']);

    // A saved place with no point cannot be picked.
    [, $body] = covOrders_npAsk('search', ['query' => 'nowhere'], $w->driver);
    expect(array_column($body['data'], 'source'))->not->toContain('saved');

    // Too short a query for the geocoder.
    $w->geocoder->asked = [];
    [, $body]           = covOrders_npAsk('search', ['query' => 'de']);
    expect($w->geocoder->asked)->toBe([])
        ->and(array_column($body['data'], 'id'))->toBe(['place_depot']);
});

test('the addresses at a dropped pin, nearest first, without plus codes or repeats', function () {
    $w = covOrders_npWorld([
        covOrders_npAddress(['streetNumber' => '12', 'streetName' => 'Quay Street', 'latitude' => 50.7200, 'longitude' => -1.9870]),
        covOrders_npAddress(['streetNumber' => '3', 'streetName' => 'Quay Street', 'latitude' => 50.7152, 'longitude' => -1.9870]),
        covOrders_npAddress(['streetNumber' => '3', 'streetName' => 'Quay Street', 'latitude' => 50.7153, 'longitude' => -1.9870]),
        covOrders_npAddress(['streetName' => '7VR2+4Q', 'locality' => null, 'country' => null, 'countryCode' => null, 'latitude' => 50.7151, 'longitude' => -1.9870]),
        covOrders_npAddress(['streetName' => 'No point at all']),
    ]);

    expect(covOrders_npAsk('reverse', ['near' => 'here']))->toBe([422, ['error' => 'A latitude and longitude are needed.']]);

    [$status, $body] = covOrders_npAsk('reverse', ['latitude' => 50.7150, 'longitude' => -1.9870, 'limit' => 50]);
    expect($status)->toBe(200)
        ->and($body['geocoder'])->toBe('custom')
        ->and(array_column($body['data'], 'source'))->toBe(['geocoded', 'geocoded'])
        ->and($body['data'][0]['distance_m'])->toBeLessThan($body['data'][1]['distance_m'])
        ->and($body['data'][0]['address'])->toContain('3 QUAY STREET')
        ->and($w->geocoder->asked[0])->toBe(['reverse', 50.715]);

    // No geocoder: the pin is used as it is.
    $plain = covOrders_npWorld([], false);
    expect(covOrders_npAsk('reverse', ['near' => '50.715,-1.987']))->toBe([200, ['data' => [], 'geocoder' => null]]);
});
