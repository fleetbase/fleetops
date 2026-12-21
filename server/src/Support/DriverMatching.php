<?php

namespace Fleetbase\FleetOps\Support;

use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\OrderConfig;
use Fleetbase\LaravelMysqlSpatial\Types\Point;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Filters shared by every query that finds drivers for an order: the order's own company, the
 * vehicle type the order needs, and, when the order's config asks for it, drivers not already
 * on an order.
 */
class DriverMatching
{
    /**
     * A driver whose current job has one of these statuses is free again, along with the
     * terminal statuses of the company's order configs.
     */
    public const FREE_JOB_STATUSES = ['completed', 'canceled'];

    /**
     * Available, online drivers who could take the order, with their `distance` from the pickup in
     * metres. Within the order's ping radius, unless testing, which skips the position checks.
     */
    public static function nearby(Order $order, Point $pickup, bool $testing = false): Builder
    {
        $query = Driver::query()
            ->withoutGlobalScopes()
            ->where(['status' => 'available', 'online' => 1])
            // A driver on a break stays online, but offers wait until they are back (Support\DriverBreaks).
            ->whereNull('break_started_at')
            ->whereNull('deleted_at');

        if (!$testing) {
            $query->whereNotNull('location')
                ->whereRaw('ST_Y(location) BETWEEN -90 AND 90 AND ST_X(location) BETWEEN -180 AND 180 AND NOT (ST_X(location) = 0 AND ST_Y(location) = 0)')
                ->distanceSphere('location', $pickup, $order->getAdhocPingDistance())
                ->distanceSphereValue('location', $pickup);
        }

        // An app store reviewer's driver is never offered a real order.
        NavigatorReview::excludeFrom($query);

        return static::forOrder($query, $order);
    }

    /**
     * Filters other extensions add, each `fn (Builder $query, Order $order): void`.
     *
     * @var array<string, callable>
     */
    protected static array $filters = [];

    /**
     * Add a filter every driver search for an order goes through, under a name (adding the
     * same name again replaces it). Ledger uses it to keep cash-on-delivery orders from
     * drivers holding more cash than the organisation allows.
     */
    public static function addFilter(string $name, callable $filter): void
    {
        static::$filters[$name] = $filter;
    }

    /**
     * Apply every filter for the order.
     */
    public static function forOrder(Builder $query, Order $order): Builder
    {
        static::inCompany($query, $order->company_uuid);

        if ($order->currentConfig()?->policy('dispatch.matching.exclude_busy_drivers')) {
            static::notBusy($query, $order->company_uuid);
        }

        foreach (static::$filters as $filter) {
            try {
                $filter($query, $order);
            } catch (\Throwable $e) {
                // Another extension's filter never stops an order being offered.
                report($e);
            }
        }

        return static::forVehicleClass($query, static::vehicleClasses($order));
    }

    /**
     * Drivers of the company, directly or through their user.
     */
    public static function inCompany(Builder $query, ?string $companyUuid): Builder
    {
        return $query->where(function ($query) use ($companyUuid) {
            $query->where($query->getModel()->getTable() . '.company_uuid', $companyUuid)
                ->orWhereHas('user', fn ($query) => $query->where('company_uuid', $companyUuid));
        });
    }

    /**
     * Drivers with no current job, or whose current job has finished. A job left behind by an
     * order that ended without clearing it doesn't keep the driver busy.
     */
    public static function notBusy(Builder $query, ?string $companyUuid = null): Builder
    {
        $drivers      = $query->getModel()->getTable();
        $freeStatuses = static::freeJobStatuses($companyUuid);

        return $query->where(function ($query) use ($drivers, $freeStatuses) {
            $query->whereNull($drivers . '.current_job_uuid')
                ->orWhereNotExists(function ($jobs) use ($drivers, $freeStatuses) {
                    $jobs->selectRaw('1')
                        ->from('orders')
                        ->whereColumn('orders.uuid', $drivers . '.current_job_uuid')
                        ->whereNull('orders.deleted_at')
                        ->whereNotIn('orders.status', $freeStatuses);
                });
        });
    }

    /**
     * The statuses at which an order no longer keeps its driver busy: completed, canceled, and
     * every terminal activity of the company's order configs.
     */
    public static function freeJobStatuses(?string $companyUuid): array
    {
        $statuses = self::FREE_JOB_STATUSES;
        if ($companyUuid) {
            foreach (OrderConfig::where('company_uuid', $companyUuid)->get() as $config) {
                $statuses = array_merge($statuses, $config->getTerminalActivityCodes());
            }
        }

        return array_values(array_unique(array_filter($statuses, 'is_string')));
    }

    /**
     * Drivers whose vehicle is of the class, or of any of several, compared without case. No
     * class matches everyone.
     */
    public static function forVehicleClass(Builder $query, string|array|null $class): Builder
    {
        $classes = array_values(array_filter(array_map(fn ($name) => strtolower(trim((string) $name)), (array) $class)));
        if (!$classes) {
            return $query;
        }

        return $query->whereHas('vehicle', fn ($query) => $query->whereIn(DB::raw('LOWER(type)'), $classes));
    }

    /**
     * The vehicle types that can take the order: `required_vehicle_type`, one or several parted
     * by commas. None means any.
     *
     * @return string[]
     */
    public static function vehicleClasses(Order $order): array
    {
        return array_values(array_unique(array_filter(array_map('trim', explode(',', (string) $order->required_vehicle_type)))));
    }
}
