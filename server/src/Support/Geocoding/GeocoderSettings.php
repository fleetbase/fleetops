<?php

namespace Fleetbase\FleetOps\Support\Geocoding;

use Fleetbase\FleetOps\Support\Geocoding;
use Fleetbase\FleetOps\Support\Routing\HostPolicy;
use Fleetbase\Models\Setting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;

/**
 * The system administrator's choice of geocoder.
 *
 * Managed from Admin -> Platform -> Maps and routing and stored as one system
 * setting:
 *   - `provider`: the key of the registered provider that answers lookups.
 *   - `providers`: each provider's own settings, by provider key. Fields the
 *     provider marks as `secret` are stored encrypted.
 *   - `timeout`: seconds a provider other than Google may take to answer.
 *   - `google_fallback`: whether Google is asked when the chosen provider
 *     fails or finds nothing, as long as a Google Maps API key is set.
 *   - `organizations`: whether organizations may use a geocoder of their own
 *     (`enabled`, off unless switched on) and which registered providers they
 *     may choose (`providers`). Google is never one of them: its key is a
 *     system setting. See OrganizationGeocoderSettings.
 *
 * GEOCODER_PROVIDER and GEOCODER_TIMEOUT only provide the starting values;
 * once saved here the admin panel wins. A change reaches every worker within
 * CACHE_TTL seconds.
 */
class GeocoderSettings
{
    public const SETTING_KEY = 'fleet-ops.geocoder-settings';

    public const CACHE_KEY = 'fleetops:geocoder-settings';

    /**
     * Seconds a saved choice may take to reach every worker. Saving from the
     * admin panel clears it immediately on the worker that saved.
     */
    public const CACHE_TTL = 30;

    public const DEFAULT_TIMEOUT = 2;

    public const MAX_TIMEOUT = 30;

    public static function settings(): array
    {
        // A cache store that is down, or cannot hold the settings, must not take geocoding down with it
        try {
            $settings = Cache::remember(static::CACHE_KEY, static::CACHE_TTL, fn () => static::normalize(static::stored()));
        } catch (\Throwable) {
            $settings = null;
        }

        return is_array($settings) ? $settings : static::normalize(static::stored());
    }

    public static function forget(): void
    {
        try {
            Cache::forget(static::CACHE_KEY);
        } catch (\Throwable) {
            // Nothing cached to forget when the cache store is down
        }
    }

    /**
     * Save what the admin panel submitted. Settings of providers that were not
     * submitted are kept, and so is a secret that was submitted empty; `false`
     * removes a secret.
     */
    public static function save(array $input, GeocoderProviderRegistry $registry): array
    {
        $current   = static::normalize(static::stored());
        $providers = $current['providers'];

        foreach ((array) data_get($input, 'providers', []) as $key => $submitted) {
            $descriptor = $registry->findByKey((string) $key);
            if ($descriptor && is_array($submitted)) {
                $providers[$descriptor->key] = static::storable($descriptor, $submitted, $providers[$descriptor->key] ?? []);
            }
        }

        $settings = static::normalize([
            'provider'        => data_get($input, 'provider', $current['provider']),
            'timeout'         => data_get($input, 'timeout', $current['timeout']),
            'google_fallback' => data_get($input, 'google_fallback', $current['google_fallback']),
            'providers'       => $providers,
            'organizations'   => array_merge($current['organizations'], array_intersect_key((array) data_get($input, 'organizations', []), $current['organizations'])),
        ]);

        Setting::configure(static::SETTING_KEY, $settings);
        static::forget();

        return $settings;
    }

    public static function normalize(array $settings): array
    {
        $provider = strtolower(trim((string) (data_get($settings, 'provider') ?: config('fleetops.geocoder.provider') ?: GeocoderProviderRegistry::GOOGLE)));

        $timeout = data_get($settings, 'timeout');
        if (!is_numeric($timeout)) {
            $timeout = config('fleetops.geocoder.timeout');
        }

        $providers = [];
        foreach ((array) data_get($settings, 'providers', []) as $key => $values) {
            if (is_array($values)) {
                $providers[(string) $key] = array_map('strval', array_filter($values, fn ($value) => is_scalar($value) && (string) $value !== ''));
            }
        }

        return [
            'provider'        => $provider,
            'timeout'         => is_numeric($timeout) ? max(1, min(static::MAX_TIMEOUT, (int) round((float) $timeout))) : static::DEFAULT_TIMEOUT,
            'google_fallback' => filter_var(data_get($settings, 'google_fallback', true), FILTER_VALIDATE_BOOLEAN),
            'providers'       => $providers,
            'organizations'   => [
                'enabled'   => filter_var(data_get($settings, 'organizations.enabled', false), FILTER_VALIDATE_BOOLEAN),
                'providers' => static::organizationProviderKeys(data_get($settings, 'organizations.providers', [])),
            ],
        ];
    }

    /**
     * Whether organizations may use a geocoder of their own.
     */
    public static function allowsOrganizations(): bool
    {
        return static::settings()['organizations']['enabled'];
    }

    /**
     * Whether an organization may choose this provider: organizations are
     * allowed their own geocoder and the administrator ticked the provider.
     */
    public static function allowsOrganizationProvider(?string $key): bool
    {
        $organizations = static::settings()['organizations'];

        return $organizations['enabled'] && in_array(strtolower(trim((string) $key)), $organizations['providers'], true);
    }

    /**
     * The provider keys organizations may be offered: never Google.
     *
     * @return string[]
     */
    protected static function organizationProviderKeys(mixed $keys): array
    {
        $keys = array_map(fn ($key) => strtolower(trim((string) $key)), array_filter((array) $keys, 'is_scalar'));

        return array_values(array_unique(array_filter($keys, fn ($key) => $key !== '' && $key !== GeocoderProviderRegistry::GOOGLE)));
    }

    /**
     * The provider's saved settings over its defaults, secrets decrypted: what
     * its factory is given.
     */
    public static function providerSettings(GeocoderProviderDescriptor $descriptor): array
    {
        return static::decrypted($descriptor, static::settings()['providers'][$descriptor->key] ?? []);
    }

    /**
     * One provider's stored values over its defaults, secrets decrypted.
     */
    public static function decrypted(GeocoderProviderDescriptor $descriptor, array $stored): array
    {
        foreach ($descriptor->secretKeys() as $key) {
            if (isset($stored[$key])) {
                $stored[$key] = static::decrypt($stored[$key]);
            }
        }

        return static::withDefaults($descriptor, $stored);
    }

    /**
     * Settings submitted from the admin panel but not saved, completed with the
     * provider's defaults and, for a secret left empty, the saved secret.
     */
    public static function submittedSettings(GeocoderProviderDescriptor $descriptor, array $submitted, ?array $saved = null): array
    {
        $saved ??= static::providerSettings($descriptor);
        $settings = [];

        foreach ($descriptor->schema as $field) {
            $key   = $field['key'];
            $value = is_scalar($submitted[$key] ?? null) ? trim((string) $submitted[$key]) : '';

            if ($value === '' && $field['type'] === 'secret' && ($submitted[$key] ?? null) !== false) {
                $value = (string) ($saved[$key] ?? '');
            }

            $settings[$key] = $value;
        }

        return static::withDefaults($descriptor, $settings);
    }

    /**
     * Why the submitted settings may not be saved or tested, or null when they may.
     */
    public static function violation(array $input, GeocoderProviderRegistry $registry): ?string
    {
        $selected = data_get($input, 'provider');
        if ($selected !== null) {
            $descriptor = is_string($selected) ? $registry->findByKey(strtolower(trim($selected))) : null;
            if (!$descriptor) {
                return 'The geocoding provider is not registered.';
            }

            if (!$descriptor->isAvailable()) {
                return 'The ' . $descriptor->name . ' provider is not installed' . ($descriptor->package ? ' (composer require ' . $descriptor->package . ').' : '.');
            }
        }

        foreach ((array) data_get($input, 'providers', []) as $key => $submitted) {
            $descriptor = $registry->findByKey((string) $key);
            if (!$descriptor || !is_array($submitted)) {
                continue;
            }

            // Administrators may use private addresses, as for the OSRM host
            $isSelected = isset($selected) && $descriptor->key === strtolower(trim((string) $selected));
            $violation  = static::settingsViolation($descriptor, static::submittedSettings($descriptor, $submitted), $isSelected, true);
            if ($violation !== null) {
                return $violation;
            }
        }

        return null;
    }

    /**
     * Why one provider's settings may not be used, or null when they may: a
     * required field left empty (only asked of the provider that is chosen), a
     * URL the host policy refuses, or a choice that is not on the list.
     */
    public static function settingsViolation(GeocoderProviderDescriptor $descriptor, array $settings, bool $requireRequired, bool $allowPrivateHosts): ?string
    {
        foreach ($descriptor->schema as $field) {
            $value = (string) ($settings[$field['key']] ?? '');

            if ($value === '') {
                if ($field['required'] && $requireRequired) {
                    return $descriptor->name . ': ' . $field['label'] . ' is required.';
                }

                continue;
            }

            if ($field['type'] === 'url' && ($violation = HostPolicy::violation($value, $allowPrivateHosts)) !== null) {
                return $descriptor->name . ': ' . str_replace('The routing host', $field['label'], $violation);
            }

            if ($field['type'] === 'select' && !in_array($value, array_column($field['options'], 'value'), true)) {
                return $descriptor->name . ': ' . $field['label'] . ' is not one of the choices.';
            }
        }

        return null;
    }

    /**
     * What the admin panel is given: the choice, each provider's settings
     * without its secrets (only whether one is saved), and every registered
     * provider with its availability, capabilities and settings schema.
     */
    public static function forConsole(GeocoderProviderRegistry $registry): array
    {
        $settings = static::settings();
        $values   = [];
        $secrets  = [];

        foreach ($registry->all() as $descriptor) {
            $stored  = $settings['providers'][$descriptor->key] ?? [];
            $visible = static::withDefaults($descriptor, $stored);

            foreach ($descriptor->secretKeys() as $key) {
                $secrets[$descriptor->key][$key] = isset($stored[$key]);
                $visible[$key]                   = '';
            }

            $values[$descriptor->key] = (object) $visible;
        }

        return [
            'provider'          => $settings['provider'],
            'timeout'           => $settings['timeout'],
            'google_fallback'   => $settings['google_fallback'],
            'organizations'     => $settings['organizations'],
            'settings'          => (object) $values,
            'secrets'           => (object) $secrets,
            'google_configured' => Geocoding::canGoogleGeocode(),
            'active_provider'   => Geocoding::systemProviderName(),
            'environment'       => static::normalize([]),
            'providers'         => $registry->all()->map(fn (GeocoderProviderDescriptor $descriptor) => $descriptor->toArray())->values()->all(),
        ];
    }

    /**
     * The values to store for one provider: only its schema's fields, secrets
     * encrypted, an empty secret keeping the stored one.
     */
    public static function storable(GeocoderProviderDescriptor $descriptor, array $submitted, array $stored): array
    {
        $values = [];

        foreach ($descriptor->schema as $field) {
            $key   = $field['key'];
            $value = is_scalar($submitted[$key] ?? null) ? trim((string) $submitted[$key]) : '';

            if ($field['type'] === 'secret') {
                if ($value !== '') {
                    $values[$key] = Crypt::encryptString($value);
                } elseif (($submitted[$key] ?? null) !== false && isset($stored[$key])) {
                    $values[$key] = $stored[$key];
                }
            } elseif ($value !== '') {
                $values[$key] = $field['type'] === 'url' ? rtrim($value, '/') : $value;
            }
        }

        return $values;
    }

    public static function withDefaults(GeocoderProviderDescriptor $descriptor, array $settings): array
    {
        $values = [];

        foreach ($descriptor->schema as $field) {
            $value                 = (string) ($settings[$field['key']] ?? '');
            $values[$field['key']] = $value !== '' ? $value : (string) ($field['default'] ?? '');
        }

        return $values;
    }

    protected static function decrypt(string $value): string
    {
        try {
            return Crypt::decryptString($value);
        } catch (\Throwable) {
            // Encrypted with another APP_KEY: the administrator has to enter it again
            return '';
        }
    }

    protected static function stored(): array
    {
        try {
            $settings = Setting::lookup(static::SETTING_KEY, []);
        } catch (\Throwable) {
            $settings = [];
        }

        return is_array($settings) ? $settings : [];
    }
}
