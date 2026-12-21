<?php

namespace Fleetbase\FleetOps\Support\Geocoding;

use Fleetbase\FleetOps\Support\Geocoding;
use Geocoder\Provider\GoogleMaps\GoogleMaps;
use Geocoder\Provider\Provider;
use Illuminate\Support\Collection;
use Psr\Http\Client\ClientInterface;

/**
 * Registry for native and extension-provided geocoding providers.
 *
 * The system administrator chooses one of them, and fills in its settings,
 * under Admin -> Platform -> Maps and routing. Third-party Fleetbase packages
 * register providers from their service providers with:
 *
 *   $this->callAfterResolving(GeocoderProviderRegistry::class, function ($registry) {
 *       $registry->register(new GeocoderProviderDescriptor([...]));
 *   });
 */
class GeocoderProviderRegistry
{
    public const GOOGLE = 'google';

    protected Collection $providers;

    public function __construct()
    {
        $this->providers = collect();
        $this->loadNativeProviders();
    }

    protected function loadNativeProviders(): void
    {
        foreach (static::nativeProviders() as $providerConfig) {
            $this->register(new GeocoderProviderDescriptor($providerConfig));
        }
    }

    public function register(GeocoderProviderDescriptor $descriptor): void
    {
        $this->providers->put($descriptor->key, $descriptor);
    }

    public function has(string $key): bool
    {
        return $this->providers->has($key);
    }

    public function all(): Collection
    {
        return $this->providers;
    }

    public function findByKey(string $key): ?GeocoderProviderDescriptor
    {
        return $this->providers->get($key);
    }

    /**
     * The provider built from its settings and an HTTP client.
     */
    public function resolve(string $key, array $settings, ClientInterface $http): Provider
    {
        $descriptor = $this->findByKey($key);

        if (!$descriptor) {
            throw new \InvalidArgumentException("Geocoder provider '{$key}' is not registered.");
        }

        if (!$descriptor->isAvailable()) {
            throw new \InvalidArgumentException("Geocoder provider '{$key}' is not installed" . ($descriptor->package ? " (composer require {$descriptor->package})." : '.'));
        }

        return $descriptor->make($settings, $http);
    }

    /**
     * The providers Fleet-Ops ships with. Google is always installed; the others
     * are listed under `suggest` in composer.json and become available once
     * their geocoder-php package is installed.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function nativeProviders(): array
    {
        $apiKey = [
            'key'   => 'api_key',
            'label' => 'API key',
            'type'  => 'secret',
            'help'  => 'Only for a hosted server that asks for one. Sent with every request as the query parameter below.',
        ];
        $apiKeyParameter = fn (string $default) => [
            'key'     => 'api_key_parameter',
            'label'   => 'API key parameter',
            'type'    => 'text',
            'help'    => 'The query parameter the server expects the API key in.',
            'default' => $default,
        ];

        return [
            [
                'key'            => static::GOOGLE,
                'name'           => 'Google Maps',
                'description'    => 'Google Geocoding API. Billed per request.',
                'note'           => 'The Google Maps API key, region and language are set under Services.',
                'package'        => 'geocoder-php/google-maps-provider',
                'provider_class' => GoogleMaps::class,
                'capabilities'   => ['forward' => true, 'reverse' => true, 'nearby' => true],
                'schema'         => [],
                'configured'     => fn () => Geocoding::canGoogleGeocode(),
                // Region biases which results rank highest. The key, region and
                // locale come from the core services settings, as they always have.
                'factory' => fn (array $settings, ClientInterface $http) => new GoogleMaps($http, Geocoding::getRegion(), Geocoding::googleApiKey()),
            ],
            [
                'key'            => 'nominatim',
                'name'           => 'Nominatim',
                'description'    => 'OpenStreetMap search. The public server allows one request a second; use your own for more.',
                'package'        => 'geocoder-php/nominatim-provider',
                'provider_class' => 'Geocoder\\Provider\\Nominatim\\Nominatim',
                'docs_url'       => 'https://nominatim.org/release-docs/latest/api/Overview/',
                'capabilities'   => ['forward' => true, 'reverse' => true, 'nearby' => false],
                'schema'         => [
                    ['key' => 'url', 'label' => 'Server URL', 'type' => 'url', 'required' => true, 'default' => 'https://nominatim.openstreetmap.org'],
                    ['key' => 'user_agent', 'label' => 'User agent', 'type' => 'text', 'required' => true, 'help' => 'Identifies this installation to the server, for example "Acme Logistics (ops@acme.example)". The public server refuses requests without one.'],
                    $apiKey,
                    $apiKeyParameter('key'),
                ],
                'factory' => fn (array $settings, ClientInterface $http) => new \Geocoder\Provider\Nominatim\Nominatim(static::withApiKey($http, $settings), rtrim((string) $settings['url'], '/'), (string) $settings['user_agent']),
            ],
            [
                'key'            => 'pelias',
                'name'           => 'Pelias',
                'description'    => 'Open-source geocoder, self-hosted or from a hosted Pelias service.',
                'package'        => 'geocoder-php/pelias-provider',
                'provider_class' => 'Geocoder\\Provider\\Pelias\\Pelias',
                'docs_url'       => 'https://github.com/pelias/documentation',
                'capabilities'   => ['forward' => true, 'reverse' => true, 'nearby' => false],
                'schema'         => [
                    ['key' => 'url', 'label' => 'Server URL', 'type' => 'url', 'required' => true, 'help' => 'The address of the Pelias API, without /v1.'],
                    $apiKey,
                    $apiKeyParameter('api_key'),
                ],
                'factory' => fn (array $settings, ClientInterface $http) => new \Geocoder\Provider\Pelias\Pelias(static::withApiKey($http, $settings), rtrim((string) $settings['url'], '/')),
            ],
            [
                'key'            => 'photon',
                'name'           => 'Photon',
                'description'    => 'Open-source geocoder built on OpenStreetMap data, self-hosted or the public Komoot server.',
                'package'        => 'geocoder-php/photon-provider',
                'provider_class' => 'Geocoder\\Provider\\Photon\\Photon',
                'docs_url'       => 'https://github.com/komoot/photon',
                'capabilities'   => ['forward' => true, 'reverse' => true, 'nearby' => false],
                'schema'         => [
                    ['key' => 'url', 'label' => 'Server URL', 'type' => 'url', 'required' => true, 'default' => 'https://photon.komoot.io'],
                    $apiKey,
                    $apiKeyParameter('api_key'),
                ],
                'factory' => fn (array $settings, ClientInterface $http) => new \Geocoder\Provider\Photon\Photon(static::withApiKey($http, $settings), rtrim((string) $settings['url'], '/')),
            ],
        ];
    }

    /**
     * The HTTP client, sending the API key with every request when one is set.
     */
    public static function withApiKey(ClientInterface $http, array $settings): ClientInterface
    {
        $apiKey    = trim((string) ($settings['api_key'] ?? ''));
        $parameter = trim((string) ($settings['api_key_parameter'] ?? ''));

        return $apiKey !== '' && $parameter !== '' ? new QueryParameterClient($http, $parameter, $apiKey) : $http;
    }
}
