<?php

namespace Fleetbase\FleetOps\Support;

use Fleetbase\FleetOps\Models\DeliveryAttempt;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Order;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Analytics › Delivery attempts: the filtered set of an organisation's failed delivery attempts,
 * and the figures and breakdowns over it.
 *
 * Filters (all optional): from, to (days, inclusive), driver (uuid or public id), reason, outcome
 * (comma-separated; `none` = no outcome yet), status, decided_by, order.
 */
class DeliveryAttemptReport
{
    protected string $company;
    protected Request $request;

    public function __construct(string $company, Request $request)
    {
        $this->company = $company;
        $this->request = $request;
    }

    public static function make(Request $request): static
    {
        return new static((string) session('company'), $request);
    }

    /** The attempts matching the filters, unordered. */
    public function query(): Builder
    {
        $request = $this->request;
        $query   = DeliveryAttempt::where('delivery_attempts.company_uuid', $this->company);

        if ($request->filled('order')) {
            $order = $request->input('order');
            $query->whereHas('order', fn ($q) => $q->where('uuid', $order)->orWhere('public_id', $order));
        }
        if ($request->filled('driver')) {
            $query->where('delivery_attempts.driver_uuid', $this->driverUuid() ?? '-');
        }
        foreach (['reason', 'outcome', 'status', 'decided_by'] as $column) {
            if (!$request->filled($column)) {
                continue;
            }
            $values = array_values(array_filter(explode(',', (string) $request->input($column))));
            // `outcome=none`: still waiting for dispatch, no outcome yet.
            $none   = $column === 'outcome' && in_array('none', $values, true);
            $values = array_values(array_diff($values, ['none']));
            $query->where(function ($q) use ($column, $values, $none) {
                if ($values) {
                    $q->whereIn('delivery_attempts.' . $column, $values);
                }
                if ($none) {
                    $q->orWhereNull('delivery_attempts.' . $column);
                }
            });
        }
        [$from, $to] = $this->range();
        if ($from) {
            $query->where('delivery_attempts.occurred_at', '>=', $from);
        }
        if ($to) {
            $query->where('delivery_attempts.occurred_at', '<=', $to);
        }

        return $query;
    }

    /** @return array{0: ?Carbon, 1: ?Carbon} */
    public function range(): array
    {
        $from = $this->request->filled('from') ? Carbon::parse($this->request->input('from'))->startOfDay() : null;
        $to   = $this->request->filled('to') ? Carbon::parse($this->request->input('to'))->endOfDay() : null;

        return [$from, $to];
    }

    protected function driverUuid(): ?string
    {
        if (!$this->request->filled('driver')) {
            return null;
        }
        $driver = $this->request->input('driver');

        return Driver::where('company_uuid', $this->company)->where(fn ($q) => $q->where('uuid', $driver)->orWhere('public_id', $driver))->value('uuid');
    }

    /** Counts of each value of a column over the filtered attempts; null counts as `none`. */
    protected function countBy(string $column): array
    {
        return $this->query()
            ->select(DB::raw("COALESCE(delivery_attempts.{$column}, 'none') as value"), DB::raw('COUNT(*) as total'))
            ->groupBy('value')
            ->orderByDesc('total')
            ->pluck('total', 'value')
            ->map(fn ($total) => (int) $total)
            ->all();
    }

    /**
     * Orders completed in a window (a COMPLETED tracking status in it), optionally by one driver
     * or grouped by driver; the denominator of the attempt rate with the attempts themselves.
     */
    protected function completedOrders(?Carbon $from, ?Carbon $to, ?string $driverUuid = null, bool $byDriver = false)
    {
        $query = Order::withoutGlobalScopes()
            ->where('orders.company_uuid', $this->company)
            ->whereNull('orders.deleted_at')
            ->where('orders.status', 'completed')
            ->whereExists(function ($q) use ($from, $to) {
                $q->select(DB::raw(1))
                    ->from('tracking_statuses')
                    ->whereColumn('tracking_statuses.tracking_number_uuid', 'orders.tracking_number_uuid')
                    ->where('tracking_statuses.code', 'COMPLETED')
                    ->whereNull('tracking_statuses.deleted_at');
                if ($from) {
                    $q->where('tracking_statuses.created_at', '>=', $from);
                }
                if ($to) {
                    $q->where('tracking_statuses.created_at', '<=', $to);
                }
            });
        if ($driverUuid) {
            $query->where('orders.driver_assigned_uuid', $driverUuid);
        }
        if ($byDriver) {
            return $query->whereNotNull('orders.driver_assigned_uuid')
                ->select('orders.driver_assigned_uuid', DB::raw('COUNT(*) as total'))
                ->groupBy('orders.driver_assigned_uuid')
                ->get()
                ->mapWithKeys(fn ($row) => [$row->driver_assigned_uuid => (int) $row->total])
                ->all();
        }

        return $query->count();
    }

    protected static function rate(int $failed, int $completed): ?float
    {
        $tries = $failed + $completed;

        return $tries > 0 ? round($failed / $tries * 100, 1) : null;
    }

    public function summary(): array
    {
        [$from, $to] = $this->range();
        $driverUuid  = $this->driverUuid();

        $total  = $this->query()->count();
        $orders = $this->query()->distinct()->count('delivery_attempts.order_uuid');

        // The rate: failed attempts out of every try in the period (failed + delivered).
        $rate     = static::rate($total, $this->completedOrders($from, $to, $driverUuid));
        $previous = null;
        if ($from && $to) {
            $days         = $from->copy()->startOfDay()->diffInDays($to->copy()->startOfDay()) + 1;
            $previousFrom = $from->copy()->subDays($days);
            $previousTo   = $from->copy()->subSecond();
            $previousReq  = $this->request->duplicate(array_merge($this->request->query(), ['from' => $previousFrom->toDateString(), 'to' => $previousTo->toDateString()]));
            $previousSet  = (new static($this->company, $previousReq))->query()->count();
            $previous     = [
                'rate' => static::rate($previousSet, $this->completedOrders($previousFrom, $previousTo, $driverUuid)),
                'from' => $previousFrom->toDateString(),
                'to'   => $previousTo->toDateString(),
                'days' => $days,
            ];
        }

        // Orders with a failed attempt that were delivered after all: left with a neighbour or in
        // a safe place, or completed on a later try.
        $deliveredLater = $orders > 0
            ? $this->query()
                ->join('orders', 'orders.uuid', '=', 'delivery_attempts.order_uuid')
                ->where(fn ($q) => $q->where('orders.status', 'completed')->orWhereIn('delivery_attempts.outcome', DeliveryAttempts::DELIVERED))
                ->distinct()
                ->count('delivery_attempts.order_uuid')
            : 0;

        // How long dispatch took to answer, from the attempt to their decision.
        $answers = $this->query()
            ->where('delivery_attempts.decided_by', 'dispatch')
            ->whereNotNull('delivery_attempts.applied_at')
            ->whereNotNull('delivery_attempts.occurred_at')
            ->get(['delivery_attempts.occurred_at', 'delivery_attempts.applied_at'])
            ->map(fn ($attempt) => max(0, $attempt->applied_at->getTimestamp() - $attempt->occurred_at->getTimestamp()))
            ->sort()
            ->values();
        $median = null;
        if ($answers->count()) {
            $middle = intdiv($answers->count(), 2);
            $median = $answers->count() % 2 ? $answers[$middle] : intdiv($answers[$middle - 1] + $answers[$middle], 2);
        }

        $decidedBy = $this->countBy('decided_by');

        // By driver: the most attempts first, with each driver's rate over their own tries.
        $byDriver  = $this->query()
            ->whereNotNull('delivery_attempts.driver_uuid')
            ->select('delivery_attempts.driver_uuid', DB::raw('COUNT(*) as total'))
            ->groupBy('delivery_attempts.driver_uuid')
            ->orderByDesc('total')
            ->limit(10)
            ->pluck('total', 'delivery_attempts.driver_uuid');
        $completed = $byDriver->isNotEmpty() ? $this->completedOrders($from, $to, $driverUuid, true) : [];
        $drivers   = Driver::withTrashed()->whereIn('uuid', $byDriver->keys())->get()->keyBy('uuid');
        $drivers   = $byDriver->map(fn ($count, $uuid) => [
            'id'       => $drivers[$uuid]?->public_id,
            'uuid'     => $uuid,
            'name'     => $drivers[$uuid]?->name,
            'attempts' => (int) $count,
            'rate'     => static::rate((int) $count, $completed[$uuid] ?? 0),
        ])->values()->all();

        return [
            'total'           => $total,
            'orders'          => $orders,
            'rate'            => $rate,
            'previous'        => $previous,
            'delivered_later' => $orders > 0 ? (int) round($deliveredLater / $orders * 100) : null,
            'answer_median_s' => $median,
            'fallback'        => (int) ($decidedBy['fallback'] ?? 0),
            'by_reason'       => $this->countBy('reason'),
            'by_outcome'      => $this->countBy('outcome'),
            'by_decided_by'   => $decidedBy,
            'by_driver'       => $drivers,
            'reasons'         => DeliveryAttempts::REASONS,
            'outcomes'        => DeliveryAttempts::OUTCOMES,
        ];
    }
}
