<?php

namespace Fleetbase\FleetOps\Support\Analytics;

use Fleetbase\FleetOps\Models\TrackingStatus;

/**
 * "Activity" on the dashboard (S2, C2_Dashboard): the latest tracking status
 * changes across the company's orders, newest first.
 */
class DashboardActivity extends AbstractAnalytics
{
    public const LIMIT = 6;

    public function get(): array
    {
        return ['items' => array_map(fn ($status) => [
            'status'     => $status->status,
            'code'       => $status->code,
            'details'    => $status->details,
            'tracking'   => $status->trackingNumber?->tracking_number,
            'created_at' => $status->created_at?->toIso8601String(),
        ], $this->latest())];
    }

    protected function latest(): array
    {
        return TrackingStatus::with('trackingNumber')
            ->where('company_uuid', $this->company->uuid)
            ->latest()
            ->limit(self::LIMIT)
            ->get()
            ->all();
    }
}
