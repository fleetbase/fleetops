<?php

namespace Fleetbase\FleetOps\Support;

use Fleetbase\FleetOps\Models\Vehicle;
use Fleetbase\Models\Company;
use Fleetbase\Models\CompanyUser;
use Fleetbase\Models\File;
use Fleetbase\Models\Setting;
use Fleetbase\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The kinds of paper an organisation's vehicles need, and who is told when one
 * ends: Settings › Vehicle papers.
 *
 * Kept like the driver onboarding settings, in a core Setting named
 * `fleet-ops.vehicle-papers.{company}`. Each kind has a lasting id the server
 * makes; the order of the kinds is the order of a vehicle's slots and of the
 * fleet page's columns.
 *
 * Before an organisation has saved its kinds, they are read from the old fixed
 * types its papers already use (insurance, registration…), needed by no
 * vehicle, so nothing becomes missing on upgrade and no paper loses its name.
 */
class VehiclePaperKinds
{
    public const SETTINGS_PREFIX = 'fleet-ops.vehicle-papers.';

    /** A kind made from an old fixed type is `kind_{type}`, so old papers find it. */
    public const OLD_TYPE_PREFIX = 'kind_';

    public const NEEDED_BY = ['all', 'types', 'none'];

    public const MAX_KINDS = 50;

    public const NAME_LIMIT = 80;

    /** The usual papers for an organisation's country, offered the first time. */
    public const STARTERS = [
        'GB' => [
            ['name' => 'Insurance certificate', 'number_label' => 'Policy number'],
            ['name' => 'MOT certificate', 'number_label' => 'Test number'],
            ['name' => 'Vehicle tax', 'number_label' => null],
            ['name' => 'V5C logbook', 'number_label' => 'Document reference', 'ends' => false, 'driver_carries' => false],
            ['name' => 'Operator licence disc', 'number_label' => 'Licence number', 'needed_by' => 'types', 'vehicle_types' => ['van', 'truck']],
        ],
        'US' => [
            ['name' => 'Insurance card', 'number_label' => 'Policy number'],
            ['name' => 'Registration', 'number_label' => 'Registration number'],
            ['name' => 'State inspection', 'number_label' => 'Certificate number'],
            ['name' => 'DOT inspection', 'number_label' => 'Inspection number', 'needed_by' => 'types', 'vehicle_types' => ['truck']],
            ['name' => 'IFTA licence', 'number_label' => 'Licence number', 'needed_by' => 'types', 'vehicle_types' => ['truck']],
        ],
        'KE' => [
            ['name' => 'Insurance sticker', 'number_label' => 'Certificate no.'],
            ['name' => 'Logbook', 'number_label' => 'Logbook no.', 'ends' => false, 'driver_carries' => false],
            ['name' => 'Inspection certificate', 'number_label' => 'Certificate no.'],
            ['name' => 'Road service licence', 'number_label' => 'Licence no.'],
        ],
        'default' => [
            ['name' => 'Insurance', 'number_label' => 'Policy number'],
            ['name' => 'Registration', 'number_label' => 'Registration number'],
            ['name' => 'Roadworthiness certificate', 'number_label' => 'Certificate number'],
        ],
    ];

    /** Other ways an organisation's country is written. */
    public const COUNTRY_ALIASES = ['UK' => 'GB', 'GBR' => 'GB', 'USA' => 'US', 'KEN' => 'KE'];

    /** What is stored, or null before the organisation has saved its kinds. */
    public static function stored(string $companyUuid): ?array
    {
        $value = Setting::where('key', static::SETTINGS_PREFIX . $companyUuid)->value('value');

        return is_array($value) ? $value : null;
    }

    /**
     * `{ kinds, notify, configured }`.
     */
    public static function settings(string $companyUuid): array
    {
        $stored = static::stored($companyUuid);
        if ($stored === null) {
            return ['kinds' => static::fromOldTypes($companyUuid), 'notify' => static::notify([]), 'configured' => false];
        }

        return [
            'kinds'      => array_values(array_map(fn (array $kind) => static::kind($kind), array_filter((array) ($stored['kinds'] ?? []), 'is_array'))),
            'notify'     => static::notify((array) ($stored['notify'] ?? [])),
            'configured' => !empty($stored['configured']),
        ];
    }

    /**
     * What the console's settings page reads: the settings, the starter set for the
     * organisation's country (or `$country`, to see another), and the vehicle types
     * its vehicles have, for "needed by".
     */
    public static function forConsole(string $companyUuid, ?string $country = null): array
    {
        $country = static::country($country ?: Company::where('uuid', $companyUuid)->value('country'));

        return array_merge(static::settings($companyUuid), [
            'starter'       => static::starter($country),
            'country'       => $country,
            'vehicle_types' => static::vehicleTypes($companyUuid),
        ]);
    }

    /**
     * Saves the organisation's kinds and who is told. A kind sent with an id it
     * already has keeps it; any other kind is new and gets a new id. A kind left
     * out is removed: its papers stay on their vehicles as other papers, and its
     * id is never given again. `$notify` left out keeps what was saved.
     *
     * @throws \InvalidArgumentException
     */
    public static function save(string $companyUuid, $kinds, $notify = null): array
    {
        if (!is_array($kinds) || !array_is_list($kinds)) {
            throw new \InvalidArgumentException('Send the kinds of paper as a list.');
        }
        if (count($kinds) > static::MAX_KINDS) {
            throw new \InvalidArgumentException('Keep to ' . static::MAX_KINDS . ' kinds of paper.');
        }

        $stored  = static::stored($companyUuid) ?? [];
        $known   = array_column(static::settings($companyUuid)['kinds'], 'id');
        $retired = static::strings($stored['retired'] ?? []);
        $taken   = array_merge($known, $retired);
        $names   = [];
        $saved   = [];

        foreach ($kinds as $input) {
            $kind = static::validate(is_array($input) ? $input : [], $names);
            $id   = is_string($input['id'] ?? null) ? $input['id'] : null;
            if (!in_array($id, $known, true) || in_array($id, array_column($saved, 'id'), true)) {
                $id      = static::newId($taken);
                $taken[] = $id;
            }
            $saved[] = array_merge(['id' => $id], $kind);
        }

        $removed = array_values(array_diff($known, array_column($saved, 'id')));
        Setting::configure(static::SETTINGS_PREFIX . $companyUuid, array_merge($stored, [
            'kinds'      => $saved,
            'notify'     => static::notify(is_array($notify) ? $notify : (array) ($stored['notify'] ?? [])),
            'configured' => true,
            'retired'    => array_values(array_unique(array_merge($retired, $removed))),
        ]));

        return static::settings($companyUuid);
    }

    /** Writes one key the server keeps beside the settings (never sent by the console). */
    public static function remember(string $companyUuid, string $key, $value): void
    {
        $stored       = static::stored($companyUuid) ?? [];
        $stored[$key] = $value;
        Setting::configure(static::SETTINGS_PREFIX . $companyUuid, $stored);
    }

    /**
     * One kind as sent by the console, checked, without its id.
     *
     * @throws \InvalidArgumentException
     */
    protected static function validate(array $input, array &$names): array
    {
        $name = static::text($input['name'] ?? null);
        if ($name === '') {
            throw new \InvalidArgumentException('Give each kind of paper a name.');
        }
        if (mb_strlen($name) > static::NAME_LIMIT) {
            throw new \InvalidArgumentException('Keep the name of a kind of paper to ' . static::NAME_LIMIT . ' characters.');
        }
        if (in_array(mb_strtolower($name), $names, true)) {
            throw new \InvalidArgumentException("Two kinds of paper are called {$name}. Give each its own name.");
        }
        $names[] = mb_strtolower($name);

        $label = static::text($input['number_label'] ?? null);
        if (mb_strlen($label) > static::NAME_LIMIT) {
            throw new \InvalidArgumentException('Keep what the number on ' . $name . ' is called to ' . static::NAME_LIMIT . ' characters.');
        }

        $ends     = static::flag($input, 'ends');
        $warnDays = VehicleDocuments::EXPIRING_DAYS;
        if ($ends && array_key_exists('warn_days', $input) && $input['warn_days'] !== null && $input['warn_days'] !== '') {
            $warnDays = filter_var($input['warn_days'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 365]]);
            if ($warnDays === false) {
                throw new \InvalidArgumentException("Warn between 1 and 365 days before {$name} ends.");
            }
        }

        $neededBy = $input['needed_by'] ?? 'all';
        if (!in_array($neededBy, static::NEEDED_BY, true)) {
            throw new \InvalidArgumentException("Say which vehicles need {$name}.");
        }
        $types = $neededBy === 'types' ? static::strings($input['vehicle_types'] ?? []) : [];
        if ($neededBy === 'types' && !$types) {
            throw new \InvalidArgumentException("Choose the vehicle types that need {$name}.");
        }

        return [
            'name'           => $name,
            'number_label'   => $label === '' ? null : $label,
            'ends'           => $ends,
            'warn_days'      => $warnDays,
            'needed_by'      => $neededBy,
            'vehicle_types'  => $types,
            'driver_carries' => static::flag($input, 'driver_carries'),
        ];
    }

    /** A stored kind in full. */
    public static function kind(array $kind): array
    {
        $neededBy = in_array($kind['needed_by'] ?? null, static::NEEDED_BY, true) ? $kind['needed_by'] : 'all';

        return [
            'id'             => $kind['id'] ?? null,
            'name'           => static::text($kind['name'] ?? null),
            'number_label'   => static::text($kind['number_label'] ?? null) ?: null,
            'ends'           => static::flag($kind, 'ends'),
            'warn_days'      => (int) ($kind['warn_days'] ?? VehicleDocuments::EXPIRING_DAYS),
            'needed_by'      => $neededBy,
            'vehicle_types'  => $neededBy === 'types' ? static::strings($kind['vehicle_types'] ?? []) : [],
            'driver_carries' => static::flag($kind, 'driver_carries'),
        ];
    }

    /**
     * The kinds read from the old fixed types the organisation's papers use, in the
     * old order, named as before and needed by no vehicle.
     */
    public static function fromOldTypes(string $companyUuid): array
    {
        $used = File::where('company_uuid', $companyUuid)
            ->where('type', VehicleDocuments::FILE_TYPE)
            ->get(['meta'])
            ->map(fn (File $file) => VehicleDocuments::oldType((array) $file->meta))
            ->unique()
            ->all();

        $kinds = [];
        foreach (VehicleDocuments::TYPES as $type) {
            if (in_array($type, $used, true)) {
                $kinds[] = static::kind([
                    'id'           => static::OLD_TYPE_PREFIX . $type,
                    'name'         => VehicleDocuments::TYPE_LABELS[$type],
                    'number_label' => 'Number',
                    'needed_by'    => 'none',
                ]);
            }
        }

        return $kinds;
    }

    /** The starter set for a country (ISO 3166 alpha-2), or the general one. Starter kinds have no id. */
    public static function starter(?string $country): array
    {
        $set = static::STARTERS[$country] ?? static::STARTERS['default'];

        return array_map(fn (array $kind) => static::kind(array_merge(['id' => null], $kind)), $set);
    }

    public static function country($country): ?string
    {
        $country = strtoupper(trim(is_string($country) ? $country : ''));

        return $country === '' ? null : (static::COUNTRY_ALIASES[$country] ?? $country);
    }

    /** The `type` values the organisation's vehicles have, A to Z. */
    public static function vehicleTypes(string $companyUuid): array
    {
        return Vehicle::where('company_uuid', $companyUuid)
            ->whereNotNull('type')
            ->where('type', '!=', '')
            ->distinct()
            ->orderBy('type')
            ->pluck('type')
            ->values()
            ->all();
    }

    /** The kinds a vehicle of this type needs, in kind order. */
    public static function neededFor(array $kinds, ?string $vehicleType): array
    {
        $type = mb_strtolower(trim((string) $vehicleType));

        return array_values(array_filter($kinds, fn (array $kind) => $kind['needed_by'] === 'all'
            || ($kind['needed_by'] === 'types' && $type !== '' && in_array($type, array_map(fn ($t) => mb_strtolower($t), $kind['vehicle_types']), true))));
    }

    public static function find(array $kinds, ?string $id): ?array
    {
        foreach ($kinds as $kind) {
            if ($id !== null && $kind['id'] === $id) {
                return $kind;
            }
        }

        return null;
    }

    /**
     * Who is told: the members holding one of the chosen roles (by id or name) and
     * the chosen people (by public id); when neither is chosen, the organisation's
     * owner and its administrators.
     */
    public static function recipients(Company $company, array $notify): Collection
    {
        $members = CompanyUser::where('company_uuid', $company->uuid)->get();
        $roles   = $notify['roles'] ?? [];
        $people  = $notify['people'] ?? [];
        $nobody  = !$roles && !$people;
        $uuids   = [];

        if ($nobody) {
            $uuids[] = $company->owner_uuid;
            $roles   = ['Administrator'];
        }
        if ($roles) {
            $roleIds = DB::table('roles')->where(fn ($q) => $q->whereIn('id', $roles)->orWhereIn('name', $roles))->pluck('id')->all();
            $holders = DB::table('model_has_roles')->whereIn('role_id', $roleIds)->pluck('model_uuid')->all();
            foreach ($members as $member) {
                if (in_array($member->uuid, $holders, true) || in_array($member->user_uuid, $holders, true)) {
                    $uuids[] = $member->user_uuid;
                }
            }
        }
        if ($people) {
            $memberUuids = $members->pluck('user_uuid')->all();
            $uuids       = array_merge($uuids, User::whereIn('public_id', $people)->whereIn('uuid', $memberUuids)->pluck('uuid')->all());
        }

        return User::whereIn('uuid', array_values(array_unique(array_filter($uuids))))->get();
    }

    public static function notify(array $notify): array
    {
        return [
            'enabled'        => static::flag($notify, 'enabled'),
            'roles'          => static::strings($notify['roles'] ?? []),
            'people'         => static::strings($notify['people'] ?? []),
            'email'          => static::flag($notify, 'email'),
            'weekly_summary' => static::flag($notify, 'weekly_summary'),
        ];
    }

    protected static function newId(array $taken): string
    {
        do {
            $id = static::OLD_TYPE_PREFIX . Str::lower(Str::random(6));
        } while (in_array($id, $taken, true) || in_array(substr($id, strlen(static::OLD_TYPE_PREFIX)), VehicleDocuments::TYPES, true));

        return $id;
    }

    /** True unless the key is there and says otherwise. */
    protected static function flag(array $values, string $key): bool
    {
        return !array_key_exists($key, $values) || filter_var($values[$key], FILTER_VALIDATE_BOOLEAN);
    }

    protected static function text($value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }

    protected static function strings($values): array
    {
        $strings = array_map(fn ($value) => static::text($value), is_array($values) ? $values : []);

        return array_values(array_unique(array_filter($strings, fn ($value) => $value !== '')));
    }
}
