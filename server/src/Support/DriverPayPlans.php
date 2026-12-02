<?php

namespace Fleetbase\FleetOps\Support;

use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\DriverPayPlan;
use Fleetbase\Models\Company;
use Fleetbase\Support\Utils;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Named pay plans: what each driver's finished job pays.
 *
 * A company has any number of plans and exactly one default; a driver is on the
 * plan `drivers.driver_pay_plan_uuid` names, or the default when it names none
 * (or one that was deleted). One driver can have some of their plan's values
 * changed for them alone: the override, a partial rule kept in the driver's
 * `meta.pay_override` with who changed it and when.
 *
 * The rule (amounts in the currency's minor units):
 *
 *   base     what every finished job starts from: fixed, a share of the order's
 *            fee (fee_share), hourly, or none
 *   extras   per km, per extra waypoint, per item, failed attempt, waiting time, tips
 *   limits   min / max a job pays before tips and bonuses
 *   bonuses  time_window (a job finished in a window) and weekly_target (N jobs a week)
 *
 * The first time a company's plans are read and it has none, a default plan is
 * made from its earlier one-rule settings (Support\DriverPay::settings()).
 */
class DriverPayPlans
{
    public const BASE_TYPES = ['fixed', 'fee_share', 'hourly', 'none'];

    public const FEE_BASES = ['delivery_fee', 'delivery_fee_with_tax', 'order_total'];

    public const HOURLY_BASES = ['on_job', 'shift'];

    public const BONUS_TYPES = ['time_window', 'weekly_target'];

    /* -- The rule. --------------------------------------------------------------- */

    public static function defaultRule(): array
    {
        return [
            'base'    => ['type' => 'fixed', 'amount' => 0, 'percent' => 0, 'fee_basis' => 'delivery_fee', 'hourly_basis' => 'on_job'],
            'extras'  => [
                'per_km'       => ['on' => false, 'amount' => 0],
                'per_waypoint' => ['on' => false, 'amount' => 0],
                'per_item'     => ['on' => false, 'amount' => 0],
                'attempt'      => ['on' => false, 'amount' => 0],
                'waiting'      => ['on' => false, 'amount_per_min' => 0, 'free_minutes' => 10],
                'tips'         => ['on' => true],
            ],
            'limits'  => ['min' => null, 'max' => null],
            'bonuses' => [],
        ];
    }

    /** The full rule, every key present, from whatever was given. */
    public static function normalizeRule($rule): array
    {
        $rule = is_array($rule) ? $rule : [];
        $out  = static::defaultRule();

        $base = (array) ($rule['base'] ?? []);
        if (in_array($base['type'] ?? null, static::BASE_TYPES, true)) {
            $out['base']['type'] = $base['type'];
        }
        $out['base']['amount']  = static::int($base['amount'] ?? null, 0);
        $out['base']['percent'] = static::percent($base['percent'] ?? null);
        if (in_array($base['fee_basis'] ?? null, static::FEE_BASES, true)) {
            $out['base']['fee_basis'] = $base['fee_basis'];
        }
        if (in_array($base['hourly_basis'] ?? null, static::HOURLY_BASES, true)) {
            $out['base']['hourly_basis'] = $base['hourly_basis'];
        }

        $extras = (array) ($rule['extras'] ?? []);
        foreach (['per_km', 'per_waypoint', 'per_item', 'attempt'] as $key) {
            $extra               = (array) ($extras[$key] ?? []);
            $out['extras'][$key] = ['on' => static::bool($extra['on'] ?? false), 'amount' => static::int($extra['amount'] ?? null, 0)];
        }
        $waiting                  = (array) ($extras['waiting'] ?? []);
        $out['extras']['waiting'] = [
            'on'             => static::bool($waiting['on'] ?? false),
            'amount_per_min' => static::int($waiting['amount_per_min'] ?? null, 0),
            'free_minutes'   => static::int($waiting['free_minutes'] ?? null, 10),
        ];
        $out['extras']['tips'] = ['on' => static::bool(data_get($extras, 'tips.on', true))];

        $limits                 = (array) ($rule['limits'] ?? []);
        $out['limits']['min']   = static::nullableInt($limits['min'] ?? null);
        $out['limits']['max']   = static::nullableInt($limits['max'] ?? null);

        $bonuses = [];
        foreach ((array) ($rule['bonuses'] ?? []) as $i => $bonus) {
            $bonus = (array) $bonus;
            $type  = $bonus['type'] ?? null;
            if (!in_array($type, static::BONUS_TYPES, true)) {
                continue;
            }
            $row = [
                'id'     => (string) (($bonus['id'] ?? null) ?: ('b' . ($i + 1))),
                'type'   => $type,
                'name'   => (string) (($bonus['name'] ?? null) ?: ($type === 'weekly_target' ? 'Weekly target' : 'Bonus')),
                'on'     => static::bool($bonus['on'] ?? true),
                'amount' => static::int($bonus['amount'] ?? null, 0),
            ];
            if ($type === 'time_window') {
                $row['from'] = static::time($bonus['from'] ?? null) ?? '00:00';
                $row['to']   = static::time($bonus['to'] ?? null) ?? '23:59';
                $days        = array_values(array_unique(array_filter(array_map('intval', (array) ($bonus['days'] ?? [1, 2, 3, 4, 5, 6, 7])), fn ($d) => $d >= 1 && $d <= 7)));
                sort($days);
                $row['days'] = $days ?: [1, 2, 3, 4, 5, 6, 7];
            } else {
                $row['jobs'] = max(1, static::int($bonus['jobs'] ?? null, 1));
            }
            $bonuses[] = $row;
        }
        $out['bonuses'] = $bonuses;

        return $out;
    }

    /**
     * What's wrong with a rule as given (before normalizing), as field => message.
     * A partial rule (an override) is checked only for the keys it has.
     */
    public static function ruleErrors($rule, string $prefix = 'rule'): array
    {
        $errors = [];
        if ($rule === null) {
            return $errors;
        }
        if (!is_array($rule)) {
            return [$prefix => 'The pay rule must be an object.'];
        }

        $amount = function ($value, string $path, string $what) use (&$errors) {
            if ($value === null || $value === '') {
                return;
            }
            if (!is_numeric($value) || (float) $value < 0) {
                $errors[$path] = $what . ' must be an amount of 0 or more.';
            }
        };

        $base = $rule['base'] ?? null;
        if (is_array($base)) {
            if (array_key_exists('type', $base) && !in_array($base['type'], static::BASE_TYPES, true)) {
                $errors["$prefix.base.type"] = 'Base pay must be fixed, a share of the fee, hourly or none.';
            }
            $amount($base['amount'] ?? null, "$prefix.base.amount", 'The base amount');
            if (isset($base['percent']) && $base['percent'] !== '' && (!is_numeric($base['percent']) || $base['percent'] < 0 || $base['percent'] > 100)) {
                $errors["$prefix.base.percent"] = 'The share of the fee must be between 0 and 100%.';
            }
            if (array_key_exists('fee_basis', $base) && !in_array($base['fee_basis'], static::FEE_BASES, true)) {
                $errors["$prefix.base.fee_basis"] = 'Pick which fee the share is of.';
            }
            if (array_key_exists('hourly_basis', $base) && !in_array($base['hourly_basis'], static::HOURLY_BASES, true)) {
                $errors["$prefix.base.hourly_basis"] = 'Hourly pay counts time on the job or on shift.';
            }
        }

        foreach ((array) ($rule['extras'] ?? []) as $key => $extra) {
            if (!is_array($extra)) {
                continue;
            }
            $amount($extra['amount'] ?? null, "$prefix.extras.$key.amount", 'An extra');
            $amount($extra['amount_per_min'] ?? null, "$prefix.extras.$key.amount_per_min", 'Waiting pay');
            $amount($extra['free_minutes'] ?? null, "$prefix.extras.$key.free_minutes", 'Free waiting minutes');
        }

        $limits = $rule['limits'] ?? null;
        if (is_array($limits)) {
            $amount($limits['min'] ?? null, "$prefix.limits.min", '"At least"');
            $amount($limits['max'] ?? null, "$prefix.limits.max", '"At most"');
        }

        foreach ((array) ($rule['bonuses'] ?? []) as $i => $bonus) {
            if (!is_array($bonus)) {
                continue;
            }
            if (isset($bonus['type']) && !in_array($bonus['type'], static::BONUS_TYPES, true)) {
                $errors["$prefix.bonuses.$i.type"] = 'A bonus is for a time window or a weekly target.';
            }
            $amount($bonus['amount'] ?? null, "$prefix.bonuses.$i.amount", 'A bonus');
            foreach (['from', 'to'] as $end) {
                if (isset($bonus[$end]) && static::time($bonus[$end]) === null) {
                    $errors["$prefix.bonuses.$i.$end"] = 'Times are written as 20:00.';
                }
            }
            if (($bonus['type'] ?? null) === 'weekly_target' && isset($bonus['jobs']) && (!is_numeric($bonus['jobs']) || (int) $bonus['jobs'] < 1)) {
                $errors["$prefix.bonuses.$i.jobs"] = 'A weekly target is at least 1 job.';
            }
        }

        return $errors;
    }

    /** The min/max check, on a full (merged) rule. */
    public static function limitErrors(array $rule, ?string $currency = null, string $prefix = 'rule'): array
    {
        $min = $rule['limits']['min'] ?? null;
        $max = $rule['limits']['max'] ?? null;
        if ($min !== null && $max !== null && $max < $min) {
            return ["$prefix.limits.max" => sprintf('"At most" (%s) is less than "at least" (%s). Raise the maximum or lower the minimum to save.', static::money($max, $currency), static::money($min, $currency))];
        }

        return [];
    }

    /** A plan's rule with a driver's override laid over it. Bonuses, when overridden, are replaced as a list. */
    public static function merge(array $rule, ?array $override): array
    {
        if (!$override) {
            return static::normalizeRule($rule);
        }
        $merged = $rule;
        foreach (['base', 'extras', 'limits'] as $key) {
            if (isset($override[$key]) && is_array($override[$key])) {
                $merged[$key] = array_replace_recursive((array) ($rule[$key] ?? []), $override[$key]);
            }
        }
        if (array_key_exists('bonuses', $override) && is_array($override['bonuses'])) {
            $merged['bonuses'] = $override['bonuses'];
        }

        return static::normalizeRule($merged);
    }

    /** Only the keys of `$override` that differ from `$rule`: what is stored for a driver. */
    public static function diff(array $rule, array $override): ?array
    {
        $rule   = static::normalizeRule($rule);
        $merged = static::merge($rule, $override);
        $out    = [];
        foreach (['base', 'limits'] as $section) {
            foreach ($merged[$section] as $key => $value) {
                if (($rule[$section][$key] ?? null) !== $value) {
                    $out[$section][$key] = $value;
                }
            }
        }
        foreach ($merged['extras'] as $extra => $values) {
            foreach ($values as $key => $value) {
                if (($rule['extras'][$extra][$key] ?? null) !== $value) {
                    $out['extras'][$extra][$key] = $value;
                }
            }
        }
        if ($merged['bonuses'] !== $rule['bonuses']) {
            $out['bonuses'] = $merged['bonuses'];
        }

        return $out ?: null;
    }

    /* -- Plans. ------------------------------------------------------------------ */

    /** The company's plans, making the default from the earlier settings the first time. */
    public static function all(string $companyUuid)
    {
        static::ensureDefault($companyUuid);

        return DriverPayPlan::where('company_uuid', $companyUuid)->orderByDesc('is_default')->orderBy('name')->get();
    }

    /**
     * Make sure the company has plans and exactly one default. Idempotent; safe
     * to call on every read.
     */
    public static function ensureDefault(string $companyUuid): DriverPayPlan
    {
        $default = DriverPayPlan::where('company_uuid', $companyUuid)->where('is_default', true)->orderBy('created_at')->first();
        if ($default) {
            return $default;
        }

        $make = function () use ($companyUuid) {
            $default = DriverPayPlan::where('company_uuid', $companyUuid)->where('is_default', true)->orderBy('created_at')->first();
            if ($default) {
                return $default;
            }
            // Plans but no default (the default was removed some other way): the oldest becomes it.
            $oldest = DriverPayPlan::where('company_uuid', $companyUuid)->orderBy('created_at')->first();
            if ($oldest) {
                $oldest->is_default = true;
                $oldest->save();

                return $oldest;
            }

            return DriverPayPlan::create(static::fromSettings($companyUuid));
        };

        try {
            return Cache::lock('fleetops:driver-pay-plans:' . $companyUuid, 10)->block(5, $make);
        } catch (\Throwable $e) {
            return $make();
        }
    }

    /** The default plan made from the one-rule settings that came before plans. */
    public static function fromSettings(string $companyUuid): array
    {
        $settings = DriverPay::settings($companyUuid);
        $rule     = static::defaultRule();

        $rule['base']['type']                     = 'fixed';
        $rule['base']['amount']                   = (int) $settings['basePerJob'];
        $rule['extras']['per_waypoint']           = ['on' => $settings['perExtraWaypoint'] > 0, 'amount' => (int) $settings['perExtraWaypoint']];
        $rule['extras']['attempt']                = ['on' => $settings['attemptPay'] > 0, 'amount' => (int) $settings['attemptPay']];
        $rule['extras']['tips']                   = ['on' => true];

        return [
            'company_uuid' => $companyUuid,
            'name'         => 'Standard',
            'description'  => 'Made from your earlier driver pay settings.',
            'is_default'   => true,
            // The earlier switch meant both: off was a salaried company.
            'pays_per_job' => (bool) $settings['showPayToDrivers'],
            'shows_pay'    => (bool) $settings['showPayToDrivers'],
            'rule'         => $rule,
        ];
    }

    public static function find(string $companyUuid, ?string $id): ?DriverPayPlan
    {
        if (!$id) {
            return null;
        }

        return DriverPayPlan::where('company_uuid', $companyUuid)->where(fn ($q) => $q->where('public_id', $id)->orWhere('uuid', $id))->first();
    }

    /** The plan the driver chose for them, or null when they're on the default. */
    public static function assignedPlan(Driver $driver): ?DriverPayPlan
    {
        $uuid = $driver->driver_pay_plan_uuid ?? null;
        if (!$uuid) {
            return null;
        }
        $plan = DriverPayPlan::where('company_uuid', $driver->company_uuid)->where('uuid', $uuid)->first();

        return $plan && !$plan->is_default ? $plan : null;
    }

    public static function effectivePlan(Driver $driver): DriverPayPlan
    {
        return static::assignedPlan($driver) ?? static::ensureDefault($driver->company_uuid);
    }

    /** `{ rule, by_uuid, by_name, at }` or null. */
    public static function override(Driver $driver): ?array
    {
        $meta     = $driver->meta;
        $meta     = is_string($meta) ? (json_decode($meta, true) ?: []) : (array) $meta;
        $override = $meta['pay_override'] ?? null;

        return is_array($override) && !empty($override['rule']) ? $override : null;
    }

    /** The rule the driver is paid by: their plan, with their override. */
    public static function effectiveRule(Driver $driver, ?DriverPayPlan $plan = null): array
    {
        $plan = $plan ?? static::effectivePlan($driver);

        return static::merge((array) $plan->rule, data_get(static::override($driver), 'rule'));
    }

    /** Whether the driver sees pay in the app: their plan shows pay (whether or not it pays per job). */
    public static function showsPay(Driver $driver): bool
    {
        try {
            return (bool) static::effectivePlan($driver)->shows_pay;
        } catch (\Throwable $e) {
            return DriverPay::visible($driver->company_uuid);
        }
    }

    /** Write (or with null, remove) the driver's override; returns the driver fresh. */
    public static function saveOverride(Driver $driver, ?array $rule, ?\Fleetbase\Models\User $by): Driver
    {
        DB::transaction(function () use ($driver, $rule, $by) {
            $row  = DB::table('drivers')->where('uuid', $driver->uuid)->lockForUpdate()->first(['meta']);
            $meta = $row && $row->meta ? (json_decode($row->meta, true) ?: []) : [];
            if ($rule) {
                $meta['pay_override'] = ['rule' => $rule, 'by_uuid' => $by?->uuid, 'by_name' => $by?->name, 'at' => now()->toISOString()];
            } else {
                unset($meta['pay_override']);
            }
            DB::table('drivers')->where('uuid', $driver->uuid)->update(['meta' => json_encode($meta ?: new \stdClass())]);
        });

        return Driver::where('uuid', $driver->uuid)->first();
    }

    public static function setDriverPlan(array $driverUuids, ?string $planUuid): void
    {
        if (!$driverUuids) {
            return;
        }
        DB::table('drivers')->whereIn('uuid', $driverUuids)->update(['driver_pay_plan_uuid' => $planUuid]);
    }

    /** Drivers on a plan; the default's are those with no other (live) plan. */
    public static function driversQuery(DriverPayPlan $plan)
    {
        $query = Driver::query()->where('company_uuid', $plan->company_uuid);
        if (!$plan->is_default) {
            return $query->where('driver_pay_plan_uuid', $plan->uuid);
        }
        $others = DriverPayPlan::where('company_uuid', $plan->company_uuid)->where('is_default', false)->pluck('uuid');

        return $query->where(fn ($q) => $q->whereNull('driver_pay_plan_uuid')->orWhereNotIn('driver_pay_plan_uuid', $others));
    }

    public static function driverCount(DriverPayPlan $plan): int
    {
        return static::driversQuery($plan)->count();
    }

    /* -- Presenting. ---------------------------------------------------------------- */

    public static function currency(?string $companyUuid): string
    {
        $currency = DriverPay::settings($companyUuid)['currency'] ?? null;
        if (!$currency && $companyUuid) {
            try {
                $currency = Company::where('uuid', $companyUuid)->value('currency');
            } catch (\Throwable $e) {
                $currency = null;
            }
        }

        return strtoupper($currency ?: 'USD');
    }

    public static function present(DriverPayPlan $plan, ?int $driverCount = null): array
    {
        $currency = static::currency($plan->company_uuid);
        $rule     = static::normalizeRule($plan->rule);

        return [
            'id'           => $plan->public_id,
            'name'         => $plan->name,
            'description'  => $plan->description ?? '',
            'is_default'   => (bool) $plan->is_default,
            'pays_per_job' => $plan->pays_per_job !== false,
            'shows_pay'    => (bool) $plan->shows_pay,
            'driver_count' => $driverCount ?? static::driverCount($plan),
            'summary'      => static::summary($rule, $plan->pays_per_job !== false, (bool) $plan->shows_pay, $currency),
            'rule'         => $rule,
            'updated_at'   => optional($plan->updated_at)->toISOString(),
        ];
    }

    /**
     * "25% of the delivery fee, at least £6 · + £0.30/km · + £0.50 per extra waypoint",
     * with " · hidden from drivers" when drivers don't see it.
     */
    public static function summary(array $rule, bool $paysPerJob, bool $showsPay, string $currency): string
    {
        if (!$paysPerJob) {
            return $showsPay ? 'No pay per job' : "No pay per job · drivers don't see pay in the app";
        }
        $text = static::ruleSummary($rule, $currency);

        return $showsPay ? $text : $text . ' · hidden from drivers';
    }

    protected static function ruleSummary(array $rule, string $currency): string
    {
        $m     = fn ($amount) => static::money($amount, $currency, true);
        $base  = $rule['base'];
        $first = match ($base['type']) {
            'fee_share' => static::number($base['percent']) . '% of the ' . match ($base['fee_basis']) {
                'delivery_fee_with_tax' => 'delivery fee (with tax)',
                'order_total'           => 'order total',
                default                 => 'delivery fee',
            },
            'hourly' => $m($base['amount']) . ' an hour ' . ($base['hourly_basis'] === 'shift' ? 'on shift' : 'on the job'),
            'none'   => 'No base pay',
            default  => $m($base['amount']) . ' a job',
        };
        if ($rule['limits']['min'] !== null && $rule['limits']['min'] > 0) {
            $first .= ', at least ' . $m($rule['limits']['min']);
        }
        if ($rule['limits']['max'] !== null) {
            $first .= ', at most ' . $m($rule['limits']['max']);
        }

        $parts  = [$first];
        $extras = $rule['extras'];
        if ($extras['per_km']['on']) {
            $parts[] = '+ ' . $m($extras['per_km']['amount']) . '/km';
        }
        if ($extras['per_waypoint']['on']) {
            $parts[] = '+ ' . $m($extras['per_waypoint']['amount']) . ' per extra waypoint';
        }
        if ($extras['per_item']['on']) {
            $parts[] = '+ ' . $m($extras['per_item']['amount']) . ' an item';
        }
        if ($extras['attempt']['on']) {
            $parts[] = $m($extras['attempt']['amount']) . ' a failed attempt';
        }
        if ($extras['waiting']['on']) {
            $parts[] = '+ ' . $m($extras['waiting']['amount_per_min']) . '/min waiting after ' . $extras['waiting']['free_minutes'] . ' min';
        }
        foreach ($rule['bonuses'] as $bonus) {
            if (!$bonus['on']) {
                continue;
            }
            $parts[] = $bonus['type'] === 'weekly_target'
                ? '+ ' . $m($bonus['amount']) . ' for ' . $bonus['jobs'] . ' jobs a week'
                : '+ ' . $m($bonus['amount']) . ' a job ' . $bonus['from'] . '–' . $bonus['to'];
        }

        return implode(' · ', $parts);
    }

    /** £6.00 (or, short, £6 when whole). Signed amounts get a leading minus. */
    public static function money(int $amount, ?string $currency, bool $short = false): string
    {
        $currency = strtoupper($currency ?: 'USD');
        try {
            $text = Utils::moneyFormat(abs($amount), $currency);
        } catch (\Throwable $e) {
            $text = $currency . ' ' . number_format(abs($amount) / 100, 2);
        }
        if ($short) {
            $text = preg_replace('/([.,])00(?!\d)/', '', $text);
        }

        return ($amount < 0 ? '−' : '') . $text;
    }

    public static function number($value): string
    {
        $value = (float) $value;

        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }

    /* -- Small parsers. ------------------------------------------------------------- */

    protected static function int($value, int $default): int
    {
        return is_numeric($value) ? max(0, (int) round((float) $value)) : $default;
    }

    protected static function nullableInt($value): ?int
    {
        return is_numeric($value) ? max(0, (int) round((float) $value)) : null;
    }

    protected static function percent($value): float
    {
        return is_numeric($value) ? min(100, max(0, round((float) $value, 2))) : 0;
    }

    protected static function bool($value): bool
    {
        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    public static function time($value): ?string
    {
        if (!is_string($value) || !preg_match('/^(\d{1,2}):(\d{2})$/', trim($value), $m)) {
            return null;
        }
        if ((int) $m[1] > 23 || (int) $m[2] > 59) {
            return null;
        }

        return sprintf('%02d:%02d', $m[1], $m[2]);
    }

    /** The Monday a week starts, in the timezone. */
    public static function weekStart(string $timezone, ?Carbon $at = null): Carbon
    {
        return ($at ? $at->copy()->setTimezone($timezone) : Carbon::now($timezone))->startOfWeek(Carbon::MONDAY);
    }
}
