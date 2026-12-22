<?php

namespace Fleetbase\FleetOps\Support\Analytics;

use Fleetbase\FleetOps\Models\Order;
use Illuminate\Support\Carbon;

/**
 * Daily count of orders by status. One stacked bar per day, in the colours the
 * dashboard's "Orders by status" card uses. Every order counts: a status that is
 * not one of the groups is an order on its way.
 */
class OrdersByStatus extends AbstractAnalytics
{
    /** Status → display label + colour for stacked bars. */
    private const STATUS_PALETTE = [
        'completed'   => ['label' => 'Completed',   'color' => '#4ADE80'],
        'in_progress' => ['label' => 'In Progress', 'color' => '#2DD4BF'],
        'dispatched'  => ['label' => 'Dispatched',  'color' => '#818CF8'],
        'created'     => ['label' => 'Created',     'color' => '#60A5FA'],
        'canceled'    => ['label' => 'Canceled',    'color' => '#94A3B8'],
        'failed'      => ['label' => 'Failed',      'color' => '#F59E0B'],
    ];

    /** Other names for a finished order, by the group it counts in. */
    private const ALIASES = [
        'cancelled'      => 'canceled',
        'order_canceled' => 'canceled',
        'expired'        => 'canceled',
        'returned'       => 'failed',
    ];

    public function get(): array
    {
        $start = $this->start ?? Carbon::now()->subDays(14)->toDateTime();
        $end   = $this->end ?? Carbon::now()->toDateTime();

        $counts = [];
        foreach ($this->statusRows($start, $end) as $row) {
            $group                        = self::group((string) $row->status);
            $counts[$row->bucket][$group] = ($counts[$row->bucket][$group] ?? 0) + (int) $row->total;
        }

        $cursor    = Carbon::instance($start)->startOfDay();
        $endDay    = Carbon::instance($end)->startOfDay();
        $labels    = [];
        $byStatus  = array_fill_keys(array_keys(self::STATUS_PALETTE), []);

        while ($cursor <= $endDay) {
            $labels[] = $cursor->format('M j');
            foreach (array_keys(self::STATUS_PALETTE) as $status) {
                $byStatus[$status][] = $counts[$cursor->format('Y-m-d')][$status] ?? 0;
            }
            $cursor->addDay();
        }

        $datasets = [];
        foreach (self::STATUS_PALETTE as $status => $cfg) {
            $datasets[] = [
                'label'           => $cfg['label'],
                'data'            => $byStatus[$status],
                'backgroundColor' => $cfg['color'],
            ];
        }

        return [
            'labels'   => $labels,
            'datasets' => $datasets,
        ];
    }

    /** The group a status counts in. */
    protected static function group(string $status): string
    {
        $status = self::ALIASES[$status] ?? $status;

        return isset(self::STATUS_PALETTE[$status]) ? $status : 'in_progress';
    }

    protected function statusRows(\DateTimeInterface $start, \DateTimeInterface $end)
    {
        return Order::where('company_uuid', $this->company->uuid)
            ->whereBetween('created_at', [$start, $end])
            ->selectRaw('DATE(created_at) as bucket, status, COUNT(*) as total')
            ->groupBy('bucket', 'status')
            ->orderBy('bucket')
            ->get();
    }
}
