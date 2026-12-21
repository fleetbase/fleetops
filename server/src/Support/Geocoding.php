<?php

namespace Fleetbase\FleetOps\Support;

use Fleetbase\FleetOps\Models\Place;
use Fleetbase\FleetOps\Support\Geocoding\FallbackProvider;
use Fleetbase\FleetOps\Support\Geocoding\GeocoderProviderDescriptor;
use Fleetbase\FleetOps\Support\Geocoding\GeocoderProviderRegistry;
use Fleetbase\FleetOps\Support\Geocoding\GeocoderSettings;
use Geocoder\Provider\GoogleMapsPlaces\GoogleMapsPlaces;
use Geocoder\Provider\Provider;
use Geocoder\Query\GeocodeQuery;
use Geocoder\Query\ReverseQuery;
use Geocoder\StatefulGeocoder;
use GuzzleHttp\Client;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Class Geocoding.
 *
 * Geocoding through the provider the system administrator chose (Admin ->
 * Platform -> Maps and routing): Google Maps unless another registered
 * provider is selected. See GeocoderProviderRegistry for how an extension
 * adds one.
 */
class Geocoding
{
    /**
     * Search radius in meters.
     */
    public const SEARCH_RADIUS = 2000;

    /**
     * Geocode a search query to get places.
     *
     * @param string     $searchQuery the query to search for
     * @param float|null $latitude    optional latitude for location-based search
     * @param float|null $longitude   optional longitude for location-based search
     *
     * @return Collection a collection of places
     *
     * @throws \Exception
     */
    public static function geocode(string $searchQuery, $latitude = null, $longitude = null): Collection
    {
        $geocoder = static::makeGeocoder();

        try {
            if ($latitude && $longitude) {
                $geoResults = $geocoder->geocodeQuery(
                    GeocodeQuery::create($searchQuery)
                        ->withData('mode', GoogleMapsPlaces::GEOCODE_MODE_SEARCH)
                        ->withData('location', "$latitude, $longitude")
                        ->withData('radius', self::SEARCH_RADIUS)
                );
            } else {
                $geoResults = $geocoder->geocodeQuery(
                    GeocodeQuery::create($searchQuery)
                        ->withData('mode', GoogleMapsPlaces::GEOCODE_MODE_SEARCH)
                );
            }

            return collect($geoResults->all())->map(
                function ($address) {
                    return static::makePlaceFromAddress($address);
                }
            )->values();
        } catch (\Exception $e) {
            // Handle exceptions here or re-throw them to be handled elsewhere
            throw $e;
        }

        return collect();
    }

    /**
     * Perform a reverse geocoding query based on a search query and coordinates.
     *
     * @param string $searchQuery the query to search for
     * @param float  $latitude    latitude of the location
     * @param float  $longitude   longitude of the location
     *
     * @return Collection a collection of places
     *
     * @throws \Exception
     */
    public static function reverseFromQuery(string $searchQuery, $latitude, $longitude): Collection
    {
        if (empty($searchQuery)) {
            return collect();
        }

        if (empty($latitude) && empty($longitude)) {
            return collect();
        }

        $geocoder = static::makeGeocoder();

        try {
            $geoResults = $geocoder->reverseQuery(
                ReverseQuery::fromCoordinates($latitude, $longitude)
                    ->withData('mode', GoogleMapsPlaces::GEOCODE_MODE_NEARBY)
                    ->withData('keyword', $searchQuery)
                    ->withData('radius', self::SEARCH_RADIUS)
            );

            return collect($geoResults->all())->map(
                function ($address) {
                    return static::makePlaceFromAddress($address);
                }
            )->values();
        } catch (\Exception $e) {
            // Handle exceptions here or re-throw them to be handled elsewhere
            throw $e;
        }

        return collect();
    }

    /**
     * Perform a reverse geocoding query based on coordinates.
     *
     * @param float       $latitude    latitude of the location
     * @param float       $longitude   longitude of the location
     * @param string|null $searchQuery optional query to refine the search
     *
     * @return Collection a collection of places
     *
     * @throws \Exception
     */
    public static function reverseFromCoordinates($latitude, $longitude, ?string $searchQuery = null): Collection
    {
        if (empty($latitude) && empty($longitude)) {
            return collect();
        }

        $geocoder = static::makeGeocoder();

        try {
            if ($searchQuery) {
                $geoResults = $geocoder->reverseQuery(
                    ReverseQuery::fromCoordinates($latitude, $longitude)
                        ->withData('mode', GoogleMapsPlaces::GEOCODE_MODE_NEARBY)
                        ->withData('keyword', $searchQuery)
                        ->withData('radius', self::SEARCH_RADIUS)
                );
            } else {
                $geoResults = $geocoder->reverseQuery(
                    ReverseQuery::fromCoordinates($latitude, $longitude)
                        ->withData('mode', GoogleMapsPlaces::GEOCODE_MODE_NEARBY)
                        ->withData('radius', self::SEARCH_RADIUS)
                );
            }

            return collect($geoResults->all())->map(
                function ($address) {
                    return static::makePlaceFromAddress($address);
                }
            )->values();
        } catch (\Exception $e) {
            // Handle exceptions here or re-throw them to be handled elsewhere
            throw $e;
        }

        return collect();
    }

    /**
     * Locate places based on a search query and coordinates.
     *
     * @param string $searchQuery the query to search for
     * @param float  $latitude    latitude of the location
     * @param float  $longitude   longitude of the location
     *
     * @return Collection a unique collection of places
     *
     * @throws \Exception
     */
    public static function locate(string $searchQuery, $latitude, $longitude): Collection
    {
        try {
            $reverseQueryResults = static::reverseFromCoordinates($latitude, $longitude, $searchQuery);
            $geodingQueryResults = static::geocode($searchQuery, $latitude, $longitude);
        } catch (\Exception $e) {
            // Handle exceptions here or re-throw them to be handled elsewhere
            throw $e;
        }

        return $reverseQueryResults->merge($geodingQueryResults)->unique('street1');
    }

    /**
     * Query places based on a search query and coordinates.
     *
     * @param string $searchQuery the query to search for
     * @param float  $latitude    latitude of the location
     * @param float  $longitude   longitude of the location
     *
     * @return Collection A unique collection
     *
     * @throws \Exception
     */
    public static function query(string $searchQuery, $latitude, $longitude): Collection
    {
        try {
            $reverseQueryResults = static::reverseFromQuery($searchQuery, $latitude, $longitude);
            $geodingQueryResults = static::geocode($searchQuery, $latitude, $longitude);
        } catch (\Exception $e) {
            // Handle exceptions here or re-throw them to be handled elsewhere
            throw $e;
        }

        return $reverseQueryResults->merge($geodingQueryResults)->unique('street1');
    }

    /**
     * Whether a Google Maps API key is set, for behaviour that only Google
     * offers. Use canGeocode() to ask whether addresses can be looked up at all.
     */
    public static function canGoogleGeocode(): bool
    {
        return Utils::notEmpty(config('services.google_maps.api_key'));
    }

    /**
     * The Google Maps API key from the core services settings, else the
     * environment.
     */
    public static function googleApiKey(): ?string
    {
        return config('services.google_maps.api_key', env('GOOGLE_MAPS_API_KEY'));
    }

    /**
     * Whether a geocoder is ready to answer: one bound as `fleetops.geocoder`,
     * the provider the administrator chose, or Google with an API key.
     * With a capability (`forward`, `reverse` or `nearby`), whether it can
     * answer that kind of lookup.
     */
    public static function canGeocode(?string $capability = null): bool
    {
        if (app()->bound('fleetops.geocoder')) {
            return true;
        }

        foreach (static::activeProviders() as $descriptor) {
            if ($capability === null || $descriptor->supports($capability)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the geocoder in use answers this kind of lookup: `forward` (an
     * address to a point), `reverse` (a point to an address) or `nearby` (a
     * keyword around a point).
     */
    public static function supports(string $capability): bool
    {
        return static::canGeocode($capability);
    }

    /**
     * The key of the provider that answers lookups, `custom` for a geocoder
     * bound as `fleetops.geocoder`, or null when none is ready.
     */
    public static function providerName(): ?string
    {
        if (app()->bound('fleetops.geocoder')) {
            return 'custom';
        }

        return (static::activeProviders()[0] ?? null)?->key;
    }

    /**
     * The providers that answer lookups, in the order they are asked: the one
     * the administrator chose, then Google when it is the fallback and has an
     * API key. A chosen provider that is not registered, not installed or not
     * configured is replaced by Google.
     *
     * @return GeocoderProviderDescriptor[]
     */
    protected static function activeProviders(bool $logProblems = false): array
    {
        $registry = static::registry();
        $settings = GeocoderSettings::settings();
        $google   = $registry->findByKey(GeocoderProviderRegistry::GOOGLE);
        $chosen   = $registry->findByKey($settings['provider']);
        $problem  = null;

        if (!$chosen) {
            $problem = 'is not registered';
        } elseif (!$chosen->isAvailable()) {
            $problem = 'is not installed';
        } elseif ($chosen !== $google && !$chosen->isConfigured(GeocoderSettings::providerSettings($chosen))) {
            $problem = 'is missing required settings';
        }

        if ($problem !== null) {
            if ($logProblems) {
                Log::warning("The geocoding provider '{$settings['provider']}' {$problem}; using Google Maps instead.");
            }

            $chosen = $google;
        }

        $providers = [$chosen];
        if ($chosen !== $google && $settings['google_fallback']) {
            $providers[] = $google;
        }

        return array_values(array_filter($providers, fn ($descriptor) => $descriptor && ($descriptor !== $google || $descriptor->isConfigured())));
    }

    protected static function registry(): GeocoderProviderRegistry
    {
        return app(GeocoderProviderRegistry::class);
    }

    /**
     * The language geocoding results are returned in — Google's `language`
     * parameter, e.g. `en`, `ru`, `es`.
     */
    public static function getLocale(): string
    {
        // `?:` rather than a config() default: the settings table stores this
        // key, so it exists-but-empty on installs that never filled it in, and
        // config()'s default only applies when the key is absent entirely.
        return config('services.google_maps.locale') ?: env('GOOGLE_MAPS_LOCALE', 'en');
    }

    /**
     * The region requests are biased towards — Google's `region` parameter.
     * This is a ccTLD (`us`, `ru`, `sg`), not a language code, and is a
     * separate concern from the locale above.
     */
    public static function getRegion(): ?string
    {
        return config('services.google_maps.region') ?: env('GOOGLE_MAPS_REGION', 'us');
    }

    /**
     * The configured geocoder (the administrator's provider, or Google Maps
     * with the settings-backed API key, region and locale) for callers that
     * need raw address results rather than places.
     */
    public static function geocoder(): object
    {
        return static::makeGeocoder();
    }

    /**
     * Raw address results for a free-text address from the configured
     * geocoder. A failed lookup resolves to an empty collection, as it did
     * through the geocoder-laravel facade, but is logged rather than hidden.
     */
    public static function lookupAddress(string $address): Collection
    {
        try {
            return collect(static::geocoder()->geocodeQuery(GeocodeQuery::create($address))->all());
        } catch (\Throwable $e) {
            Log::warning('Geocoding lookup failed: ' . $e->getMessage(), ['address' => $address]);

            return collect();
        }
    }

    /**
     * Raw address results for a coordinate pair from the configured geocoder,
     * resolving a failed lookup to an empty collection like lookupAddress().
     */
    public static function lookupCoordinates(float $latitude, float $longitude): Collection
    {
        try {
            return collect(static::geocoder()->reverseQuery(ReverseQuery::fromCoordinates($latitude, $longitude))->all());
        } catch (\Throwable $e) {
            Log::warning('Reverse geocoding lookup failed: ' . $e->getMessage(), ['latitude' => $latitude, 'longitude' => $longitude]);

            return collect();
        }
    }

    protected static function makeGeocoder(): object
    {
        // Allow an alternative geocoder (or test double) to be injected
        // through the container without constructing a live HTTP client.
        if (app()->bound('fleetops.geocoder')) {
            return app('fleetops.geocoder');
        }

        // Locale controls the language results come back in. Applying it here
        // covers every caller rather than each construction site repeating it.
        return new StatefulGeocoder(static::makeProvider(), static::getLocale());
    }

    /**
     * The provider the administrator chose, followed by Google when it is the
     * fallback. Google alone when nothing else is usable, as before providers
     * could be chosen.
     */
    protected static function makeProvider(): Provider
    {
        $registry  = static::registry();
        $timeout   = GeocoderSettings::settings()['timeout'];
        $providers = [];

        foreach (static::activeProviders(true) as $descriptor) {
            try {
                $providers[] = $descriptor->key === GeocoderProviderRegistry::GOOGLE
                    ? $descriptor->make([], new Client())
                    : $descriptor->make(GeocoderSettings::providerSettings($descriptor), new Client(['timeout' => $timeout, 'connect_timeout' => $timeout]));
            } catch (\Throwable $e) {
                Log::warning("The geocoding provider '{$descriptor->key}' could not be built: " . $e->getMessage());
            }
        }

        if (empty($providers)) {
            $providers[] = $registry->resolve(GeocoderProviderRegistry::GOOGLE, [], new Client());
        }

        return count($providers) === 1 ? $providers[0] : new FallbackProvider(...$providers);
    }

    protected static function makePlaceFromAddress($address): Place
    {
        return static::makePlaceFromGoogleAddress($address);
    }

    /**
     * The place for one address result, from any provider. Named before other
     * providers could be chosen and kept as the seam subclasses override.
     */
    protected static function makePlaceFromGoogleAddress($googleAddress): Place
    {
        return Place::createFromAddress($googleAddress);
    }
}
