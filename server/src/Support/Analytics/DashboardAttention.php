<?php

namespace Fleetbase\FleetOps\Support\Analytics;

use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Support\Analytics\DashboardStatusBars as Bars;
use Fleetbase\FleetOps\Tracking\TrackingOptions;
use Illuminate\Support\Carbon;

/**
 * "Needs attention" on the dashboard (S2, C2_Dashboard): what a dispatcher
 * should act on now. Online drivers whose position has gone quiet (one row
 * each, up to three), unfinished orders with no driver, and orders waiting
 * for a slot. Live, so the period does not apply.
 */
class DashboardAttention extends AbstractAnalytics
{
    public const STALE_DRIVER_LIMIT = 3;

    public function get(): array
    {
        $items = [];

        foreach ($this->staleDrivers() as $driver) {
            $items[] = [
                'type'      => 'stale_gps',
                'driver'    => $driver['name'],
                'driver_id' => $driver['public_id'],
                'phone'     => $driver['phone'],
                'order'     => $driver['order'],
                'minutes'   => $driver['minutes'],
            ];
        }

        $unassigned = $this->unassignedOrders();
        if ($unassigned['count'] > 0) {
            $items[] = ['type' => 'unassigned', 'count' => $unassigned['count'], 'orders' => $unassigned['orders']];
        }

        $unscheduled = $this->unscheduledCount();
        if ($unscheduled > 0) {
            $items[] = ['type' => 'unscheduled', 'count' => $unscheduled];
        }

        return ['count' => count($items), 'items' => $items];
    }

    /** How people know an order: its tracking number, or its id without one. */
    public static function orderLabel(?Order $order): ?string
    {
        return $order?->trackingNumber?->tracking_number ?? $order?->public_id;
    }

    protected function staleAfterSeconds(): int
    {
        return TrackingOptions::fromArray([], $this->company->uuid)->staleLocationThresholdSeconds;
    }

    /** @return array<int, array{name: ?string, public_id: ?string, phone: ?string, order: ?string, minutes: int}> */
    protected function staleDrivers(): array
    {
        $now = Carbon::now();

        return Driver::with(['user', 'currentOrder.trackingNumber'])
            ->where('company_uuid', $this->company->uuid)
            ->where('online', true)
            ->where('updated_at', '<', $now->copy()->subSeconds($this->staleAfterSeconds()))
            ->orderBy('updated_at')
            ->limit(self::STALE_DRIVER_LIMIT)
            ->get()
            ->map(fn (Driver $driver) => [
                'name'      => $driver->name,
                'public_id' => $driver->public_id,
                'phone'     => $driver->phone,
                'order'     => self::orderLabel($driver->currentOrder),
                'minutes'   => (int) floor(Carbon::parse($driver->updated_at)->diffInSeconds($now, true) / 60),
            ])
            ->all();
    }

    /** @return array{count: int, orders: array<int, string>} */
    protected function unassignedOrders(): array
    {
        $query = Order::with('trackingNumber')
            ->where('company_uuid', $this->company->uuid)
            ->whereNull('driver_assigned_uuid')
            ->whereNotIn('status', array_merge(['completed'], Bars::FINISHED_ELSEWHERE));

        return [
            'count'  => (clone $query)->count(),
            'orders' => $query->orderBy('created_at')->limit(2)->get()->map(fn (Order $order) => self::orderLabel($order))->all(),
        ];
    }

    protected function unscheduledCount(): int
    {
        return Order::where('company_uuid', $this->company->uuid)
            ->where('status', 'created')
            ->whereNull('scheduled_at')
            ->count();
    }
}
