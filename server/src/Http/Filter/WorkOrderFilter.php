<?php

namespace Fleetbase\FleetOps\Http\Filter;

use Fleetbase\FleetOps\Models\Vehicle;
use Fleetbase\Http\Filter\Filter;

class WorkOrderFilter extends Filter
{
    public function queryForInternal()
    {
        $this->builder->where('company_uuid', $this->session->get('company'));
    }

    public function queryForPublic()
    {
        $this->queryForInternal();
    }

    public function query(?string $searchQuery)
    {
        $this->builder->search($searchQuery);
    }

    /**
     * The work orders on one vehicle (its public id, or uuid inside the console).
     *
     * The base filter ignores a parameter it has no method for, so before this
     * a request for one vehicle's work orders answered with the whole
     * organization's. A vehicle that is not the organization's matches nothing.
     */
    public function vehicle(?string $vehicle)
    {
        $uuid = Vehicle::where('company_uuid', $this->session->get('company'))
            ->where(fn ($q) => $q->where('public_id', $vehicle)->orWhere('uuid', $vehicle))
            ->value('uuid');

        $this->builder->where('target_type', Vehicle::class)->where('target_uuid', $uuid ?? '');
    }

    /** Alias for the vehicle filter. */
    public function vehicleUuid(?string $vehicle)
    {
        $this->vehicle($vehicle);
    }

    /** One status, or several separated by commas: `status=open,in_progress`. */
    public function status($status)
    {
        $statuses = is_array($status) ? $status : explode(',', (string) $status);
        $this->builder->whereIn('status', array_values(array_filter(array_map('trim', $statuses))));
    }

    /** The work orders raised at the steps of one order (its public id, or uuid inside the console). */
    public function order(?string $order)
    {
        $uuid = \Fleetbase\FleetOps\Models\Order::where('company_uuid', $this->session->get('company'))
            ->where(fn ($q) => $q->where('public_id', $order)->orWhere('uuid', $order))
            ->value('uuid');

        $this->builder->where('meta->order_uuid', $uuid ?? '');
    }

    /** The work orders raised for one issue (its public id). */
    public function issue(?string $issue)
    {
        $uuid = \Fleetbase\FleetOps\Models\Issue::where('company_uuid', $this->session->get('company'))
            ->where(fn ($q) => $q->where('public_id', $issue)->orWhere('uuid', $issue))
            ->value('uuid');

        $this->builder->where('meta->issue_uuid', $uuid ?? '');
    }
}
