<?php

require_once __DIR__ . '/../Manifests/covManifestsHarness.php';

use Fleetbase\FleetOps\Http\Controllers\Api\v1\ServiceQuoteController;
use Fleetbase\FleetOps\Http\Requests\QueryServiceQuotesRequest;
use Fleetbase\FleetOps\Models\Place;
use Illuminate\Support\Carbon;

/**
 * Quotes asked for a payload by its public id, and for a pickup sent as an address rather
 * than the id of a place.
 */
beforeEach(function () {
    covManifests_Db::boot();
    Carbon::setTestNow('2026-08-05 09:00:00');
});

afterEach(function () {
    covManifests_Db::reset();
    Carbon::setTestNow();
});

if (!class_exists('covAssign_QuoteProbe')) {
    /** The quote endpoint, with the rates it finds and the places it makes answered here. */
    class covAssign_QuoteProbe extends ServiceQuoteController
    {
        public bool $recordPreliminary = false;

        public array $preliminary = [];

        public array $rateLookups = [];

        public array $placesMade = [];

        public array $matrices = [];

        public function queryFromPreliminary(QueryServiceQuotesRequest $request)
        {
            if ($this->recordPreliminary) {
                $this->preliminary[] = $request->input('payload');

                return 'preliminary';
            }

            return parent::queryFromPreliminary($request);
        }

        protected function getServicableServiceRates(iterable $waypoints, ?string $serviceType, mixed $currency, callable $callback): iterable
        {
            $this->rateLookups[] = collect($waypoints)->map(fn ($stop) => $stop->uuid)->values()->all();

            return [];
        }

        protected function createPlaceFromMixed(mixed $value): Place
        {
            $this->placesMade[] = $value;

            return tap(new Place(), fn (Place $place) => $place->setRawAttributes(['uuid' => 'made-' . count($this->placesMade), 'name' => data_get($value, 'name')], true));
        }

        protected function distanceMatrix(array $origins, iterable $destinations): mixed
        {
            $this->matrices[] = [array_map(fn ($stop) => $stop->uuid, $origins), collect($destinations)->map(fn ($stop) => $stop->uuid)->values()->all()];

            return (object) ['distance' => 4200, 'time' => 900];
        }

        protected function serviceQuoteResourceCollection(iterable $serviceQuotes)
        {
            return ['quotes' => collect($serviceQuotes)->values()->all()];
        }

        protected function generateServiceQuoteRequestId(): string
        {
            return 'request_test';
        }
    }

    function covAssign_quoteRequest(array $input): QueryServiceQuotesRequest
    {
        $request = new QueryServiceQuotesRequest($input);
        $request->setLaravelSession(app('session.store'));

        return $request;
    }
}

test('a payload asked for by its public id is quoted with its own stops', function () {
    covManifests_Db::place('a', 51.50, -0.12);
    covManifests_Db::place('b', 51.52, -0.12);
    covManifests_Db::order('o', [], ['public_id' => 'payload_quoteme', 'pickup_uuid' => 'a', 'dropoff_uuid' => 'b']);
    $probe = new covAssign_QuoteProbe();

    expect($probe->query(covAssign_quoteRequest(['payload' => 'payload_quoteme'])))->toBe(['quotes' => []])
        ->and($probe->rateLookups)->toBe([['a', 'b']])
        ->and($probe->preliminary)->toBe([]);

    // A public id that is no payload is quoted from what was sent.
    $probe->recordPreliminary = true;
    expect($probe->query(covAssign_quoteRequest(['payload' => 'payload_nowhere'])))->toBe('preliminary')
        ->and($probe->preliminary)->toBe(['payload_nowhere']);
});

test('a pickup sent as an address is made a place to quote from', function () {
    covManifests_Db::place('b', 51.52, -0.12, ['public_id' => 'place_dropoff']);
    $probe  = new covAssign_QuoteProbe();
    $pickup = ['name' => 'Depot', 'street1' => '1 Depot Way', 'location' => ['type' => 'Point', 'coordinates' => [-0.12, 51.5]]];

    $answer = $probe->query(covAssign_quoteRequest(['pickup' => $pickup, 'dropoff' => 'place_dropoff']));

    expect($answer)->toBe(['quotes' => []])
        ->and($probe->placesMade)->toBe([$pickup])
        ->and($probe->matrices)->toBe([[['made-1'], ['b']]])
        ->and($probe->rateLookups)->toBe([['made-1', 'b']]);
});
