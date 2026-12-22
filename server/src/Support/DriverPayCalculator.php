<?php

namespace Fleetbase\FleetOps\Support;

use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\DriverDutyPeriod;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * What one job pays under a pay rule (Support\DriverPayPlans), line by line.
 *
 * A job's pay is worked out once, when it finishes (OrderObserver calls
 * record()), and kept on the order in `meta.driver_pay`:
 *
 *   lines        [{ key, label, title, amount }] in the currency's minor units, each rounded
 *   total        the sum of the lines (tip and adjustment included)
 *   pay, tip     total without the tip, and the tip
 *   currency, plan_id, plan_name, outcome (completed|attempt_failed), finished_at,
 *   distance_m, waypoints, notes, recorded_at
 *   adjustment   { amount, reason, by, by_uuid, at } when dispatch adjusted it
 *
 * so a later change to the plan never changes a finished job. The keys dispatch
 * could already set there (base, extra, attempt, tip, hold, hold_reason) are kept
 * and still win over the rule.
 *
 * Lines, in order: base, per_km, per_waypoint, per_item, attempt, waiting, then
 * min or max (what the limits changed), then bonus:<id>, tip, adjustment.
 * A job that couldn't be delivered is paid the attempt pay only (plus a tip and
 * adjustment); limits and bonuses don't apply to it.
 */
class DriverPayCalculator
{
    public const FINISHED = ['completed', 'failed'];

    /* -- What the order says. ---------------------------------------------------- */

    public static function facts(Order $order, ?Carbon $finishedAt = null): array
    {
        $meta = $order->meta;
        $meta = is_string($meta) ? (json_decode($meta, true) ?: []) : (array) $meta;

        // The fee: the service quote the order was bought on, and its transaction for tax / total.
        $fee         = null;
        $feeCurrency = null;
        $tax         = 0;
        $total       = null;
        try {
            $rate  = $order->purchase_rate_uuid ? DB::table('purchase_rates')->where('uuid', $order->purchase_rate_uuid)->first(['service_quote_uuid', 'transaction_uuid']) : null;
            $quote = $rate && $rate->service_quote_uuid ? DB::table('service_quotes')->where('uuid', $rate->service_quote_uuid)->first(['amount', 'currency']) : null;
            if ($quote && (int) $quote->amount > 0) {
                $fee         = (int) $quote->amount;
                $feeCurrency = $quote->currency ? strtoupper($quote->currency) : null;
            }
            $txUuid = $rate->transaction_uuid ?? null ?: $order->transaction_uuid;
            $tx     = $txUuid ? DB::table('transactions')->where('uuid', $txUuid)->first(['amount', 'tax_amount', 'currency']) : null;
            if ($tx) {
                $tax         = max(0, (int) $tx->tax_amount);
                $total       = (int) $tx->amount > 0 ? (int) $tx->amount : null;
                $feeCurrency = $feeCurrency ?? ($tx->currency ? strtoupper($tx->currency) : null);
            }
        } catch (\Throwable $e) {
            // No fee to go on.
        }

        // Waypoints: every place the order goes; the extra ones are those after the first drop-off.
        $payload = $order->payload_uuid ? DB::table('payloads')->where('uuid', $order->payload_uuid)->first(['uuid', 'pickup_uuid', 'dropoff_uuid']) : null;
        $wps     = $payload ? DB::table('waypoints')->where('payload_uuid', $payload->uuid)->whereNull('deleted_at')->get(['type', 'tracking_number_uuid']) : collect();
        $stops   = ($payload && $payload->pickup_uuid ? 1 : 0) + ($payload && $payload->dropoff_uuid ? 1 : 0) + $wps->count();
        $drops   = ($payload && $payload->dropoff_uuid ? 1 : 0) + $wps->filter(fn ($w) => strtolower((string) $w->type) !== 'pickup')->count();
        $items   = $payload ? DB::table('entities')->where('payload_uuid', $payload->uuid)->whereNull('deleted_at')->count() : 0;

        $tracking = $order->tracking_number_uuid ? DB::table('tracking_numbers')->where('uuid', $order->tracking_number_uuid)->value('tracking_number') : null;
        if (!$finishedAt && in_array($order->status, static::FINISHED, true) && $order->tracking_number_uuid) {
            $at         = DB::table('tracking_statuses')->where('tracking_number_uuid', $order->tracking_number_uuid)->max('created_at');
            $finishedAt = $at ? Carbon::parse($at, 'UTC') : null;
        }

        $set = (array) ($meta['driver_pay'] ?? []);

        return [
            'order_uuid'        => $order->uuid,
            'id'                => $order->public_id,
            'tracking_number'   => $tracking,
            'status'            => $order->status,
            'failed'            => $order->status === 'failed',
            'fee'               => $fee,
            'fee_with_tax'      => $fee !== null ? $fee + $tax : null,
            'order_total'       => $total ?? ($fee !== null ? $fee + $tax : null),
            'fee_currency'      => $feeCurrency,
            'distance_m'        => is_numeric($order->distance) ? (int) round((float) $order->distance) : null,
            'waypoints'         => $stops,
            'extra_waypoints'   => max(0, $drops - 1),
            'items'             => $items,
            'started_at'        => $order->started_at ? Carbon::parse($order->started_at)->utc() : null,
            'finished_at'       => $finishedAt ? $finishedAt->copy()->utc() : null,
            'tip'               => static::minor($set['tip'] ?? ($meta['tip'] ?? null)),
            'waits'             => static::waits(array_values(array_filter(array_merge([$order->tracking_number_uuid], $wps->pluck('tracking_number_uuid')->all())))),
            'set'               => array_intersect_key($set, array_flip(['base', 'extra', 'attempt'])),
        ];
    }

    /** Minutes waited at each arrival: from ARRIVED to the next status of that waypoint. */
    protected static function waits(array $trackingNumberUuids): array
    {
        if (!$trackingNumberUuids) {
            return [];
        }
        try {
            $statuses = DB::table('tracking_statuses')->whereIn('tracking_number_uuid', $trackingNumberUuids)->whereNull('deleted_at')
                ->orderBy('created_at')->get(['tracking_number_uuid', 'code', 'created_at'])->groupBy('tracking_number_uuid');
        } catch (\Throwable $e) {
            return [];
        }
        $waits = [];
        foreach ($statuses as $rows) {
            $rows = $rows->values();
            foreach ($rows as $i => $row) {
                if (!in_array(strtoupper((string) $row->code), ['ARRIVED', 'PROVIDER_ARRIVED'], true) || !isset($rows[$i + 1])) {
                    continue;
                }
                $minutes = (int) floor((strtotime($rows[$i + 1]->created_at) - strtotime($row->created_at)) / 60);
                if ($minutes > 0) {
                    $waits[] = $minutes;
                }
            }
        }

        return $waits;
    }

    /* -- The lines. ---------------------------------------------------------------- */

    /**
     * @param array $context currency, timezone, pays_per_job (false: only the tip and an adjustment;
     *                       `shows_pay` is still read when it's absent, as it once meant the same),
     *                       shift_seconds (null: no shift data), weekly_bonuses (ids of weekly
     *                       targets this job reaches), adjustment
     */
    public static function compute(array $rule, array $facts, array $context = []): array
    {
        $rule     = DriverPayPlans::normalizeRule($rule);
        $currency = strtoupper($context['currency'] ?? 'USD');
        $timezone = $context['timezone'] ?? 'UTC';
        $m        = fn (int $amount) => DriverPayPlans::money($amount, $currency);
        $lines    = [];
        $notes    = [];
        $set      = (array) ($facts['set'] ?? []);
        // label: the console's working ("25% of £40.00 fee"); title and detail: the driver's words and working, for the app.
        $line     = function (string $key, string $label, int $amount, ?string $title = null, ?string $detail = null) use (&$lines) {
            $lines[] = ['key' => $key, 'label' => $label, 'amount' => (int) $amount, 'title' => $title ?? $label, 'detail' => $detail];
        };

        $paysPerJob = array_key_exists('pays_per_job', $context) ? $context['pays_per_job'] !== false : (($context['shows_pay'] ?? true) !== false);
        if (!$paysPerJob) {
            // No pay per job (salaried outside Fleetbase): nothing from the rule, only a tip and an adjustment.
            $notes[] = 'salaried';
        }

        $extras = $rule['extras'];

        if (!$paysPerJob) {
            // Nothing from the rule.
        } elseif ($facts['failed'] ?? false) {
            if (isset($set['attempt']) && is_numeric($set['attempt'])) {
                $line('attempt', 'Set by dispatch', static::minor($set['attempt']), "Couldn't deliver", 'Set by dispatch');
            } elseif ($extras['attempt']['on']) {
                $line('attempt', 'Attempt pay', $extras['attempt']['amount'], "Couldn't deliver", 'Attempt pay');
            }
        } else {
            // Base.
            $base = $rule['base'];
            if (isset($set['base']) && is_numeric($set['base'])) {
                $line('base', 'Set by dispatch', static::minor($set['base']), 'Base pay', 'Set by dispatch');
            } elseif ($base['type'] === 'fixed') {
                $line('base', 'Base pay', $base['amount'], 'Base pay', null);
            } elseif ($base['type'] === 'fee_share') {
                $field = ['delivery_fee' => 'fee', 'delivery_fee_with_tax' => 'fee_with_tax', 'order_total' => 'order_total'][$base['fee_basis']];
                $what  = ['delivery_fee' => 'fee', 'delivery_fee_with_tax' => 'fee with tax', 'order_total' => 'order total'][$base['fee_basis']];
                $fee   = $facts[$field] ?? null;
                if ($fee === null) {
                    $notes[] = 'no_fee';
                    $fee     = 0;
                }
                if (!empty($facts['fee_currency']) && $facts['fee_currency'] !== $currency && $fee > 0) {
                    // No exchange rates here: the share is of the fee's own amount; said so.
                    $notes[] = 'fee_currency_differs';
                }
                $pct     = DriverPayPlans::number($base['percent']);
                $title   = $pct . '% of the ' . ($base['fee_basis'] === 'order_total' ? 'order total' : 'delivery fee');
                $feeText = DriverPayPlans::money((int) $fee, $facts['fee_currency'] ?? $currency);
                $detail  = in_array('no_fee', $notes, true) ? 'No ' . ($base['fee_basis'] === 'order_total' ? 'order total' : 'delivery fee') . ' on this order' : $feeText . ' ' . $what . ' · your rate';
                $line('base', $pct . '% of ' . $feeText . ' ' . $what, (int) round($fee * $base['percent'] / 100), $title, $detail);
            } elseif ($base['type'] === 'hourly') {
                $seconds = null;
                $onShift = false;
                if ($base['hourly_basis'] === 'shift') {
                    if (isset($context['shift_seconds']) && $context['shift_seconds'] !== null) {
                        $seconds = (int) $context['shift_seconds'];
                        $onShift = true;
                    } else {
                        $notes[] = 'shift_fallback';
                    }
                }
                if ($seconds === null && !empty($facts['started_at']) && !empty($facts['finished_at'])) {
                    $seconds = max(0, $facts['finished_at']->getTimestamp() - $facts['started_at']->getTimestamp());
                }
                if ($seconds === null) {
                    $notes[] = 'no_time';
                    $seconds = 0;
                }
                $working = static::duration($seconds) . ' × ' . $m($base['amount']) . '/h';
                $line('base', $working, (int) round($seconds / 3600 * $base['amount']), $onShift ? 'Time on shift' : 'Time on the job', $working);
            }

            // Extras.
            if ($extras['per_km']['on']) {
                if ($facts['distance_m'] === null) {
                    $notes[] = 'no_distance';
                }
                $km      = ($facts['distance_m'] ?? 0) / 1000;
                $working = number_format($km, 1) . ' km × ' . $m($extras['per_km']['amount']);
                $line('per_km', $working, (int) round($km * $extras['per_km']['amount']), 'Distance', $working);
            }
            if (isset($set['extra']) && is_numeric($set['extra'])) {
                $line('per_waypoint', 'Set by dispatch', static::minor($set['extra']), 'Extra waypoints', 'Set by dispatch');
            } elseif ($extras['per_waypoint']['on']) {
                $n = (int) ($facts['extra_waypoints'] ?? 0);
                $line('per_waypoint', $n . ' extra waypoint' . ($n === 1 ? '' : 's') . ' × ' . $m($extras['per_waypoint']['amount']), $n * $extras['per_waypoint']['amount'], 'Extra waypoints', $n . ' × ' . $m($extras['per_waypoint']['amount']));
            }
            if ($extras['per_item']['on']) {
                $n = (int) ($facts['items'] ?? 0);
                $line('per_item', $n . ' item' . ($n === 1 ? '' : 's') . ' × ' . $m($extras['per_item']['amount']), $n * $extras['per_item']['amount'], 'Items', $n . ' × ' . $m($extras['per_item']['amount']));
            }
            if ($extras['waiting']['on']) {
                $free    = (int) $extras['waiting']['free_minutes'];
                $minutes = array_sum(array_map(fn ($w) => max(0, $w - $free), (array) ($facts['waits'] ?? [])));
                if ($minutes > 0) {
                    $line('waiting', $minutes . ' min waiting × ' . $m($extras['waiting']['amount_per_min']), $minutes * $extras['waiting']['amount_per_min'], 'Waiting time', $minutes . ' min × ' . $m($extras['waiting']['amount_per_min']) . ' after the first ' . $free . ' min');
                }
            }

            // Limits, on what the job paid so far.
            $subtotal = array_sum(array_column($lines, 'amount'));
            $min      = $rule['limits']['min'];
            $max      = $rule['limits']['max'];
            if ($min !== null && $min > 0) {
                if ($subtotal < $min) {
                    $line('min', 'Raised to the ' . $m($min) . ' minimum', $min - $subtotal, 'Raised to the minimum', 'At least ' . $m($min) . ' a job');
                } else {
                    $line('min', 'At least ' . $m($min) . ' met', 0, 'Minimum met', 'At least ' . $m($min) . ' a job');
                }
            }
            if ($max !== null && $subtotal > $max) {
                $line('max', 'Capped at the ' . $m($max) . ' maximum', $max - $subtotal, 'Capped at the maximum', 'At most ' . $m($max) . ' a job');
            }

            // Bonuses.
            $at = ($facts['finished_at'] ?? null) ? $facts['finished_at']->copy()->setTimezone($timezone) : Carbon::now($timezone);
            foreach ($rule['bonuses'] as $bonus) {
                if (!$bonus['on']) {
                    continue;
                }
                if ($bonus['type'] === 'time_window' && static::inWindow($at, $bonus)) {
                    $line('bonus:' . $bonus['id'], $bonus['name'], $bonus['amount'], $bonus['name'], 'finished between ' . $bonus['from'] . ' and ' . $bonus['to']);
                }
                if ($bonus['type'] === 'weekly_target' && in_array($bonus['id'], (array) ($context['weekly_bonuses'] ?? []), true)) {
                    $line('bonus:' . $bonus['id'], $bonus['name'] . ': ' . $bonus['jobs'] . ' jobs this week', $bonus['amount'], $bonus['name'], $bonus['jobs'] . ' jobs this week');
                }
            }
        }

        // Tip, in full.
        $tip = 0;
        if (($facts['tip'] ?? 0) > 0) {
            if ($extras['tips']['on']) {
                $tip = (int) $facts['tip'];
                $line('tip', 'Tip', $tip, 'Tip', 'from the customer, in full');
            } else {
                $notes[] = 'tips_off';
            }
        }

        // Adjustment.
        $adjustment = $context['adjustment'] ?? null;
        if (is_array($adjustment) && (int) ($adjustment['amount'] ?? 0) !== 0) {
            $line('adjustment', static::adjustmentLabel($adjustment, $currency), (int) $adjustment['amount'], 'Adjusted', $adjustment['reason'] ?? null);
        }

        $total = (int) array_sum(array_column($lines, 'amount'));

        return ['lines' => $lines, 'total' => $total, 'pay' => $total - $tip, 'tip' => $tip, 'notes' => array_values(array_unique($notes))];
    }

    /** Lines as the console reads them: { key, label, amount }. */
    public static function consoleLines(array $lines): array
    {
        return array_values(array_map(fn ($l) => ['key' => $l['key'] ?? null, 'label' => $l['label'] ?? '', 'amount' => (int) ($l['amount'] ?? 0)], $lines));
    }

    /**
     * Lines as the driver app reads them: { key, label (the driver's words), detail, amount },
     * without the tip and the adjustment (the app shows those from the job's `tip` and `adjusted`).
     */
    public static function appLines(array $lines): array
    {
        $lines = array_filter($lines, fn ($l) => !in_array($l['key'] ?? null, ['tip', 'adjustment'], true));

        return array_values(array_map(fn ($l) => ['key' => $l['key'] ?? null, 'label' => $l['title'] ?? ($l['label'] ?? ''), 'detail' => $l['detail'] ?? null, 'amount' => (int) ($l['amount'] ?? 0)], $lines));
    }

    public static function adjustmentLabel(array $adjustment, string $currency): string
    {
        $amount = (int) $adjustment['amount'];
        $label  = 'Adjusted ' . ($amount >= 0 ? '+' : '') . DriverPayPlans::money($amount, $currency);
        if (!empty($adjustment['by'])) {
            $label .= ' by ' . $adjustment['by'];
        }
        if (!empty($adjustment['reason'])) {
            $label .= ': ' . $adjustment['reason'];
        }

        return $label;
    }

    protected static function inWindow(Carbon $at, array $bonus): bool
    {
        if (!in_array($at->dayOfWeekIso, $bonus['days'], true)) {
            return false;
        }
        $now  = $at->format('H:i');
        $from = $bonus['from'];
        $to   = $bonus['to'];

        return $from <= $to ? ($now >= $from && $now <= $to) : ($now >= $from || $now <= $to);
    }

    protected static function duration(int $seconds): string
    {
        $h = intdiv($seconds, 3600);
        $m = intdiv($seconds % 3600, 60);

        return $h ? ($h . ' h' . ($m ? ' ' . $m . ' min' : '')) : ($m . ' min');
    }

    protected static function minor($value): int
    {
        return is_numeric($value) ? max(0, (int) $value) : 0;
    }

    /* -- Recording a finished job. ------------------------------------------------- */

    /** The stored pay of a finished order, or null when it was finished before plans. */
    public static function stored(mixed $meta): ?array
    {
        if ($meta instanceof Order) {
            $meta = $meta->meta;
        }
        $meta = is_string($meta) ? (json_decode($meta, true) ?: []) : (array) $meta;
        $pay  = $meta['driver_pay'] ?? null;

        return is_array($pay) && isset($pay['lines']) && is_array($pay['lines']) ? $pay : null;
    }

    /**
     * Work out and keep what a finished order pays its driver. Once: an order
     * that already has its pay recorded keeps it.
     */
    public static function record(Order $order, bool $force = false, ?Carbon $finishedAt = null): ?array
    {
        if (!in_array($order->status, static::FINISHED, true) || !$order->driver_assigned_uuid) {
            return null;
        }
        $current = DB::table('orders')->where('uuid', $order->uuid)->value('meta');
        if (!$force && static::stored($current)) {
            return static::stored($current);
        }
        $driver = Driver::where('uuid', $order->driver_assigned_uuid)->first();
        if (!$driver) {
            return null;
        }

        $plan                 = DriverPayPlans::effectivePlan($driver);
        $rule                 = DriverPayPlans::effectiveRule($driver, $plan);
        $currency             = DriverPayPlans::currency($driver->company_uuid);
        $timezone             = DriverPay::timezoneOf($driver);
        $facts                = static::facts($order, $finishedAt ?? ($force ? null : now()));
        $facts['finished_at'] = $facts['finished_at'] ?? now()->utc();

        $context = [
            'currency'       => $currency,
            'timezone'       => $timezone,
            'pays_per_job'   => $plan->pays_per_job !== false,
            'shift_seconds'  => $rule['base']['type'] === 'hourly' && $rule['base']['hourly_basis'] === 'shift' ? static::shiftSeconds($driver, $order, $facts['finished_at']) : null,
            'weekly_bonuses' => $order->status === 'completed' ? static::weeklyBonusesReached($driver, $order, $rule, $timezone, $facts['finished_at']) : [],
        ];
        $stored                = static::stored($current);
        $adjustment            = $stored['adjustment'] ?? null;
        $context['adjustment'] = $adjustment;

        $result = static::compute($rule, $facts, $context);
        $record = [
            'lines'       => $result['lines'],
            'total'       => $result['total'],
            'pay'         => $result['pay'],
            'tip'         => $result['tip'],
            'notes'       => $result['notes'],
            'currency'    => $currency,
            'plan_id'     => $plan->public_id,
            'plan_name'   => $plan->name,
            'outcome'     => $order->status === 'failed' ? 'attempt_failed' : 'completed',
            'finished_at' => $facts['finished_at']->toISOString(),
            'distance_m'  => $facts['distance_m'],
            'waypoints'   => $facts['waypoints'],
            'recorded_at' => now()->toISOString(),
        ];
        if ($adjustment) {
            $record['adjustment'] = $adjustment;
        }

        $pay = static::write($order->uuid, $record);
        static::syncModel($order, $pay);

        return $pay;
    }

    /** Keep the order in memory in step, so a later save of it doesn't write the old meta back. */
    protected static function syncModel(Order $order, array $pay): void
    {
        try {
            $meta               = $order->meta;
            $meta               = is_string($meta) ? (json_decode($meta, true) ?: []) : (array) $meta;
            $meta['driver_pay'] = $pay;
            $order->meta        = $meta;
            $order->syncOriginalAttribute('meta');
        } catch (\Throwable $e) {
            // Only the in-memory copy.
        }
    }

    /** Merge a record into `orders.meta.driver_pay`, keeping what dispatch set there. Quiet: no model events. */
    protected static function write(string $orderUuid, array $record): array
    {
        return DB::transaction(function () use ($orderUuid, $record) {
            $raw  = DB::table('orders')->where('uuid', $orderUuid)->lockForUpdate()->value('meta');
            $meta = is_string($raw) ? (json_decode($raw, true) ?: []) : [];
            $pay  = array_merge((array) ($meta['driver_pay'] ?? []), $record);
            if (!array_key_exists('adjustment', $record)) {
                unset($pay['adjustment']);
            }
            $meta['driver_pay'] = $pay;
            DB::table('orders')->where('uuid', $orderUuid)->update(['meta' => json_encode($meta)]);

            return $pay;
        });
    }

    /** Set (or with 0, clear) dispatch's adjustment of a finished job; returns its stored pay. */
    public static function adjust(Order $order, int $amount, ?string $reason, ?User $by): ?array
    {
        $stored = static::stored(DB::table('orders')->where('uuid', $order->uuid)->value('meta')) ?? static::record($order, true);
        if (!$stored) {
            return null;
        }
        $currency   = $stored['currency'] ?? DriverPayPlans::currency($order->company_uuid);
        $adjustment = $amount !== 0 ? ['amount' => $amount, 'reason' => $reason, 'by' => $by?->name, 'by_uuid' => $by?->uuid, 'at' => now()->toISOString()] : null;

        $lines = array_values(array_filter((array) $stored['lines'], fn ($l) => ($l['key'] ?? null) !== 'adjustment'));
        if ($adjustment) {
            $lines[] = ['key' => 'adjustment', 'label' => static::adjustmentLabel($adjustment, $currency), 'amount' => $amount, 'title' => 'Adjusted', 'detail' => $reason];
        }
        $total  = (int) array_sum(array_column($lines, 'amount'));
        $tip    = (int) ($stored['tip'] ?? 0);
        $record = array_merge($stored, ['lines' => $lines, 'total' => $total, 'pay' => $total - $tip]);
        unset($record['adjustment']);
        if ($adjustment) {
            $record['adjustment'] = $adjustment;
        }

        $pay = static::write($order->uuid, $record);
        static::syncModel($order, $pay);

        return $pay;
    }

    /**
     * Time on shift this job is paid for: from the later of the duty period's
     * start and the driver's previous finished job in it, to this job's finish.
     * Null when the driver has no duty period covering the finish (no shift data).
     */
    protected static function shiftSeconds(Driver $driver, Order $order, Carbon $finishedAt): ?int
    {
        try {
            $duty = DriverDutyPeriod::where('driver_uuid', $driver->uuid)
                ->where('started_at', '<=', $finishedAt)
                ->where(fn ($q) => $q->whereNull('ended_at')->orWhere('ended_at', '>=', $finishedAt))
                ->orderByDesc('started_at')->first(['started_at', 'ended_at']);
        } catch (\Throwable $e) {
            return null;
        }
        if (!$duty) {
            return null;
        }
        $previous = DB::table('orders')->where('driver_assigned_uuid', $driver->uuid)->where('uuid', '!=', $order->uuid)
            ->whereIn('status', static::FINISHED)->whereNull('deleted_at')
            ->whereBetween('updated_at', [$duty->started_at, $finishedAt])->max('updated_at');
        $from = $previous ? Carbon::parse($previous, 'UTC')->max($duty->started_at) : $duty->started_at;

        return max(0, $finishedAt->getTimestamp() - $from->getTimestamp());
    }

    /** Completed jobs the driver finished in the week `$at` falls in (their timezone). */
    public static function completedThisWeek(Driver $driver, string $timezone, ?Carbon $at = null): int
    {
        $from = DriverPayPlans::weekStart($timezone, $at);

        return DriverPay::finishedOrders($driver, $from, $from->copy()->addWeek(), false)->where('status', 'completed')->count();
    }

    /** Weekly targets this job reaches: the driver's count gets to the goal with it, and no job this week was paid it yet. */
    protected static function weeklyBonusesReached(Driver $driver, Order $order, array $rule, string $timezone, Carbon $finishedAt): array
    {
        $targets = array_filter($rule['bonuses'], fn ($b) => $b['on'] && $b['type'] === 'weekly_target');
        if (!$targets) {
            return [];
        }
        $from   = DriverPayPlans::weekStart($timezone, $finishedAt);
        $orders = DriverPay::finishedOrders($driver, $from, $from->copy()->addWeek(), true)->where('status', 'completed');
        $count  = $orders->where('uuid', '!=', $order->uuid)->count() + 1;
        $paid   = $orders->flatMap(fn ($o) => array_column((array) data_get(static::stored($o->meta), 'lines', []), 'key'))->all();
        $out    = [];
        foreach ($targets as $bonus) {
            if ($count >= $bonus['jobs'] && !in_array('bonus:' . $bonus['id'], $paid, true)) {
                $out[] = $bonus['id'];
            }
        }

        return $out;
    }

    /** `{ name, done, goal, bonus, ends_at }` for the driver's first weekly target, or null. */
    public static function weeklyTarget(Driver $driver, ?array $rule = null, ?string $timezone = null): ?array
    {
        $rule     = $rule ?? DriverPayPlans::effectiveRule($driver);
        $target   = collect($rule['bonuses'])->first(fn ($b) => $b['on'] && $b['type'] === 'weekly_target');
        if (!$target) {
            return null;
        }
        $timezone = $timezone ?? DriverPay::timezoneOf($driver);
        $from     = DriverPayPlans::weekStart($timezone);

        return [
            'name'     => $target['name'],
            'done'     => static::completedThisWeek($driver, $timezone),
            'goal'     => (int) $target['jobs'],
            'bonus'    => (int) $target['amount'],
            'currency' => DriverPayPlans::currency($driver->company_uuid),
            'ends_at'  => $from->copy()->addWeek()->subSecond()->toIso8601String(),
        ];
    }

    /** A plan's driver, for the preview: none (the rule alone). */
    public static function preview(array $rule, ?Order $order, string $companyUuid, bool $paysPerJob = true): array
    {
        $currency = DriverPayPlans::currency($companyUuid);
        if (!$order) {
            return ['order' => null, 'lines' => [], 'total' => 0, 'notes' => ['no_order']];
        }
        $facts    = static::facts($order);
        $timezone = null;
        try {
            $timezone = DB::table('companies')->where('uuid', $companyUuid)->value('timezone');
        } catch (\Throwable $e) {
        }
        $result = static::compute($rule, $facts, [
            'currency'     => $currency,
            'timezone'     => DriverDaySummary::isTimezone($timezone) ? $timezone : config('app.timezone', 'UTC'),
            'pays_per_job' => $paysPerJob,
        ]);

        return [
            'order' => [
                'id'              => $facts['id'],
                'tracking_number' => $facts['tracking_number'],
                'fee'             => $facts['fee'],
                'currency'        => $facts['fee_currency'] ?? $currency,
                'distance_m'      => $facts['distance_m'],
                'waypoints'       => $facts['waypoints'],
                'items'           => $facts['items'],
                'finished_at'     => $facts['finished_at']?->toISOString(),
            ],
            'lines' => static::consoleLines($result['lines']),
            'total' => $result['total'],
            'notes' => $result['notes'],
        ];
    }
}
