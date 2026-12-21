<?php

if (!function_exists('Fleetbase\Traits\config')) {
    eval('namespace Fleetbase\Traits; function config($key = null, $default = null) { return $key === "api.cache.enabled" ? false : $default; }');
}

if (!function_exists('Fleetbase\Models\config')) {
    eval('namespace Fleetbase\Models; function config($key = null, $default = null) { return $key === "fleetbase.connection.db" ? "mysql" : $default; }');
}

if (!class_exists('Fleetbase\Http\Requests\Internal\BulkDeleteRequest', false)) {
    eval('namespace Fleetbase\Http\Requests\Internal; class BulkDeleteRequest extends \Illuminate\Http\Request {}');
}

use Fleetbase\FleetOps\Http\Controllers\Internal\v1\FleetOpsLookupController;
use Fleetbase\FleetOps\Http\Controllers\Internal\v1\GeocoderController;
use Fleetbase\FleetOps\Models\Contact;
use Fleetbase\FleetOps\Models\Vendor;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

if (!method_exists(Request::class, 'or')) {
    Request::macro('or', function (array $keys, mixed $default = null) {
        foreach ($keys as $key) {
            if ($this->has($key)) {
                return $this->input($key);
            }
        }

        return $default;
    });
}

class FleetOpsGeocoderControllerProbe extends GeocoderController
{
    public Collection $forwardResults;
    public Collection $reverseResults;
    public array $forwardCalls  = [];
    public array $reverseCalls  = [];
    public array $createdPlaces = [];

    public function __construct()
    {
        $this->forwardResults = collect();
        $this->reverseResults = collect();
    }

    protected function reverseGeocode(float $latitude, float $longitude)
    {
        $this->reverseCalls[] = [$latitude, $longitude];

        return $this->reverseResults;
    }

    protected function forwardGeocode(string $query)
    {
        $this->forwardCalls[] = $query;

        return $this->forwardResults;
    }

    protected function placeFromGoogleAddress($googleAddress)
    {
        $place = [
            'address' => $googleAddress->address,
            'source'  => $googleAddress->source,
        ];
        $this->createdPlaces[] = $place;

        return $place;
    }
}

// Keeps the real forward/reverse lookups so they run against whatever
// geocoder Geocoding resolves, mapping each address to its display string
class FleetOpsGeocoderControllerLookupProbe extends GeocoderController
{
    public function __construct()
    {
    }

    protected function placeFromGoogleAddress($googleAddress)
    {
        return ['street' => $googleAddress->getStreetName()];
    }
}

class FleetOpsLookupControllerProbe extends FleetOpsLookupController
{
    public Collection $contacts;
    public Collection $vendors;
    public array $calls = [];

    public function __construct()
    {
        $this->contacts = collect();
        $this->vendors  = collect();
    }

    protected function searchContacts(?string $query, int|string $limit)
    {
        $this->calls[] = ['contacts', $query, $limit];

        return $this->contacts;
    }

    protected function searchVendors(?string $query, int|string $limit)
    {
        $this->calls[] = ['vendors', $query, $limit];

        return $this->vendors;
    }
}

function fleetopsLookupContact(string $name): Contact
{
    $contact = new class extends Contact {
        public function toArray(): array
        {
            return $this->getAttributes();
        }
    };
    $contact->setRawAttributes(['uuid' => strtolower(str_replace(' ', '-', $name)), 'name' => $name], true);

    return $contact;
}

function fleetopsLookupVendor(string $name): Vendor
{
    $vendor = new class extends Vendor {
        public function toArray(): array
        {
            return $this->getAttributes();
        }
    };
    $vendor->setRawAttributes(['uuid' => strtolower(str_replace(' ', '-', $name)), 'name' => $name], true);

    return $vendor;
}

test('geocoder controller handles invalid empty single and multiple reverse geocode responses', function () {
    $controller = new FleetOpsGeocoderControllerProbe();

    $invalid = $controller->reverse(new Request(['coordinates' => 'not-coordinates']));
    $empty   = $controller->reverse(new Request(['coordinates' => [1.3, 103.8]]));

    $controller->reverseResults = collect([
        (object) ['address' => 'One Way', 'source' => 'reverse-a'],
        (object) ['address' => 'Two Way', 'source' => 'reverse-b'],
    ]);

    $single = $controller->reverse(new Request(['coordinates' => [1.3, 103.8], 'single' => true]));
    $many   = $controller->reverse(new Request(['coordinates' => [1.3, 103.8]]));

    // Unusable coordinates are rejected outright. They must not fall through to
    // a Point(0, 0) and reverse-geocode Null Island, so no lookup is attempted
    expect($invalid->getData(true))->toBe(['error' => 'Invalid coordinates provided.'])
        ->and($empty->getData(true))->toBe([])
        ->and($single->getData(true))->toBe(['address' => 'One Way', 'source' => 'reverse-a'])
        ->and($many->getData(true))->toBe([
            ['address' => 'One Way', 'source' => 'reverse-a'],
            ['address' => 'Two Way', 'source' => 'reverse-b'],
        ])
        ->and($controller->reverseCalls)->toBe([
            [1.3, 103.8],
            [1.3, 103.8],
            [1.3, 103.8],
        ]);
});

test('geocoder controller handles forward geocode array delegation and result shapes', function () {
    $controller                 = new FleetOpsGeocoderControllerProbe();
    $controller->forwardResults = collect([
        (object) ['address' => 'Forward One', 'source' => 'forward-a'],
        (object) ['address' => 'Forward Two', 'source' => 'forward-b'],
    ]);
    $controller->reverseResults = collect([
        (object) ['address' => 'Reverse One', 'source' => 'reverse-a'],
    ]);

    $single    = $controller->geocode(new Request(['query' => 'depot', 'single' => true]));
    $many      = $controller->geocode(new Request(['query' => 'depot']));
    $delegated = $controller->geocode(new Request(['query' => [1.3, 103.8], 'single' => true]));

    $emptyController = new FleetOpsGeocoderControllerProbe();
    $empty           = $emptyController->geocode(new Request(['query' => 'missing']));

    expect($single->getData(true))->toBe(['address' => 'Forward One', 'source' => 'forward-a'])
        ->and($many->getData(true))->toBe([
            ['address' => 'Forward One', 'source' => 'forward-a'],
            ['address' => 'Forward Two', 'source' => 'forward-b'],
        ])
        ->and($delegated->getData(true))->toBe(['address' => 'Reverse One', 'source' => 'reverse-a'])
        ->and($empty->getData(true))->toBe([])
        ->and($controller->forwardCalls)->toBe(['depot', 'depot']);
});

test('geocoder controller resolves lookups through the fleet ops geocoder rather than the facade', function () {
    $geocoder = new class {
        public array $queries = [];

        public function geocodeQuery($query)
        {
            $this->queries[] = $query;

            return new Geocoder\Model\AddressCollection([
                Geocoder\Model\Address::createFromArray(['providedBy' => 'google', 'streetName' => 'улица Зенкова', 'latitude' => 43.2551875, 'longitude' => 76.9567153]),
            ]);
        }

        public function reverseQuery($query)
        {
            $this->queries[] = $query;

            return new Geocoder\Model\AddressCollection([
                Geocoder\Model\Address::createFromArray(['providedBy' => 'google', 'streetName' => 'Reverse Way', 'latitude' => 1.3, 'longitude' => 103.8]),
            ]);
        }
    };
    app()->instance('fleetops.geocoder', $geocoder);

    // A facade-bound geocoder must not be consulted: it is the one built
    // before the settings-backed API key is available
    app()->instance('geocoder', new class {
        public function __call($method, $arguments)
        {
            throw new RuntimeException('geocoder facade should not be used');
        }
    });
    Geocoder\Laravel\Facades\Geocoder::clearResolvedInstance('geocoder');

    try {
        $controller = new FleetOpsGeocoderControllerLookupProbe();
        $forward    = $controller->geocode(new Request(['query' => 'зенкова 21 алматы', 'single' => true]));
        $reverse    = $controller->reverse(new Request(['coordinates' => '1.3,103.8']));
    } finally {
        app()->forgetInstance('fleetops.geocoder');
        app()->forgetInstance('geocoder');
        Geocoder\Laravel\Facades\Geocoder::clearResolvedInstance('geocoder');
    }

    expect($forward->getData(true))->toBe(['street' => 'улица Зенкова'])
        ->and($reverse->getData(true))->toBe([['street' => 'Reverse Way']])
        ->and($geocoder->queries[0])->toBeInstanceOf(Geocoder\Query\GeocodeQuery::class)
        ->and($geocoder->queries[0]->getText())->toBe('зенкова 21 алматы')
        ->and($geocoder->queries[1])->toBeInstanceOf(Geocoder\Query\ReverseQuery::class)
        ->and($geocoder->queries[1]->getCoordinates()->getLatitude())->toBe(1.3)
        ->and($geocoder->queries[1]->getCoordinates()->getLongitude())->toBe(103.8);
});

test('fleet ops lookup controller merges polymorphic contact and vendor facilitators', function () {
    session(['company' => 'company-uuid']);

    $controller           = new FleetOpsLookupControllerProbe();
    $controller->contacts = collect([fleetopsLookupContact('Beta Contact')]);
    $controller->vendors  = collect([fleetopsLookupVendor('Alpha Vendor')]);

    $response = $controller->polymorphs(Request::create('/int/v1/fleet-ops/facilitators', 'GET', [
        'q'     => 'vendor',
        'limit' => 7,
    ]));

    $data = $response->getData(true);

    expect($data['facilitators'])->toHaveCount(2)
        ->and($data['facilitators'][0])->toMatchArray([
            'uuid' => 'alpha-vendor',
            'name' => 'Alpha Vendor',
            'type' => 'facilitator',
        ])
        ->and($data['facilitators'][1])->toMatchArray([
            'uuid' => 'beta-contact',
            'name' => 'Beta Contact',
            'type' => 'facilitator',
        ])
        ->and($data['facilitators'][0]['facilitator_type'])->toContain('lookupandgeocodercontrollercontractstest')
        ->and($data['facilitators'][1]['facilitator_type'])->toContain('lookupandgeocodercontrollercontractstest')
        ->and($controller->calls)->toBe([
            ['contacts', 'vendor', 7],
            ['vendors', 'vendor', 7],
        ]);
});
