<?php

namespace Fleetbase\FleetOps\Support;

use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\Models\Company;
use Illuminate\Support\Facades\DB;

class GettingStarted
{
    protected Company $company;

    public static function forCompany(Company $company): static
    {
        return new static($company);
    }

    public function __construct(Company $company)
    {
        $this->company = $company;
    }

    public function get(): array
    {
        $steps       = $this->steps();
        $completed   = collect($steps)->filter(fn ($step) => $step['completed'])->count();
        $total       = count($steps);
        $nextStep    = collect($steps)->first(fn ($step) => !$step['completed']);
        $isCompleted = $completed === $total;

        return [
            'profile_source'  => 'generic',
            'profile'         => null,
            'is_completed'    => $isCompleted,
            'progress'        => [
                'completed' => $completed,
                'total'     => $total,
                'percent'   => $total > 0 ? (int) round(($completed / $total) * 100) : 0,
            ],
            'next_step'       => $nextStep['key'] ?? null,
            'steps'           => $steps,
            'recommendations' => $this->recommendations(),
            'sample'          => SampleData::forCompany($this->company)->status(),
        ];
    }

    protected function steps(): array
    {
        $companyUuid = $this->company->uuid;

        // Sample data never counts: a step is done by the organization's own work.
        $drivers   = SampleData::exclude(Driver::where('company_uuid', $companyUuid));
        $hasDriver = (clone $drivers)->exists();
        $hasOrder  = SampleData::exclude(Order::where('company_uuid', $companyUuid))->exists();

        return [
            [
                'key'         => 'add_driver',
                'title'       => 'Add a driver',
                'description' => 'Name and mobile number.',
                'estimate'    => '1 min',
                'completed'   => $hasDriver,
                'icon'        => 'id-card',
                'route'       => 'console.fleet-ops.management.drivers.index.new',
                'docs_url'    => 'https://www.fleetbase.io/docs/fleet-ops/drivers',
            ],
            [
                'key'         => 'driver_app',
                'title'       => 'Get the driver app',
                'description' => 'A driver signs in on a phone.',
                'estimate'    => '2 min',
                'completed'   => $hasDriver && $this->hasDriverOnAPhone($drivers),
                'icon'        => 'mobile-screen',
                'route'       => 'console.fleet-ops.management.drivers.index',
                'docs_url'    => 'https://www.fleetbase.io/docs/navigator-app',
            ],
            [
                'key'         => 'create_order',
                'title'       => 'Create an order',
                'description' => 'Send it to a driver.',
                'estimate'    => '2 min',
                'completed'   => $hasOrder,
                'icon'        => 'box',
                'route'       => 'console.fleet-ops.operations.orders.index.new',
                'docs_url'    => 'https://www.fleetbase.io/docs/fleet-ops/orders',
            ],
            [
                'key'         => 'add_extensions',
                'title'       => 'Add extensions',
                'description' => 'Trackers, accounting and more.',
                'estimate'    => '1 min',
                'completed'   => $this->hasInstalledExtension(),
                'icon'        => 'puzzle-piece',
                'route'       => 'console.extensions',
                'docs_url'    => 'https://www.fleetbase.io/docs/extensions',
            ],
        ];
    }

    /**
     * Whether one of the organization's own drivers has signed in on a phone: one is
     * online, or one of their accounts has registered a device.
     */
    protected function hasDriverOnAPhone($drivers): bool
    {
        if ((clone $drivers)->where('online', true)->exists()) {
            return true;
        }

        try {
            return DB::table('user_devices')->whereIn('user_uuid', (clone $drivers)->whereNotNull('user_uuid')->select('user_uuid'))->exists();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Whether the organization has installed an extension from the registry.
     */
    protected function hasInstalledExtension(): bool
    {
        try {
            return DB::table('registry_extension_installs')->where('company_uuid', $this->company->uuid)->whereNull('deleted_at')->exists();
        } catch (\Throwable $e) {
            return false;
        }
    }

    protected function recommendations(): array
    {
        return [
            [
                'key'         => 'route_optimization',
                'title'       => 'Route Optimization',
                'description' => 'Plan efficient multi-stop routes and reduce time on the road.',
                'icon'        => 'route',
                'accent'      => 'blue',
                'docs_url'    => 'https://www.fleetbase.io/docs/fleet-ops/orchestrator',
            ],
            [
                'key'         => 'live_fleet',
                'title'       => 'Live Fleet Map',
                'description' => 'Watch active drivers, vehicles, and orders in real time.',
                'icon'        => 'map-location-dot',
                'accent'      => 'green',
                'docs_url'    => 'https://www.fleetbase.io/docs/fleet-ops/live-map',
            ],
            [
                'key'         => 'service_rates',
                'title'       => 'Service Rates',
                'description' => 'Create pricing rules for deliveries, zones, and service areas.',
                'icon'        => 'receipt',
                'accent'      => 'amber',
                'docs_url'    => 'https://www.fleetbase.io/docs/fleet-ops/service-rates',
            ],
            [
                'key'         => 'customer_portal',
                'title'       => 'Customer Portal',
                'description' => 'Let customers submit orders and track deliveries from a branded portal.',
                'icon'        => 'store',
                'accent'      => 'purple',
                'docs_url'    => 'https://www.fleetbase.io/docs/customer-portal',
            ],
        ];
    }
}
