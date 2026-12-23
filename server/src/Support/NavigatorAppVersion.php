<?php

namespace Fleetbase\FleetOps\Support;

use Fleetbase\Models\Company;
use Fleetbase\Models\Setting;
use Illuminate\Support\Str;

/**
 * Which Navigator app versions are still accepted, per platform, and what a driver on an
 * older one is told: the instance sets it (system admin), and an organization may override
 * any field for its own drivers. An empty organization field keeps the instance's.
 *
 * Stored as `fleet-ops.navigator-app-version` (instance) and
 * `fleet-ops.navigator-app-version.{company uuid}` (organization), both in this shape:
 *
 *   { ios: { minimum_version, latest_version, required_from, store_url, install_url },
 *     android: { ... }, release_notes: [up to 3 lines] }
 */
class NavigatorAppVersion
{
    public const KEY = 'fleet-ops.navigator-app-version';

    public const PLATFORMS = ['ios', 'android'];

    public const FIELDS = ['minimum_version', 'latest_version', 'required_from', 'store_url', 'install_url'];

    public const MAX_NOTES = 3;

    public const MAX_NOTE_LENGTH = 120;

    /**
     * Known fields only, each valid or null: versions as dotted numbers, dates as Y-m-d, links
     * http(s) only (a store link may also be itms-apps:// or market://).
     */
    public static function sanitize(mixed $input): array
    {
        $input  = is_array($input) ? $input : [];
        $result = [];
        foreach (static::PLATFORMS as $platform) {
            $values            = is_array($input[$platform] ?? null) ? $input[$platform] : [];
            $result[$platform] = [
                'minimum_version' => static::version($values['minimum_version'] ?? null),
                'latest_version'  => static::version($values['latest_version'] ?? null),
                'required_from'   => static::date($values['required_from'] ?? null),
                'store_url'       => static::url($values['store_url'] ?? null, true),
                'install_url'     => static::url($values['install_url'] ?? null, false),
            ];
        }

        $notes = $input['release_notes'] ?? [];
        if (is_string($notes)) {
            $notes = preg_split('/\r\n|\r|\n/', $notes);
        }
        $result['release_notes'] = collect(is_array($notes) ? $notes : [])
            ->filter(fn ($line) => is_string($line))
            ->map(fn ($line) => Str::limit(trim(preg_replace('/\s+/', ' ', strip_tags($line))), static::MAX_NOTE_LENGTH, ''))
            ->filter(fn ($line) => $line !== '')
            ->take(static::MAX_NOTES)
            ->values()
            ->all();

        return $result;
    }

    public static function instance(): array
    {
        return static::sanitize(static::stored(static::KEY));
    }

    public static function forCompany(string $companyUuid): array
    {
        return static::sanitize(static::stored(static::KEY . '.' . $companyUuid));
    }

    public static function saveInstance(mixed $input): array
    {
        $value = static::sanitize($input);
        Setting::configure(static::KEY, $value);

        return $value;
    }

    public static function saveForCompany(string $companyUuid, mixed $input): array
    {
        $value = static::sanitize($input);
        Setting::configure(static::KEY . '.' . $companyUuid, $value);

        return $value;
    }

    /**
     * What the app reads for one platform: the instance's values, with any field the
     * organization filled in taking their place, and the organization's name and dispatch
     * phone when one was named and found.
     */
    public static function forApp(string $platform, ?Company $company = null): array
    {
        $instance = static::instance();
        $override = $company ? static::forCompany((string) $company->uuid) : null;

        $values = $instance[$platform];
        if ($override) {
            foreach (static::FIELDS as $field) {
                if (filled($override[$platform][$field])) {
                    $values[$field] = $override[$platform][$field];
                }
            }
        }

        $notes = $override && $override['release_notes'] ? $override['release_notes'] : $instance['release_notes'];

        return [
            'platform'          => $platform,
            'minimum_version'   => $values['minimum_version'],
            'latest_version'    => $values['latest_version'],
            'required_from'     => $values['required_from'],
            'store_url'         => $values['store_url'],
            'install_url'       => $values['install_url'],
            'release_notes'     => $notes,
            'dispatch_phone'    => $company ? (filled($company->phone) ? (string) $company->phone : null) : null,
            'organization_name' => $company ? (filled($company->name) ? (string) $company->name : null) : null,
        ];
    }

    /** An organization by uuid or public id; null when there is none. */
    public static function findCompany(mixed $id): ?Company
    {
        if (!is_string($id) || trim($id) === '' || strlen($id) > 64) {
            return null;
        }

        $id = trim($id);

        return Company::where(Str::isUuid($id) ? 'uuid' : 'public_id', $id)->first();
    }

    protected static function stored(string $key): array
    {
        $value = Setting::where('key', $key)->value('value');

        return is_array($value) ? $value : [];
    }

    protected static function version(mixed $value): ?string
    {
        $value = is_string($value) || is_numeric($value) ? ltrim(trim((string) $value), 'vV') : '';

        return preg_match('/^\d{1,5}(\.\d{1,5}){0,3}$/', $value) ? $value : null;
    }

    protected static function date(mixed $value): ?string
    {
        $value = is_string($value) ? trim($value) : '';
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }
        [$y, $m, $d] = array_map('intval', explode('-', $value));

        return checkdate($m, $d, $y) ? $value : null;
    }

    protected static function url(mixed $value, bool $store): ?string
    {
        $value = is_string($value) ? trim($value) : '';
        if ($value === '' || strlen($value) > 2048 || preg_match('/\s/', $value)) {
            return null;
        }

        $scheme = strtolower((string) parse_url($value, PHP_URL_SCHEME));
        if (in_array($scheme, ['http', 'https'], true)) {
            return filter_var($value, FILTER_VALIDATE_URL) ? $value : null;
        }

        return $store && in_array($scheme, ['itms-apps', 'market'], true) && strlen($value) > strlen($scheme) + 3 ? $value : null;
    }
}
