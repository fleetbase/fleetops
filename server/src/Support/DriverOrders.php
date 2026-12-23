<?php

namespace Fleetbase\FleetOps\Support;

use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Manifest;
use Fleetbase\FleetOps\Models\ManifestStop;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\OrderConfig;
use Fleetbase\FleetOps\Models\Place;
use Fleetbase\FleetOps\Support\Manifests\ManifestBuilder;
use Fleetbase\FleetOps\Support\Manifests\ManifestEvents;
use Fleetbase\FleetOps\Support\Manifests\ManifestSequencer;
use Fleetbase\FleetOps\Support\Manifests\ManifestStops;
use Fleetbase\FleetOps\Support\Routing\MatrixProvider;
use Fleetbase\LaravelMysqlSpatial\Types\Point;
use Fleetbase\Models\Company;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Orders a driver creates from the Navigator app (FleetOps → Settings → Navigator App →
 * "Drivers can create new orders", `allowDriverCreateOrders`).
 *
 * `POST v1/orders` with a driver's own token is let through RestrictDriverToken only when
 * the organisation allows it ({@see refusal()}), and then:
 *
 *   - the order is the driver's: assigned to them (and their vehicle), never an offer, no
 *     facilitator, quote or status of the caller's choosing ({@see prepare()});
 *   - its type is one of those the organisation lets drivers use, the first by default;
 *   - the required custom fields of the type are asked for, and cash on delivery is held
 *     to the organisation's limit;
 *   - an order for the same customer or the same drop-off the driver already has from the
 *     last hours is answered with `409 possible_duplicate` and that order, unless the app
 *     says to create it anyway (`confirm_duplicate`) ({@see duplicateOf()});
 *   - it is dispatched at once, unless dispatch reviews new orders first (it then waits,
 *     `created`, for dispatch to dispatch it);
 *   - it joins the driver's manifest for its day through ManifestOrderObserver and
 *     ManifestBuilder, and is then put where the driver asked (`join`: best, next, end)
 *     on today's route ({@see afterCreate()}).
 *
 * The `Idempotency-Key` the app sends with every create (and keeps when the create is
 * queued offline) makes a retried create return the first order instead of a second one:
 * core's IdempotentRequest middleware and OrderController::create both honour it.
 */
class DriverOrders
{
    public const CODE_NOT_ALLOWED  = 'driver_create_not_allowed';
    public const CODE_TYPE         = 'order_type_not_allowed';
    public const CODE_FIELDS       = 'order_type_needs_fields';
    public const CODE_CASH         = 'cash_not_allowed';
    public const CODE_CASH_LIMIT   = 'cash_over_limit';
    public const CODE_DUPLICATE    = 'possible_duplicate';
    public const CODE_NO_PICKUP    = 'pickup_required';

    /** How far back an order of the driver's counts as a possible duplicate. */
    public const DUPLICATE_HOURS = 12;

    /** Two drop-offs this close (metres) are the same place. */
    public const SAME_PLACE_METRES = 60;

    public const JOINS = ['best', 'next', 'end'];

    /**
     * The organisation's choices, by their NavigatorSettings keys. Kept in one place so a
     * renamed key is a one-line change.
     */
    public const KEYS = [
        'allowed'          => 'allowDriverCreateOrders',
        'types'            => 'driverCreateOrderTypes',
        'pickup'           => 'driverCreateOrderPickupFrom',
        // No depot place is configured yet: a depot pickup is chosen in the app.
        'depot'            => 'driverCreateOrderDepot',
        'cash_on_delivery' => 'driverCreateOrderAllowCod',
        'cash_limit'       => 'driverCreateOrderCodLimit',
        'tracking_text'    => 'driverCreateOrderSendTrackingLink',
        'review'           => 'driverCreatedOrdersNeedReview',
    ];

    /**
     * What the organisation allows, with defaults for keys it never set: off, any type,
     * pickup where the driver is, no cash, tracking text on, no review.
     *
     * @return array{allowed: bool, types: string[], pickup: string, depot: ?string, cash_on_delivery: bool, cash_limit: ?int, tracking_text: bool, review: bool}
     */
    public static function settings(?string $companyUuid): array
    {
        $stored = [];
        if ($companyUuid) {
            try {
                $stored = NavigatorSettings::get($companyUuid);
            } catch (\Throwable $e) {
                $stored = [];
            }
        }
        $value = fn (string $name, $default = null) => array_key_exists(static::KEYS[$name], $stored) ? $stored[static::KEYS[$name]] : $default;

        $types = $value('types', []);
        // @codeCoverageIgnoreStart
        // NavigatorSettings::get() normalizes the list to an array, so a comma-separated string
        // only reaches here if that changes; kept so a stored string still reads as a list.
        if (is_string($types)) {
            $types = array_map('trim', explode(',', $types));
        }
        // @codeCoverageIgnoreEnd
        $limit = $value('cash_limit');

        return [
            'allowed'          => filter_var($value('allowed', false), FILTER_VALIDATE_BOOLEAN),
            'types'            => array_values(array_filter(is_array($types) ? $types : [], fn ($type) => is_string($type) && $type !== '')),
            'pickup'           => $value('pickup', 'driver') === 'depot' ? 'depot' : 'driver',
            'depot'            => is_string($value('depot')) && $value('depot') !== '' ? $value('depot') : null,
            'cash_on_delivery' => filter_var($value('cash_on_delivery', false), FILTER_VALIDATE_BOOLEAN),
            // In the currency's minor unit (pence), as an order's cod_amount is. Null or 0: no limit.
            'cash_limit'       => is_numeric($limit) && (int) $limit > 0 ? (int) $limit : null,
            'tracking_text'    => filter_var($value('tracking_text', true), FILTER_VALIDATE_BOOLEAN),
            'review'           => filter_var($value('review', false), FILTER_VALIDATE_BOOLEAN),
        ];
    }

    public static function allows(?string $companyUuid): bool
    {
        return static::settings($companyUuid)['allowed'];
    }

    /* -- The gate (RestrictDriverToken) ------------------------------------------------- */

    /** A refusal when the organisation does not let drivers create orders. */
    public static function notAllowed(Driver $driver): ?Response
    {
        return static::allows($driver->company_uuid) ? null : response()->apiError('Your organisation creates orders for you. Drivers can\'t create orders.', 403, ['code' => static::CODE_NOT_ALLOWED]);
    }

    /**
     * Everything a driver's create must meet before it reaches the controller: the
     * option on, a type drivers may use, the type's required fields, cash within limits,
     * and places of the driver's own organisation.
     */
    public static function refusal(Request $request, Driver $driver): ?Response
    {
        if ($refusal = static::notAllowed($driver)) {
            return $refusal;
        }

        $settings = static::settings($driver->company_uuid);

        $config = static::configFor($request, $settings, $driver->company_uuid);
        if (!$config) {
            return response()->apiError('Drivers can\'t create orders of this type.', 422, ['code' => static::CODE_TYPE]);
        }

        $missing = static::missingFields($config, (array) $request->input('custom_fields', []));
        if ($missing) {
            return response()->apiError(($config->name ?: 'This order type') . ' needs ' . implode(', ', array_column($missing, 'label')) . '.', 422, ['code' => static::CODE_FIELDS, 'fields' => $missing]);
        }

        $cash = static::cashOf($request);
        if ($cash !== null && $cash > 0) {
            if (!$settings['cash_on_delivery']) {
                return response()->apiError('Your organisation doesn\'t let drivers take cash on delivery on orders they create.', 422, ['code' => static::CODE_CASH]);
            }
            if ($settings['cash_limit'] !== null && $cash > $settings['cash_limit']) {
                return response()->apiError('This is over the cash limit for an order.', 422, [
                    'code'     => static::CODE_CASH_LIMIT,
                    'limit'    => $settings['cash_limit'],
                    'currency' => static::currencyOf($driver->company_uuid),
                ]);
            }
        }

        // A saved place named by its id must be the organisation's own.
        foreach (static::placeInputs($request) as $place) {
            $id = is_string($place) ? $place : (is_array($place) ? ($place['id'] ?? $place['public_id'] ?? null) : null);
            if (is_string($id) && Utils::isPublicId($id) && !Place::where('public_id', $id)->where('company_uuid', $driver->company_uuid)->exists()) {
                return response()->apiError('A place on this order is not one of your organisation\'s.', 422);
            }
        }

        // The pickup the organisation chose, before the request's own validation asks for one.
        return static::fillPickup($request, $driver, $settings);
    }

    /** With only a drop-off, the pickup where the organisation starts it: where the driver is, or its depot. */
    protected static function fillPickup(Request $request, Driver $driver, array $settings): ?Response
    {
        $hasWaypoints = is_array($request->input('waypoints')) && count($request->input('waypoints')) >= 2;
        if ($hasWaypoints || $request->filled('pickup') || $request->has('payload')) {
            return null;
        }
        $pickup = static::defaultPickup($driver, $settings);
        if (!$pickup) {
            return response()->apiError('Choose where the pickup is.', 422, ['code' => static::CODE_NO_PICKUP]);
        }
        $request->merge(['pickup' => $pickup]);

        return null;
    }

    /**
     * The order config the create asks for (`order_config` or `type`), held to the types
     * the organisation lets drivers use; the first of those when none is asked for.
     */
    public static function configFor(Request $request, array $settings, ?string $companyUuid): ?OrderConfig
    {
        $asked   = $request->input('order_config') ?: $request->input('type');
        $allowed = $settings['types'];

        if (!$asked && $allowed) {
            $asked = $allowed[0];
        }

        $company = $companyUuid ? Company::where('uuid', $companyUuid)->first() : null;
        // No types chosen: the organisation's default order config only.
        $default = $allowed ? null : OrderConfig::default($company);
        if (!$allowed) {
            if (!$default) {
                return null;
            }
            if ($asked && !in_array((string) $asked, array_filter([$default->uuid, $default->public_id, $default->key, $default->namespace]), true)) {
                return null;
            }

            return $default;
        }

        $config = OrderConfig::resolveFromIdentifier((string) $asked, $company);
        if (!$config || ($companyUuid && $config->company_uuid && $config->company_uuid !== $companyUuid)) {
            return null;
        }

        return array_intersect($allowed, array_filter([$config->uuid, $config->public_id])) ? $config : null;
    }

    /**
     * The type's required custom fields the create leaves empty.
     *
     * @return array<int, array{name: string, label: string}>
     */
    public static function missingFields(OrderConfig $config, array $values): array
    {
        try {
            $fields = $config->customFields()->get();
        } catch (\Throwable $e) {
            return [];
        }

        $missing = [];
        foreach ($fields as $field) {
            if (!$field->required) {
                continue;
            }
            $given = null;
            foreach (array_filter([$field->name, $field->label, $field->label ? \Illuminate\Support\Str::snake($field->label) : null]) as $key) {
                if (array_key_exists($key, $values)) {
                    $given = $values[$key];
                    break;
                }
            }
            if ($given === null || (is_string($given) && trim($given) === '') || $given === []) {
                $missing[] = ['name' => (string) $field->name, 'label' => (string) ($field->label ?: $field->name)];
            }
        }

        return $missing;
    }

    /** The cash to collect, in minor units, as `cod_amount` (or `payload.cod_amount`). */
    public static function cashOf(Request $request): ?int
    {
        $value = $request->input('cod_amount', data_get($request->input('payload'), 'cod_amount'));

        return is_numeric($value) ? (int) round((float) $value) : null;
    }

    public static function currencyOf(?string $companyUuid): ?string
    {
        try {
            return $companyUuid ? (Company::where('uuid', $companyUuid)->value('currency') ?: null) : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /* -- The controller ------------------------------------------------------------------ */

    /**
     * Make the create the driver's own: assigned to them, of an allowed type, with a pickup,
     * and without what only dispatch decides. Returns a refusal when there is no pickup.
     */
    public static function prepare(Request $request, Driver $driver): ?Response
    {
        $settings = static::settings($driver->company_uuid);

        foreach (['facilitator', 'service_quote', 'purchase_rate', 'adhoc', 'adhoc_distance', 'adhoc_strategy', 'status', 'dispatch', 'vehicle', 'orchestrator_priority'] as $key) {
            $request->request->remove($key);
            $request->query->remove($key);
        }

        $config = static::configFor($request, $settings, $driver->company_uuid);
        $merge  = ['driver' => $driver->public_id];
        if ($config) {
            $merge['order_config'] = $config->public_id;
            $request->request->remove('type');
        }

        // Without a pickup (one waypoint only), the organisation's choice: where the driver is, or its depot.
        if ($refusal = static::fillPickup($request, $driver, $settings)) {
            return $refusal;
        }

        // A customer given by name and phone (or email): the organisation's contact with that
        // name and number, else a new one. Kept as given for the duplicate check. A customer
        // named by its id: one of the organisation's contacts or vendors, else none.
        $customer = $request->input('customer');
        if (is_string($customer) && $customer !== '') {
            if (static::ownCustomer($customer, $driver->company_uuid)) {
                $merge['customer'] = $customer;
            } else {
                // From the input source (the JSON body), which is what input() and has() read.
                $request->offsetUnset('customer');
                $request->request->remove('customer');
                $customer = null;
            }
        }
        if (is_array($customer)) {
            $request->attributes->set('driver_order_customer', $customer);
            $contact = static::customerContact($customer, $driver->company_uuid);
            if ($contact) {
                $merge['customer'] = $contact->public_id;
            } else {
                $request->request->remove('customer');
            }
        }

        // A customer per waypoint, the same way: an id of the organisation's contacts or vendors, or a
        // name and phone (or email) found or made. Payload::setWaypoints reads `customer_id`
        // (and `customer_uuid`) without asking whose contact it is, so those are held to the
        // same rule: a `customer_id` sent as is counts as `customer`, a `customer_uuid` is dropped.
        $waypoints = $request->input('waypoints');
        if (is_array($waypoints)) {
            foreach ($waypoints as $index => $waypoint) {
                if (!is_array($waypoint)) {
                    continue;
                }
                if (!array_key_exists('customer', $waypoint) && isset($waypoint['customer_id'])) {
                    $waypoint['customer'] = $waypoint['customer_id'];
                }
                if (array_key_exists('customer', $waypoint)) {
                    $waypoints[$index] = static::waypointCustomer($waypoint, $driver->company_uuid);
                } elseif (array_key_exists('customer_uuid', $waypoint) || array_key_exists('customer_type', $waypoint)) {
                    unset($waypoint['customer_uuid'], $waypoint['customer_type']);
                    $waypoints[$index] = $waypoint;
                }
            }
            $merge['waypoints'] = $waypoints;
        }

        $meta = (array) $request->input('meta', []);
        if (is_array($customer) && !isset($merge['customer'])) {
            $meta['customer_name']  = $customer['name'] ?? null;
            $meta['customer_phone'] = $customer['phone'] ?? null;
        }
        $meta['created_by_driver'] = $driver->public_id;
        $meta['created_from']      = 'navigator';
        if ($settings['review']) {
            $meta['driver_order_review'] = 'pending';
        }
        $merge['meta'] = $meta;

        $request->merge($merge);

        return null;
    }

    /**
     * A waypoint's `customer` (a contact or vendor id, or `{name, phone, email}`) as the `customer_id` and
     * `customer_type` Payload::setWaypoints reads; dropped when it is not one of the organisation's
     * customers and cannot be made.
     */
    protected static function waypointCustomer(array $waypoint, string $companyUuid): array
    {
        $customer = $waypoint['customer'];
        unset($waypoint['customer'], $waypoint['customer_id'], $waypoint['customer_uuid'], $waypoint['customer_type']);

        $contact = null;
        if (is_string($customer) && $customer !== '') {
            $contact = static::ownCustomer($customer, $companyUuid);
        } elseif (is_array($customer)) {
            $contact = static::customerContact($customer, $companyUuid);
        }
        if ($contact) {
            $waypoint['customer_id']   = $contact->public_id;
            $waypoint['customer_type'] = $contact instanceof \Fleetbase\FleetOps\Models\Vendor ? 'fleetops:vendor' : 'fleetops:contact';
        }

        return $waypoint;
    }

    /**
     * The organisation's contact (of any type, not a driver's own record) or vendor with this
     * public id, not deleted; null otherwise. A vendor's public id need not start with `vendor_`.
     */
    protected static function ownCustomer(string $publicId, string $companyUuid): \Fleetbase\FleetOps\Models\Contact|\Fleetbase\FleetOps\Models\Vendor|null
    {
        return static::pickableContacts($companyUuid)->where('contacts.public_id', $publicId)->first()
            ?? static::pickableVendors($companyUuid)->where('vendors.public_id', $publicId)->first();
    }

    /**
     * The organisation's contacts a driver may name as a customer: any type, not deleted, and
     * not the record of one of the organisation's drivers (a contact on a driver's user).
     */
    public static function pickableContacts(string $companyUuid): Builder
    {
        return \Fleetbase\FleetOps\Models\Contact::query()
            ->where('contacts.company_uuid', $companyUuid)
            ->whereNull('contacts.deleted_at')
            ->where(fn ($q) => $q->whereNull('contacts.user_uuid')->orWhereNotExists(
                fn ($d) => $d->select(DB::raw(1))
                    ->from('drivers')
                    ->whereColumn('drivers.user_uuid', 'contacts.user_uuid')
                    ->whereColumn('drivers.company_uuid', 'contacts.company_uuid')
                    ->whereNull('drivers.deleted_at')
            ));
    }

    /** The organisation's vendors, not deleted. */
    public static function pickableVendors(string $companyUuid): Builder
    {
        return \Fleetbase\FleetOps\Models\Vendor::query()
            ->where('vendors.company_uuid', $companyUuid)
            ->whereNull('vendors.deleted_at');
    }

    /** The organisation's customer with this name and phone (or email), else a new one; null when it cannot be made. */
    protected static function customerContact(array $customer, string $companyUuid): ?\Fleetbase\FleetOps\Models\Contact
    {
        $name  = is_string($customer['name'] ?? null) ? trim($customer['name']) : '';
        $phone = is_string($customer['phone'] ?? null) ? trim($customer['phone']) : '';
        $email = is_string($customer['email'] ?? null) ? strtolower(trim($customer['email'])) : '';
        if ($name === '' && $phone === '' && $email === '') {
            return null;
        }

        try {
            $existing = \Fleetbase\FleetOps\Models\Contact::where('company_uuid', $companyUuid)
                ->where('type', 'customer')
                ->where(function ($q) use ($phone, $email) {
                    if ($phone !== '') {
                        $q->orWhere('phone', $phone);
                    }
                    if ($email !== '') {
                        $q->orWhere('email', $email);
                    }
                })
                ->when($phone === '' && $email === '', fn ($q) => $q->whereRaw('1 = 0'))
                ->get()
                // Only one the driver named as well: a number alone does not open someone else's record.
                ->first(fn ($contact) => $name === '' || mb_strtolower(trim((string) $contact->name)) === mb_strtolower($name));
            if ($existing) {
                return $existing;
            }

            return \Fleetbase\FleetOps\Models\Contact::create(array_filter([
                'company_uuid' => $companyUuid,
                'type'         => 'customer',
                'name'         => $name !== '' ? $name : ($phone ?: $email),
                'phone'        => $phone ?: null,
                'email'        => $email ?: null,
            ]));
        } catch (\Throwable $e) {
            Log::info('A customer for a driver\'s new order could not be found or made', ['error' => $e->getMessage()]);

            return null;
        }
    }

    /** Where a pickup starts when the app sends none. */
    protected static function defaultPickup(Driver $driver, array $settings)
    {
        if ($settings['pickup'] === 'depot') {
            return $settings['depot'];
        }

        $point = ManifestSequencer::pointOf($driver);

        return $point ? ['name' => 'Pickup', 'latitude' => $point->getLat(), 'longitude' => $point->getLng()] : null;
    }

    /** Whether the order is dispatched on create: not while dispatch reviews new orders. */
    public static function dispatchesOnCreate(?string $companyUuid): bool
    {
        return !static::settings($companyUuid)['review'];
    }

    /**
     * An order the driver already has from the last hours for the same customer or the
     * same drop-off, still to do. Null when there is none.
     */
    public static function duplicateOf(Request $request, Driver $driver): ?Order
    {
        $customer = static::customerInput($request);
        $dropoff  = static::dropoffPoint($request);
        if (!$customer && !$dropoff) {
            return null;
        }

        $orders = Order::where('company_uuid', $driver->company_uuid)
            ->where('driver_assigned_uuid', $driver->uuid)
            ->where('created_at', '>=', now()->subHours(static::DUPLICATE_HOURS))
            ->whereNotIn('status', ['canceled', 'completed'])
            ->whereNull('deleted_at')
            ->with(['payload.dropoff', 'payload.waypoints', 'trackingNumber', 'customer'])
            ->orderByDesc('created_at')
            ->limit(50)
            ->get();

        foreach ($orders as $order) {
            if ($customer && static::sameCustomer($order, $customer)) {
                return $order;
            }
            if ($dropoff) {
                $place = $order->payload?->getDropoffOrLastWaypoint();
                $point = $place ? ManifestSequencer::pointOf($place) : null;
                if ($point && MatrixProvider::metres($point, $dropoff) <= static::SAME_PLACE_METRES) {
                    return $order;
                }
            }
        }

        return null;
    }

    /** The duplicate, as the app shows it. */
    public static function duplicatePayload(Order $order): array
    {
        $customer = $order->customer;

        return [
            'id'              => $order->public_id,
            'tracking_number' => $order->trackingNumber?->tracking_number,
            'customer_name'   => $customer?->name,
            'dropoff_name'    => $order->payload?->getDropoffOrLastWaypoint()?->name,
            'created_at'      => $order->created_at?->toIso8601String(),
        ];
    }

    /** @return array{id?: string, name?: string, phone?: string, email?: string}|null */
    protected static function customerInput(Request $request): ?array
    {
        $customer = $request->attributes->get('driver_order_customer') ?? $request->input('customer');
        if (is_string($customer) && $customer !== '') {
            return ['id' => $customer];
        }
        if (!is_array($customer)) {
            return null;
        }
        $out = array_filter([
            'name'  => is_string($customer['name'] ?? null) ? trim($customer['name']) : null,
            'phone' => is_string($customer['phone'] ?? null) ? preg_replace('/\D+/', '', $customer['phone']) : null,
            'email' => is_string($customer['email'] ?? null) ? strtolower(trim($customer['email'])) : null,
        ]);

        return $out ?: null;
    }

    protected static function sameCustomer(Order $order, array $customer): bool
    {
        $existing = $order->customer;
        if (!$existing) {
            return false;
        }
        if (isset($customer['id'])) {
            return $existing->public_id === $customer['id'];
        }
        if (($customer['id'] ?? null) === null && ($resolved = request()->input('customer')) && is_string($resolved) && $existing->public_id === $resolved) {
            return true;
        }
        $phone = preg_replace('/\D+/', '', (string) ($existing->phone ?? ''));
        if (isset($customer['phone']) && strlen($customer['phone']) >= 6 && $phone !== '' && substr($phone, -9) === substr($customer['phone'], -9)) {
            return true;
        }
        if (isset($customer['email']) && $existing->email && strtolower($existing->email) === $customer['email']) {
            return true;
        }

        return isset($customer['name']) && $existing->name && mb_strtolower(trim($existing->name)) === mb_strtolower($customer['name']);
    }

    /** Where the new order ends: its drop-off, else its last waypoint. */
    protected static function dropoffPoint(Request $request): ?Point
    {
        $waypoints = $request->input('waypoints');
        $place     = $request->input('dropoff') ?? (is_array($waypoints) && $waypoints ? end($waypoints) : null);
        if (is_string($place)) {
            $place = Place::where('public_id', $place)->first();
        }
        if (is_array($place) && isset($place['place'])) {
            $place = $place['place'];
        }

        return $place ? ManifestSequencer::pointOf($place) : null;
    }

    /** Every place the create names: pickup, drop-off, return and waypoints. */
    protected static function placeInputs(Request $request): array
    {
        $places = [];
        foreach (['pickup', 'dropoff', 'return'] as $key) {
            if ($request->filled($key)) {
                $places[] = $request->input($key);
            }
        }
        foreach ((array) $request->input('waypoints', []) as $waypoint) {
            $places[] = is_array($waypoint) && isset($waypoint['place']) ? $waypoint['place'] : $waypoint;
        }

        return $places;
    }

    /**
     * After the order is made: cash on delivery on its payload, where it joins today's
     * route, and the customer's tracking text. Never throws; the order exists either way.
     *
     * @return array{manifest_id?: string, position?: int, stop_count?: int, eta?: ?string, day?: string, review: bool, tracking_text_sent: bool}
     */
    public static function afterCreate(Order $order, Driver $driver, Request $request): array
    {
        $settings = static::settings($driver->company_uuid);
        $result   = ['review' => $settings['review'], 'tracking_text_sent' => false];

        try {
            $cash = static::cashOf($request);
            if ($cash !== null && $cash > 0 && $order->payload) {
                $order->payload->update([
                    'cod_amount'         => $cash,
                    'cod_currency'       => $request->input('cod_currency') ?: static::currencyOf($driver->company_uuid),
                    'cod_payment_method' => 'cash',
                ]);
            }
        } catch (\Throwable $e) {
            Log::warning('Cash on delivery could not be set on a driver\'s new order', ['order' => $order->public_id, 'error' => $e->getMessage()]);
        }

        try {
            $result = array_merge($result, static::join($order, $driver, (string) $request->input('join', 'best')));
        } catch (\Throwable $e) {
            Log::warning('A driver\'s new order could not be placed on their route', ['order' => $order->public_id, 'error' => $e->getMessage()]);
        }

        if (!$settings['review'] && $settings['tracking_text'] && $request->boolean('notify_customer', true)) {
            $result['tracking_text_sent'] = static::sendTrackingText($order);
        }

        return $result;
    }

    /** The tracking link by text when it can, else by email. False when it could not be sent. */
    protected static function sendTrackingText(Order $order): bool
    {
        try {
            $order->loadMissing(['customer', 'trackingNumber']);
            $customer = $order->customer;
            if (!$customer) {
                return false;
            }
            $channel = match (true) {
                (bool) $customer->phone && TrackingLinks::smsAvailable() => TrackingLinks::CHANNEL_SMS,
                (bool) $customer->email                                  => TrackingLinks::CHANNEL_EMAIL,
                default                                                  => null,
            };
            if (!$channel) {
                return false;
            }
            TrackingLinks::send($order, $channel, TrackingLinks::BY_DRIVER);

            return true;
        } catch (\Throwable $e) {
            Log::info('The tracking link for a driver\'s new order was not sent', ['order' => $order->public_id, 'error' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * Where the order's stops are on the driver's route. On today's route, `next` puts them
     * right after what the driver is at (and any locked head), `best` where its first stop
     * adds least, `end` leaves them where ManifestBuilder appended them. When the
     * organisation holds route changes for dispatch, they stay at the end.
     */
    protected static function join(Order $order, Driver $driver, string $mode): array
    {
        $mode  = in_array($mode, static::JOINS, true) ? $mode : 'best';
        $order = $order->fresh() ?? $order;

        $mine = ManifestStop::where('order_uuid', $order->uuid)
            ->whereHas('manifest', fn ($q) => $q->where('driver_uuid', $driver->uuid)->whereIn('status', Manifest::OPEN_STATUSES))
            ->orderBy('sequence')
            ->get();
        if ($mine->isEmpty()) {
            return ['day' => ManifestBuilder::dayFor($order, $driver)];
        }

        $manifest = Manifest::where('uuid', $mine->first()->manifest_uuid)->first();
        if (!$manifest) {
            return [];
        }
        $day     = $manifest->scheduled_date?->toDateString();
        $isToday = $day === ManifestBuilder::today($driver);

        if ($isToday && $mode !== 'end' && !NavigatorSettings::driverRouteChangesNeedApproval($driver->company_uuid)) {
            $all    = ManifestStop::where('manifest_uuid', $manifest->uuid)->orderBy('sequence')->orderBy('created_at')->with('place')->get()->all();
            $mineId = $mine->pluck('uuid')->flip();
            $fixed  = array_values(array_filter($all, fn ($s) => in_array($s->status, [...ManifestStop::DONE_STATUSES, 'arrived'], true)));
            $rest   = array_values(array_filter($all, fn ($s) => !in_array($s->status, [...ManifestStop::DONE_STATUSES, 'arrived'], true) && !isset($mineId[$s->uuid])));
            $ours   = array_values(array_filter($all, fn ($s) => isset($mineId[$s->uuid]) && !in_array($s->status, [...ManifestStop::DONE_STATUSES, 'arrived'], true)));

            $first = 0;
            while (isset($rest[$first]) && $rest[$first]->locked) {
                $first++;
            }
            $position = count($rest);
            if ($mode === 'next') {
                $position = $first;
            } elseif ($ours && ($point = ManifestSequencer::pointOf($ours[0]->place))) {
                $fit      = ManifestStops::make()->fit($manifest, $point, 0, ManifestSequencer::pointOf($driver));
                $position = max($first, min((int) $fit['position'], count($rest)));
            }

            if ($ours && $position < count($rest)) {
                $ordered   = [...$fixed, ...array_slice($rest, 0, $position), ...$ours, ...array_slice($rest, $position)];
                $sequencer = ManifestSequencer::make();
                [$valid]   = $sequencer->validate($manifest, array_map(fn ($s) => $s->public_id, $ordered));
                if ($valid) {
                    $sequencer->apply($manifest, $valid, ManifestEvents::SOURCE_DRIVER, 'driver_order', ManifestSequencer::pointOf($driver), ['order' => $order->public_id, 'join' => $mode]);
                }
            }
        }

        $stops = ManifestStop::where('manifest_uuid', $manifest->uuid)->orderBy('sequence')->orderBy('created_at')->get()->values();
        $index = $stops->search(fn ($s) => $s->order_uuid === $order->uuid);
        $stop  = $index === false ? null : $stops[$index];

        return [
            'manifest_id' => $manifest->public_id,
            'stop_id'     => $stop?->public_id,
            'day'         => $day,
            'position'    => $index === false ? null : $index + 1,
            'stop_count'  => $stops->count(),
            'eta'         => $stop?->estimated_arrival_at ? Carbon::parse($stop->estimated_arrival_at)->toIso8601String() : null,
        ];
    }

    /* -- Route preview (Waypoints step: distance, time, best order) ------------------------- */

    /**
     * The road distance and time through the points in the order given, and with `optimise`
     * the order that is shortest with the first point (the pickup) kept first.
     *
     * @param array<int, array{latitude: float, longitude: float}> $points
     */
    public static function preview(array $points, bool $optimise, ?string $companyUuid): array
    {
        $parsed = [];
        foreach ($points as $point) {
            $p = ManifestSequencer::pointOf(is_array($point) ? ['latitude' => $point['latitude'] ?? null, 'longitude' => $point['longitude'] ?? null] : null);
            if (!$p) {
                return ['error' => 'Every waypoint needs a location.'];
            }
            $parsed[] = $p;
        }

        $matrix = MatrixProvider::matrix($parsed, $companyUuid, 'driver-order-preview:' . sha1(json_encode($points)));
        $n      = count($parsed);
        $order  = range(0, $n - 1);

        if ($optimise && $n > 2) {
            $order = static::bestOrder($matrix['durations'], $n);
        }

        $distance = 0.0;
        $duration = 0.0;
        for ($i = 1; $i < count($order); $i++) {
            $distance += (float) ($matrix['distances'][$order[$i - 1]][$order[$i]] ?? 0);
            $duration += (float) ($matrix['durations'][$order[$i - 1]][$order[$i]] ?? 0);
        }

        return [
            'order'      => $order,
            'distance_m' => (int) round($distance),
            'duration_s' => (int) round($duration),
            'measured'   => $matrix['engine'] === 'haversine' ? 'straight_line' : 'road',
        ];
    }

    /** The quickest order with 0 first: every order up to 8 points, nearest next beyond. */
    protected static function bestOrder(array $durations, int $n): array
    {
        $cost = fn (array $seq) => array_sum(array_map(fn ($i) => (float) ($durations[$seq[$i - 1]][$seq[$i]] ?? 0), range(1, count($seq) - 1)));

        if ($n <= 8) {
            $best     = null;
            $bestCost = INF;
            foreach (static::permutations(range(1, $n - 1)) as $perm) {
                $seq = [0, ...$perm];
                $c   = $cost($seq);
                if ($c < $bestCost - 1e-6) {
                    $bestCost = $c;
                    $best     = $seq;
                }
            }

            return $best ?? range(0, $n - 1);
        }

        $seq  = [0];
        $left = range(1, $n - 1);
        while ($left) {
            $from = end($seq);
            usort($left, fn ($a, $b) => ($durations[$from][$a] ?? INF) <=> ($durations[$from][$b] ?? INF));
            $seq[] = array_shift($left);
        }

        return $seq;
    }

    protected static function permutations(array $items): \Generator
    {
        if (count($items) <= 1) {
            yield $items;

            return;
        }
        foreach ($items as $i => $item) {
            $rest = $items;
            unset($rest[$i]);
            foreach (static::permutations(array_values($rest)) as $perm) {
                yield [$item, ...$perm];
            }
        }
    }
}
