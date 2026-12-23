<?php

namespace Fleetbase\FleetOps\Support\Analytics;

use Fleetbase\FleetOps\Models\Order;
use Illuminate\Support\Carbon;

/**
 * "Orders by status" on the dashboard (S2, C2_Dashboard): the orders created
 * in the period, in four bars. Created and dispatched are their own; anything
 * past dispatch that has not finished is en route; completed is done. Canceled
 * and failed orders are left out of the bars but counted in the total.
 */
class DashboardStatusBars extends AbstractAnalytics
{
    public const FINISHED_ELSEWHERE = ['canceled', 'cancelled', 'order_canceled', 'failed', 'returned', 'expired'];

    public function get(): array
    {
        $start = $this->start ?? Carbon::now()->startOfDay()->toDateTime();
        $end   = $this->end ?? Carbon::now()->toDateTime();

        $bars  = ['created' => 0, 'dispatched' => 0, 'en_route' => 0, 'completed' => 0];
        $total = 0;

        foreach ($this->statusCounts($start, $end) as $status => $count) {
            $count = (int) $count;
            $total += $count;

            if (array_key_exists($status, $bars) && $status !== 'en_route') {
                $bars[$status] += $count;
            } elseif (!in_array($status, self::FINISHED_ELSEWHERE, true)) {
                $bars['en_route'] += $count;
            }
        }

        $max = max($bars) ?: 1;

        return [
            'total' => $total,
            'bars'  => array_map(
                fn (string $key) => ['key' => $key, 'count' => $bars[$key], 'percent' => (int) round($bars[$key] / $max * 100)],
                array_keys($bars)
            ),
        ];
    }

    /** @return array<string, int> status → orders */
    protected function statusCounts(\DateTimeInterface $start, \DateTimeInterface $end): array
    {
        return Order::where('company_uuid', $this->company->uuid)
            ->whereBetween('created_at', [$start, $end])
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->all();
    }
}
