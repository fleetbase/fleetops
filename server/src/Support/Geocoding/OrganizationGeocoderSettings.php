<?php

namespace Fleetbase\FleetOps\Support\Geocoding;

use Fleetbase\FleetOps\Support\Geocoding;
use Fleetbase\FleetOps\Support\Routing\HostPolicy;
use Fleetbase\Models\Setting;
use Illuminate\Support\Facades\Cache;

/**
 * An organization's own geocoder.
 *
 * Managed from Fleet-Ops Settings -> Routing and stored as one company setting:
 *   - `provider`: the key of the registered provider the organization chose.
 *   - `providers`: each provider's own settings, by provider key. Fields the
 *     provider marks as `secret` are stored encrypted.
 *
 * It is used only while the administrator allows organizations their own
 * geocoder and that provider (GeocoderSettings `organizations`), the provider
 * is installed and has its required settings, and every URL in its settings
 * passes the HostPolicy: public addresses only, unless
 * GEOCODER_ALLOW_PRIVATE_HOSTS is set. Otherwise the organization gets the
 * system geocoder, as an organization without settings does. The timeout and
 * the Google fallback stay system settings.
 *
 * Everything here is keyed by the company, and nothing is kept in memory
 * between requests, so one organization's geocoder is never used for another.
 */
class OrganizationGeocoderSettings
{
    public const SETTING_KEY = 'geocoder';

    /**
     * Seconds a saved choice, or a host that stopped being public, may take to
     * reach every worker. Saving clears it on the worker that saved.
     */
    public const CACHE_TTL = 30;

    /**
     * The organization's stored choice, and whether the URLs of the chosen
     * provider pass the host policy.
     *
     * @return array{provider: ?string, providers: array<string, array<string, string>>, hosts_allowed: bool}
     */
    public static function settings(?string $companyUuid, ?GeocoderProviderRegistry $registry = null): array
    {
        if (!$companyUuid) {
            return static::normalize([]) + ['hosts_allowed' => false];
        }

        $load = function () use ($companyUuid, $registry) {
            $settings   = static::normalize(static::stored($companyUuid));
            $descriptor = $settings['provider'] ? ($registry ?? app(GeocoderProviderRegistry::class))->findByKey($settings['provider']) : null;

            // The host is resolved here, not on every lookup, and checked again once the cache expires
            return $settings + ['hosts_allowed' => $descriptor !== null && static::hostsAllowed($descriptor, $settings['providers'][$descriptor->key] ?? [])];
        };

        // A cache store that is down, or cannot hold the settings, must not take geocoding down with it
        try {
            $settings = Cache::remember(static::cacheKey($companyUuid), static::CACHE_TTL, $load);
        } catch (\Throwable) {
            $settings = null;
        }

        return is_array($settings) ? $settings : $load();
    }

    public static function forget(?string $companyUuid): void
    {
        try {
            Cache::forget(static::cacheKey($companyUuid));
        } catch (\Throwable) {
            // Nothing cached to forget when the cache store is down
        }
    }

    /**
     * The provider the organization geocodes with and the settings its factory
     * is given, or null when the organization uses the system geocoder.
     *
     * @return array{descriptor: GeocoderProviderDescriptor, settings: array<string, string>}|null
     */
    public static function resolve(?string $companyUuid, GeocoderProviderRegistry $registry): ?array
    {
        if (!$companyUuid || !GeocoderSettings::allowsOrganizations()) {
            return null;
        }

        $settings = static::settings($companyUuid, $registry);
        if (!$settings['provider'] || !$settings['hosts_allowed'] || !GeocoderSettings::allowsOrganizationProvider($settings['provider'])) {
            return null;
        }

        $descriptor = $registry->findByKey($settings['provider']);
        if (!$descriptor || !$descriptor->isAvailable()) {
            return null;
        }

        $values = GeocoderSettings::decrypted($descriptor, $settings['providers'][$descriptor->key] ?? []);

        return $descriptor->isConfigured($values) ? ['descriptor' => $descriptor, 'settings' => $values] : null;
    }

    /**
     * Save what the organization submitted. Settings of providers that were
     * not submitted are kept, and so is a secret that was submitted empty;
     * `false` removes a secret.
     */
    public static function save(string $companyUuid, array $input, GeocoderProviderRegistry $registry): array
    {
        $current   = static::normalize(static::stored($companyUuid));
        $providers = $current['providers'];

        foreach ((array) data_get($input, 'providers', []) as $key => $submitted) {
            $descriptor = $registry->findByKey((string) $key);
            if ($descriptor && is_array($submitted)) {
                $providers[$descriptor->key] = GeocoderSettings::storable($descriptor, $submitted, $providers[$descriptor->key] ?? []);
            }
        }

        $settings = static::normalize(['provider' => data_get($input, 'provider', $current['provider']), 'providers' => $providers]);

        Setting::configure(static::settingKey($companyUuid), $settings);
        static::forget($companyUuid);

        return $settings;
    }

    /**
     * Remove the organization's geocoder and its settings, secrets included,
     * so it uses the system geocoder again.
     */
    public static function clear(string $companyUuid): void
    {
        Setting::where('key', static::settingKey($companyUuid))->delete();
        static::forget($companyUuid);
    }

    /**
     * Settings the organization submitted but did not save, completed with the
     * provider's defaults and, for a secret left empty, the saved secret.
     */
    public static function submittedSettings(string $companyUuid, GeocoderProviderDescriptor $descriptor, array $submitted): array
    {
        $stored = static::normalize(static::stored($companyUuid))['providers'][$descriptor->key] ?? [];

        return GeocoderSettings::submittedSettings($descriptor, $submitted, GeocoderSettings::decrypted($descriptor, $stored));
    }

    /**
     * Why the organization's submitted settings may not be saved or tested, or
     * null when they may.
     */
    public static function violation(string $companyUuid, array $input, GeocoderProviderRegistry $registry): ?string
    {
        if (!GeocoderSettings::allowsOrganizations()) {
            return 'The administrator has not allowed organizations to use their own geocoder.';
        }

        $selected = data_get($input, 'provider');
        if ($selected !== null) {
            $selected   = is_string($selected) ? strtolower(trim($selected)) : '';
            $descriptor = $registry->findByKey($selected);
            if (!$descriptor || !GeocoderSettings::allowsOrganizationProvider($selected)) {
                return 'This geocoding provider is not offered to organizations.';
            }

            if (!$descriptor->isAvailable()) {
                return 'The ' . $descriptor->name . ' provider is not installed.';
            }
        }

        foreach ((array) data_get($input, 'providers', []) as $key => $submitted) {
            $descriptor = $registry->findByKey((string) $key);
            if (!$descriptor || !is_array($submitted)) {
                continue;
            }

            if (!GeocoderSettings::allowsOrganizationProvider($descriptor->key)) {
                return 'This geocoding provider is not offered to organizations.';
            }

            $violation = GeocoderSettings::settingsViolation($descriptor, static::submittedSettings($companyUuid, $descriptor, $submitted), $descriptor->key === $selected, static::allowsPrivateHosts());
            if ($violation !== null) {
                return $violation;
            }
        }

        return null;
    }

    /**
     * What the organization's panel is given: whether it may use its own
     * geocoder, its choice and settings without the secrets (only whether one
     * is saved), the providers it may choose with their settings schema, and
     * the keys and names of the geocoder in effect and of the system's.
     * Nothing of the system's settings is included.
     */
    public static function forConsole(string $companyUuid, GeocoderProviderRegistry $registry): array
    {
        $settings  = static::normalize(static::stored($companyUuid));
        $allowed   = GeocoderSettings::allowsOrganizations();
        $providers = $registry->all()->filter(fn (GeocoderProviderDescriptor $descriptor) => GeocoderSettings::allowsOrganizationProvider($descriptor->key))->values();
        $values    = [];
        $secrets   = [];

        foreach ($providers as $descriptor) {
            $stored  = $settings['providers'][$descriptor->key] ?? [];
            $visible = GeocoderSettings::withDefaults($descriptor, $stored);

            foreach ($descriptor->secretKeys() as $key) {
                $secrets[$descriptor->key][$key] = isset($stored[$key]);
                $visible[$key]                   = '';
            }

            $values[$descriptor->key] = (object) $visible;
        }

        $name   = fn (?string $key) => $key === null ? null : ($registry->findByKey($key)?->name ?? ($key === 'custom' ? 'Custom geocoder' : $key));
        $system = Geocoding::systemProviderName();
        $active = Geocoding::providerName();

        return [
            'allowed'              => $allowed,
            'provider'             => $settings['provider'],
            'settings'             => (object) $values,
            'secrets'              => (object) $secrets,
            'providers'            => $providers->map(fn (GeocoderProviderDescriptor $descriptor) => $descriptor->toArray())->all(),
            'source'               => Geocoding::providerSource(),
            'active_provider'      => $active,
            'active_provider_name' => $name($active),
            'system_provider'      => $system,
            'system_provider_name' => $name($system),
        ];
    }

    /**
     * Whether organization geocoders may point at private network addresses
     * (self-hosted installs only): GEOCODER_ALLOW_PRIVATE_HOSTS.
     */
    public static function allowsPrivateHosts(): bool
    {
        return filter_var(config('fleetops.geocoder.allow_private_hosts', false), FILTER_VALIDATE_BOOLEAN);
    }

    public static function normalize(array $settings): array
    {
        $provider  = strtolower(trim((string) data_get($settings, 'provider')));
        $providers = [];

        foreach ((array) data_get($settings, 'providers', []) as $key => $values) {
            if (is_array($values)) {
                $providers[(string) $key] = array_map('strval', array_filter($values, fn ($value) => is_scalar($value) && (string) $value !== ''));
            }
        }

        return ['provider' => $provider !== '' ? $provider : null, 'providers' => $providers];
    }

    /**
     * Whether every URL in the provider's stored settings is one the server
     * may call for an organization.
     */
    protected static function hostsAllowed(GeocoderProviderDescriptor $descriptor, array $stored): bool
    {
        $values = GeocoderSettings::withDefaults($descriptor, $stored);

        foreach ($descriptor->schema as $field) {
            $value = $values[$field['key']];
            if ($field['type'] === 'url' && $value !== '' && !HostPolicy::allows($value, static::allowsPrivateHosts())) {
                return false;
            }
        }

        return true;
    }

    protected static function settingKey(string $companyUuid): string
    {
        return 'company.' . $companyUuid . '.' . static::SETTING_KEY;
    }

    protected static function cacheKey(?string $companyUuid): string
    {
        return 'fleetops:geocoder-settings:' . $companyUuid;
    }

    protected static function stored(string $companyUuid): array
    {
        try {
            $settings = Setting::lookupForCompany($companyUuid, static::SETTING_KEY, []);
        } catch (\Throwable) {
            $settings = [];
        }

        return is_array($settings) ? $settings : [];
    }
}
