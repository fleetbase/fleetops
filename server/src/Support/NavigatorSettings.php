<?php

namespace Fleetbase\FleetOps\Support;

use Fleetbase\Models\Setting;

/**
 * An organization's choices for its drivers' Navigator app that are not about
 * onboarding or field editing. Every switch has a default, so an organization
 * that has never opened the settings page behaves as before.
 */
class NavigatorSettings
{
    public const PREFIX = 'fleet-ops.navigator-app-settings.';

    public const DEFAULTS = [
        // Whether drivers see what an order is charged at (its service rate and lines).
        'showServiceRateToDrivers' => true,
        // Whether a driver may dispatch an order to themselves from the app. Off: orders are dispatched from the console only.
        'allowDriverDispatch'      => false,
        // Whether a driver may close an issue they reported once it is resolved. Off: dispatch closes resolved issues.
        'allowDriverCloseIssues'   => false,
        // Whether a driver may reopen an issue they reported that was resolved or closed ("Still happening?").
        'allowDriverReopenIssues'  => true,
        // Whether the customer is sent the live tracking link (SMS, else email) when the driver starts the order.
        'autoSendTrackingLink'     => false,
        // Failed deliveries. Whether dispatch decides what happens to a parcel the driver could not deliver (the driver gives the reason and proof, then waits).
        'failedDeliveryDispatchDecides' => false,
        // Minutes dispatch has to answer before the waypoint falls back to "try again later".
        'failedDeliveryDecideMinutes'   => 5,
        // Whether the driver must call the customer from the app before leaving (not when the place is unsafe).
        'failedDeliveryCallFirst'       => false,
        // Whether a parcel may be left with a neighbour, or in a safe place, instead of coming back.
        'failedDeliveryAllowNeighbour'  => true,
        'failedDeliveryAllowSafePlace'  => true,
        // Shifts and hours. Whether drivers see their shifts in the app and can send dispatch when they can work.
        'driverShifts'                  => true,
        // Whether a driver can take a break from the app: they stay online, dispatch sees them on a break, and offers wait.
        'driverBreaks'                  => true,
        // The drivers' hours rules the app counts against: `eu` (GB/EU), `us_fmcsa`, or `off`.
        'hoursOfServiceRules'           => 'eu',
        // Route optimisation. Whether a driver may optimise the order of their own route from the app (today's only).
        'allowDriverOptimise'           => true,
        // Whether a driver may drag their waypoints into a new order, and pin one as "do this one next" (today's only).
        'allowDriverReorder'            => true,
        // Whether a driver's change to their route waits for dispatch to approve it. Off: it applies at once.
        'driverRouteChangesNeedApproval' => false,
        // Whether a driver may add stops of their own to today's route (fuel, a break, the depot, another place) and take them off again.
        'allowDriverAddStops'           => true,
        // Whether a driver may ask dispatch to add a waypoint to a customer's order. Off: only dispatch changes an order's waypoints.
        'allowDriverAddOrderWaypoints'  => false,
        // Whether a waypoint a driver adds to an order waits for dispatch to approve it. Off: it is added at once and dispatch is told.
        'driverOrderWaypointsNeedApproval' => true,
        // Drivers who run their own work. Whether a driver may create a new order from the app; it is assigned to them and joins their route.
        'allowDriverCreateOrders'          => false,
        // The order configs (public ids) a driver may create orders with, the first being the default. Empty: the organisation's default config only.
        'driverCreateOrderTypes'           => [],
        // Where a new order's pickup starts: where the driver is (`driver`), or the organisation's depot (`depot`).
        'driverCreateOrderPickupFrom'      => 'driver',
        // Whether a driver's new order may take cash on delivery, and up to how much per order (minor units of the organisation's currency; 0 = no limit).
        'driverCreateOrderAllowCod'        => true,
        'driverCreateOrderCodLimit'        => 50000,
        // Whether the customer of a driver's new order is texted the tracking link.
        'driverCreateOrderSendTrackingLink' => true,
        // Whether dispatch reviews a driver's new order before it is sent to the customer.
        'driverCreatedOrdersNeedReview'    => false,
    ];

    /** Settings that are a list of ids. */
    public const LISTS = ['driverCreateOrderTypes'];

    /** Settings that are an amount of money in minor units, 0 or more. */
    public const AMOUNTS = ['driverCreateOrderCodLimit'];

    /** Settings that are one of a list, not a switch. */
    public const CHOICES = [
        'hoursOfServiceRules'         => ['eu', 'us_fmcsa', 'off'],
        'driverCreateOrderPickupFrom' => ['driver', 'depot'],
    ];

    public static function get(string $companyUuid): array
    {
        $stored = Setting::where('key', static::PREFIX . $companyUuid)->value('value');

        return static::normalize(is_array($stored) ? $stored : []);
    }

    public static function save(string $companyUuid, array $settings): array
    {
        $settings = static::normalize($settings);
        Setting::configure(static::PREFIX . $companyUuid, $settings);

        return $settings;
    }

    /**
     * Known keys only, each as a boolean (or whole minutes), missing ones at their default.
     */
    public static function normalize(array $settings): array
    {
        $normalized = [];
        foreach (static::DEFAULTS as $key => $default) {
            if (isset(static::CHOICES[$key])) {
                $normalized[$key] = array_key_exists($key, $settings) && in_array($settings[$key], static::CHOICES[$key], true) ? $settings[$key] : $default;
                continue;
            }
            if (in_array($key, static::LISTS, true)) {
                $list             = array_key_exists($key, $settings) && is_array($settings[$key]) ? $settings[$key] : $default;
                $normalized[$key] = array_values(array_unique(array_filter($list, fn ($id) => is_string($id) && $id !== '' && strlen($id) <= 191)));
                continue;
            }
            if (in_array($key, static::AMOUNTS, true)) {
                $normalized[$key] = array_key_exists($key, $settings) && is_numeric($settings[$key]) ? max(0, (int) round((float) $settings[$key])) : $default;
                continue;
            }
            if (is_int($default)) {
                // A number of minutes: whole, between 1 and an hour.
                $normalized[$key] = array_key_exists($key, $settings) && is_numeric($settings[$key]) ? max(1, min(60, (int) $settings[$key])) : $default;
                continue;
            }
            $normalized[$key] = array_key_exists($key, $settings) ? filter_var($settings[$key], FILTER_VALIDATE_BOOLEAN) : $default;
        }

        return $normalized;
    }

    /**
     * The settings as the driver app reads them.
     */
    public static function forDriverApp(string $companyUuid): array
    {
        $settings = static::get($companyUuid);

        return [
            'show_service_rate'     => $settings['showServiceRateToDrivers'],
            // Whether the app offers a driver the dispatch step of an order that has not been dispatched.
            'allow_driver_dispatch' => $settings['allowDriverDispatch'],
            // Whether the app offers "Close it" on a resolved issue the driver reported.
            'allow_driver_close_issues'  => $settings['allowDriverCloseIssues'],
            // Whether the app offers "Still happening? Reopen" on a resolved or closed issue.
            'allow_driver_reopen_issues' => $settings['allowDriverReopenIssues'],
            // Whether the customer gets the live tracking link on their own when the order starts.
            'auto_send_tracking_link'    => $settings['autoSendTrackingLink'],
            // What a driver who cannot deliver is asked for, and may do with the parcel.
            'failed_delivery'            => [
                'dispatch_decides' => $settings['failedDeliveryDispatchDecides'],
                'decide_minutes'   => $settings['failedDeliveryDecideMinutes'],
                'call_first'       => $settings['failedDeliveryCallFirst'],
                'allow_neighbour'  => $settings['failedDeliveryAllowNeighbour'],
                'allow_safe_place' => $settings['failedDeliveryAllowSafePlace'],
            ],
            // Whether drivers see their pay (Earnings, payouts): the signed-in driver's pay plan shows pay
            // (Settings → Driver pay); without a driver, the earlier company-wide switch.
            'show_driver_pay'       => DriverPay::visible($companyUuid, DriverToken::driver()),
            // The organization's routing distance unit (Settings → Routing), so the app shows distances the way the console does.
            'distance_unit'         => static::distanceUnit($companyUuid),
            // Shifts: shown when the organization lets drivers see them and plans any in the scheduler.
            'driver_shifts'         => $settings['driverShifts'] && static::plansShifts($companyUuid),
            // Whether the app offers Take a break.
            'driver_breaks'         => $settings['driverBreaks'],
            // The drivers' hours rules the app counts against (Support\DriverHours::RULE_SETS), or null for none.
            'hours_rules'           => $settings['hoursOfServiceRules'] === 'off' ? null : $settings['hoursOfServiceRules'],
            // Whether the app offers "Optimise my route", and whether a route change the driver makes waits for dispatch.
            'allow_driver_optimise'              => $settings['allowDriverOptimise'],
            // Whether the app offers dragging waypoints into a new order and "Do this one next".
            'allow_driver_reorder'               => $settings['allowDriverReorder'],
            'driver_route_changes_need_approval' => $settings['driverRouteChangesNeedApproval'],
            // Whether the app offers "Add a stop" on today's route (fuel, break, depot, other), and taking the driver's own stops off.
            'allow_driver_add_stops'             => $settings['allowDriverAddStops'],
            // Whether an order and Route's add menu offer "Add a waypoint" on an order, and whether it waits for dispatch.
            'allow_driver_add_order_waypoints'      => $settings['allowDriverAddOrderWaypoints'],
            'driver_order_waypoints_need_approval'  => $settings['driverOrderWaypointsNeedApproval'],
            // Whether the app offers creating a new order (+ on Jobs, Home, Route's add menu), and how.
            'allow_driver_create_orders'            => $settings['allowDriverCreateOrders'],
            'driver_create_orders'                  => static::driverCreateOrdersFor($companyUuid, $settings),
        ];
    }

    /**
     * What a driver's new order may be, as the app reads it: the order types (first is the
     * default), where the pickup starts, cash on delivery and its limit, the tracking text,
     * and whether dispatch reviews it first.
     */
    public static function driverCreateOrdersFor(string $companyUuid, ?array $settings = null): array
    {
        $settings ??= static::get($companyUuid);
        $types      = [];
        $ids        = $settings['driverCreateOrderTypes'];
        if ($ids) {
            try {
                $configs = \Fleetbase\FleetOps\Models\OrderConfig::where('company_uuid', $companyUuid)
                    ->where(fn ($q) => $q->whereIn('public_id', $ids)->orWhereIn('uuid', $ids))
                    ->get(['uuid', 'public_id', 'name', 'key', 'namespace']);
                foreach ($ids as $id) {
                    $config = $configs->first(fn ($c) => $c->public_id === $id || $c->uuid === $id);
                    if ($config) {
                        $types[] = ['id' => $config->public_id, 'key' => $config->key, 'namespace' => $config->namespace, 'name' => $config->name];
                    }
                }
            } catch (\Throwable $e) {
                $types = [];
            }
        }

        return [
            'order_types'        => $types,
            'pickup_from'        => $settings['driverCreateOrderPickupFrom'],
            'allow_cod'          => $settings['driverCreateOrderAllowCod'],
            'cod_limit'          => $settings['driverCreateOrderAllowCod'] && $settings['driverCreateOrderCodLimit'] > 0 ? $settings['driverCreateOrderCodLimit'] : null,
            'currency'           => static::currency($companyUuid),
            'send_tracking_link' => $settings['driverCreateOrderSendTrackingLink'],
            'needs_review'       => $settings['driverCreatedOrdersNeedReview'],
        ];
    }

    /** The organisation's currency code, for amounts it sets (USD when it never chose). */
    public static function currency(string $companyUuid): string
    {
        try {
            $currency = \Fleetbase\Models\Company::where('uuid', $companyUuid)->value('currency');
        } catch (\Throwable $e) {
            $currency = null;
        }

        return is_string($currency) && $currency !== '' ? strtoupper($currency) : 'USD';
    }

    /** Whether a waypoint a driver adds to an order waits for dispatch. On unless turned off (today's behaviour). */
    public static function driverOrderWaypointsNeedApproval(?string $companyUuid): bool
    {
        return static::flag($companyUuid, 'driverOrderWaypointsNeedApproval');
    }

    /** Whether a driver may create a new order from the app. Off unless turned on. */
    public static function allowsDriverCreateOrders(?string $companyUuid): bool
    {
        return static::flag($companyUuid, 'allowDriverCreateOrders');
    }

    /** The drivers' hours rule set the organization holds its drivers to, or null for none. */
    public static function hoursRules(?string $companyUuid): ?string
    {
        if (!$companyUuid) {
            return null;
        }

        try {
            $rules = static::get($companyUuid)['hoursOfServiceRules'];
        } catch (\Throwable $e) {
            $rules = static::DEFAULTS['hoursOfServiceRules'];
        }

        return $rules === 'off' ? null : $rules;
    }

    /** Whether a driver may optimise their own route from the app. On unless turned off. */
    public static function allowsDriverOptimise(?string $companyUuid): bool
    {
        return static::flag($companyUuid, 'allowDriverOptimise');
    }

    /** Whether a driver may reorder their own route by hand and pin a waypoint. On unless turned off. */
    public static function allowsDriverReorder(?string $companyUuid): bool
    {
        return static::flag($companyUuid, 'allowDriverReorder');
    }

    /** Whether a driver's route change is held for dispatch to approve. Off unless turned on. */
    public static function driverRouteChangesNeedApproval(?string $companyUuid): bool
    {
        return static::flag($companyUuid, 'driverRouteChangesNeedApproval');
    }

    /** Whether a driver may add stops of their own to today's route. On unless turned off. */
    public static function allowsDriverAddStops(?string $companyUuid): bool
    {
        return static::flag($companyUuid, 'allowDriverAddStops');
    }

    /** Whether a driver may ask dispatch to add a waypoint to an order. Off unless turned on. */
    public static function allowsDriverAddOrderWaypoints(?string $companyUuid): bool
    {
        return static::flag($companyUuid, 'allowDriverAddOrderWaypoints');
    }

    /** Whether drivers can take breaks from the app. */
    public static function allowsDriverBreaks(?string $companyUuid): bool
    {
        return static::flag($companyUuid, 'driverBreaks');
    }

    /** Whether the organization plans any shifts in the scheduler. */
    public static function plansShifts(string $companyUuid): bool
    {
        try {
            return \Fleetbase\Models\ScheduleItem::where('company_uuid', $companyUuid)->exists();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Whether the organization lets its drivers dispatch orders from the app. Off unless it was
     * turned on: an organization that never chose keeps dispatch in the console.
     */
    public static function allowsDriverDispatch(?string $companyUuid): bool
    {
        if (!$companyUuid) {
            return false;
        }

        try {
            return (bool) static::get($companyUuid)['allowDriverDispatch'];
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Whether the organization lets its drivers close their own resolved issues. Off unless
     * it was turned on: an organization that never chose keeps closing for dispatch.
     */
    public static function allowsDriverCloseIssues(?string $companyUuid): bool
    {
        return static::flag($companyUuid, 'allowDriverCloseIssues');
    }

    /**
     * Whether the organization lets its drivers reopen their own resolved or closed issues.
     * On unless it was turned off: a driver saying a fault came back is worth hearing.
     */
    public static function allowsDriverReopenIssues(?string $companyUuid): bool
    {
        return static::flag($companyUuid, 'allowDriverReopenIssues');
    }

    /**
     * Whether the customer is sent the live tracking link when the order starts. Off unless
     * it was turned on.
     */
    public static function autoSendsTrackingLink(?string $companyUuid): bool
    {
        return static::flag($companyUuid, 'autoSendTrackingLink');
    }

    /**
     * One switch, at its default when it cannot be read.
     */
    protected static function flag(?string $companyUuid, string $key): bool
    {
        if (!$companyUuid) {
            return (bool) static::DEFAULTS[$key];
        }

        try {
            return (bool) static::get($companyUuid)[$key];
        } catch (\Throwable $e) {
            return (bool) static::DEFAULTS[$key];
        }
    }

    /**
     * `km` or `mi`, from the organization's routing settings; `km` when it never chose.
     */
    public static function distanceUnit(string $companyUuid): string
    {
        try {
            $routing = Setting::lookupForCompany($companyUuid, 'routing', ['unit' => 'km']);
        } catch (\Throwable $e) {
            $routing = null;
        }

        $unit = strtolower(trim((string) data_get($routing, 'unit', 'km')));

        return in_array($unit, ['mi', 'mile', 'miles', 'imperial'], true) ? 'mi' : 'km';
    }
}
