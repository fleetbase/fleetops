<?php

use Fleetbase\FleetOps\Http\Controllers\Internal\v1\SettingController;
use Fleetbase\FleetOps\Models\Place;
use Fleetbase\FleetOps\Support\Geocoding;
use Fleetbase\FleetOps\Support\Geocoding\FallbackProvider;
use Fleetbase\FleetOps\Support\Geocoding\GeocoderProviderDescriptor;
use Fleetbase\FleetOps\Support\Geocoding\GeocoderProviderRegistry;
use Fleetbase\FleetOps\Support\Geocoding\GeocoderSettings;
use Fleetbase\FleetOps\Support\Geocoding\OrganizationGeocoderSettings;
use Fleetbase\FleetOps\Support\Geocoding\QueryParameterClient;
use Fleetbase\FleetOps\Support\PlaceSearch;
use Fleetbase\FleetOps\Support\Routing\HostPolicy;
use Fleetbase\LaravelMysqlSpatial\Types\Point as SpatialPoint;
use Geocoder\Collection as GeocoderCollection;
use Geocoder\Model\Address;
use Geocoder\Model\AddressCollection;
use Geocoder\Provider\GoogleMaps\GoogleMaps;
use Geocoder\Provider\GoogleMaps\Model\GoogleAddress;
use Geocoder\Provider\Provider;
use Geocoder\Query\GeocodeQuery;
use Geocoder\Query\ReverseQuery;
use Geocoder\StatefulGeocoder;
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\Request as PsrRequest;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\Eloquent\Model as EloquentModel;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/*
 * Covers the geocoder the system administrator chooses: the provider registry
 * and what an extension registers in it, the saved choice with its encrypted
 * secrets, how Geocoding resolves and falls back, places made from addresses of
 * providers other than Google, and the admin endpoints.
 */

// The geocoder-php providers for Nominatim, Pelias and Photon are optional
// (composer `suggest`). Stand-ins with their real constructor signatures let
// the native factories be exercised whether or not they are installed.
foreach (['Nominatim' => 'ClientInterface $client, $rootUrl, string $userAgent, string $referer = \'\'', 'Pelias' => 'ClientInterface $client, string $root, int $version = 1', 'Photon' => 'ClientInterface $client, $rootUrl'] as $geocoderName => $geocoderSignature) {
    if (!class_exists("Geocoder\\Provider\\{$geocoderName}\\{$geocoderName}")) {
        eval("namespace Geocoder\\Provider\\{$geocoderName}; use Psr\\Http\\Client\\ClientInterface; class {$geocoderName} implements \\Geocoder\\Provider\\Provider { public array \$arguments; public function __construct({$geocoderSignature}) { \$this->arguments = func_get_args(); } public function geocodeQuery(\\Geocoder\\Query\\GeocodeQuery \$query): \\Geocoder\\Collection { return new \\Geocoder\\Model\\AddressCollection([]); } public function reverseQuery(\\Geocoder\\Query\\ReverseQuery \$query): \\Geocoder\\Collection { return new \\Geocoder\\Model\\AddressCollection([]); } public function getName(): string { return '" . strtolower($geocoderName) . "'; } }");
    }
}

// The harness has no dotenv: env() answers its default, as it does where no variable is set
if (!function_exists('Fleetbase\\FleetOps\\Support\\env')) {
    eval('namespace Fleetbase\\FleetOps\\Support; function env($key = null, $default = null) { return $default; }');
}

// The session Geocoding reads the organization from, which a test can take down
if (!function_exists('Fleetbase\\FleetOps\\Support\\session')) {
    eval('namespace Fleetbase\\FleetOps\\Support; function session($key = null, $default = null) { if ($GLOBALS["fleetopsGeocoderSessionDown"] ?? false) { throw new \\RuntimeException("no session"); } return \\session($key, $default); }');
}

if (!function_exists('Fleetbase\Support\session')) {
    eval('namespace Fleetbase\Support; function session($key = null, $default = null) { if ($key === null) { return new class { public function has($k) { return \session($k) !== null; } public function get($k, $d = null) { return \session($k, $d); } }; } return \session($key, $default); }');
}

/** A provider that answers with what it was given, or throws it, and remembers what it was asked. */
class FleetopsGeocoderFakeProvider implements Provider
{
    public array $asked = [];

    public function __construct(public string $name = 'fake', public mixed $forward = [], public mixed $reverse = [])
    {
    }

    public function geocodeQuery(GeocodeQuery $query): GeocoderCollection
    {
        $this->asked[] = ['forward', $query->getText(), $query->getLocale()];

        return $this->answer($this->forward);
    }

    public function reverseQuery(ReverseQuery $query): GeocoderCollection
    {
        $this->asked[] = ['reverse', $query->getCoordinates()->getLatitude(), $query->getCoordinates()->getLongitude()];

        return $this->answer($this->reverse);
    }

    public function getName(): string
    {
        return $this->name;
    }

    protected function answer(mixed $answer): GeocoderCollection
    {
        if ($answer instanceof Throwable) {
            throw $answer;
        }

        return new AddressCollection($answer);
    }
}

/** An address as Nominatim, Photon or Pelias models it: the Location interface plus getters of its own. */
class FleetopsGeocoderOpenAddress extends Address
{
    public ?string $displayName   = null;
    public ?string $name          = null;
    public ?string $state         = null;
    public ?string $neighbourhood = null;

    public function getDisplayName(): ?string
    {
        return $this->displayName;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function getState(): ?string
    {
        return $this->state;
    }

    public function getNeighbourhood(): ?string
    {
        return $this->neighbourhood;
    }
}

class FleetopsGeocoderSettingControllerProbe extends SettingController
{
    public array $clients = [];

    public function __construct()
    {
    }

    protected function geocoderHttpClient(?int $timeout, bool $forOrganization = false): ClientInterface
    {
        return $this->clients[] = new Client(($timeout === null ? [] : ['timeout' => $timeout]) + ['allow_redirects' => !$forOrganization]);
    }

    public function realHttpClient(?int $timeout, bool $forOrganization = false): ClientInterface
    {
        return parent::geocoderHttpClient($timeout, $forOrganization);
    }
}

function fleetopsGeocoderBoot(): GeocoderProviderRegistry
{
    $pdo        = new PDO('sqlite::memory:');
    $connection = new SQLiteConnection($pdo);
    $resolver   = new ConnectionResolver(['default' => $connection, 'mysql' => $connection]);
    $resolver->setDefaultConnection('mysql');
    EloquentModel::setConnectionResolver($resolver);
    app()->instance('db', new class($connection) {
        public function __construct(public SQLiteConnection $c)
        {
        }

        public function connection($name = null): SQLiteConnection
        {
            return $this->c;
        }

        public function __call($method, $arguments)
        {
            return $this->c->{$method}(...$arguments);
        }
    });
    DB::clearResolvedInstance('db');

    $connection->getSchemaBuilder()->create('settings', function ($blueprint) {
        $blueprint->increments('id');
        $blueprint->string('key')->nullable();
        $blueprint->text('value')->nullable();
        $blueprint->timestamps();
    });

    config([
        'fleetops.geocoder.provider'   => 'google',
        'fleetops.geocoder.timeout'    => 2,
        'services.google_maps.api_key' => null,
        'services.google_maps.region'  => 'sg',
        'services.google_maps.locale'  => 'en',
    ]);
    Cache::swap(new Illuminate\Cache\Repository(new Illuminate\Cache\ArrayStore()));

    app()->instance('encrypter', new class {
        public function encryptString($value)
        {
            return 'enc:' . base64_encode((string) $value);
        }

        public function decryptString($value)
        {
            if (!str_starts_with((string) $value, 'enc:')) {
                throw new RuntimeException('Unable to decrypt.');
            }

            return base64_decode(substr((string) $value, 4));
        }
    });
    Crypt::clearResolvedInstance('encrypter');

    $log = new class {
        public array $warnings = [];

        public function warning($message, array $context = [])
        {
            $this->warnings[] = $message;
        }

        public function __call($method, $arguments)
        {
            return null;
        }
    };
    app()->instance('log', $log);
    Log::clearResolvedInstance('log');
    $GLOBALS['fleetopsGeocoderLog'] = $log;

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

    app()->forgetInstance('fleetops.geocoder');
    session(['company' => null]);
    $GLOBALS['fleetopsGeocoderSessionDown'] = false;
    // Hosts resolve without the network: `internal` names to a private address, the rest to a public one
    HostPolicy::resolveHostsUsing(fn (string $host) => str_contains($host, 'internal') ? ['10.0.0.5'] : (str_contains($host, 'nowhere') ? [] : ['93.184.216.34']));

    $registry = new GeocoderProviderRegistry();
    app()->instance(GeocoderProviderRegistry::class, $registry);

    return $registry;
}

function fleetopsGeocoderWarnings(): array
{
    return $GLOBALS['fleetopsGeocoderLog']->warnings;
}

/** Registers a provider an extension might add, built around a fake, and returns the fake. */
function fleetopsGeocoderRegister(GeocoderProviderRegistry $registry, string $key, array $config = [], ?FleetopsGeocoderFakeProvider $provider = null): FleetopsGeocoderFakeProvider
{
    $provider ??= new FleetopsGeocoderFakeProvider($key);
    $registry->register(new GeocoderProviderDescriptor(array_merge([
        'key'     => $key,
        'name'    => ucfirst($key),
        'schema'  => [
            ['key' => 'url', 'label' => 'Server URL', 'type' => 'url', 'required' => true],
            ['key' => 'token', 'label' => 'Token', 'type' => 'secret'],
        ],
        'factory' => function (array $settings, ClientInterface $http) use ($provider) {
            $GLOBALS['fleetopsGeocoderBuilt'][] = [$provider->name, $settings, $http];

            return $provider;
        },
    ], $config)));
    $GLOBALS['fleetopsGeocoderBuilt'] = [];

    return $provider;
}

function fleetopsGeocoderAddress(array $overrides = []): Address
{
    return Address::createFromArray(array_merge([
        'providedBy'   => 'photon',
        'latitude'     => 52.5170,
        'longitude'    => 13.3889,
        'streetNumber' => '1',
        'streetName'   => 'Unter den Linden',
        'locality'     => 'Berlin',
        'postalCode'   => '10117',
        'subLocality'  => 'Mitte',
        'adminLevels'  => [['name' => 'Berlin State', 'code' => 'BE', 'level' => 1]],
        'country'      => 'Germany',
        'countryCode'  => 'DE',
    ], $overrides));
}

function fleetopsGeocoderProvider(): Provider
{
    $geocoder = Geocoding::geocoder();
    $property = new ReflectionProperty(StatefulGeocoder::class, 'provider');

    return $property->getValue($geocoder);
}

beforeEach(function () {
    $this->registry = fleetopsGeocoderBoot();
});

afterEach(function () {
    app()->forgetInstance(GeocoderProviderRegistry::class);
    app()->forgetInstance('fleetops.geocoder');
    config(['fleetops.geocoder' => null, 'services.google_maps.api_key' => null]);
    session(['company' => null]);
    HostPolicy::resolveHostsUsing(null);
    Cache::flush();
});

test('the registry ships Google and the optional open geocoders, and resolves what is registered', function () {
    expect($this->registry->all()->keys()->all())->toBe(['google', 'nominatim', 'pelias', 'photon'])
        ->and($this->registry->has('google'))->toBeTrue()
        ->and($this->registry->has('mapbox'))->toBeFalse()
        ->and($this->registry->findByKey('mapbox'))->toBeNull();

    $google = $this->registry->findByKey('google');
    expect($google->schema)->toBe([])
        ->and($google->note)->toContain('Services')
        ->and($google->capabilities)->toBe(['forward' => true, 'reverse' => true, 'nearby' => true])
        ->and($google->isAvailable())->toBeTrue()
        ->and($google->isConfigured())->toBeFalse();
    config(['services.google_maps.api_key' => 'google-key']);
    expect($google->isConfigured())->toBeTrue()
        ->and($this->registry->resolve('google', [], new Client()))->toBeInstanceOf(GoogleMaps::class);

    $nominatim = $this->registry->findByKey('nominatim');
    expect(array_column($nominatim->schema, 'key'))->toBe(['url', 'user_agent', 'api_key', 'api_key_parameter'])
        ->and($nominatim->field('user_agent')['required'])->toBeTrue()
        ->and($nominatim->field('missing'))->toBeNull()
        ->and($nominatim->secretKeys())->toBe(['api_key'])
        ->and($nominatim->defaults())->toBe(['url' => 'https://nominatim.openstreetmap.org', 'user_agent' => null, 'api_key' => null, 'api_key_parameter' => 'key'])
        ->and($nominatim->package)->toBe('geocoder-php/nominatim-provider')
        ->and($nominatim->supports('reverse'))->toBeTrue()
        ->and($nominatim->supports('nearby'))->toBeFalse()
        ->and($nominatim->supports('batch'))->toBeFalse()
        ->and($nominatim->isConfigured(['url' => 'https://nominatim.example.com']))->toBeFalse()
        ->and($nominatim->isConfigured(['url' => 'https://nominatim.example.com', 'user_agent' => 'Acme']))->toBeTrue();

    expect(fn () => $this->registry->resolve('mapbox', [], new Client()))->toThrow(InvalidArgumentException::class, "Geocoder provider 'mapbox' is not registered.");

    $this->registry->register(new GeocoderProviderDescriptor(['key' => 'absent', 'package' => 'acme/absent-geocoder', 'provider_class' => 'Acme\\Absent\\Geocoder', 'factory' => fn () => null]));
    $this->registry->register(new GeocoderProviderDescriptor(['key' => 'gone', 'available' => fn () => false, 'factory' => fn () => null]));
    expect($this->registry->findByKey('absent')->isAvailable())->toBeFalse()
        ->and(fn () => $this->registry->resolve('absent', [], new Client()))->toThrow(InvalidArgumentException::class, "Geocoder provider 'absent' is not installed (composer require acme/absent-geocoder).")
        ->and(fn () => $this->registry->resolve('gone', [], new Client()))->toThrow(InvalidArgumentException::class, "Geocoder provider 'gone' is not installed.");
});

test('the native open geocoders are built from their settings, with the API key sent as a query parameter', function () {
    $http = new class implements ClientInterface {
        public array $requests = [];

        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            $this->requests[] = (string) $request->getUri();

            return new PsrResponse(200, [], '{}');
        }
    };

    $nominatim = $this->registry->resolve('nominatim', ['url' => 'https://nominatim.example.com/', 'user_agent' => 'Acme Logistics', 'api_key' => '', 'api_key_parameter' => 'key'], $http);
    expect($nominatim)->toBeInstanceOf('Geocoder\\Provider\\Nominatim\\Nominatim');

    $pelias = $this->registry->resolve('pelias', ['url' => 'https://pelias.example.com', 'api_key' => 'pelias-secret', 'api_key_parameter' => 'api_key'], $http);
    $photon = $this->registry->resolve('photon', ['url' => 'https://photon.example.com/'], $http);
    expect($pelias)->toBeInstanceOf('Geocoder\\Provider\\Pelias\\Pelias')
        ->and($photon)->toBeInstanceOf('Geocoder\\Provider\\Photon\\Photon');

    // Without a key the provider is handed the client as it is; with one, every request carries it
    expect(GeocoderProviderRegistry::withApiKey($http, ['api_key' => '', 'api_key_parameter' => 'key']))->toBe($http)
        ->and(GeocoderProviderRegistry::withApiKey($http, ['api_key' => 'secret', 'api_key_parameter' => '']))->toBe($http);
    $keyed = GeocoderProviderRegistry::withApiKey($http, ['api_key' => 'pelias-secret', 'api_key_parameter' => 'api_key']);
    expect($keyed)->toBeInstanceOf(QueryParameterClient::class);
    $keyed->sendRequest(new PsrRequest('GET', 'https://pelias.example.com/v1/search?text=Berlin'));
    expect($http->requests)->toBe(['https://pelias.example.com/v1/search?text=Berlin&api_key=pelias-secret']);

    // The stand-ins record what the factory passed: the root URL without its trailing slash, and the user agent
    if (property_exists($nominatim, 'arguments')) {
        expect($nominatim->arguments)->toBe([$http, 'https://nominatim.example.com', 'Acme Logistics'])
            ->and($pelias->arguments[0])->toBeInstanceOf(QueryParameterClient::class)
            ->and($pelias->arguments[1])->toBe('https://pelias.example.com')
            ->and($photon->arguments)->toBe([$http, 'https://photon.example.com']);
    }
});

test('a descriptor normalizes its schema and refuses what is not a provider', function () {
    expect(fn () => new GeocoderProviderDescriptor(['factory' => fn () => null]))->toThrow(InvalidArgumentException::class, 'A geocoder provider needs a key.')
        ->and(fn () => new GeocoderProviderDescriptor(['key' => 'broken']))->toThrow(InvalidArgumentException::class, "Geocoder provider 'broken' needs a factory.");

    $descriptor = new GeocoderProviderDescriptor([
        'key'          => ' Acme ',
        'description'  => 'Acme geocoder',
        'docs_url'     => 'https://acme.example/docs',
        'capabilities' => ['reverse' => false, 'nearby' => true],
        'configured'   => fn (array $settings) => ($settings['mode'] ?? null) === 'fast',
        'schema'       => [
            'not a field',
            ['label' => 'No key'],
            ['key' => 'mode', 'label' => 'Mode', 'type' => 'select', 'required' => true, 'help' => 'How to search', 'default' => 'fast', 'options' => ['fast' => 'Fast', ['value' => 'exact', 'label' => 'Exact'], ['value' => 'plain']]],
            ['key' => 'layers', 'type' => 'select', 'options' => ['address', 'venue']],
            ['key' => 'colour', 'type' => 'colour'],
        ],
        'factory' => fn () => 'not a provider',
    ]);

    expect($descriptor->key)->toBe('acme')
        ->and($descriptor->name)->toBe(' Acme ')
        ->and($descriptor->capabilities)->toBe(['forward' => true, 'reverse' => false, 'nearby' => true])
        ->and(array_column($descriptor->schema, 'key'))->toBe(['mode', 'layers', 'colour'])
        ->and($descriptor->schema[0])->toBe([
            'key'      => 'mode',
            'label'    => 'Mode',
            'type'     => 'select',
            'required' => true,
            'help'     => 'How to search',
            'default'  => 'fast',
            'options'  => [['value' => 'fast', 'label' => 'Fast'], ['value' => 'exact', 'label' => 'Exact'], ['value' => 'plain', 'label' => 'plain']],
        ])
        ->and($descriptor->schema[1]['options'])->toBe([['value' => 'address', 'label' => 'address'], ['value' => 'venue', 'label' => 'venue']])
        ->and($descriptor->schema[1]['label'])->toBe('layers')
        ->and($descriptor->schema[2]['type'])->toBe('text')
        ->and($descriptor->schema[2]['options'])->toBe([])
        ->and($descriptor->isAvailable())->toBeTrue()
        ->and($descriptor->isConfigured(['mode' => 'fast']))->toBeTrue()
        ->and($descriptor->isConfigured(['mode' => 'exact']))->toBeFalse()
        ->and($descriptor->toArray())->toMatchArray(['key' => 'acme', 'description' => 'Acme geocoder', 'docs_url' => 'https://acme.example/docs', 'available' => true, 'package' => null, 'note' => null])
        ->and(fn () => $descriptor->make([], new Client()))->toThrow(InvalidArgumentException::class, "Geocoder provider 'acme' must build a Geocoder\\Provider\\Provider.");
});

test('an extension registers its provider once the registry is resolved', function () {
    app()->forgetInstance(GeocoderProviderRegistry::class);
    app()->singleton(GeocoderProviderRegistry::class, fn () => new GeocoderProviderRegistry());

    // What ServiceProvider::callAfterResolving() does in an extension's service provider
    $provider = new FleetopsGeocoderFakeProvider('mapbox', [fleetopsGeocoderAddress()]);
    app()->afterResolving(GeocoderProviderRegistry::class, function (GeocoderProviderRegistry $registry) use ($provider) {
        $registry->register(new GeocoderProviderDescriptor([
            'key'          => 'mapbox',
            'name'         => 'Mapbox',
            'capabilities' => ['forward' => true, 'reverse' => true, 'nearby' => true],
            'schema'       => [['key' => 'access_token', 'label' => 'Access token', 'type' => 'secret', 'required' => true]],
            'factory'      => fn (array $settings, ClientInterface $http) => $provider,
        ]));
    });

    $registry = app(GeocoderProviderRegistry::class);
    expect($registry)->toBe(app(GeocoderProviderRegistry::class))
        ->and($registry->has('mapbox'))->toBeTrue()
        ->and($registry->resolve('mapbox', [], new Client()))->toBe($provider);

    GeocoderSettings::save(['provider' => 'mapbox', 'providers' => ['mapbox' => ['access_token' => 'pk.secret']]], $registry);
    expect(Geocoding::providerName())->toBe('mapbox')
        ->and(Geocoding::supports('nearby'))->toBeTrue()
        ->and(Geocoding::lookupAddress('Unter den Linden 1')->first()->getLocality())->toBe('Berlin');

    app()->offsetUnset(GeocoderProviderRegistry::class);
});

test('the fallback provider answers with the first provider that finds something', function () {
    $address = fleetopsGeocoderAddress();
    $empty   = new FleetopsGeocoderFakeProvider('empty');
    $broken  = new FleetopsGeocoderFakeProvider('broken', new RuntimeException('primary down'), new RuntimeException('primary down'));
    $working = new FleetopsGeocoderFakeProvider('working', [$address], [$address]);
    $query   = GeocodeQuery::create('Unter den Linden 1');
    $reverse = ReverseQuery::fromCoordinates(52.517, 13.3889);

    $fallback = new FallbackProvider($broken, $empty, $working);
    expect($fallback->getName())->toBe('fallback')
        ->and($fallback->providers())->toBe([$broken, $empty, $working])
        ->and($fallback->geocodeQuery($query)->first())->toBe($address)
        ->and($fallback->reverseQuery($reverse)->first())->toBe($address)
        ->and($working->asked)->toHaveCount(2)
        ->and(fleetopsGeocoderWarnings())->toHaveCount(2)
        ->and(fleetopsGeocoderWarnings()[0])->toContain('primary down');

    // The first answer wins: the next provider is not asked
    $first = new FallbackProvider($working, $broken);
    expect($first->geocodeQuery($query)->first())->toBe($address)
        ->and($broken->asked)->toHaveCount(2);

    // Nothing found anywhere is an empty answer, even when one provider failed
    expect((new FallbackProvider($broken, $empty))->geocodeQuery($query)->isEmpty())->toBeTrue();

    // Every provider failing is a failure, not an address nobody knows
    expect(fn () => (new FallbackProvider($broken, new FleetopsGeocoderFakeProvider('also', new RuntimeException('fallback down'))))->geocodeQuery($query))
        ->toThrow(RuntimeException::class, 'fallback down');
});

test('the choice starts from the environment and is normalized', function () {
    expect(GeocoderSettings::settings())->toBe(['provider' => 'google', 'timeout' => 2, 'google_fallback' => true, 'providers' => [], 'organizations' => ['enabled' => false, 'providers' => []]]);

    config(['fleetops.geocoder.provider' => ' Photon ', 'fleetops.geocoder.timeout' => '5']);
    GeocoderSettings::forget();
    expect(GeocoderSettings::settings())->toMatchArray(['provider' => 'photon', 'timeout' => 5]);

    config(['fleetops.geocoder' => null]);
    expect(GeocoderSettings::normalize([]))->toMatchArray(['provider' => 'google', 'timeout' => GeocoderSettings::DEFAULT_TIMEOUT])
        ->and(GeocoderSettings::normalize(['timeout' => 0])['timeout'])->toBe(1)
        ->and(GeocoderSettings::normalize(['timeout' => 900])['timeout'])->toBe(GeocoderSettings::MAX_TIMEOUT)
        ->and(GeocoderSettings::normalize(['timeout' => '3.6'])['timeout'])->toBe(4)
        ->and(GeocoderSettings::normalize(['google_fallback' => 'false'])['google_fallback'])->toBeFalse()
        ->and(GeocoderSettings::normalize(['providers' => ['photon' => ['url' => 'https://photon.example.com', 'empty' => '', 'nested' => ['x']], 'bad' => 'string']])['providers'])
            ->toBe(['photon' => ['url' => 'https://photon.example.com']]);
});

test('saved settings keep secrets encrypted and never hand them back', function () {
    fleetopsGeocoderRegister($this->registry, 'mapbox');
    $descriptor = $this->registry->findByKey('mapbox');

    $saved = GeocoderSettings::save([
        'provider'        => 'mapbox',
        'timeout'         => 4,
        'google_fallback' => false,
        'providers'       => [
            'mapbox'  => ['url' => ' https://geo.example.com/ ', 'token' => 'tok-secret', 'unknown' => 'dropped'],
            'missing' => ['url' => 'https://nowhere.example.com'],
            'photon'  => 'not settings',
        ],
    ], $this->registry);

    expect($saved['provider'])->toBe('mapbox')
        ->and($saved['timeout'])->toBe(4)
        ->and($saved['google_fallback'])->toBeFalse()
        ->and(array_keys($saved['providers']))->toBe(['mapbox'])
        ->and($saved['providers']['mapbox']['url'])->toBe('https://geo.example.com')
        ->and($saved['providers']['mapbox']['token'])->not->toContain('tok-secret')
        ->and(DB::table('settings')->where('key', GeocoderSettings::SETTING_KEY)->value('value'))->not->toContain('tok-secret')
        ->and(GeocoderSettings::providerSettings($descriptor))->toBe(['url' => 'https://geo.example.com', 'token' => 'tok-secret']);

    $console = json_decode(json_encode(GeocoderSettings::forConsole($this->registry)), true);
    expect(json_encode($console))->not->toContain('tok-secret')
        ->and($console['provider'])->toBe('mapbox')
        ->and($console['settings']['mapbox'])->toBe(['url' => 'https://geo.example.com', 'token' => ''])
        ->and($console['settings']['photon']['url'])->toBe('https://photon.komoot.io')
        ->and($console['secrets']['mapbox'])->toBe(['token' => true])
        ->and($console['secrets']['photon'])->toBe(['api_key' => false])
        ->and($console['google_configured'])->toBeFalse()
        ->and($console['active_provider'])->toBe('mapbox')
        ->and($console['environment'])->toMatchArray(['provider' => 'google', 'timeout' => 2])
        ->and(array_column($console['providers'], 'key'))->toBe(['google', 'nominatim', 'pelias', 'photon', 'mapbox'])
        ->and($console['providers'][4]['schema'][1])->toMatchArray(['key' => 'token', 'type' => 'secret']);

    // An empty secret keeps the saved one; other providers' settings are kept too
    $kept = GeocoderSettings::save(['providers' => ['mapbox' => ['url' => 'https://other.example.com', 'token' => ''], 'photon' => ['url' => 'https://photon.example.com']]], $this->registry);
    expect($kept['provider'])->toBe('mapbox')
        ->and($kept['timeout'])->toBe(4)
        ->and($kept['providers']['photon'])->toBe(['url' => 'https://photon.example.com'])
        ->and(GeocoderSettings::providerSettings($descriptor))->toBe(['url' => 'https://other.example.com', 'token' => 'tok-secret']);

    // Unsaved settings from the panel: a secret left empty is the saved one, a typed one is used as typed
    expect(GeocoderSettings::submittedSettings($descriptor, ['url' => 'https://try.example.com', 'token' => '']))->toBe(['url' => 'https://try.example.com', 'token' => 'tok-secret'])
        ->and(GeocoderSettings::submittedSettings($descriptor, ['url' => ['x'], 'token' => 'typed']))->toBe(['url' => '', 'token' => 'typed'])
        ->and(GeocoderSettings::submittedSettings($descriptor, ['token' => false]))->toBe(['url' => '', 'token' => '']);

    // false removes the secret
    $cleared = GeocoderSettings::save(['providers' => ['mapbox' => ['url' => 'https://other.example.com', 'token' => false]]], $this->registry);
    expect($cleared['providers']['mapbox'])->toBe(['url' => 'https://other.example.com'])
        ->and(json_decode(json_encode(GeocoderSettings::forConsole($this->registry)), true)['secrets']['mapbox'])->toBe(['token' => false]);

    // A secret encrypted with another key reads as not set, so the administrator enters it again
    DB::table('settings')->where('key', GeocoderSettings::SETTING_KEY)->update(['value' => json_encode(['provider' => 'mapbox', 'providers' => ['mapbox' => ['url' => 'https://other.example.com', 'token' => 'garbage']]])]);
    GeocoderSettings::forget();
    expect(GeocoderSettings::providerSettings($descriptor))->toBe(['url' => 'https://other.example.com', 'token' => '']);
});

test('a cache or settings store that is down does not take geocoding down', function () {
    GeocoderSettings::save(['provider' => 'photon', 'timeout' => 7], $this->registry);

    // A store that cannot hold the settings
    Cache::swap(new class {
        public function remember($key, $ttl, $callback)
        {
            return 'not an array';
        }

        public function forget($key)
        {
            return true;
        }
    });
    expect(GeocoderSettings::settings())->toMatchArray(['provider' => 'photon', 'timeout' => 7]);

    // A store that is down
    Cache::swap(new class {
        public function __call($method, $arguments)
        {
            throw new RuntimeException('cache down');
        }
    });
    expect(GeocoderSettings::settings())->toMatchArray(['provider' => 'photon', 'timeout' => 7]);
    GeocoderSettings::forget();

    // No settings table, or a value that is not settings
    DB::table('settings')->where('key', GeocoderSettings::SETTING_KEY)->update(['value' => json_encode('photon')]);
    expect(GeocoderSettings::settings()['provider'])->toBe('google');
    DB::connection()->getSchemaBuilder()->drop('settings');
    expect(GeocoderSettings::settings())->toBe(['provider' => 'google', 'timeout' => 2, 'google_fallback' => true, 'providers' => [], 'organizations' => ['enabled' => false, 'providers' => []]]);

    Cache::swap(new Illuminate\Cache\Repository(new Illuminate\Cache\ArrayStore()));
});

test('settings that cannot work are refused', function () {
    fleetopsGeocoderRegister($this->registry, 'mapbox', ['schema' => [
        ['key' => 'url', 'label' => 'Server URL', 'type' => 'url', 'required' => true],
        ['key' => 'mode', 'label' => 'Mode', 'type' => 'select', 'options' => ['fast', 'exact']],
    ]]);
    $this->registry->register(new GeocoderProviderDescriptor(['key' => 'absent', 'name' => 'Absent', 'package' => 'acme/absent', 'available' => fn () => false, 'factory' => fn () => null]));
    $this->registry->register(new GeocoderProviderDescriptor(['key' => 'bare', 'name' => 'Bare', 'available' => fn () => false, 'factory' => fn () => null]));

    $violation = fn (array $input) => GeocoderSettings::violation($input, $this->registry);

    expect($violation([]))->toBeNull()
        ->and($violation(['provider' => 'google']))->toBeNull()
        ->and($violation(['provider' => 'nowhere']))->toBe('The geocoding provider is not registered.')
        ->and($violation(['provider' => ['google']]))->toBe('The geocoding provider is not registered.')
        ->and($violation(['provider' => 'absent']))->toBe('The Absent provider is not installed (composer require acme/absent).')
        ->and($violation(['provider' => 'bare']))->toBe('The Bare provider is not installed.')
        // The chosen provider needs its required fields; another provider's may stay empty
        ->and($violation(['provider' => 'mapbox', 'providers' => ['mapbox' => ['url' => '']]]))->toBe('Mapbox: Server URL is required.')
        ->and($violation(['provider' => 'google', 'providers' => ['mapbox' => ['url' => ''], 'nowhere' => ['url' => 'x'], 'photon' => 'x']]))->toBeNull()
        // URLs are held to the admin OSRM host's rules: http(s), no credentials, private addresses allowed
        ->and($violation(['provider' => 'mapbox', 'providers' => ['mapbox' => ['url' => 'http://10.0.0.5:2322']]]))->toBeNull()
        ->and($violation(['providers' => ['mapbox' => ['url' => 'ftp://geo.example.com']]]))->toBe('Mapbox: Server URL must be an http or https URL.')
        ->and($violation(['providers' => ['mapbox' => ['url' => 'https://user:pass@geo.example.com']]]))->toBe('Mapbox: Server URL must not contain credentials.')
        ->and($violation(['providers' => ['mapbox' => ['url' => 'https://geo.example.com', 'mode' => 'slow']]]))->toBe('Mapbox: Mode is not one of the choices.')
        ->and($violation(['providers' => ['mapbox' => ['url' => 'https://geo.example.com', 'mode' => 'exact']]]))->toBeNull();
});

test('a bound geocoder keeps precedence over the chosen provider', function () {
    fleetopsGeocoderRegister($this->registry, 'mapbox');
    GeocoderSettings::save(['provider' => 'mapbox', 'providers' => ['mapbox' => ['url' => 'https://geo.example.com']]], $this->registry);

    $bound = new stdClass();
    app()->instance('fleetops.geocoder', $bound);

    expect(Geocoding::geocoder())->toBe($bound)
        ->and(Geocoding::canGeocode())->toBeTrue()
        ->and(Geocoding::canGeocode('nearby'))->toBeTrue()
        ->and(Geocoding::supports('reverse'))->toBeTrue()
        ->and(Geocoding::providerName())->toBe('custom')
        ->and($GLOBALS['fleetopsGeocoderBuilt'])->toBe([]);
});

test('Google answers by default, with its key, region and locale from the services settings', function () {
    expect(Geocoding::canGeocode())->toBeFalse()
        ->and(Geocoding::canGoogleGeocode())->toBeFalse()
        ->and(Geocoding::providerName())->toBeNull()
        ->and(Geocoding::googleApiKey())->toBeNull()
        // Still Google, as before a provider could be chosen: its lookups fail without a key
        ->and(fleetopsGeocoderProvider())->toBeInstanceOf(GoogleMaps::class);

    config(['services.google_maps.api_key' => 'google-key']);
    $provider = fleetopsGeocoderProvider();
    $read     = fn (string $property) => (new ReflectionProperty(GoogleMaps::class, $property))->getValue($provider);

    expect(Geocoding::canGeocode())->toBeTrue()
        ->and(Geocoding::canGeocode('nearby'))->toBeTrue()
        ->and(Geocoding::providerName())->toBe('google')
        ->and(Geocoding::googleApiKey())->toBe('google-key')
        ->and($provider)->toBeInstanceOf(GoogleMaps::class)
        ->and($read('apiKey'))->toBe('google-key')
        ->and($read('region'))->toBe('sg')
        ->and(fleetopsGeocoderWarnings())->toBe([]);
});

test('the chosen provider answers, followed by Google when it is the fallback and has a key', function () {
    $address = fleetopsGeocoderAddress();
    $mapbox  = fleetopsGeocoderRegister($this->registry, 'mapbox', [], new FleetopsGeocoderFakeProvider('mapbox', [$address], [$address]));
    GeocoderSettings::save(['provider' => 'mapbox', 'timeout' => 6, 'providers' => ['mapbox' => ['url' => 'https://geo.example.com', 'token' => 'tok-secret']]], $this->registry);

    // No Google key: the provider alone, built with its decrypted settings and the administrator's timeout
    expect(Geocoding::canGoogleGeocode())->toBeFalse()
        ->and(Geocoding::canGeocode())->toBeTrue()
        ->and(Geocoding::canGeocode('forward'))->toBeTrue()
        ->and(Geocoding::canGeocode('nearby'))->toBeFalse()
        ->and(Geocoding::providerName())->toBe('mapbox')
        ->and(fleetopsGeocoderProvider())->toBe($mapbox);
    [$name, $settings, $http] = $GLOBALS['fleetopsGeocoderBuilt'][0];
    expect($name)->toBe('mapbox')
        ->and($settings)->toBe(['url' => 'https://geo.example.com', 'token' => 'tok-secret'])
        ->and($http->getConfig('timeout'))->toBe(6)
        ->and($http->getConfig('connect_timeout'))->toBe(6);

    // Lookups go through it, in the configured language
    expect(Geocoding::lookupAddress('Unter den Linden 1')->first())->toBe($address)
        ->and(Geocoding::lookupCoordinates(52.517, 13.3889)->first())->toBe($address)
        ->and($mapbox->asked)->toBe([['forward', 'Unter den Linden 1', 'en'], ['reverse', 52.517, 13.3889]]);

    // With a Google key, Google follows; nearby search is then available again
    config(['services.google_maps.api_key' => 'google-key']);
    $provider = fleetopsGeocoderProvider();
    expect($provider)->toBeInstanceOf(FallbackProvider::class)
        ->and($provider->providers()[0])->toBe($mapbox)
        ->and($provider->providers()[1])->toBeInstanceOf(GoogleMaps::class)
        ->and(Geocoding::providerName())->toBe('mapbox')
        ->and(Geocoding::canGeocode('nearby'))->toBeTrue();

    // Unless the administrator switched the fallback off
    GeocoderSettings::save(['google_fallback' => false], $this->registry);
    expect(fleetopsGeocoderProvider())->toBe($mapbox)
        ->and(Geocoding::canGeocode('nearby'))->toBeFalse()
        ->and(fleetopsGeocoderWarnings())->toBe([]);
});

test('a chosen provider that cannot be used falls back to Google with a warning', function () {
    config(['services.google_maps.api_key' => 'google-key']);
    $this->registry->register(new GeocoderProviderDescriptor(['key' => 'absent', 'available' => fn () => false, 'factory' => fn () => null]));
    fleetopsGeocoderRegister($this->registry, 'mapbox');
    $this->registry->register(new GeocoderProviderDescriptor(['key' => 'faulty', 'factory' => fn () => throw new RuntimeException('bad settings')]));

    $cases = [
        'nowhere' => "The geocoding provider 'nowhere' is not registered; using Google Maps instead.",
        'absent'  => "The geocoding provider 'absent' is not installed; using Google Maps instead.",
        // Registered and installed, but its required server URL was never filled in
        'mapbox'  => "The geocoding provider 'mapbox' is missing required settings; using Google Maps instead.",
        'faulty'  => "The geocoding provider 'faulty' could not be built: bad settings",
    ];

    foreach ($cases as $key => $warning) {
        DB::table('settings')->where('key', GeocoderSettings::SETTING_KEY)->delete();
        DB::table('settings')->insert(['key' => GeocoderSettings::SETTING_KEY, 'value' => json_encode(['provider' => $key, 'google_fallback' => $key === 'faulty'])]);
        GeocoderSettings::forget();

        expect(fleetopsGeocoderProvider())->toBeInstanceOf(GoogleMaps::class)
            ->and(fleetopsGeocoderWarnings())->toContain($warning)
            ->and(Geocoding::canGeocode())->toBeTrue();
    }

    // The capability checks ask quietly: only building the geocoder warns
    expect(Geocoding::providerName())->toBe('faulty')
        ->and(fleetopsGeocoderWarnings())->toHaveCount(4);

    // Without a Google key there is nothing to fall back to: not ready, and Google is still what is built
    config(['services.google_maps.api_key' => null]);
    expect(Geocoding::providerName())->toBe('faulty')
        ->and(fleetopsGeocoderProvider())->toBeInstanceOf(GoogleMaps::class);
    DB::table('settings')->where('key', GeocoderSettings::SETTING_KEY)->update(['value' => json_encode(['provider' => 'nowhere'])]);
    GeocoderSettings::forget();
    expect(Geocoding::canGeocode())->toBeFalse()
        ->and(Geocoding::providerName())->toBeNull()
        ->and(fleetopsGeocoderProvider())->toBeInstanceOf(GoogleMaps::class);
});

test('an address from a provider other than Google makes a place', function () {
    $place = Place::createFromAddress(fleetopsGeocoderAddress());

    expect($place)->toBeInstanceOf(Place::class)
        ->and($place->exists)->toBeFalse()
        ->and($place->street1)->toBe('1 Unter den Linden')
        ->and($place->building)->toBe('1')
        ->and($place->city)->toBe('Berlin')
        ->and($place->postal_code)->toBe('10117')
        ->and($place->neighborhood)->toBe('Mitte')
        ->and($place->province)->toBe('Berlin State')
        ->and($place->country)->toBe('DE')
        ->and($place->location->getLat())->toBe(52.517)
        ->and($place->location->getLng())->toBe(13.3889);

    // Only empty attributes are filled, and an address without a point leaves the location alone
    $own = new Place(['street1' => 'Depot gate', 'city' => 'Potsdam', 'postal_code' => '14467', 'neighborhood' => 'Nord', 'building' => 'B', 'province' => 'Brandenburg', 'country' => 'DE']);
    $own->setAttribute('location', new SpatialPoint(52.39, 13.06));
    $own->fillWithAddress(fleetopsGeocoderAddress(['latitude' => null, 'longitude' => null]));
    expect($own->only(['street1', 'city', 'postal_code', 'neighborhood', 'building', 'province', 'country']))->toBe(['street1' => 'Depot gate', 'city' => 'Potsdam', 'postal_code' => '14467', 'neighborhood' => 'Nord', 'building' => 'B', 'province' => 'Brandenburg', 'country' => 'DE'])
        ->and($own->location->getLat())->toBe(52.39);

    // What a provider's own address model adds is read when it is there
    $open                = FleetopsGeocoderOpenAddress::createFromArray(['providedBy' => 'nominatim', 'latitude' => 48.8584, 'longitude' => 2.2945, 'locality' => 'Paris', 'countryCode' => 'FR', 'country' => 'France']);
    $open->displayName   = 'Tour Eiffel, 5, Avenue Anatole France, Paris, France';
    $open->state         = 'Île-de-France';
    $open->neighbourhood = 'Gros-Caillou';
    $values              = Place::getAddressArray($open);
    expect($values['street1'])->toBe('Tour Eiffel, 5')
        ->and($values['name'])->toBe('Tour Eiffel, 5')
        ->and($values['neighborhood'])->toBe('Gros-Caillou')
        ->and($values['province'])->toBe('Île-de-France')
        ->and($values['country'])->toBe('FR')
        ->and($values['location']->getLat())->toBe(48.8584);

    // A short full line is used whole; with none, the name of what was found; with nothing, an empty street
    $open->displayName = 'Tour Eiffel, Paris';
    expect(Place::getAddressArray($open)['street1'])->toBe('Tour Eiffel, Paris');
    $open->displayName = null;
    $open->name        = 'Tour Eiffel';
    expect(Place::getAddressArray($open)['street1'])->toBe('Tour Eiffel');
    $open->name = null;
    $bare       = Place::getAddressArray(Address::createFromArray(['providedBy' => 'pelias']));
    expect(Place::getAddressArray($open)['street1'])->toBe('')
        ->and($bare)->not->toHaveKey('province')
        ->and($bare['country'])->toBeNull()
        ->and($bare['location']->getLat())->toBe(0.0)
        ->and(Place::getAddressArray(null))->toHaveKeys(['location'])->toHaveCount(1);

    // createFromMixed takes any provider's address
    expect(Place::createFromMixed(fleetopsGeocoderAddress(), [], false)->city)->toBe('Berlin');
});

test('the Google-named methods still take Google addresses and answer as before', function () {
    $address = GoogleAddress::createFromArray([
        'providedBy'   => 'google_maps',
        'latitude'     => 1.2816,
        'longitude'    => 103.8636,
        'streetNumber' => '1',
        'streetName'   => 'Marina Boulevard',
        'locality'     => 'Singapore',
        'postalCode'   => '018989',
        'adminLevels'  => [['name' => 'Central Region', 'code' => 'CR', 'level' => 1]],
        'country'      => 'Singapore',
        'countryCode'  => 'SG',
    ])->withNeighborhood('Downtown Core')->withFormattedAddress('1 Marina Boulevard, Singapore 018989');

    $created = Place::createFromGoogleAddress($address);
    $filled  = (new Place())->fillWithGoogleAddress($address);
    $values  = Place::getGoogleAddressArray($address);

    expect($created->street1)->toBe('1 Marina Boulevard')
        ->and($created->neighborhood)->toBe('Downtown Core')
        // Google results never filled the province, and still do not
        ->and($created->province)->toBeNull()
        ->and($filled->only(['street1', 'city', 'postal_code', 'country']))->toBe(['street1' => '1 Marina Boulevard', 'city' => 'Singapore', 'postal_code' => '018989', 'country' => 'SG'])
        ->and($values)->toEqual(Place::getAddressArray($address))
        ->and(array_keys($values))->toBe(['location', 'name', 'street1', 'postal_code', 'neighborhood', 'city', 'building', 'country'])
        ->and($values['street1'])->toBe('1 Marina Boulevard')
        ->and(Place::getGoogleAddressArray(null))->toHaveCount(1);

    // Without a street, the start of Google's formatted address
    $landmark = GoogleAddress::createFromArray(['providedBy' => 'google_maps', 'latitude' => 1.28, 'longitude' => 103.86])->withFormattedAddress('Marina Bay Sands, 10 Bayfront Ave, Singapore 018956');
    expect((new Place())->fillWithGoogleAddress($landmark)->street1)->toBe('Marina Bay Sands,  10 Bayfront Ave');

    foreach (['fillWithGoogleAddress', 'getGoogleAddressArray', 'createFromGoogleAddress', 'insertFromGoogleAddress'] as $method) {
        $parameter = (new ReflectionMethod(Place::class, $method))->getParameters()[0];
        expect(ltrim((string) $parameter->getType(), '?'))->toBe(GoogleAddress::class);
    }
});

test('the insert methods store what the address gives', function () {
    $probe = new class extends Place {
        public static array $inserted = [];

        public static function insertGetUuid($values = [], ?string $uuid = null)
        {
            static::$inserted[] = $values;

            return 'inserted-uuid';
        }
    };

    expect($probe::insertFromAddress(fleetopsGeocoderAddress()))->toBe('inserted-uuid')
        ->and($probe::$inserted[0])->toMatchArray(['street1' => '1 Unter den Linden', 'city' => 'Berlin', 'province' => 'Berlin State', 'country' => 'DE'])
        ->and($probe::insertFromGoogleAddress(GoogleAddress::createFromArray(['providedBy' => 'google_maps', 'latitude' => 1.28, 'longitude' => 103.86, 'streetNumber' => '10', 'streetName' => 'Bayfront Ave', 'locality' => 'Singapore'])))->toBe('inserted-uuid')
        ->and($probe::$inserted[1])->toMatchArray(['street1' => '10 Bayfront Ave', 'city' => 'Singapore'])
        ->and($probe::insertFromMixed(fleetopsGeocoderAddress(['locality' => 'Hamburg'])))->toBe('inserted-uuid')
        ->and($probe::$inserted[2]['city'])->toBe('Hamburg');
});

test('without a Google key, another provider answers place searches', function () {
    $address = fleetopsGeocoderAddress();
    $near    = fleetopsGeocoderAddress(['streetNumber' => '77', 'streetName' => 'Friedrichstrasse', 'latitude' => 52.5069, 'longitude' => 13.3904]);
    $photon  = fleetopsGeocoderRegister($this->registry, 'photon', ['schema' => []], new FleetopsGeocoderFakeProvider('photon', [$address], [$near]));
    GeocoderSettings::save(['provider' => 'photon'], $this->registry);

    expect(Geocoding::canGoogleGeocode())->toBeFalse()
        ->and(Geocoding::canGeocode())->toBeTrue();

    // Text near a point: a forward lookup only, since Photon has no keyword search around a point
    $found = PlaceSearch::geocode('Unter den Linden', 52.5, 13.4);
    expect($found)->toHaveCount(1)
        ->and($found->first())->toBeInstanceOf(Place::class)
        ->and($found->first()->street1)->toBe('1 Unter den Linden')
        ->and($found->first()->city)->toBe('Berlin')
        ->and(array_column($photon->asked, 0))->toBe(['forward']);

    // A point alone: the address there
    $photon->asked = [];
    $here          = PlaceSearch::geocode(null, 52.5069, 13.3904);
    expect($here->first()->street1)->toBe('77 Friedrichstrasse')
        ->and(array_column($photon->asked, 0))->toBe(['reverse']);

    // No geocoder ready at all: nothing is looked up
    GeocoderSettings::save(['provider' => 'google'], $this->registry);
    expect(Geocoding::canGeocode())->toBeFalse()
        ->and(PlaceSearch::geocode('Unter den Linden', 52.5, 13.4))->toHaveCount(0);

    // A provider that breaks while it is asked whether it is ready does not break the search
    fleetopsGeocoderRegister($this->registry, 'broken', ['schema' => [], 'available' => fn () => throw new RuntimeException('not ready')], new FleetopsGeocoderFakeProvider('broken', [$address], [$near]));
    DB::table('settings')->where('key', GeocoderSettings::SETTING_KEY)->update(['value' => json_encode(['provider' => 'broken'])]);
    GeocoderSettings::forget();
    expect(PlaceSearch::geocode('Unter den Linden', 52.5, 13.4))->toHaveCount(0);

    // A provider that only answers one direction is only asked that
    $forwardOnly = fleetopsGeocoderRegister($this->registry, 'postcodes', ['schema' => [], 'capabilities' => ['reverse' => false]], new FleetopsGeocoderFakeProvider('postcodes', [$address], [$near]));
    $reverseOnly = fleetopsGeocoderRegister($this->registry, 'whereami', ['schema' => [], 'capabilities' => ['forward' => false]], new FleetopsGeocoderFakeProvider('whereami', [$address], [$near]));
    GeocoderSettings::save(['provider' => 'postcodes'], $this->registry);
    expect(PlaceSearch::geocode(null, 52.5069, 13.3904))->toHaveCount(0)
        ->and(Geocoding::canGeocode('reverse'))->toBeFalse()
        ->and($forwardOnly->asked)->toBe([]);
    GeocoderSettings::save(['provider' => 'whereami'], $this->registry);
    expect(PlaceSearch::geocode('Unter den Linden', 52.5, 13.4))->toHaveCount(0)
        ->and($reverseOnly->asked)->toBe([]);
});

test('a failed reverse lookup keeps the coordinates and does not throw', function () {
    $point  = new SpatialPoint(52.5069, 13.3904);
    $photon = fleetopsGeocoderRegister($this->registry, 'photon', ['schema' => []], new FleetopsGeocoderFakeProvider('photon', [], new RuntimeException('photon is down')));
    GeocoderSettings::save(['provider' => 'photon'], $this->registry);

    $place = Place::createFromReverseGeocodingLookup($point);
    expect($place)->toBeInstanceOf(Place::class)
        ->and($place->street1)->toBeNull()
        ->and($place->location->getLat())->toBe(52.5069)
        ->and($place->location->getLng())->toBe(13.3904)
        ->and(fleetopsGeocoderWarnings())->toContain('Reverse geocoding lookup failed: photon is down');

    // An address the provider gives without a point is placed at the point that was asked for
    $photon->reverse = [fleetopsGeocoderAddress(['latitude' => null, 'longitude' => null])];
    $named           = Place::createFromReverseGeocodingLookup($point);
    expect($named->street1)->toBe('1 Unter den Linden')
        ->and($named->location->getLat())->toBe(52.5069);

    // Nothing found: the point alone
    $photon->reverse = [];
    expect(Place::createFromReverseGeocodingLookup($point)->location->getLng())->toBe(13.3904);
});

test('the admin endpoints list the providers, save the choice and refuse what cannot work', function () {
    fleetopsGeocoderRegister($this->registry, 'mapbox');
    $controller = new FleetopsGeocoderSettingControllerProbe();

    $settings = $controller->getAdminGeocoderSettings()->getData(true);
    expect($settings['provider'])->toBe('google')
        ->and($settings['timeout'])->toBe(2)
        ->and($settings['google_fallback'])->toBeTrue()
        ->and($settings['settings']['google'])->toBe([])
        ->and(array_column($settings['providers'], 'key'))->toBe(['google', 'nominatim', 'pelias', 'photon', 'mapbox'])
        ->and($settings['providers'][0])->toMatchArray(['name' => 'Google Maps', 'available' => true, 'capabilities' => ['forward' => true, 'reverse' => true, 'nearby' => true], 'schema' => []])
        ->and($settings['providers'][4]['schema'][0])->toMatchArray(['key' => 'url', 'label' => 'Server URL', 'type' => 'url', 'required' => true]);

    $saved = $controller->saveAdminGeocoderSettings(new Request([
        'provider'        => 'mapbox',
        'timeout'         => 5,
        'google_fallback' => false,
        'providers'       => ['mapbox' => ['url' => 'https://geo.example.com', 'token' => 'tok-secret']],
        'ignored'         => 'not a setting',
    ]))->getData(true);
    expect($saved['provider'])->toBe('mapbox')
        ->and($saved['timeout'])->toBe(5)
        ->and($saved['google_fallback'])->toBeFalse()
        ->and($saved['settings']['mapbox'])->toBe(['url' => 'https://geo.example.com', 'token' => ''])
        ->and($saved['secrets']['mapbox'])->toBe(['token' => true])
        ->and(json_encode($saved))->not->toContain('tok-secret');

    $refused = $controller->saveAdminGeocoderSettings(new Request(['provider' => 'mapbox', 'providers' => ['mapbox' => ['url' => 'file:///etc/passwd']]]));
    expect($refused->getStatusCode())->toBe(422)
        ->and($refused->getData(true)['error'])->toBe('Mapbox: Server URL must be an http or https URL.')
        ->and(GeocoderSettings::settings()['providers']['mapbox']['url'])->toBe('https://geo.example.com');

    // The registry and HTTP client the controller uses outside tests
    $resolve = new ReflectionMethod(SettingController::class, 'geocoderProviders');
    expect($resolve->invoke($controller))->toBe($this->registry)
        ->and($controller->realHttpClient(null)->getConfig('timeout'))->toBeNull()
        ->and($controller->realHttpClient(3)->getConfig('timeout'))->toBe(3)
        ->and($controller->realHttpClient(3)->getConfig('connect_timeout'))->toBe(3);
});

test('the test endpoint looks an address up with unsaved settings and reports the result or the error', function () {
    $address = fleetopsGeocoderAddress();
    $mapbox  = fleetopsGeocoderRegister($this->registry, 'mapbox', [], new FleetopsGeocoderFakeProvider('mapbox', [$address]));
    GeocoderSettings::save(['providers' => ['mapbox' => ['url' => 'https://saved.example.com', 'token' => 'tok-secret']]], $this->registry);
    $controller = new FleetopsGeocoderSettingControllerProbe();

    $found = $controller->testAdminGeocoder(new Request(['provider' => 'Mapbox', 'address' => ' Unter den Linden 1 ', 'timeout' => 9, 'settings' => ['url' => 'https://try.example.com', 'token' => '']]))->getData(true);
    expect($found)->toBe([
        'status'   => 'ok',
        'provider' => 'mapbox',
        'result'   => ['address' => '1 Unter den Linden, Berlin, Berlin State, 10117, DE', 'latitude' => 52.517, 'longitude' => 13.3889],
    ])
        // The unsaved URL with the saved secret, the submitted timeout, and nothing saved by testing
        ->and($GLOBALS['fleetopsGeocoderBuilt'][0][1])->toBe(['url' => 'https://try.example.com', 'token' => 'tok-secret'])
        ->and($controller->clients[0]->getConfig('timeout'))->toBe(9)
        ->and($mapbox->asked)->toBe([['forward', 'Unter den Linden 1', 'en']])
        ->and(GeocoderSettings::settings()['provider'])->toBe('google')
        ->and(GeocoderSettings::settings()['providers']['mapbox']['url'])->toBe('https://saved.example.com');

    // Google is tested with the client it is always built with
    config(['services.google_maps.api_key' => 'google-key']);
    $this->registry->register(new GeocoderProviderDescriptor(['key' => 'google', 'factory' => fn () => new FleetopsGeocoderFakeProvider('google', [fleetopsGeocoderAddress(['latitude' => null, 'longitude' => null])])]));
    $google = $controller->testAdminGeocoder(new Request(['provider' => 'google', 'address' => 'Berlin']))->getData(true);
    expect($google['status'])->toBe('ok')
        ->and($google['result']['latitude'])->toBeNull()
        ->and($controller->clients[1]->getConfig('timeout'))->toBeNull();

    $mapbox->forward = [];
    expect($controller->testAdminGeocoder(new Request(['provider' => 'mapbox', 'address' => 'Nowhere', 'settings' => ['url' => 'https://try.example.com']]))->getData(true))
        ->toBe(['status' => 'error', 'provider' => 'mapbox', 'error' => 'No result for this address.']);

    $mapbox->forward = new RuntimeException('Connection timed out after 2 seconds');
    expect($controller->testAdminGeocoder(new Request(['provider' => 'mapbox', 'address' => 'Berlin', 'settings' => ['url' => 'https://try.example.com']]))->getData(true))
        ->toBe(['status' => 'error', 'provider' => 'mapbox', 'error' => 'Connection timed out after 2 seconds']);

    $blank = $controller->testAdminGeocoder(new Request(['provider' => 'mapbox', 'address' => '  ']));
    $bad   = $controller->testAdminGeocoder(new Request(['provider' => 'mapbox', 'address' => 'Berlin', 'settings' => ['url' => '']]));
    $none  = $controller->testAdminGeocoder(new Request(['address' => 'Berlin']));
    expect($blank->getStatusCode())->toBe(422)
        ->and($blank->getData(true)['error'])->toBe('Enter an address to look up.')
        ->and($bad->getStatusCode())->toBe(422)
        ->and($bad->getData(true)['error'])->toBe('Mapbox: Server URL is required.')
        ->and($none->getStatusCode())->toBe(422)
        ->and($none->getData(true)['error'])->toBe('The geocoding provider is not registered.');
});

/*
 * An organization's own geocoder: what the administrator allows, the order
 * providers are resolved in, hosts the server may not call, and the
 * organization's endpoints.
 */

/** Lets organizations choose from these providers, and registers them as extensions would. */
function fleetopsGeocoderAllowOrganizations(GeocoderProviderRegistry $registry, array $providers = ['ownmap']): void
{
    GeocoderSettings::save(['organizations' => ['enabled' => true, 'providers' => $providers]], $registry);
}

/** Stores an organization's settings as they are, without the checks saving them makes. */
function fleetopsGeocoderStoreForCompany(string $company, array $settings): void
{
    $key = 'company.' . $company . '.' . OrganizationGeocoderSettings::SETTING_KEY;
    DB::table('settings')->where('key', $key)->delete();
    DB::table('settings')->insert(['key' => $key, 'value' => json_encode($settings)]);
    OrganizationGeocoderSettings::forget($company);
}

test('organizations may not use their own geocoder until the administrator allows it, and never Google', function () {
    fleetopsGeocoderRegister($this->registry, 'ownmap');

    expect(GeocoderSettings::allowsOrganizations())->toBeFalse()
        ->and(GeocoderSettings::allowsOrganizationProvider('ownmap'))->toBeFalse();

    // Ticking providers without switching organizations on allows nothing
    GeocoderSettings::save(['organizations' => ['providers' => ['ownmap']]], $this->registry);
    expect(GeocoderSettings::allowsOrganizationProvider('ownmap'))->toBeFalse();

    $saved = GeocoderSettings::save(['organizations' => ['enabled' => 'true', 'providers' => [' OwnMap ', 'google', '', ['nested'], 'ownmap', 'photon'], 'ignored' => true]], $this->registry);
    expect($saved['organizations'])->toBe(['enabled' => true, 'providers' => ['ownmap', 'photon']])
        ->and(GeocoderSettings::allowsOrganizations())->toBeTrue()
        ->and(GeocoderSettings::allowsOrganizationProvider(' OWNMAP '))->toBeTrue()
        ->and(GeocoderSettings::allowsOrganizationProvider('google'))->toBeFalse()
        ->and(GeocoderSettings::allowsOrganizationProvider(null))->toBeFalse();

    // Saving something else keeps the policy, and the admin panel is given it
    GeocoderSettings::save(['timeout' => 4], $this->registry);
    expect(GeocoderSettings::settings()['organizations'])->toBe(['enabled' => true, 'providers' => ['ownmap', 'photon']])
        ->and(GeocoderSettings::forConsole($this->registry)['organizations'])->toBe(['enabled' => true, 'providers' => ['ownmap', 'photon']]);

    $controller = new FleetopsGeocoderSettingControllerProbe();
    $off        = $controller->saveAdminGeocoderSettings(new Request(['organizations' => ['enabled' => false]]))->getData(true);
    expect($off['organizations'])->toBe(['enabled' => false, 'providers' => ['ownmap', 'photon']]);
});

test('the organization own geocoder answers before the system one, for that organization only', function () {
    $address = fleetopsGeocoderAddress();
    $mapbox  = fleetopsGeocoderRegister($this->registry, 'mapbox', [], new FleetopsGeocoderFakeProvider('mapbox', [$address], [$address]));
    $ownmap  = fleetopsGeocoderRegister($this->registry, 'ownmap', ['capabilities' => ['reverse' => false]], new FleetopsGeocoderFakeProvider('ownmap', [$address]));
    GeocoderSettings::save(['provider' => 'mapbox', 'timeout' => 6, 'google_fallback' => true, 'providers' => ['mapbox' => ['url' => 'https://system.example.com', 'token' => 'system-secret']]], $this->registry);
    fleetopsGeocoderAllowOrganizations($this->registry);
    OrganizationGeocoderSettings::save('company-a', ['provider' => 'ownmap', 'providers' => ['ownmap' => ['url' => 'https://a.example.com/', 'token' => 'a-secret']]], $this->registry);

    // No organization in context, as in a queued job or a console command: the system geocoder
    expect(Geocoding::companyUuid())->toBeNull()
        ->and(Geocoding::providerName())->toBe('mapbox')
        ->and(Geocoding::providerSource())->toBe('system')
        ->and(Geocoding::supports('reverse'))->toBeTrue()
        ->and(fleetopsGeocoderProvider())->toBe($mapbox);

    // The organization that has its own
    session(['company' => 'company-a']);
    $GLOBALS['fleetopsGeocoderBuilt'] = [];
    expect(Geocoding::companyUuid())->toBe('company-a')
        ->and(Geocoding::providerName())->toBe('ownmap')
        ->and(Geocoding::providerSource())->toBe('organization')
        ->and(Geocoding::systemProviderName())->toBe('mapbox')
        // What can be looked up is what the organization's provider can do
        ->and(Geocoding::supports('forward'))->toBeTrue()
        ->and(Geocoding::supports('reverse'))->toBeFalse()
        ->and(fleetopsGeocoderProvider())->toBe($ownmap);
    [$name, $settings, $http] = $GLOBALS['fleetopsGeocoderBuilt'][0];
    expect($name)->toBe('ownmap')
        ->and($settings)->toBe(['url' => 'https://a.example.com', 'token' => 'a-secret'])
        // The administrator's timeout, and no following a redirect off the organization's server
        ->and($http->getConfig('timeout'))->toBe(6)
        ->and($http->getConfig('allow_redirects'))->toBeFalse()
        ->and(Geocoding::lookupAddress('Unter den Linden 1')->first())->toBe($address)
        ->and($mapbox->asked)->toBe([]);

    // Another organization in the same process gets the system geocoder, and its settings
    session(['company' => 'company-b']);
    $GLOBALS['fleetopsGeocoderBuilt'] = [];
    expect(Geocoding::providerName())->toBe('mapbox')
        ->and(Geocoding::providerSource())->toBe('system')
        ->and(Geocoding::supports('reverse'))->toBeTrue()
        ->and(fleetopsGeocoderProvider())->toBe($mapbox)
        ->and($GLOBALS['fleetopsGeocoderBuilt'][0][1])->toBe(['url' => 'https://system.example.com', 'token' => 'system-secret'])
        ->and($GLOBALS['fleetopsGeocoderBuilt'][0][2]->getConfig('allow_redirects'))->not->toBeFalse();

    // And a third with its own gets its own, not the first one's
    OrganizationGeocoderSettings::save('company-c', ['provider' => 'ownmap', 'providers' => ['ownmap' => ['url' => 'https://c.example.com', 'token' => 'c-secret']]], $this->registry);
    session(['company' => 'company-c']);
    $GLOBALS['fleetopsGeocoderBuilt'] = [];
    fleetopsGeocoderProvider();
    expect($GLOBALS['fleetopsGeocoderBuilt'][0][1])->toBe(['url' => 'https://c.example.com', 'token' => 'c-secret']);
    session(['company' => 'company-a']);
    $GLOBALS['fleetopsGeocoderBuilt'] = [];
    fleetopsGeocoderProvider();
    expect($GLOBALS['fleetopsGeocoderBuilt'][0][1])->toBe(['url' => 'https://a.example.com', 'token' => 'a-secret']);

    // Google follows the organization's provider when it is the fallback and has a key
    config(['services.google_maps.api_key' => 'google-key']);
    $provider = fleetopsGeocoderProvider();
    expect($provider)->toBeInstanceOf(FallbackProvider::class)
        ->and($provider->providers()[0])->toBe($ownmap)
        ->and($provider->providers()[1])->toBeInstanceOf(GoogleMaps::class)
        ->and(count($provider->providers()))->toBe(2)
        ->and(Geocoding::providerName())->toBe('ownmap')
        ->and(Geocoding::supports('nearby'))->toBeTrue();

    // Also when Google is the system geocoder itself
    GeocoderSettings::save(['provider' => 'google'], $this->registry);
    expect(fleetopsGeocoderProvider()->providers()[0])->toBe($ownmap)
        ->and(Geocoding::systemProviderName())->toBe('google');
    GeocoderSettings::save(['provider' => 'mapbox', 'google_fallback' => false], $this->registry);
    expect(fleetopsGeocoderProvider())->toBe($ownmap);

    // A geocoder bound in the container still comes first
    $bound = new StatefulGeocoder(new FleetopsGeocoderFakeProvider('bound'), 'en');
    app()->instance('fleetops.geocoder', $bound);
    expect(Geocoding::geocoder())->toBe($bound)
        ->and(Geocoding::providerName())->toBe('custom')
        ->and(Geocoding::providerSource())->toBe('custom')
        ->and(Geocoding::systemProviderName())->toBe('custom');
    app()->forgetInstance('fleetops.geocoder');
    app()->offsetUnset('fleetops.geocoder');

    // A session that cannot be read is no organization
    $GLOBALS['fleetopsGeocoderSessionDown'] = true;
    expect(Geocoding::companyUuid())->toBeNull()
        ->and(Geocoding::providerName())->toBe('mapbox');
    $GLOBALS['fleetopsGeocoderSessionDown'] = false;

    // Nothing ready at all
    config(['services.google_maps.api_key' => null]);
    session(['company' => null]);
    GeocoderSettings::save(['provider' => 'google'], $this->registry);
    expect(Geocoding::providerName())->toBeNull()
        ->and(Geocoding::providerSource())->toBeNull()
        ->and(Geocoding::systemProviderName())->toBeNull();
});

test('a stored organization geocoder is ignored when it may not or cannot be used', function () {
    $address = fleetopsGeocoderAddress();
    $mapbox  = fleetopsGeocoderRegister($this->registry, 'mapbox', [], new FleetopsGeocoderFakeProvider('mapbox', [$address]));
    $ownmap  = fleetopsGeocoderRegister($this->registry, 'ownmap', [], new FleetopsGeocoderFakeProvider('ownmap', [$address]));
    GeocoderSettings::save(['provider' => 'mapbox', 'providers' => ['mapbox' => ['url' => 'https://system.example.com']]], $this->registry);
    session(['company' => 'company-a']);
    $own = ['provider' => 'ownmap', 'providers' => ['ownmap' => ['url' => 'https://a.example.com']]];
    fleetopsGeocoderStoreForCompany('company-a', $own);

    // The administrator has not allowed organizations their own geocoder
    expect(Geocoding::providerName())->toBe('mapbox')
        ->and(fleetopsGeocoderProvider())->toBe($mapbox)
        ->and(OrganizationGeocoderSettings::resolve('company-a', $this->registry))->toBeNull();

    // Allowed, but not this provider
    fleetopsGeocoderAllowOrganizations($this->registry, ['photon']);
    expect(Geocoding::providerName())->toBe('mapbox');

    // Allowed: it answers
    fleetopsGeocoderAllowOrganizations($this->registry, ['ownmap', 'missing', 'absent']);
    expect(Geocoding::providerName())->toBe('ownmap')
        ->and(fleetopsGeocoderProvider())->toBe($ownmap);

    // Switched off again: the stored settings stay, unused
    GeocoderSettings::save(['organizations' => ['enabled' => false]], $this->registry);
    expect(Geocoding::providerName())->toBe('mapbox')
        ->and(OrganizationGeocoderSettings::settings('company-a')['provider'])->toBe('ownmap');
    GeocoderSettings::save(['organizations' => ['enabled' => true]], $this->registry);

    // A provider that is not registered, not installed, or missing a required setting
    fleetopsGeocoderStoreForCompany('company-a', ['provider' => 'missing']);
    expect(Geocoding::providerName())->toBe('mapbox');
    fleetopsGeocoderRegister($this->registry, 'absent', ['available' => fn () => false]);
    fleetopsGeocoderStoreForCompany('company-a', ['provider' => 'absent', 'providers' => ['absent' => ['url' => 'https://a.example.com']]]);
    expect(Geocoding::providerName())->toBe('mapbox');
    fleetopsGeocoderStoreForCompany('company-a', ['provider' => 'ownmap', 'providers' => ['ownmap' => ['token' => 'only-a-token']]]);
    expect(Geocoding::providerName())->toBe('mapbox');

    // No provider chosen, a value that is not settings, no organization, and a settings store that is down
    fleetopsGeocoderStoreForCompany('company-a', ['providers' => ['ownmap' => ['url' => 'https://a.example.com'], 'bad' => 'string']]);
    expect(Geocoding::providerName())->toBe('mapbox')
        ->and(OrganizationGeocoderSettings::settings('company-a'))->toBe(['provider' => null, 'providers' => ['ownmap' => ['url' => 'https://a.example.com']], 'hosts_allowed' => false]);
    fleetopsGeocoderStoreForCompany('company-a', ['ownmap']);
    DB::table('settings')->where('key', 'company.company-a.geocoder')->update(['value' => json_encode('ownmap')]);
    expect(Geocoding::providerName())->toBe('mapbox')
        ->and(OrganizationGeocoderSettings::settings(null))->toBe(['provider' => null, 'providers' => [], 'hosts_allowed' => false])
        ->and(OrganizationGeocoderSettings::resolve(null, $this->registry))->toBeNull();

    // A cache store that cannot hold the settings, or is down, does not take the organization's geocoder away
    fleetopsGeocoderStoreForCompany('company-a', $own);
    Cache::swap(new class {
        public function __call($method, $arguments)
        {
            throw new RuntimeException('cache down');
        }
    });
    expect(OrganizationGeocoderSettings::resolve('company-a', $this->registry)['descriptor']->key)->toBe('ownmap');
    OrganizationGeocoderSettings::forget('company-a');
    Cache::swap(new Illuminate\Cache\Repository(new Illuminate\Cache\ArrayStore()));

    // A provider that breaks while it is asked whether it is ready leaves the organization on the system geocoder
    fleetopsGeocoderRegister($this->registry, 'ownmap', ['configured' => fn () => throw new RuntimeException('not ready')], $ownmap);
    expect(Geocoding::providerName())->toBe('mapbox')
        ->and(fleetopsGeocoderWarnings())->toBe([])
        ->and(fleetopsGeocoderProvider())->toBe($mapbox)
        ->and(fleetopsGeocoderWarnings())->toBe(['The organization geocoder could not be resolved: not ready']);

    // A settings store that is down is an organization without settings
    DB::connection()->getSchemaBuilder()->drop('settings');
    expect(OrganizationGeocoderSettings::settings('company-z'))->toBe(['provider' => null, 'providers' => [], 'hosts_allowed' => false]);
});

test('an organization geocoder may only point at public addresses, when saved and again when it is built', function () {
    $address = fleetopsGeocoderAddress();
    $mapbox  = fleetopsGeocoderRegister($this->registry, 'mapbox', [], new FleetopsGeocoderFakeProvider('mapbox', [$address]));
    $ownmap  = fleetopsGeocoderRegister($this->registry, 'ownmap', [], new FleetopsGeocoderFakeProvider('ownmap', [$address]));
    // The administrator's own server may be private, as for routing
    GeocoderSettings::save(['provider' => 'mapbox', 'providers' => ['mapbox' => ['url' => 'http://10.0.0.9:8080']]], $this->registry);
    expect(GeocoderSettings::violation(['provider' => 'mapbox', 'providers' => ['mapbox' => ['url' => 'http://10.0.0.9:8080']]], $this->registry))->toBeNull();
    fleetopsGeocoderAllowOrganizations($this->registry);
    session(['company' => 'company-a']);

    $violation = fn (string $url) => OrganizationGeocoderSettings::violation('company-a', ['provider' => 'ownmap', 'providers' => ['ownmap' => ['url' => $url]]], $this->registry);
    expect($violation('https://geo.example.com'))->toBeNull()
        ->and($violation('http://10.0.0.5:8080'))->toBe('Ownmap: Server URL must not point to a private, loopback or reserved address.')
        ->and($violation('http://127.0.0.1'))->toBe('Ownmap: Server URL must not point to a private, loopback or reserved address.')
        ->and($violation('http://169.254.169.254/latest/meta-data'))->toBe('Ownmap: Server URL must not point to a private, loopback or reserved address.')
        ->and($violation('http://[::1]:8080'))->toBe('Ownmap: Server URL must not point to a private, loopback or reserved address.')
        // A name that resolves to a private address, or to nothing
        ->and($violation('https://internal.example.com'))->toBe('Ownmap: Server URL must not point to a private, loopback or reserved address.')
        ->and($violation('https://nowhere.example.com'))->toBe('Ownmap: Server URL could not be resolved.')
        ->and($violation('https://user:pass@geo.example.com'))->toBe('Ownmap: Server URL must not contain credentials.')
        ->and($violation('file:///etc/passwd'))->toBe('Ownmap: Server URL must be an http or https URL.');

    // A stored host that does not pass is ignored when the geocoder is built: the system provider answers
    foreach (['http://10.0.0.5:8080', 'http://169.254.169.254', 'https://internal.example.com'] as $url) {
        fleetopsGeocoderStoreForCompany('company-a', ['provider' => 'ownmap', 'providers' => ['ownmap' => ['url' => $url]]]);
        expect(OrganizationGeocoderSettings::settings('company-a')['hosts_allowed'])->toBeFalse()
            ->and(Geocoding::providerName())->toBe('mapbox')
            ->and(Geocoding::providerSource())->toBe('system')
            ->and(fleetopsGeocoderProvider())->toBe($mapbox);
    }

    // A host that passed when it was saved and no longer does stops being used once the cached check expires
    OrganizationGeocoderSettings::save('company-a', ['provider' => 'ownmap', 'providers' => ['ownmap' => ['url' => 'https://moved.example.com']]], $this->registry);
    expect(Geocoding::providerName())->toBe('ownmap');
    HostPolicy::resolveHostsUsing(fn () => ['192.168.1.20']);
    expect(Geocoding::providerName())->toBe('ownmap');
    OrganizationGeocoderSettings::forget('company-a');
    expect(Geocoding::providerName())->toBe('mapbox')
        ->and(fleetopsGeocoderProvider())->toBe($mapbox);

    // A self-hosted install may allow private hosts
    config(['fleetops.geocoder.allow_private_hosts' => true]);
    OrganizationGeocoderSettings::forget('company-a');
    expect(OrganizationGeocoderSettings::allowsPrivateHosts())->toBeTrue()
        ->and($violation('http://10.0.0.5:8080'))->toBeNull()
        ->and(Geocoding::providerName())->toBe('ownmap')
        ->and(fleetopsGeocoderProvider())->toBe($ownmap);
});

test('the organization endpoints show, save, test and clear its own geocoder without the system settings', function () {
    $address = fleetopsGeocoderAddress();
    fleetopsGeocoderRegister($this->registry, 'mapbox');
    $ownmap = fleetopsGeocoderRegister($this->registry, 'ownmap', [
        'schema' => [
            ['key' => 'url', 'label' => 'Server URL', 'type' => 'url', 'required' => true],
            ['key' => 'token', 'label' => 'Token', 'type' => 'secret'],
            ['key' => 'layer', 'label' => 'Layer', 'type' => 'select', 'options' => ['address', 'venue'], 'default' => 'address'],
        ],
    ], new FleetopsGeocoderFakeProvider('ownmap', [$address]));
    fleetopsGeocoderRegister($this->registry, 'absent', ['available' => fn () => false, 'schema' => []]);
    GeocoderSettings::save(['provider' => 'mapbox', 'timeout' => 7, 'providers' => ['mapbox' => ['url' => 'https://system.example.com', 'token' => 'system-secret']]], $this->registry);
    $controller = new FleetopsGeocoderSettingControllerProbe();

    // Without an organization there is nothing to show or change
    foreach ([$controller->getGeocoderSettings(), $controller->saveGeocoderSettings(new Request()), $controller->clearGeocoderSettings(), $controller->testGeocoder(new Request(['address' => 'Berlin']))] as $response) {
        expect($response->getStatusCode())->toBe(400);
    }

    // Not allowed: nothing to choose, and saving or testing is refused
    session(['company' => 'company-a']);
    $shown = $controller->getGeocoderSettings()->getData(true);
    expect($shown)->toBe([
        'allowed'              => false,
        'provider'             => null,
        'settings'             => [],
        'secrets'              => [],
        'providers'            => [],
        'source'               => 'system',
        'active_provider'      => 'mapbox',
        'active_provider_name' => 'Mapbox',
        'system_provider'      => 'mapbox',
        'system_provider_name' => 'Mapbox',
    ]);
    $refused = $controller->saveGeocoderSettings(new Request(['provider' => 'ownmap', 'providers' => ['ownmap' => ['url' => 'https://a.example.com']]]));
    $untried = $controller->testGeocoder(new Request(['provider' => 'ownmap', 'address' => 'Berlin', 'settings' => ['url' => 'https://a.example.com']]));
    expect($refused->getStatusCode())->toBe(422)
        ->and($refused->getData(true)['error'])->toBe('The administrator has not allowed organizations to use their own geocoder.')
        ->and($untried->getStatusCode())->toBe(422)
        ->and($ownmap->asked)->toBe([]);

    // Allowed: the providers the administrator ticked, with their schema, and nothing of the system's settings
    fleetopsGeocoderAllowOrganizations($this->registry, ['ownmap', 'absent']);
    $shown = $controller->getGeocoderSettings()->getData(true);
    expect($shown['allowed'])->toBeTrue()
        ->and(array_column($shown['providers'], 'key'))->toBe(['ownmap', 'absent'])
        ->and($shown['providers'][0]['schema'][2])->toMatchArray(['key' => 'layer', 'type' => 'select', 'default' => 'address'])
        ->and($shown['settings']['ownmap'])->toBe(['url' => '', 'token' => '', 'layer' => 'address'])
        ->and($shown['secrets']['ownmap'])->toBe(['token' => false])
        ->and(json_encode($shown))->not->toContain('system.example.com')
        ->and(json_encode($shown))->not->toContain('system-secret')
        ->and(json_encode($shown))->not->toContain('timeout');

    // What may not be saved
    $save = fn (array $input) => $controller->saveGeocoderSettings(new Request($input));
    expect($save(['provider' => 'mapbox'])->getData(true)['error'])->toBe('This geocoding provider is not offered to organizations.')
        ->and($save(['provider' => 'google'])->getData(true)['error'])->toBe('This geocoding provider is not offered to organizations.')
        ->and($save(['provider' => ['ownmap']])->getData(true)['error'])->toBe('This geocoding provider is not offered to organizations.')
        ->and($save(['provider' => 'absent'])->getData(true)['error'])->toBe('The Absent provider is not installed.')
        ->and($save(['providers' => ['mapbox' => ['url' => 'https://a.example.com']]])->getData(true)['error'])->toBe('This geocoding provider is not offered to organizations.')
        ->and($save(['provider' => 'ownmap', 'providers' => ['ownmap' => ['token' => 'a-secret']]])->getData(true)['error'])->toBe('Ownmap: Server URL is required.')
        ->and($save(['provider' => 'ownmap', 'providers' => ['ownmap' => ['url' => 'http://10.0.0.5']]])->getData(true)['error'])->toBe('Ownmap: Server URL must not point to a private, loopback or reserved address.')
        ->and($save(['provider' => 'ownmap', 'providers' => ['ownmap' => ['url' => 'https://a.example.com', 'layer' => 'street']]])->getData(true)['error'])->toBe('Ownmap: Layer is not one of the choices.')
        ->and($save(['provider' => 'ownmap', 'providers' => ['ownmap' => ['url' => 'http://10.0.0.5']]])->getStatusCode())->toBe(422)
        ->and(DB::table('settings')->where('key', 'company.company-a.geocoder')->exists())->toBeFalse();

    // Saved: the secret is stored encrypted and never handed back; unknown providers and values are skipped
    $saved  = $save(['provider' => ' OwnMap ', 'providers' => ['ownmap' => ['url' => 'https://a.example.com/', 'token' => 'a-secret', 'layer' => 'venue', 'extra' => 'x'], 'unknown' => ['url' => 'x'], 'absent' => 'not settings'], 'timeout' => 30])->getData(true);
    $stored = DB::table('settings')->where('key', 'company.company-a.geocoder')->value('value');
    expect($saved['provider'])->toBe('ownmap')
        ->and($saved['settings']['ownmap'])->toBe(['url' => 'https://a.example.com', 'token' => '', 'layer' => 'venue'])
        ->and($saved['secrets']['ownmap'])->toBe(['token' => true])
        ->and($saved['source'])->toBe('organization')
        ->and($saved['active_provider'])->toBe('ownmap')
        ->and($saved['active_provider_name'])->toBe('Ownmap')
        ->and($saved['system_provider'])->toBe('mapbox')
        ->and(json_encode($saved))->not->toContain('a-secret')
        ->and($stored)->not->toContain('a-secret')
        ->and($stored)->not->toContain('extra')
        ->and(GeocoderSettings::settings()['timeout'])->toBe(7);

    // A secret left empty is kept; the test lookup uses the unsaved settings with it, and saves nothing
    $save(['providers' => ['ownmap' => ['url' => 'https://a.example.com', 'token' => '']]]);
    $GLOBALS['fleetopsGeocoderBuilt'] = [];
    $found                            = $controller->testGeocoder(new Request(['provider' => 'ownmap', 'address' => ' Unter den Linden 1 ', 'timeout' => 30, 'settings' => ['url' => 'https://try.example.com', 'token' => '']]))->getData(true);
    $client                           = end($controller->clients);
    expect($found)->toBe([
        'status'   => 'ok',
        'provider' => 'ownmap',
        'result'   => ['address' => '1 Unter den Linden, Berlin, Berlin State, 10117, DE', 'latitude' => 52.517, 'longitude' => 13.3889],
    ])
        ->and($GLOBALS['fleetopsGeocoderBuilt'][0][1])->toBe(['url' => 'https://try.example.com', 'token' => 'a-secret', 'layer' => 'address'])
        // The administrator's timeout, not one the organization sends, and no following redirects
        ->and($client->getConfig('timeout'))->toBe(7)
        ->and($client->getConfig('allow_redirects'))->toBeFalse()
        ->and(OrganizationGeocoderSettings::settings('company-a')['providers']['ownmap']['url'])->toBe('https://a.example.com');

    // The same checks as saving apply to a test lookup
    $private = $controller->testGeocoder(new Request(['provider' => 'ownmap', 'address' => 'Berlin', 'settings' => ['url' => 'http://169.254.169.254']]));
    $other   = $controller->testGeocoder(new Request(['provider' => 'mapbox', 'address' => 'Berlin', 'settings' => ['url' => 'https://a.example.com']]));
    $blank   = $controller->testGeocoder(new Request(['provider' => 'ownmap', 'address' => ' ']));
    $asked   = count($ownmap->asked);
    expect($private->getStatusCode())->toBe(422)
        ->and($private->getData(true)['error'])->toBe('Ownmap: Server URL must not point to a private, loopback or reserved address.')
        ->and($other->getStatusCode())->toBe(422)
        ->and($blank->getData(true)['error'])->toBe('Enter an address to look up.')
        ->and($asked)->toBe(1);
    $ownmap->forward = new RuntimeException('Connection refused');
    expect($controller->testGeocoder(new Request(['provider' => 'ownmap', 'address' => 'Berlin', 'settings' => ['url' => 'https://try.example.com']]))->getData(true))
        ->toBe(['status' => 'error', 'provider' => 'ownmap', 'error' => 'Connection refused']);

    // `false` removes the secret
    $removed = $save(['providers' => ['ownmap' => ['url' => 'https://a.example.com', 'token' => false]]])->getData(true);
    expect($removed['secrets']['ownmap'])->toBe(['token' => false]);

    // Another organization sees none of it
    session(['company' => 'company-b']);
    $other = $controller->getGeocoderSettings()->getData(true);
    expect($other['provider'])->toBeNull()
        ->and($other['settings']['ownmap']['url'])->toBe('')
        ->and($other['source'])->toBe('system')
        ->and(json_encode($other))->not->toContain('a.example.com');

    // Back to the system geocoder: the settings are removed, also when organizations are no longer allowed
    session(['company' => 'company-a']);
    GeocoderSettings::save(['organizations' => ['enabled' => false]], $this->registry);
    $cleared = $controller->clearGeocoderSettings()->getData(true);
    expect($cleared['provider'])->toBeNull()
        ->and($cleared['allowed'])->toBeFalse()
        ->and($cleared['source'])->toBe('system')
        ->and(DB::table('settings')->where('key', 'company.company-a.geocoder')->exists())->toBeFalse()
        ->and(Geocoding::providerName())->toBe('mapbox');

    // A geocoder bound in the container is named as such
    app()->instance('fleetops.geocoder', new StatefulGeocoder(new FleetopsGeocoderFakeProvider('bound'), 'en'));
    expect($controller->getGeocoderSettings()->getData(true))->toMatchArray(['source' => 'custom', 'active_provider' => 'custom', 'active_provider_name' => 'Custom geocoder', 'system_provider_name' => 'Custom geocoder']);
    app()->forgetInstance('fleetops.geocoder');
    app()->offsetUnset('fleetops.geocoder');

    // And none at all as none
    GeocoderSettings::save(['provider' => 'google'], $this->registry);
    expect($controller->getGeocoderSettings()->getData(true))->toMatchArray(['source' => null, 'active_provider' => null, 'active_provider_name' => null, 'system_provider_name' => null]);
});

test('the http client an organization geocoder is built with does not follow redirects', function () {
    expect(Geocoding::httpClient(null)->getConfig('timeout'))->toBeNull()
        ->and(Geocoding::httpClient(4)->getConfig('timeout'))->toBe(4)
        ->and(Geocoding::httpClient(4)->getConfig('connect_timeout'))->toBe(4)
        ->and(Geocoding::httpClient(4)->getConfig('allow_redirects'))->not->toBeFalse()
        ->and(Geocoding::httpClient(4, true)->getConfig('allow_redirects'))->toBeFalse()
        ->and(Geocoding::httpClient(4, true)->getConfig('timeout'))->toBe(4)
        ->and((new FleetopsGeocoderSettingControllerProbe())->realHttpClient(5, true)->getConfig('allow_redirects'))->toBeFalse();
});
