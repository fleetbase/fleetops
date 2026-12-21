<?php

namespace Fleetbase\FleetOps\Support\Geocoding;

use Geocoder\Provider\Provider;
use Psr\Http\Client\ClientInterface;

/**
 * One geocoding provider the system administrator can choose.
 *
 *   new GeocoderProviderDescriptor([
 *       'key'            => 'photon',
 *       'name'           => 'Photon',
 *       'description'    => 'Open-source geocoder built on OpenStreetMap data.',
 *       'package'        => 'geocoder-php/photon-provider',
 *       'provider_class' => \Geocoder\Provider\Photon\Photon::class,
 *       'capabilities'   => ['forward' => true, 'reverse' => true, 'nearby' => false],
 *       'schema'         => [
 *           ['key' => 'url', 'label' => 'Server URL', 'type' => 'url', 'required' => true, 'default' => 'https://photon.komoot.io'],
 *           ['key' => 'api_key', 'label' => 'API key', 'type' => 'secret'],
 *       ],
 *       'factory'        => fn (array $settings, ClientInterface $http) => new Photon($http, $settings['url']),
 *   ]);
 *
 * `factory` builds a geocoder-php provider from the saved settings and an HTTP
 * client that already carries the administrator's timeout. `schema` is what
 * the admin panel renders: each field has a key, a label, a type (`text`,
 * `url`, `secret` or `select`, the last with `options`), and optionally
 * `required`, `help` and `default`. Secret fields are stored encrypted and
 * never sent back to the console.
 *
 * A provider is available when `provider_class` exists, or when the optional
 * `available` callable says so. It is configured when every required field
 * has a value, or when the optional `configured` callable says so.
 */
class GeocoderProviderDescriptor
{
    public const FIELD_TYPES = ['text', 'url', 'secret', 'select'];

    public const CAPABILITIES = ['forward', 'reverse', 'nearby'];

    public string $key;
    public string $name;
    public ?string $description;
    public ?string $note;
    public ?string $package;
    public ?string $providerClass;
    public ?string $docsUrl;

    /** @var array<string, bool> */
    public array $capabilities;

    /** @var array<int, array<string, mixed>> */
    public array $schema;

    /** @var callable(array, ClientInterface): Provider */
    protected $factory;

    /** @var (callable(): bool)|null */
    protected $available;

    /** @var (callable(array): bool)|null */
    protected $configured;

    public function __construct(array $config)
    {
        if (empty($config['key']) || !is_string($config['key'])) {
            throw new \InvalidArgumentException('A geocoder provider needs a key.');
        }

        if (!isset($config['factory']) || !is_callable($config['factory'])) {
            throw new \InvalidArgumentException("Geocoder provider '{$config['key']}' needs a factory.");
        }

        $this->key           = strtolower(trim($config['key']));
        $this->name          = (string) ($config['name'] ?? $config['key']);
        $this->description   = $config['description'] ?? null;
        $this->note          = $config['note'] ?? null;
        $this->package       = $config['package'] ?? null;
        $this->providerClass = $config['provider_class'] ?? null;
        $this->docsUrl       = $config['docs_url'] ?? null;
        $this->factory       = $config['factory'];
        $this->available     = isset($config['available']) && is_callable($config['available']) ? $config['available'] : null;
        $this->configured    = isset($config['configured']) && is_callable($config['configured']) ? $config['configured'] : null;
        $this->capabilities  = static::normalizeCapabilities((array) ($config['capabilities'] ?? []));
        $this->schema        = static::normalizeSchema((array) ($config['schema'] ?? []));
    }

    /**
     * Forward and reverse lookups unless the provider says otherwise; keyword
     * search around a point only when it says so.
     *
     * @return array<string, bool>
     */
    protected static function normalizeCapabilities(array $capabilities): array
    {
        return [
            'forward' => (bool) ($capabilities['forward'] ?? true),
            'reverse' => (bool) ($capabilities['reverse'] ?? true),
            'nearby'  => (bool) ($capabilities['nearby'] ?? false),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected static function normalizeSchema(array $schema): array
    {
        $fields = [];
        foreach ($schema as $field) {
            $key = is_array($field) ? trim((string) ($field['key'] ?? '')) : '';
            if ($key === '') {
                continue;
            }

            $type     = in_array($field['type'] ?? 'text', static::FIELD_TYPES, true) ? $field['type'] : 'text';
            $fields[] = [
                'key'      => $key,
                'label'    => (string) ($field['label'] ?? $key),
                'type'     => $type,
                'required' => (bool) ($field['required'] ?? false),
                'help'     => isset($field['help']) ? (string) $field['help'] : null,
                'default'  => $field['default'] ?? null,
                'options'  => $type === 'select' ? static::normalizeOptions((array) ($field['options'] ?? [])) : [],
            ];
        }

        return $fields;
    }

    /**
     * Select options as `['value' => ..., 'label' => ...]`, from that shape, a
     * `value => label` map or a plain list of values.
     *
     * @return array<int, array{value: string, label: string}>
     */
    protected static function normalizeOptions(array $options): array
    {
        $normalized = [];
        foreach ($options as $value => $option) {
            if (is_array($option)) {
                $normalized[] = ['value' => (string) ($option['value'] ?? ''), 'label' => (string) ($option['label'] ?? $option['value'] ?? '')];
            } else {
                $normalized[] = ['value' => (string) (is_int($value) ? $option : $value), 'label' => (string) $option];
            }
        }

        return $normalized;
    }

    public function isAvailable(): bool
    {
        if ($this->available) {
            return (bool) ($this->available)();
        }

        return $this->providerClass === null || class_exists($this->providerClass);
    }

    /**
     * Whether the settings are enough to make lookups with.
     */
    public function isConfigured(array $settings = []): bool
    {
        if ($this->configured) {
            return (bool) ($this->configured)($settings);
        }

        foreach ($this->schema as $field) {
            if ($field['required'] && trim((string) ($settings[$field['key']] ?? '')) === '') {
                return false;
            }
        }

        return true;
    }

    public function supports(string $capability): bool
    {
        return $this->capabilities[$capability] ?? false;
    }

    public function make(array $settings, ClientInterface $http): Provider
    {
        $provider = ($this->factory)($settings, $http);

        if (!$provider instanceof Provider) {
            throw new \InvalidArgumentException("Geocoder provider '{$this->key}' must build a Geocoder\\Provider\\Provider.");
        }

        return $provider;
    }

    public function field(string $key): ?array
    {
        foreach ($this->schema as $field) {
            if ($field['key'] === $key) {
                return $field;
            }
        }

        return null;
    }

    /**
     * @return string[] the keys of the fields stored encrypted
     */
    public function secretKeys(): array
    {
        return array_column(array_filter($this->schema, fn ($field) => $field['type'] === 'secret'), 'key');
    }

    /**
     * @return array<string, mixed> each field's default value
     */
    public function defaults(): array
    {
        return array_column($this->schema, 'default', 'key');
    }

    public function toArray(): array
    {
        return [
            'key'          => $this->key,
            'name'         => $this->name,
            'description'  => $this->description,
            'note'         => $this->note,
            'package'      => $this->package,
            'docs_url'     => $this->docsUrl,
            'available'    => $this->isAvailable(),
            'capabilities' => $this->capabilities,
            'schema'       => $this->schema,
        ];
    }
}
