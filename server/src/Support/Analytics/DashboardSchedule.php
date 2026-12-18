<?php

namespace Fleetbase\FleetOps\Support\Analytics;

use Fleetbase\FleetOps\Models\Order;
use Illuminate\Support\Carbon;

/**
 * "Today's schedule" on the dashboard (S2, C2_Dashboard): the next orders on
 * the clock, from now to the end of the day (and through the night, to 06:00,
 * since tonight's runs belong to today's shift), each with its driver and its
 * route in a line. Plus how many orders still have no slot.
 */
class DashboardSchedule extends AbstractAnalytics
{
    public const LIMIT = 5;

    public function get(): array
    {
        return [
            'items'       => array_map(fn ($order) => $this->row($order), $this->upcoming()),
            'unscheduled' => $this->unscheduledCount(),
        ];
    }

    protected function window(): array
    {
        $now = Carbon::now();

        return [$now, $now->copy()->addDay()->startOfDay()->addHours(6)];
    }

    protected function upcoming(): array
    {
        [$from, $to] = $this->window();

        return Order::with(['trackingNumber', 'driverAssigned', 'payload.pickup', 'payload.dropoff', 'payload.waypoints'])
            ->where('company_uuid', $this->company->uuid)
            ->whereBetween('scheduled_at', [$from, $to])
            ->whereNotIn('status', array_merge(['completed'], DashboardStatusBars::FINISHED_ELSEWHERE))
            ->orderBy('scheduled_at')
            ->limit(self::LIMIT)
            ->get()
            ->all();
    }

    protected function row($order): array
    {
        return [
            'id'           => $order->public_id,
            'label'        => DashboardAttention::orderLabel($order),
            'scheduled_at' => Carbon::parse($order->scheduled_at)->toIso8601String(),
            'driver'       => $order->driverAssigned?->name,
            'route'        => self::route($order->payload),
        ];
    }

    /** "Pickup → Dropoff", or "3 stops" for a multi-stop payload. */
    public static function route($payload): ?string
    {
        if (!$payload) {
            return null;
        }

        $stops = count($payload->waypoints ?? []);
        if ($stops > 0) {
            return $stops . ' ' . ($stops === 1 ? 'stop' : 'stops');
        }

        $ends = array_filter([$payload->pickup?->name, $payload->dropoff?->name]);

        return $ends ? implode(' → ', $ends) : null;
    }

    protected function unscheduledCount(): int
    {
        return Order::where('company_uuid', $this->company->uuid)
            ->where('status', 'created')
            ->whereNull('scheduled_at')
            ->count();
    }
}
