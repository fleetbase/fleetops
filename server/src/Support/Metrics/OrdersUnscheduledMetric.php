<?php

namespace Fleetbase\FleetOps\Support\Metrics;

use Fleetbase\FleetOps\Models\Order;

/**
 * Orders waiting for a slot: created, not yet dispatched, and with no
 * scheduled time. A live count, so the period does not narrow it (S2).
 */
class OrdersUnscheduledMetric extends AbstractMetric
{
    public static function slug(): string
    {
        return 'orders_unscheduled';
    }

    public function format(): string
    {
        return 'count';
    }

    protected function query(?\DateTimeInterface $start, ?\DateTimeInterface $end)
    {
        return Order::where('company_uuid', $this->company->uuid)
            ->where('status', 'created')
            ->whereNull('scheduled_at');
    }

    protected function aggregate($query): int
    {
        return (int) $query->count();
    }
}
