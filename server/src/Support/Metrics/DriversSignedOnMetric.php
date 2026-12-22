<?php

namespace Fleetbase\FleetOps\Support\Metrics;

use Fleetbase\FleetOps\Models\Driver;

/**
 * Drivers who are online now, on a job or waiting for one. `drivers_online`
 * counts only those on a job.
 */
class DriversSignedOnMetric extends AbstractMetric
{
    public static function slug(): string
    {
        return 'drivers_signed_on';
    }

    public function format(): string
    {
        return 'count';
    }

    protected function query(?\DateTimeInterface $start, ?\DateTimeInterface $end)
    {
        return Driver::where('company_uuid', $this->company->uuid)->where('online', true);
    }

    protected function aggregate($query): int
    {
        return (int) $query->count();
    }
}
