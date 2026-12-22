<?php

namespace Fleetbase\FleetOps\Support;

use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\DriverDutyPeriod;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\Payload;
use Fleetbase\FleetOps\Models\Place;
use Fleetbase\FleetOps\Models\TrackingNumber;
use Fleetbase\FleetOps\Models\TrackingStatus;
use Fleetbase\FleetOps\Models\Waypoint;
use Fleetbase\Models\Setting;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * What a driver earns per job, and when it is paid out.
 *
 * Pay is the organization's to define and its drivers see it only when it says
 * so (`showPayToDrivers`, off by default: salaried drivers see no pay at all).
 * Each finished job pays, in the currency's minor units:
 *
 *   - a completed job: `basePerJob`, plus `perExtraWaypoint` for each waypoint
 *     between its pickup and drop-off;
 *   - a job that could not be delivered: `attemptPay` (often nothing);
 *   - a tip, when the order carries one (`meta.tip` or `meta.driver_pay.tip`).
 *
 * Dispatch can set any part of one job's pay on the order itself
 * (`meta.driver_pay`: base, extra, attempt, tip, currency), and hold it while a
 * dispute is looked at (`hold: true`, `hold_reason`): held pay is left out of
 * the totals and the payout until it is released.
 *
 * Pay weeks run Monday to Sunday and are paid out on `payoutWeekday` after the
 * week ends. When the Ledger extension is installed, the driver's payout
 * transactions say whether a payout was made or failed (and why); without it a
 * past payout date has no status. Bank details never pass through here.
 */
class DriverPay
{
    public const PREFIX = 'fleet-ops.driver-pay-settings.';

    public const DEFAULTS = [
        'showPayToDrivers' => false,
        'currency'         => null,
        'basePerJob'       => 0,
        'perExtraWaypoint' => 0,
        'attemptPay'       => 0,
        // ISO weekday: 1 Monday … 7 Sunday.
        'payoutWeekday'    => 1,
    ];

    /* -- Settings. ------------------------------------------------------------ */

    public static function settings(?string $companyUuid): array
    {
        if (!$companyUuid) {
            return static::DEFAULTS;
        }

        try {
            $stored = Setting::where('key', static::PREFIX . $companyUuid)->value('value');
        } catch (\Throwable $e) {
            $stored = null;
        }

        return static::normalize(is_array($stored) ? $stored : []);
    }

    public static function save(string $companyUuid, array $settings): array
    {
        $settings = static::normalize($settings);
        Setting::configure(static::PREFIX . $companyUuid, $settings);

        return $settings;
    }

    public static function normalize(array $settings): array
    {
        $out = static::DEFAULTS;
        if (array_key_exists('showPayToDrivers', $settings)) {
            $out['showPayToDrivers'] = filter_var($settings['showPayToDrivers'], FILTER_VALIDATE_BOOLEAN);
        }
        if (!empty($settings['currency']) && is_string($settings['currency'])) {
            $out['currency'] = strtoupper(substr(trim($settings['currency']), 0, 3));
        }
        foreach (['basePerJob', 'perExtraWaypoint', 'attemptPay'] as $key) {
            if (isset($settings[$key]) && is_numeric($settings[$key])) {
                $out[$key] = max(0, (int) $settings[$key]);
            }
        }
        if (isset($settings['payoutWeekday']) && is_numeric($settings['payoutWeekday'])) {
            $out['payoutWeekday'] = min(7, max(1, (int) $settings['payoutWeekday']));
        }

        return $out;
    }

    /**
     * Whether drivers see their pay. With a driver: whether their pay plan shows
     * pay (`shows_pay`, apart from whether it pays per job). Without one: the
     * earlier company-wide switch.
     */
    public static function visible(?string $companyUuid, ?Driver $driver = null): bool
    {
        if ($driver) {
            return DriverPayPlans::showsPay($driver);
        }

        return (bool) static::settings($companyUuid)['showPayToDrivers'];
    }

    /* -- Periods. -------------------------------------------------------------- */

    public static function timezoneOf(Driver $driver, ?string $asked = null): string
    {
        if (DriverDaySummary::isTimezone($asked)) {
            return $asked;
        }
        $driver->loadMissing('user');
        foreach ([data_get($driver, 'user.timezone'), data_get($driver->company()->first(['uuid', 'timezone']), 'timezone'), config('app.timezone')] as $timezone) {
            if (DriverDaySummary::isTimezone($timezone)) {
                return $timezone;
            }
        }

        return 'UTC';
    }

    /**
     * `today`, `week`, `last_week` or `month`, cut in the driver's timezone.
     *
     * @return array{0: Carbon, 1: Carbon} start (inclusive) and end (exclusive), local
     */
    public static function period(string $period, string $timezone): array
    {
        $now = Carbon::now($timezone);

        return match ($period) {
            'today'     => [$now->copy()->startOfDay(), $now->copy()->startOfDay()->addDay()],
            'last_week' => [$now->copy()->startOfWeek(Carbon::MONDAY)->subWeek(), $now->copy()->startOfWeek(Carbon::MONDAY)],
            'month'     => [$now->copy()->startOfMonth(), $now->copy()->startOfMonth()->addMonth()],
            default     => [$now->copy()->startOfWeek(Carbon::MONDAY), $now->copy()->startOfWeek(Carbon::MONDAY)->addWeek()],
        };
    }

    /** The day a pay week starting `weekStart` (a Monday) is paid out. */
    public static function payoutDateFor(Carbon $weekStart, int $weekday): Carbon
    {
        $date = $weekStart->copy()->addWeek()->startOfDay();
        while ($date->dayOfWeekIso !== $weekday) {
            $date->addDay();
        }

        return $date;
    }

    /* -- Jobs. ------------------------------------------------------------------ */

    /**
     * The driver's orders finished (completed, or could not be delivered) in the
     * window: uuid, public_id, payload_uuid, tracking_number_uuid, status, adhoc,
     * distance, meta and finished_at (the last status its tracking number got, UTC).
     */
    public static function finishedOrders(Driver $driver, Carbon $from, Carbon $to, bool $withMeta = true): Collection
    {
        $fromUtc = $from->copy()->utc();
        $toUtc   = $to->copy()->utc();
        $orders  = Order::query()
            ->setEagerLoads([])
            ->where('company_uuid', $driver->company_uuid)
            ->where('driver_assigned_uuid', $driver->uuid)
            ->whereIn('status', ['completed', 'failed'])
            ->where('updated_at', '>=', $fromUtc)
            ->whereNotNull('tracking_number_uuid')
            ->toBase()
            ->get(array_merge(['uuid', 'public_id', 'payload_uuid', 'tracking_number_uuid', 'status', 'adhoc', 'distance'], $withMeta ? ['meta'] : []));

        if ($orders->isEmpty()) {
            return collect();
        }

        // When each was finished: the last status its tracking number got.
        $finishedAt = TrackingStatus::query()->setEagerLoads([])
            ->whereIn('tracking_number_uuid', $orders->pluck('tracking_number_uuid'))
            ->toBase()
            ->selectRaw('tracking_number_uuid, MAX(created_at) as finished_at')
            ->groupBy('tracking_number_uuid')
            ->pluck('finished_at', 'tracking_number_uuid');

        return $orders->map(function ($order) use ($finishedAt) {
            $at                 = $finishedAt->get($order->tracking_number_uuid);
            $order->finished_at = $at ? Carbon::parse($at, 'UTC') : null;

            return $order;
        })->filter(fn ($order) => $order->finished_at && $order->finished_at >= $fromUtc && $order->finished_at < $toUtc)->values();
    }

    /**
     * The driver's jobs finished (completed, or could not be delivered) in the
     * window, with what each pays. A job finished since pay plans keeps the pay
     * worked out when it finished (`meta.driver_pay.lines`, Support\DriverPayCalculator);
     * one finished before is paid by the earlier one-rule settings and has no lines.
     */
    public static function jobs(Driver $driver, Carbon $from, Carbon $to, array $settings, bool $consoleLines = false): Collection
    {
        $orders = static::finishedOrders($driver, $from, $to);

        if ($orders->isEmpty()) {
            return collect();
        }

        $payloads  = Payload::query()->setEagerLoads([])->whereIn('uuid', $orders->pluck('payload_uuid')->filter()->unique())->toBase()
            ->get(['uuid', 'cod_amount', 'cod_currency', 'cod_payment_method', 'payment_method', 'pickup_uuid', 'dropoff_uuid'])->keyBy('uuid');
        $waypoints = Waypoint::query()->setEagerLoads([])->whereIn('payload_uuid', $orders->pluck('payload_uuid')->filter()->unique())->toBase()
            ->selectRaw('payload_uuid, COUNT(*) as n')->groupBy('payload_uuid')->pluck('n', 'payload_uuid');
        $places    = Place::query()->setEagerLoads([])->whereIn('uuid', $payloads->pluck('dropoff_uuid')->filter()->unique())->toBase()->get(['uuid', 'name', 'street1'])->keyBy('uuid');
        $tracking  = TrackingNumber::query()->setEagerLoads([])->whereIn('uuid', $orders->pluck('tracking_number_uuid'))->toBase()->pluck('tracking_number', 'uuid');

        return $orders->map(function ($order) use ($settings, $payloads, $waypoints, $places, $tracking, $consoleLines) {
            $meta     = is_string($order->meta) ? (json_decode($order->meta, true) ?: []) : (array) $order->meta;
            $set      = (array) data_get($meta, 'driver_pay', []);
            $payload  = $payloads->get($order->payload_uuid);
            $place    = $payload && $payload->dropoff_uuid ? $places->get($payload->dropoff_uuid) : null;
            $failed   = $order->status === 'failed';
            $extraWps = max(0, (int) $waypoints->get($order->payload_uuid, 0));

            $stored   = DriverPayCalculator::stored($meta);

            if ($stored) {
                $amountOf = fn (string $key) => (int) collect($stored['lines'])->where('key', $key)->sum('amount');
                $base     = $amountOf('base');
                $extra    = $amountOf('per_waypoint');
                $attempt  = $amountOf('attempt');
                $tip      = (int) ($stored['tip'] ?? 0);
                $pay      = (int) ($stored['pay'] ?? (($stored['total'] ?? 0) - $tip));
                $wpLabel  = (string) data_get(collect($stored['lines'])->firstWhere('key', 'per_waypoint'), 'label', '');
                $extraWps = $extra > 0 && preg_match('/^(\d+) extra waypoint/', $wpLabel, $mm) ? (int) $mm[1] : 0;
            } else {
                $base    = $failed ? 0 : static::minor($set['base'] ?? null, $settings['basePerJob']);
                $extra   = $failed ? 0 : static::minor($set['extra'] ?? null, $extraWps * $settings['perExtraWaypoint']);
                $attempt = $failed ? static::minor($set['attempt'] ?? null, $settings['attemptPay']) : 0;
                $tip     = static::minor($set['tip'] ?? data_get($meta, 'tip'), 0);
                $pay     = $base + $extra + $attempt;
            }
            $hold     = filter_var($set['hold'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $adjusted = $stored['adjustment'] ?? null;

            $cash    = $payload && (int) $payload->cod_amount > 0 && in_array(strtolower((string) $payload->cod_payment_method), ['', 'cash', 'cod'], true);
            $method  = strtolower((string) (data_get($meta, 'payment.method') ?? $payload?->payment_method ?? ''));

            return [
                'id'              => $order->public_id,
                'tracking_number' => $tracking->get($order->tracking_number_uuid),
                'place'           => $place ? ($place->name ?: $place->street1) : null,
                'finished_at'     => $order->finished_at->toISOString(),
                'status'          => $hold ? 'on_hold' : ($failed ? 'not_delivered' : 'completed'),
                'hold_reason'     => $hold ? ($set['hold_reason'] ?? null) : null,
                'currency'        => $stored['currency'] ?? $set['currency'] ?? $settings['currency'] ?? ($payload?->cod_currency ?: null),
                'pay'             => $pay,
                'parts'           => array_filter(['base' => $base, 'extra' => $extra, 'extra_waypoints' => $extra ? $extraWps : 0, 'attempt' => $attempt]),
                'tip'             => $tip,
                'payment'         => $cash ? 'cash' : (str_contains($method, 'card') ? 'card' : null),
                'cash_amount'     => $cash ? (int) $payload->cod_amount : null,
                'offer'           => (bool) $order->adhoc,
                // How the pay was worked out, for jobs finished since pay plans (empty before).
                'lines'           => $stored ? ($consoleLines ? DriverPayCalculator::consoleLines($stored['lines']) : DriverPayCalculator::appLines($stored['lines'])) : [],
                'total'           => $pay + $tip,
                'plan_name'       => $stored['plan_name'] ?? null,
                'outcome'         => $failed ? 'attempt_failed' : 'completed',
                'distance_m'      => $stored['distance_m'] ?? (is_numeric($order->distance) ? (int) round((float) $order->distance) : null),
                'waypoints'       => $stored['waypoints'] ?? ($waypoints->get($order->payload_uuid, 0) + ($payload && $payload->dropoff_uuid ? 1 : 0) + ($payload && $payload->pickup_uuid ? 1 : 0)),
                'adjusted'        => $adjusted ? ['amount' => (int) $adjusted['amount'], 'reason' => $adjusted['reason'] ?? null] + ($consoleLines ? ['by' => $adjusted['by'] ?? null] : []) : null,
            ];
        })->sortByDesc('finished_at')->values();
    }

    protected static function minor($value, int $default): int
    {
        return is_numeric($value) ? max(0, (int) $value) : $default;
    }

    /* -- Earnings. -------------------------------------------------------------- */

    public static function earnings(Driver $driver, string $period = 'week', ?string $timezone = null): array
    {
        $settings = static::settings($driver->company_uuid);
        $cash     = CashHandovers::totals(CashHandovers::heldOrders($driver));

        if (!DriverPayPlans::showsPay($driver)) {
            return ['visible' => false, 'shows_pay' => false, 'target' => null, 'cash_held' => $cash];
        }

        $timezone    = static::timezoneOf($driver, $timezone);
        [$from, $to] = static::period($period, $timezone);
        $jobs        = static::jobs($driver, $from, $to, $settings);
        $counted     = $jobs->where('status', '!=', 'on_hold');
        $currency    = $settings['currency'] ?? $jobs->pluck('currency')->filter()->first() ?? ($cash[0]['currency'] ?? null);

        // One bar per day of the period (a month has up to 31).
        $bars = [];
        for ($day = $from->copy(); $day < $to; $day->addDay()) {
            $date   = $day->toDateString();
            $bars[] = [
                'date'   => $date,
                'amount' => (int) $counted->filter(fn ($job) => Carbon::parse($job['finished_at'])->setTimezone($timezone)->toDateString() === $date)->sum(fn ($job) => $job['pay'] + $job['tip']),
                'future' => $day->copy()->startOfDay()->isAfter(Carbon::now($timezone)),
            ];
        }

        $days = $jobs
            ->groupBy(fn ($job) => Carbon::parse($job['finished_at'])->setTimezone($timezone)->toDateString())
            ->map(fn (Collection $group, string $date) => ['date' => $date, 'jobs' => $group->values()->all()])
            ->sortByDesc('date')
            ->values()
            ->all();

        // The payout this period's pay goes out in: the pay week the period ends in.
        $weekStart = $to->copy()->subSecond()->startOfWeek(Carbon::MONDAY);
        $payout    = static::payoutRow($driver, $settings, $weekStart, $timezone);

        return [
            'visible'        => true,
            'period'         => $period,
            'timezone'       => $timezone,
            'from'           => $from->toDateString(),
            'to'             => $to->copy()->subDay()->toDateString(),
            'currency'       => $currency,
            'total'          => (int) $counted->sum(fn ($job) => $job['pay'] + $job['tip']),
            'pay'            => (int) $counted->sum('pay'),
            'tips'           => (int) $counted->sum('tip'),
            'jobs_count'     => $jobs->count(),
            'on_hold'        => (int) $jobs->where('status', 'on_hold')->sum(fn ($job) => $job['pay'] + $job['tip']),
            'seconds_online' => static::secondsOnline($driver, $from, $to),
            'cash_held'      => $cash,
            'bars'           => $bars,
            'days'           => $days,
            'payout'         => $payout,
            'payout_failed'  => static::lastFailedPayout($driver),
            // The driver's pay plan shows pay (always true here: a hidden plan returns early). A plan
            // that doesn't pay per job still shows here: its jobs pay 0, plus tips and adjustments.
            'shows_pay'      => true,
            // Weekly target bonus progress this week, or null when the driver's plan has none.
            'target'         => DriverPayCalculator::weeklyTarget($driver, null, $timezone),
        ];
    }

    /**
     * Payouts, newest first: the week now being earned (upcoming) and the weeks before it.
     */
    public static function payouts(Driver $driver, ?string $timezone = null, int $weeks = 8): array
    {
        $settings = static::settings($driver->company_uuid);
        if (!DriverPayPlans::showsPay($driver)) {
            return ['visible' => false, 'payouts' => []];
        }
        $timezone = static::timezoneOf($driver, $timezone);
        $start    = Carbon::now($timezone)->startOfWeek(Carbon::MONDAY);
        $rows     = [];
        for ($i = 0; $i < $weeks; $i++) {
            $rows[] = static::payoutRow($driver, $settings, $start->copy()->subWeeks($i), $timezone);
        }

        return ['visible' => true, 'payouts' => $rows, 'payout_failed' => static::lastFailedPayout($driver)];
    }

    protected static function payoutRow(Driver $driver, array $settings, Carbon $weekStart, string $timezone): array
    {
        $weekEnd = $weekStart->copy()->addWeek();
        $date    = static::payoutDateFor($weekStart, (int) $settings['payoutWeekday']);
        $jobs    = static::jobs($driver, $weekStart, $weekEnd, $settings)->where('status', '!=', 'on_hold');
        $ledger  = static::ledgerPayoutNear($driver, $date);
        $status  = $date->isAfter(Carbon::now($timezone)) ? 'upcoming' : ($ledger['status'] ?? null);

        return [
            'date'           => $date->toDateString(),
            'from'           => $weekStart->toDateString(),
            'to'             => $weekEnd->copy()->subDay()->toDateString(),
            'jobs'           => $jobs->count(),
            'amount'         => $ledger['amount'] ?? (int) $jobs->sum(fn ($job) => $job['pay'] + $job['tip']),
            'currency'       => $ledger['currency'] ?? $settings['currency'] ?? $jobs->pluck('currency')->filter()->first(),
            'status'         => $status,
            'failure_reason' => $status === 'failed' ? ($ledger['failure_reason'] ?? null) : null,
        ];
    }

    /* -- Ledger. ---------------------------------------------------------------- */

    /** The driver's ledger payout transactions, when the Ledger extension is installed. */
    protected static function ledgerPayouts(Driver $driver): Collection
    {
        $wallet      = 'Fleetbase\\Ledger\\Models\\Wallet';
        $transaction = 'Fleetbase\\Ledger\\Models\\Transaction';
        if (!class_exists($wallet) || !class_exists($transaction)) {
            return collect();
        }

        try {
            $wallets = $wallet::where('subject_uuid', $driver->uuid)->pluck('uuid');
            if ($wallets->isEmpty()) {
                return collect();
            }

            return $transaction::whereIn('owner_uuid', $wallets)->where('type', 'payout')->where('created_at', '>=', now()->subWeeks(12))->orderByDesc('created_at')->get();
        } catch (\Throwable $e) {
            return collect();
        }
    }

    protected static function ledgerPayoutNear(Driver $driver, Carbon $date): ?array
    {
        $tx = static::ledgerPayouts($driver)->first(fn ($tx) => $tx->created_at && $tx->created_at->between($date->copy()->subDay(), $date->copy()->addDays(6)));

        return $tx ? static::presentLedgerPayout($tx) : null;
    }

    protected static function presentLedgerPayout($tx): array
    {
        $status = strtolower((string) $tx->status);
        $amount = $tx->getRawOriginal('amount') ?? $tx->amount;

        return [
            'amount'         => abs((int) (is_object($amount) && method_exists($amount, 'getAmount') ? $amount->getAmount() : $amount)),
            'currency'       => $tx->currency,
            'status'         => in_array($status, ['failed', 'declined', 'error', 'reversed', 'voided'], true) ? 'failed' : (in_array($status, ['pending', 'processing'], true) ? 'upcoming' : 'paid'),
            'failure_reason' => $tx->failure_reason ?? null,
            'at'             => optional($tx->created_at)->toISOString(),
        ];
    }

    /** The newest payout, when it failed: shown until a later one goes through. */
    public static function lastFailedPayout(Driver $driver): ?array
    {
        $latest = static::ledgerPayouts($driver)->first();
        if (!$latest) {
            return null;
        }
        $row = static::presentLedgerPayout($latest);

        return $row['status'] === 'failed' ? $row : null;
    }

    /* -- Time online. ------------------------------------------------------------ */

    protected static function secondsOnline(Driver $driver, Carbon $from, Carbon $to): ?int
    {
        try {
            $fromUtc = $from->copy()->utc();
            $toUtc   = $to->copy()->utc();
            $periods = DriverDutyPeriod::where('driver_uuid', $driver->uuid)
                ->where('started_at', '<', $toUtc)
                ->where(fn ($q) => $q->whereNull('ended_at')->orWhere('ended_at', '>', $fromUtc))
                ->get(['started_at', 'ended_at']);
        } catch (\Throwable $e) {
            return null;
        }

        $seconds = $periods->sum(function ($period) use ($fromUtc, $toUtc) {
            $start = $period->started_at->max($fromUtc);
            $end   = ($period->ended_at ?? now())->min($toUtc)->min(now());

            return max(0, $end->getTimestamp() - $start->getTimestamp());
        });

        return $seconds > 0 ? (int) $seconds : null;
    }
}
