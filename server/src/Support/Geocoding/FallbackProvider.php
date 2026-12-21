<?php

namespace Fleetbase\FleetOps\Support\Geocoding;

use Geocoder\Collection;
use Geocoder\Model\AddressCollection;
use Geocoder\Provider\Provider;
use Geocoder\Query\GeocodeQuery;
use Geocoder\Query\ReverseQuery;
use Illuminate\Support\Facades\Log;

/**
 * Asks each provider in turn and answers with the first one that finds
 * something. A provider that fails is logged and the next one is asked; when
 * every provider fails the last failure is thrown, so callers can still tell
 * a broken geocoder from an address nobody knows.
 */
class FallbackProvider implements Provider
{
    /** @var Provider[] */
    protected array $providers;

    public function __construct(Provider ...$providers)
    {
        $this->providers = $providers;
    }

    public function geocodeQuery(GeocodeQuery $query): Collection
    {
        return $this->first(fn (Provider $provider) => $provider->geocodeQuery($query));
    }

    public function reverseQuery(ReverseQuery $query): Collection
    {
        return $this->first(fn (Provider $provider) => $provider->reverseQuery($query));
    }

    public function getName(): string
    {
        return 'fallback';
    }

    /**
     * @return Provider[]
     */
    public function providers(): array
    {
        return $this->providers;
    }

    protected function first(\Closure $lookup): Collection
    {
        $failure   = null;
        $succeeded = false;

        foreach ($this->providers as $provider) {
            try {
                $results   = $lookup($provider);
                $succeeded = true;

                if (!$results->isEmpty()) {
                    return $results;
                }
            } catch (\Throwable $e) {
                $failure = $e;
                Log::warning('Geocoding provider failed, trying the next one: ' . $e->getMessage(), ['provider' => $provider->getName()]);
            }
        }

        if ($failure && !$succeeded) {
            throw $failure;
        }

        return new AddressCollection([]);
    }
}
