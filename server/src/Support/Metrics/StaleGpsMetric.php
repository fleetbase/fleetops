<?php

namespace Fleetbase\FleetOps\Support\Metrics;

use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Tracking\TrackingOptions;
use Illuminate\Support\Carbon;

/**
 * Online drivers whose position has gone quiet: their record has not been
 * updated (each location ping updates it) for longer than the company's stale
 * location threshold, 5 minutes unless set. A live count (S2).
 */
class StaleGpsMetric extends AbstractMetric
{
    public static function slug(): string
    {
        return 'stale_gps';
    }

    public function format(): string
    {
        return 'count';
    }

    protected function staleAfterSeconds(): int
    {
        return TrackingOptions::fromArray([], $this->company->uuid)->staleLocationThresholdSeconds;
    }

    protected function query(?\DateTimeInterface $start, ?\DateTimeInterface $end)
    {
        return Driver::where('company_uuid', $this->company->uuid)
            ->where('online', true)
            ->where('updated_at', '<', Carbon::now()->subSeconds($this->staleAfterSeconds()));
    }

    protected function aggregate($query): int
    {
        return (int) $query->count();
    }
}
