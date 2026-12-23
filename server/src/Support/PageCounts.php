<?php

namespace Fleetbase\FleetOps\Support;

use Fleetbase\FleetOps\Http\Filter\OrderFilter;
use Fleetbase\FleetOps\Models;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * How many records each Fleet-Ops page lists, for the console's module menu.
 *
 * Every count is taken in one UNION ALL query and cached per company, so the
 * menu costs one cheap request however many pages it shows or how often it
 * opens. Counts follow what the pages list: a company's records, without
 * soft-deleted ones (the models' own scopes), customers apart from every other contact,
 * orders with a routed payload and tracking (OrderFilter::listable).
 */
class PageCounts
{
    /** Seconds a company's counts are reused. */
    public const CACHE_TTL = 60;

    /**
     * The model name (as the console's store knows it) → its model class, any
     * fixed filter the page applies, and any constraint its list shares.
     */
    public const MODELS = [
        'order'                     => [Models\Order::class, [], [OrderFilter::class, 'listable']],
        'order-config'              => [Models\OrderConfig::class],
        'service-rate'              => [Models\ServiceRate::class],
        'driver'                    => [Models\Driver::class],
        'vehicle'                   => [Models\Vehicle::class],
        'trailer'                   => [Models\Trailer::class],
        'fleet'                     => [Models\Fleet::class],
        'vendor'                    => [Models\Vendor::class],
        'contact'                   => [Models\Contact::class, [], [Models\Contact::class, 'excludeCustomers']],
        'customer'                  => [Models\Contact::class, ['type' => 'customer']],
        'place'                     => [Models\Place::class],
        'fuel-report'               => [Models\FuelReport::class],
        'fuel-provider-transaction' => [Models\FuelProviderTransaction::class],
        'issue'                     => [Models\Issue::class],
        'inspection-form'           => [Models\InspectionForm::class],
        'inspection-submission'     => [Models\InspectionSubmission::class],
        'maintenance-schedule'      => [Models\MaintenanceSchedule::class],
        'work-order'                => [Models\WorkOrder::class],
        'maintenance'               => [Models\Maintenance::class],
        'equipment'                 => [Models\Equipment::class],
        'part'                      => [Models\Part::class],
        'telematic'                 => [Models\Telematic::class],
        'fuel-provider-connection'  => [Models\FuelProviderConnection::class],
        'device'                    => [Models\Device::class],
        'sensor'                    => [Models\Sensor::class],
        'device-event'              => [Models\DeviceEvent::class],
    ];

    /** Pages guarded by another resource's permission than their own name: customers are read from the contacts API. */
    public const PERMISSION_RESOURCES = ['customer' => 'contact'];

    /** The permission that lets a user see a page, e.g. `list contact` for customers. */
    public static function permissionFor(string $model): string
    {
        return 'list ' . (static::PERMISSION_RESOURCES[$model] ?? $model);
    }

    public static function cacheKey(string $companyUuid): string
    {
        return 'fleetops:page-counts:' . $companyUuid;
    }

    /**
     * Every page's count for a company: model name → count.
     *
     * @return array<string, int>
     */
    public static function forCompany(string $companyUuid): array
    {
        return Cache::remember(static::cacheKey($companyUuid), static::CACHE_TTL, fn () => static::count($companyUuid));
    }

    /** Forget a company's counts, so the next read takes them again. */
    public static function forget(string $companyUuid): void
    {
        Cache::forget(static::cacheKey($companyUuid));
    }

    /**
     * Only the counts of the pages the given test allows (a permission check).
     *
     * @param array<string, int> $counts
     *
     * @return array<string, int>
     */
    public static function allowed(array $counts, callable $canList): array
    {
        return array_filter($counts, fn ($count, $model) => $canList($model), ARRAY_FILTER_USE_BOTH);
    }

    /** @return array<string, int> */
    protected static function count(string $companyUuid): array
    {
        $query = null;
        foreach (static::MODELS as $name => $entry) {
            $class  = $entry[0];
            $select = $class::query()->where('company_uuid', $companyUuid);
            foreach ($entry[1] ?? [] as $column => $value) {
                $select->where($column, $value);
            }
            if (isset($entry[2])) {
                $select = call_user_func($entry[2], $select);
            }
            $select = $select
                ->toBase()
                ->selectRaw('? as model, count(*) as total', [$name]);
            $query = $query ? $query->unionAll($select) : $select;
        }

        $counts = array_fill_keys(array_keys(static::MODELS), 0);
        foreach (DB::query()->fromSub($query, 'page_counts')->get() as $row) {
            $counts[$row->model] = (int) $row->total;
        }

        return $counts;
    }
}
