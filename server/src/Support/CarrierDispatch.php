<?php

namespace Fleetbase\FleetOps\Support;

use Fleetbase\Carriers\Accounts;
use Fleetbase\Carriers\Address;
use Fleetbase\Carriers\Booking;
use Fleetbase\Carriers\Capability;
use Fleetbase\Carriers\CarrierException;
use Fleetbase\Carriers\CarrierProfile;
use Fleetbase\Carriers\Carriers;
use Fleetbase\Carriers\Parcel;
use Fleetbase\Carriers\Rate;
use Fleetbase\Carriers\ShipmentRequest;
use Fleetbase\Carriers\Tracking;
use Fleetbase\Carriers\TrackingEvent;
use Fleetbase\Carriers\TrackingStatus;
use Fleetbase\FleetOps\Flow\Activity;
use Fleetbase\FleetOps\Models\CarrierBooking;
use Fleetbase\FleetOps\Models\Contact;
use Fleetbase\FleetOps\Models\Entity;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\Payload;
use Fleetbase\FleetOps\Models\Place;
use Fleetbase\FleetOps\Models\ServiceQuote;
use Fleetbase\FleetOps\Models\ServiceQuoteItem;
use Fleetbase\FleetOps\Models\Vendor;
use Fleetbase\LaravelMysqlSpatial\Types\Point;
use Fleetbase\Models\CarrierAccount;
use Fleetbase\Models\Company;
use Fleetbase\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * Sending an order to a carrier instead of a driver of one's own.
 *
 * The carriers themselves, their accounts and the address they call are
 * Fleetbase's ({@see \Fleetbase\Carriers}); extensions bring the drivers.
 * This is what Fleet-Ops does with them: it asks the accounts that are
 * switched on for it what an order would cost, books the one somebody (or a
 * rule) picked, keeps the booking beside the order, follows it, and calls
 * it off.
 *
 * Three rules hold throughout. Nothing is booked twice: every attempt at a
 * booking carries the same reference, and a request nobody answered is
 * looked up before it is tried again. Nothing is spent unseen: a price is
 * the carrier's own, signed when quoted and checked when booked. And the
 * carrier's words are kept: what it said is on the booking and in the
 * order's activity.
 */
class CarrierDispatch
{
    /** The key Fleet-Ops keeps its part of a carrier account under. */
    public const MODULE = 'fleet-ops';

    /** How long a request may go unanswered before the booking is given up. */
    public const UNANSWERED_MINUTES = 10;

    protected static ?bool $ready = null;

    /** The model a booking's order is read as. @var class-string<Order> */
    public static string $orders = Order::class;

    public static function ready(): bool
    {
        if (static::$ready === null) {
            static::$ready = Accounts::ready() && Schema::hasTable('carrier_bookings');
        }

        return static::$ready;
    }

    public static function flush(): void
    {
        static::$ready = null;
        Accounts::flush();
    }

    /* ── Accounts ─────────────────────────────────────────────────────── */

    /**
     * What Fleet-Ops keeps about an account: whether orders may go to it,
     * and what is added to its price for the customer (the carrier's price
     * plus a percentage, and never less than a fixed amount on top).
     *
     * @return array{is_on: bool, markup_percent: float, markup_min: int}
     */
    public static function settings(CarrierAccount $account): array
    {
        return [
            'is_on'          => $account->setting(self::MODULE, 'is_on', true) !== false,
            'markup_percent' => max(0, (float) $account->setting(self::MODULE, 'markup_percent', 0)),
            'markup_min'     => max(0, (int) $account->setting(self::MODULE, 'markup_min', 0)),
        ];
    }

    /** An account as the Carriers page has it: Fleetbase's own shape, with Fleet-Ops' part and what the carrier can do. */
    public static function shape(CarrierAccount $account): array
    {
        $profile = Carriers::get($account->carrier)?->profile();

        return Accounts::shape($account) + [
            'fleetops'     => self::settings($account),
            'capabilities' => $profile?->capabilities ?? [],
            'is_usable'    => $profile !== null && $account->isOnFor(self::MODULE) && $account->status !== 'failed',
            'open'         => self::ready() ? CarrierBooking::where('carrier_account_uuid', $account->uuid)->whereNull('closed_at')->where('status', '!=', CarrierBooking::PROPOSED)->count() : 0,
        ];
    }

    /** The carriers that are installed and the organization's accounts, for the Carriers page. */
    public static function page(): array
    {
        $page             = Accounts::page();
        $page['accounts'] = Accounts::all()->map(fn (CarrierAccount $account) => self::shape($account))->values()->all();
        $page['is_ready'] = self::ready();

        return $page;
    }

    /**
     * Connects an account, or changes one. `fleetops` carries what Fleet-Ops keeps about it.
     *
     * @param array{carrier?: string, name?: ?string, values?: array, credentials_source?: ?string, is_sandbox?: bool, is_enabled?: bool, options?: array, fleetops?: array{is_on?: bool, markup_percent?: float|int|string, markup_min?: float|int|string}} $data
     */
    public static function saveAccount(array $data, ?string $id = null): CarrierAccount
    {
        $own = [];
        if (is_array($data['fleetops'] ?? null)) {
            $given                                             = $data['fleetops'];
            array_key_exists('is_on', $given) && $own['is_on'] = (bool) $given['is_on'];
            foreach (['markup_percent' => 1000.0, 'markup_min' => 100000000.0] as $key => $most) {
                if (!array_key_exists($key, $given)) {
                    continue;
                }
                $value = is_numeric($given[$key]) ? (float) $given[$key] : -1.0;
                if ($value < 0 || $value > $most) {
                    throw new \RuntimeException($key === 'markup_percent' ? 'The markup is a percentage from 0 to 1000.' : 'The least to add is an amount of 0 or more.');
                }
                $own[$key] = $key === 'markup_min' ? (int) round($value) : round($value, 2);
            }
        }
        unset($data['fleetops'], $data['modules']);
        if ($own) {
            $data['modules'] = [self::MODULE => $own];
            // switching it on for Fleet-Ops switches the account on: an account that is off is off everywhere
            ($own['is_on'] ?? false) && !array_key_exists('is_enabled', $data) && $data['is_enabled'] = true;
        }

        return Accounts::save($data, $id);
    }

    /** What the customer pays for a booking that costs this much with this account. Minor units. */
    public static function customerPrice(CarrierAccount $account, int $cost): int
    {
        $settings = self::settings($account);

        return $cost + max((int) round($cost * $settings['markup_percent'] / 100), $settings['markup_min']);
    }

    /* ── The request ──────────────────────────────────────────────────── */

    /**
     * An order as a carrier is asked about it.
     *
     * @throws \RuntimeException when the order has nowhere to collect from or to deliver to
     */
    public static function request(Order $order, ?string $reference = null, ?string $service = null): ShipmentRequest
    {
        $order->loadMissing(['payload.pickup', 'payload.dropoff', 'payload.waypoints', 'payload.entities']);
        $payload = $order->payload;
        $stops   = collect([$payload?->pickup])->merge($payload?->waypoints ?? [])->push($payload?->dropoff)->filter(fn ($stop) => $stop instanceof Place)->values();
        if ($stops->count() < 2) {
            throw new \RuntimeException('The order needs a place to collect from and a place to deliver to before a carrier can be asked.');
        }
        // a place without a phone number of its own: the pickup answers on the organization's, a drop-off on the customer's
        [$ours, $theirs] = self::phones($order);
        $addresses       = $stops->values()->map(fn (Place $place, int $at) => self::address($place, $at === 0 ? $ours : $theirs))->all();
        $missing         = collect($addresses)->search(fn (Address $address) => !$address->hasPoint() && !$address->line1);
        if ($missing !== false) {
            throw new \RuntimeException(($stops[$missing]->name ?: 'A stop') . ' has no address a carrier could find.');
        }
        $dropoffs = array_slice($addresses, 1);
        $ready    = $order->scheduled_at ? Carbon::parse($order->scheduled_at) : null;

        return new ShipmentRequest(
            reference: $reference ?? self::reference($order),
            number: (string) $order->public_id,
            from: $addresses[0],
            to: end($dropoffs),
            parcels: self::parcels($order),
            currency: strtoupper((string) (data_get($order, 'meta.currency') ?: data_get($order, 'company.currency') ?: 'USD')),
            shipOn: $ready,
            service: $service,
            readyFrom: $ready,
            readyUntil: $order->time_window_end ? Carbon::parse($order->time_window_end) : null,
            proof: $order->pod_required ? (in_array($order->pod_method, ['photo', 'signature'], true) ? $order->pod_method : 'signature') : null,
            note: $order->notes ? mb_substr((string) $order->notes, 0, 500) : null,
            stops: count($dropoffs) > 1 ? $dropoffs : [],
        );
    }

    /** The reference of the order's next booking: the same however often that booking is tried. */
    public static function reference(Order $order): string
    {
        $made = self::ready() ? CarrierBooking::withTrashed()->where('order_uuid', $order->uuid)->count() : 0;

        return 'FO-' . $order->public_id . '-' . ($made + 1);
    }

    /**
     * The numbers a driver calls when a place has none: the organization's (else its owner's) at the pickup, the
     * order's customer's at a drop-off.
     *
     * @return array{0: ?string, 1: ?string}
     */
    public static function phones(Order $order): array
    {
        $ours = $theirs = null;
        try {
            $company = $order->relationLoaded('company') && $order->company ? $order->company : ($order->company_uuid ? Company::where('uuid', $order->company_uuid)->first() : null);
            $ours    = $company?->phone ?: ($company?->owner_uuid ? User::where('uuid', $company->owner_uuid)->value('phone') : null);
            $theirs  = $order->customer?->phone;
        } catch (\Throwable) {
            // a customer of a kind that is no longer installed, or nobody to ask: the place's own number, or none
        }

        return [$ours ?: null, $theirs ?: null];
    }

    /**
     * Who a carrier's driver would call at each stop of the order, and where each number comes from: the place
     * itself, else the organization (its owner when it has none) at the pickup and the customer at a drop-off.
     * Shown beside the prices, so that a number a carrier refuses can be found and corrected.
     *
     * @return array<int, array{stop: string, name: ?string, phone: ?string, from: ?string}>
     */
    public static function contacts(Order $order): array
    {
        $order->loadMissing(['payload.pickup', 'payload.dropoff', 'payload.waypoints']);
        $payload         = $order->payload;
        $stops           = collect([$payload?->pickup])->merge($payload?->waypoints ?? [])->push($payload?->dropoff)->filter(fn ($stop) => $stop instanceof Place)->values();
        [$ours, $theirs] = self::phones($order);
        $last            = $stops->count() - 1;

        return $stops->map(function (Place $place, int $at) use ($ours, $theirs, $last) {
            $fallback = $at === 0 ? $ours : $theirs;

            return [
                'stop'  => $at === 0 ? 'Pickup' : ($at === $last ? 'Drop-off' : 'Stop ' . $at),
                'name'  => $place->name ?: ($place->street1 ?: null),
                'phone' => $place->phone ?: $fallback,
                'from'  => $place->phone ? 'place' : ($fallback ? ($at === 0 ? 'organization' : 'customer') : null),
            ];
        })->all();
    }

    public static function address(Place $place, ?string $phone = null): Address
    {
        $point = $place->location;
        // a place that is not saved yet keeps the point it was given beside the attribute
        if (!is_object($point) || !method_exists($point, 'getLat')) {
            $point = $place->geometries['location'] ?? null;
        }
        $lat   = is_object($point) && method_exists($point, 'getLat') ? (float) $point->getLat() : null;
        $lng   = is_object($point) && method_exists($point, 'getLng') ? (float) $point->getLng() : null;
        // a place nobody ever located sits at 0,0: that is not somewhere a courier can go
        $known = $lat !== null && $lng !== null && !($lat == 0.0 && $lng == 0.0);

        return new Address(
            name: $place->name ?: null,
            line1: $place->street1 ?: null,
            line2: $place->street2 ?: null,
            city: $place->city ?: null,
            state: $place->province ?: null,
            postcode: $place->postal_code ?: null,
            country: $place->country ? strtoupper((string) $place->country) : null,
            phone: $place->phone ?: $phone,
            lat: $known ? $lat : null,
            lng: $known ? $lng : null,
        );
    }

    /** @return Parcel[] the order's items; one unnamed parcel when it lists none */
    public static function parcels(Order $order): array
    {
        $entities = $order->payload?->entities ?? [];
        $parcels  = [];
        foreach ($entities as $entity) {
            $parcels[] = new Parcel(
                reference: (string) ($entity->public_id ?: $entity->uuid ?: 'item-' . (count($parcels) + 1)),
                weight: self::kilograms($entity),
                length: self::centimetres($entity, 'length'),
                width: self::centimetres($entity, 'width'),
                height: self::centimetres($entity, 'height'),
                value: is_numeric($entity->declared_value) ? (int) $entity->declared_value : null,
                description: $entity->name ?: ($entity->description ?: null),
            );
        }

        return $parcels ?: [new Parcel(reference: (string) $order->public_id)];
    }

    protected static function kilograms(Entity $entity): ?float
    {
        if (!is_numeric($entity->weight) || (float) $entity->weight <= 0) {
            return null;
        }
        $by = ['g' => 0.001, 'gram' => 0.001, 'grams' => 0.001, 'oz' => 0.0283495, 'lb' => 0.453592, 'lbs' => 0.453592, 'pound' => 0.453592, 'pounds' => 0.453592, 't' => 1000.0];

        return round((float) $entity->weight * ($by[strtolower((string) $entity->weight_unit)] ?? 1.0), 3);
    }

    protected static function centimetres(Entity $entity, string $side): ?float
    {
        if (!is_numeric($entity->{$side}) || (float) $entity->{$side} <= 0) {
            return null;
        }
        $by = ['mm' => 0.1, 'm' => 100.0, 'in' => 2.54, 'inch' => 2.54, 'inches' => 2.54, 'ft' => 30.48];

        return round((float) $entity->{$side} * ($by[strtolower((string) $entity->dimensions_unit)] ?? 1.0), 1);
    }

    /* ── Quotes ───────────────────────────────────────────────────────── */

    /**
     * What each account that is on for Fleet-Ops would charge for the order.
     *
     * An account that cannot take it is listed all the same, with the
     * reason, so nobody wonders why a carrier is missing.
     *
     * @return array<int, array{account: string, carrier: string, carrier_name: string, kind: ?string, logo: ?string, name: string, cannot: ?string, rates: array<int, array>}>
     */
    public static function quotes(Order $order): array
    {
        $request = self::request($order);
        $open    = self::open($order);
        $offers  = [];
        foreach (Accounts::usable(self::MODULE, Capability::BOOK) as $account) {
            $driver  = Accounts::driver($account);
            $profile = $driver->profile();
            $cannot  = $open ? 'The order is with ' . ($open->carrier_name ?: $open->carrier) . ' already.' : self::cannot($account, $profile, $request);
            $rates   = [];
            if (!$cannot) {
                try {
                    $rates            = array_values(array_filter($driver->rates(Accounts::context($account, $profile), $request), fn ($rate) => $rate instanceof Rate));
                    $rates || $cannot = "{$profile->name} has no service for this order.";
                } catch (CarrierException $refused) {
                    $cannot = $refused->getMessage();
                    $refused->kind === CarrierException::CREDENTIALS && Accounts::mark($account, 'failed', $refused->getMessage());
                } catch (\Throwable $failed) {
                    report($failed);
                    $cannot = "{$profile->name} did not answer. Try again in a moment.";
                }
            }
            $offers[] = [
                'account' => $account->public_id, 'carrier' => $profile->key, 'carrier_name' => $profile->name, 'kind' => $profile->kind, 'logo' => $profile->logo, 'name' => (string) $account->name,
                'cannot'  => $cannot,
                'rates'   => array_map(fn (Rate $rate) => self::offer($order, $account, $rate), $rates),
            ];
        }

        return $offers;
    }

    /**
     * An order that is still being written, for asking what it would cost before it exists: the places it names
     * and the items typed so far. It is never saved.
     *
     * @param array{customer?: ?string, pickup?: string|array|null, dropoff?: string|array|null, waypoints?: array<int, string|array>, entities?: array<int, array>, scheduled_at?: ?string, pod_required?: mixed, pod_method?: ?string, notes?: ?string} $draft places by uuid or public id, or as `{ name, street1, city, country, latitude, longitude, … }` when not saved yet
     */
    public static function draft(array $draft): Order
    {
        $ids    = array_values(array_filter(array_merge([$draft['pickup'] ?? null, $draft['dropoff'] ?? null], (array) ($draft['waypoints'] ?? [])), 'is_string'));
        $places = $ids ? Place::where('company_uuid', session('company'))->where(fn ($where) => $where->whereIn('uuid', $ids)->orWhereIn('public_id', $ids))->get() : collect();
        // a place by its id, or one that was picked on the map and is not saved yet, as its address and point
        $place = function ($given) use ($places) {
            if (is_string($given)) {
                return $places->first(fn (Place $place) => $place->uuid === $given || $place->public_id === $given);
            }
            if (!is_array($given)) {
                return null;
            }
            $typed = (new Place())->forceFill(array_intersect_key($given, array_flip(['name', 'street1', 'street2', 'city', 'province', 'postal_code', 'country', 'phone'])));
            if (is_numeric($given['latitude'] ?? null) && is_numeric($given['longitude'] ?? null)) {
                $typed->location = new Point((float) $given['latitude'], (float) $given['longitude']);
            }

            return $typed;
        };

        $payload = new Payload();
        $payload->setRelation('pickup', $place($draft['pickup'] ?? null));
        $payload->setRelation('dropoff', $place($draft['dropoff'] ?? null));
        $payload->setRelation('waypoints', collect((array) ($draft['waypoints'] ?? []))->map($place)->filter()->values());
        $payload->setRelation('entities', collect((array) ($draft['entities'] ?? []))->filter(fn ($entity) => is_array($entity))->map(fn (array $entity) => (new Entity())->forceFill(array_intersect_key($entity, array_flip(['name', 'description', 'weight', 'weight_unit', 'length', 'width', 'height', 'dimensions_unit', 'declared_value']))))->values());

        $order = new (static::$orders)();
        $order->forceFill(['company_uuid' => session('company'), 'public_id' => 'draft', 'scheduled_at' => $draft['scheduled_at'] ?? null, 'pod_required' => !empty($draft['pod_required']), 'pod_method' => $draft['pod_method'] ?? null, 'notes' => $draft['notes'] ?? null]);
        $order->setRelation('payload', $payload);
        $order->setRelation('company', null);
        // the customer chosen so far, for the number a driver calls at the drop-off
        $customer = is_string($draft['customer'] ?? null) ? $draft['customer'] : null;
        $found    = null;
        foreach ($customer ? [Contact::class, Vendor::class] : [] as $kind) {
            $found = $found ?? $kind::where('company_uuid', session('company'))->where(fn ($where) => $where->where('uuid', $customer)->orWhere('public_id', $customer))->first();
        }
        $order->setRelation('customer', $found);

        return $order;
    }

    /** Why an account cannot take a request, or null when it can be asked. The carrier's own limits come back from the carrier. */
    public static function cannot(CarrierAccount $account, CarrierProfile $profile, ShipmentRequest $request): ?string
    {
        if ($account->status === 'failed') {
            return "{$profile->name} refused this account’s keys. Enter new ones on the Carriers page.";
        }
        if (!$profile->can(Capability::RATES)) {
            return "{$profile->name} gives no price before booking.";
        }
        $dropoffs = count($request->dropoffs());
        if ($dropoffs > 1 && !$profile->can(Capability::MULTI_STOP)) {
            return "{$profile->name} takes one drop-off; this order has {$dropoffs}.";
        }
        if ($profile->isCourier() && (!$request->from->hasPoint() || collect($request->dropoffs())->contains(fn (Address $stop) => !$stop->hasPoint()))) {
            return "{$profile->name} needs every stop placed on the map.";
        }
        if ($request->from->country && !$profile->serves($request->from->country)) {
            return "{$profile->name} does not collect in {$request->from->country}.";
        }

        return null;
    }

    /** A rate as the browser gets it: with what the customer would pay, and signed so that it comes back as it was given. */
    public static function offer(Order $order, CarrierAccount $account, Rate $rate): array
    {
        $price = self::customerPrice($account, $rate->amount);

        return $rate->toArray() + [
            'customer_price' => $price,
            'margin'         => $price - $rate->amount,
            'signature'      => self::sign($order, $account, $rate),
        ];
    }

    public static function sign(Order $order, CarrierAccount $account, Rate $rate): string
    {
        return hash_hmac('sha256', implode('|', [$order->uuid, $account->uuid, $rate->service, $rate->amount, $rate->currency, (string) $rate->id]), (string) config('app.key', 'fleetops'));
    }

    /* ── Booking ──────────────────────────────────────────────────────── */

    /** The order's open booking, if it is with a carrier now. */
    public static function open(Order $order): ?CarrierBooking
    {
        return self::ready() ? CarrierBooking::where('order_uuid', $order->uuid)->whereNull('closed_at')->where('status', '!=', CarrierBooking::PROPOSED)->latest('id')->first() : null;
    }

    /**
     * Sends the order to a carrier at a rate it quoted.
     *
     * The booking is written down before the carrier is asked, so that a
     * request nobody answered is still known here: it stays `unanswered`
     * and is looked up at the carrier, never sent again.
     *
     * @param array  $offer a rate as {@see self::offer()} gave it
     * @param string $by    {@see CarrierBooking::BY_PERSON} or {@see CarrierBooking::BY_RULE}
     *
     * @throws \RuntimeException with words for the dispatcher when the order cannot go, or the carrier said no
     */
    public static function book(Order $order, string $accountId, array $offer, string $by = CarrierBooking::BY_PERSON): CarrierBooking
    {
        if (!self::ready()) {
            throw new \RuntimeException('The carrier tables are not there yet. An administrator has to run the migrations first.');
        }
        if ($open = self::open($order)) {
            throw new \RuntimeException('The order is with ' . ($open->carrier_name ?: $open->carrier) . ' already. Cancel that booking first.');
        }
        if (in_array($order->status, ['completed', 'canceled'], true)) {
            throw new \RuntimeException("The order is {$order->status}. It cannot be sent to a carrier.");
        }
        $account = Accounts::find($accountId);
        $driver  = Accounts::driver($account);
        $profile = $driver->profile();
        if (!$account->isOnFor(self::MODULE) || !$profile->can(Capability::BOOK)) {
            throw new \RuntimeException("{$account->name} is not switched on for Fleet-Ops.");
        }
        if (!isset($offer['service'], $offer['amount'], $offer['currency'])) {
            throw new \RuntimeException('Pick one of the carrier’s prices first.');
        }
        $rate = Rate::fromArray($offer);
        if (!hash_equals(self::sign($order, $account, $rate), (string) ($offer['signature'] ?? ''))) {
            throw new \RuntimeException('That price is not one the carrier gave for this order. Ask for prices again.');
        }
        $request = self::request($order, null, $rate->service);
        // somebody decided: a rule's proposal for the order is overtaken
        CarrierBooking::where('order_uuid', $order->uuid)->where('status', CarrierBooking::PROPOSED)->whereNull('closed_at')->update(['status' => CarrierBooking::SKIPPED, 'closed_at' => now()]);
        $booking = CarrierBooking::create([
            'company_uuid'      => $order->company_uuid, 'order_uuid' => $order->uuid, 'carrier_account_uuid' => $account->uuid, 'carrier' => $profile->key, 'carrier_name' => $profile->name,
            'request_reference' => $request->reference, 'service' => $rate->service, 'service_name' => $rate->serviceName, 'status' => CarrierBooking::UNANSWERED,
            'cost'              => $rate->amount, 'customer_price' => self::customerPrice($account, $rate->amount), 'currency' => $rate->currency,
            'booked_by'         => $by === CarrierBooking::BY_RULE ? CarrierBooking::BY_RULE : CarrierBooking::BY_PERSON, 'booked_by_uuid' => $by === CarrierBooking::BY_RULE ? null : session('user'),
            'arrives_at'        => self::moment($rate->arrivesAt), 'status_at' => now(), 'meta' => ['promised_at' => $rate->arrivesAt?->toIso8601String(), 'rate' => $rate->toArray()],
        ]);
        try {
            $answer = $driver->book(Accounts::context($account, $profile), $request, $rate);
        } catch (CarrierException $refused) {
            if ($refused->isRetriable()) {
                return self::unanswered($booking, $refused->getMessage());
            }
            // the carrier said no: nothing exists there, so nothing is kept here
            $booking->forceDelete();
            $refused->kind === CarrierException::CREDENTIALS && Accounts::mark($account, 'failed', $refused->getMessage());
            throw new \RuntimeException($refused->getMessage(), 0, $refused);
        } catch (\Throwable $failed) {
            report($failed);

            return self::unanswered($booking, "{$profile->name} did not answer.");
        }

        return self::booked($order, $account, $booking, $answer);
    }

    /**
     * Sends the order to an account's service at today's price: for an order that was quoted before it existed,
     * and for a rule. The carrier is asked again, and the order only goes when the price is not above what was
     * seen; otherwise the new price comes back in the refusal, to be shown and asked about once.
     *
     * @param ?int $seen the price somebody saw, in minor units; null: whatever it costs now
     *
     * @throws CarrierPriceChanged when it costs more than was seen
     * @throws \RuntimeException   as {@see self::book()}
     */
    public static function bookService(Order $order, string $accountId, string $service, ?int $seen = null, string $by = CarrierBooking::BY_PERSON): CarrierBooking
    {
        $account = Accounts::find($accountId);
        $offer   = collect(self::quotes($order))->firstWhere('account', $account->public_id);
        if (!$offer) {
            throw new \RuntimeException("{$account->name} is not switched on for Fleet-Ops.");
        }
        if ($offer['cannot']) {
            throw new \RuntimeException($offer['cannot']);
        }
        $rate = collect($offer['rates'])->firstWhere('service', $service);
        if (!$rate) {
            throw new \RuntimeException("{$offer['carrier_name']} no longer offers that service for this order. Ask for prices again.");
        }
        if ($seen !== null && $rate['amount'] > $seen) {
            throw new CarrierPriceChanged($offer['carrier_name'], $seen, $offer + ['rates' => [$rate]]);
        }

        return self::book($order, $account->public_id, $rate, $by);
    }

    protected static function unanswered(CarrierBooking $booking, string $note): CarrierBooking
    {
        $booking->forceFill(['status_note' => mb_substr($note, 0, 500), 'checked_at' => now()])->save();

        return $booking;
    }

    /** The carrier took it: the answer goes on the booking, the order is out, and the customer's price follows the carrier's. */
    protected static function booked(Order $order, CarrierAccount $account, CarrierBooking $booking, Booking $answer): CarrierBooking
    {
        $cost = $answer->amount ?? $booking->cost;
        $booking->forceFill([
            'reference'      => $answer->reference, 'tracking_number' => $answer->trackingNumber, 'tracking_url' => $answer->trackingUrl,
            'status'         => TrackingStatus::isKnown($answer->status) ? $answer->status : TrackingStatus::PENDING, 'status_note' => null, 'status_at' => now(), 'checked_at' => now(),
            'cost'           => $cost, 'customer_price' => self::customerPrice($account, (int) $cost), 'currency' => $answer->currency ?? $booking->currency,
            'service'        => $answer->service ?? $booking->service, 'driver' => $answer->driver, 'arrives_at' => self::moment($answer->arrivesAt) ?? $booking->arrives_at,
            'meta'           => array_merge((array) $booking->meta, ['carrier' => $answer->meta]),
        ])->save();
        self::close($booking);

        // who has it goes on the order itself, so that a list of orders can say so without asking per order
        $with = ['key' => $booking->carrier, 'name' => $booking->carrier_name, 'booking' => $booking->public_id];
        $order->forceFill(['dispatched' => true, 'dispatched_at' => now(), 'status' => 'dispatched', 'meta' => array_merge((array) $order->meta, ['carrier' => $with])])->saveQuietly();
        self::note($order, 'carrier_booked', "Sent to {$booking->carrier_name}", trim(($booking->service_name ?: '') . ' · ' . $booking->reference, ' ·'));
        try {
            self::price($order, $booking);
        } catch (\Throwable $failed) {
            // the booking stands whatever happens to the price: it is on the booking, and can be set by hand
            report($failed);
        }

        return $booking;
    }

    /**
     * The order's Service Quote becomes the booking's price for the customer: the carrier's price and the markup,
     * as two lines. An order that was priced already keeps its price: the customer was told that one.
     */
    public static function price(Order $order, CarrierBooking $booking): ?ServiceQuote
    {
        if ($order->purchase_rate_uuid || $booking->customer_price === null) {
            return null;
        }
        $quote = ServiceQuote::create([
            'company_uuid' => $order->company_uuid, 'payload_uuid' => $order->payload_uuid, 'amount' => $booking->customer_price, 'currency' => $booking->currency,
            'meta'         => ['carrier' => $booking->carrier, 'carrier_booking' => $booking->public_id],
        ]);
        $lines = [['Courier delivery · ' . $booking->carrier_name, 'CARRIER', (int) $booking->cost], ['Service fee', 'MARKUP', (int) $booking->customer_price - (int) $booking->cost]];
        foreach ($lines as [$details, $code, $amount]) {
            $amount > 0 && ServiceQuoteItem::create(['service_quote_uuid' => $quote->uuid, 'amount' => $amount, 'currency' => $booking->currency, 'details' => $details, 'code' => $code]);
        }
        $order->purchaseServiceQuote($quote, ['carrier_booking' => $booking->public_id]);

        return $quote;
    }

    /* ── Following ────────────────────────────────────────────────────── */

    /** The booking as a driver is handed it back. */
    public static function handle(CarrierBooking $booking): Booking
    {
        return new Booking(
            reference: (string) $booking->reference,
            trackingNumber: $booking->tracking_number,
            trackingUrl: $booking->tracking_url,
            amount: $booking->cost,
            currency: $booking->currency,
            service: $booking->service,
            arrivesAt: $booking->arrives_at,
            status: TrackingStatus::isKnown($booking->status) ? $booking->status : TrackingStatus::PENDING,
            driver: $booking->driver,
            meta: (array) data_get($booking->meta, 'carrier', []),
        );
    }

    /**
     * Asks the carrier where a booking stands. For one nobody answered, asks
     * first whether it exists: it is taken up if it does, and given up once
     * the carrier has had time to know.
     */
    public static function refresh(CarrierBooking $booking): CarrierBooking
    {
        if (!$booking->isOpen() || !($account = $booking->account) || $account->trashed()) {
            return $booking;
        }
        $driver  = Accounts::driver($account);
        $context = Accounts::context($account);
        try {
            if ($booking->isUnanswered()) {
                $found = $driver->find($context, (string) $booking->request_reference);
                if ($found) {
                    return self::booked(self::order($booking), $account, $booking, $found);
                }
                if ($booking->created_at && $booking->created_at->lt(now()->subMinutes(self::UNANSWERED_MINUTES))) {
                    $booking->forceFill(['status' => TrackingStatus::CANCELLED, 'status_note' => "{$booking->carrier_name} never took the booking. Nothing was charged.", 'status_at' => now()])->save();
                    self::close($booking);
                    self::released($booking);
                }
                $booking->forceFill(['checked_at' => now()])->save();

                return $booking;
            }
            if ($driver->profile()->can(Capability::TRACK)) {
                self::apply($booking, $driver->track($context, self::handle($booking)));
            }
        } catch (CarrierException $refused) {
            $refused->kind === CarrierException::CREDENTIALS && Accounts::mark($account, 'failed', $refused->getMessage());
            $booking->forceFill(['status_note' => mb_substr($refused->getMessage(), 0, 500)])->save();
        } catch (\Throwable $failed) {
            report($failed);
        }
        $booking->forceFill(['checked_at' => now()])->save();

        return $booking;
    }

    /**
     * A carrier told Fleetbase about one of its bookings ({@see \Fleetbase\Carriers\Webhooks}).
     *
     * @return bool whether the booking is one of Fleet-Ops'
     */
    public static function heard(string $carrier, string $companyUuid, Tracking $update): bool
    {
        if (!self::ready() || !$update->reference) {
            return false;
        }
        $booking = CarrierBooking::where('company_uuid', $companyUuid)->where('carrier', $carrier)->where('reference', $update->reference)->latest('id')->first();
        if (!$booking) {
            return false;
        }
        self::apply($booking, $update);

        return true;
    }

    /**
     * Takes what the carrier says onto the booking and the order.
     *
     * Events are kept once, in the order they happened. A status is only
     * taken when it is not older than the one the booking has, so calls
     * that arrive out of order do no harm, and nothing changes a booking
     * that is over except the carrier replacing it by another.
     */
    public static function apply(CarrierBooking $booking, Tracking $update): CarrierBooking
    {
        $replaced = $update->newReference && $update->newReference !== $booking->reference;
        if (!$booking->isOpen() && !$replaced) {
            return $booking;
        }
        $order  = self::order($booking);
        $kept   = collect((array) $booking->events);
        $newest = null;
        foreach (collect($update->events)->filter(fn ($event) => $event instanceof TrackingEvent)->sortBy(fn (TrackingEvent $event) => $event->occurredAt->getTimestamp()) as $event) {
            $key    = $event->id ?: sha1($event->status . '|' . $event->occurredAt->toIso8601String() . '|' . $event->description);
            $newest = $newest && $newest->gt($event->occurredAt) ? $newest : $event->occurredAt;
            if ($kept->contains('key', $key)) {
                continue;
            }
            $kept->push(['key' => $key, 'status' => $event->status, 'description' => $event->description, 'at' => $event->occurredAt->toIso8601String(), 'location' => $event->location]);
            self::note($order, 'carrier_' . $event->status, "{$booking->carrier_name}: {$event->description}", $event->location);
        }
        $at    = $newest ?? now();
        $was   = $booking->status;
        $fresh = !$booking->status_at || !$at->lt($booking->status_at) || $replaced;
        $fill  = ['events' => $kept->sortBy('at')->values()->all()];
        if ($replaced) {
            $fill += ['reference' => $update->newReference, 'closed_at' => null];
            self::note($order, 'carrier_replaced', "{$booking->carrier_name} moved the booking to a new reference", $update->newReference);
        }
        if ($fresh) {
            $fill += ['status' => $update->status, 'status_at' => self::moment($at), 'status_note' => null];
        }
        $update->arrivesAt && $fill['arrives_at']           = self::moment($update->arrivesAt);
        $update->driver && $fill['driver']                  = array_merge((array) $booking->driver, array_filter($update->driver, fn ($value) => $value !== null));
        $update->trackingUrl && $fill['tracking_url']       = $update->trackingUrl;
        $update->trackingNumber && $fill['tracking_number'] = $update->trackingNumber;
        if ($update->position && isset($update->position['lat'], $update->position['lng'])) {
            $seen             = $update->position['at'] ?? null;
            $fill['position'] = ['lat' => (float) $update->position['lat'], 'lng' => (float) $update->position['lng'], 'heading' => $update->position['heading'] ?? null, 'at' => ($seen instanceof Carbon ? $seen : now())->toIso8601String()];
        }
        if ($update->amount !== null && $update->amount !== $booking->cost) {
            $fill['cost'] = $update->amount;
            self::note($order, 'carrier_price', "{$booking->carrier_name} changed its price", ($update->currency ?? $booking->currency) . ' ' . number_format($update->amount / 100, 2));
        }
        if ($update->proof) {
            $fill['meta'] = array_merge((array) $booking->meta, ['proof' => $update->proof]);
        }
        $booking->forceFill($fill)->save();
        self::close($booking);

        if ($booking->status !== $was) {
            self::moved($order, $booking, $was);
        }

        return $booking;
    }

    /** The booking's status changed: the order follows. */
    protected static function moved(?Order $order, CarrierBooking $booking, ?string $was): void
    {
        if (!$order) {
            return;
        }
        if ($booking->status === TrackingStatus::DELIVERED) {
            try {
                $order->complete();
            } catch (\Throwable $failed) {
                report($failed);
            }
        } elseif (in_array($booking->status, [TrackingStatus::CANCELLED, TrackingStatus::RETURNED], true)) {
            self::released($booking, $order);
        } elseif (in_array($booking->status, [TrackingStatus::IN_TRANSIT, TrackingStatus::OUT_FOR_DELIVERY], true) && !in_array($was, [TrackingStatus::IN_TRANSIT, TrackingStatus::OUT_FOR_DELIVERY], true)) {
            $order->forceFill(['started' => true, 'started_at' => $order->started_at ?? now(), 'status' => 'started'])->saveQuietly();
        }
    }

    /** The carrier let go of the order: it is nobody's again, and a dispatcher or a rule has to place it. */
    protected static function released(CarrierBooking $booking, ?Order $order = null): void
    {
        $order ??= self::order($booking);
        if (!$order || in_array($order->status, ['completed', 'canceled'], true)) {
            return;
        }
        $order->forceFill(['dispatched' => false, 'dispatched_at' => null, 'started' => false, 'started_at' => null, 'status' => 'created', 'meta' => array_diff_key((array) $order->meta, ['carrier' => true])])->saveQuietly();
        self::note($order, 'carrier_released', "{$booking->carrier_name} no longer has this order", $booking->status_note ?: 'It needs a driver or another carrier.');
    }

    /** Stamps a booking that is over. */
    protected static function close(CarrierBooking $booking): void
    {
        if ($booking->closed_at === null && TrackingStatus::isFinal($booking->status)) {
            $booking->forceFill(['closed_at' => now()])->save();
        }
    }

    /* ── Calling it off ───────────────────────────────────────────────── */

    /**
     * Cancels a booking at the carrier. The order stays, and is nobody's again.
     *
     * @throws \RuntimeException with the carrier's words when it will not cancel
     */
    public static function cancel(CarrierBooking $booking, ?string $reason = null, bool $release = true): CarrierBooking
    {
        if (!$booking->isOpen()) {
            return $booking;
        }
        $account = $booking->account;
        if ($booking->isUnanswered()) {
            $booking = self::refresh($booking);
            if (!$booking->isOpen()) {
                return $booking;
            }
            if ($booking->isUnanswered()) {
                throw new \RuntimeException("{$booking->carrier_name} has not said whether it took the booking. It can be cancelled once it answers.");
            }
        }
        if (!$account || $account->trashed()) {
            throw new \RuntimeException("The account this was booked with was removed. Cancel it with {$booking->carrier_name} directly.");
        }
        $driver = Accounts::driver($account);
        if (!$driver->profile()->can(Capability::CANCEL)) {
            throw new \RuntimeException("{$booking->carrier_name} does not take cancellations here. Cancel it with them directly.");
        }
        try {
            $driver->cancel(Accounts::context($account), self::handle($booking));
        } catch (CarrierException $refused) {
            throw new \RuntimeException($refused->getMessage(), 0, $refused);
        }
        $booking->forceFill(['status' => TrackingStatus::CANCELLED, 'status_note' => $reason ? mb_substr($reason, 0, 500) : 'Cancelled from Fleet-Ops.', 'status_at' => now(), 'meta' => array_merge((array) $booking->meta, ['cancelled_here' => true])])->save();
        self::close($booking);
        $release && self::released($booking);

        return $booking;
    }

    /**
     * The order itself was cancelled or deleted: its booking goes with it.
     * A carrier that will not cancel is not a reason to keep the order; what
     * it said stays on the booking for somebody to act on.
     */
    public static function orderEnded(Order $order): void
    {
        try {
            if (!($booking = self::open($order))) {
                return;
            }
        } catch (\Throwable $failed) {
            report($failed);

            return;
        }
        try {
            self::cancel($booking, 'The order was cancelled.', false);
        } catch (\Throwable $refused) {
            $booking->forceFill(['status_note' => mb_substr('Not cancelled with the carrier: ' . $refused->getMessage(), 0, 500)])->save();
        }
    }

    /* ── Reading ──────────────────────────────────────────────────────── */

    /** A carrier's time as the database keeps it: the same moment, on the application's clock. */
    protected static function moment(?\DateTimeInterface $at): ?Carbon
    {
        return $at ? Carbon::instance($at)->setTimezone((string) config('app.timezone', 'UTC')) : null;
    }

    protected static function order(CarrierBooking $booking): ?Order
    {
        return (static::$orders)::withoutGlobalScopes()->where('uuid', $booking->order_uuid)->first();
    }

    /** One line in the order's activity. It tells what happened and leaves the order's own status alone. */
    protected static function note(?Order $order, string $code, string $status, ?string $details = null): void
    {
        if (!$order || !$order->tracking_number_uuid) {
            return;
        }
        try {
            $order->insertActivity(new Activity(['code' => $code, 'status' => $status, 'details' => (string) $details]), $order->getLastLocation());
        } catch (\Throwable $failed) {
            // a line that could not be written must not undo what the carrier did
            report($failed);
        }
    }

    /** A booking as the browser gets it. */
    public static function present(CarrierBooking $booking): array
    {
        return [
            'id'             => $booking->public_id, 'uuid' => $booking->uuid, 'order_uuid' => $booking->order_uuid, 'account' => $booking->account?->public_id, 'account_name' => $booking->account?->name,
            'carrier'        => $booking->carrier, 'carrier_name' => $booking->carrier_name, 'logo' => Carriers::get($booking->carrier)?->profile()->logo,
            'reference'      => $booking->reference, 'tracking_number' => $booking->tracking_number, 'tracking_url' => $booking->tracking_url, 'service' => $booking->service, 'service_name' => $booking->service_name,
            'status'         => $booking->status, 'status_note' => $booking->status_note, 'is_open' => $booking->isOpen(), 'is_proposal' => $booking->isProposal(), 'can_cancel' => $booking->isOpen() && (bool) Carriers::get($booking->carrier)?->profile()->can(Capability::CANCEL),
            'cost'           => $booking->cost, 'customer_price' => $booking->customer_price, 'margin' => $booking->margin(), 'currency' => $booking->currency,
            'booked_by'      => $booking->booked_by, 'booked_by_uuid' => $booking->booked_by_uuid, 'driver' => $booking->driver, 'position' => $booking->position, 'events' => array_values((array) $booking->events),
            'arrives_at'     => $booking->arrives_at?->toIso8601String(), 'promised_at' => data_get($booking->meta, 'promised_at'), 'proof' => data_get($booking->meta, 'proof'),
            'status_at'      => $booking->status_at?->toIso8601String(), 'checked_at' => $booking->checked_at?->toIso8601String(), 'closed_at' => $booking->closed_at?->toIso8601String(), 'created_at' => $booking->created_at?->toIso8601String(),
        ];
    }

    /** Every booking an order has had, the newest first. */
    public static function ofOrder(Order $order): Collection
    {
        return self::ready() ? CarrierBooking::with('account')->where('order_uuid', $order->uuid)->latest('id')->get() : collect();
    }

    /**
     * The organization's bookings, the newest first, and what they add up to.
     *
     * @param array{days?: int|string, carrier?: ?string, status?: ?string, query?: ?string, limit?: int|string} $filters
     */
    public static function bookings(array $filters = []): array
    {
        if (!self::ready()) {
            return ['bookings' => [], 'summary' => self::summary(collect(), collect()), 'is_ready' => false];
        }
        $company = (string) session('company');
        $days    = max(1, min(366, (int) ($filters['days'] ?? 1)));
        $since   = $days === 1 ? now()->startOfDay() : now()->subDays($days)->startOfDay();
        $all     = CarrierBooking::with('account')->where('company_uuid', $company)->where('created_at', '>=', $since)->latest('id')->limit(2000)->get();
        $orders  = Order::withoutGlobalScopes()->whereIn('uuid', $all->pluck('order_uuid')->unique()->all())->get(['uuid', 'public_id'])->keyBy('uuid');
        $shown   = $all
            ->when($filters['carrier'] ?? null, fn ($rows, $carrier) => $rows->where('carrier', $carrier))
            ->when($filters['status'] ?? null, fn ($rows, $status) => $status === 'open' ? $rows->filter->isOpen() : $rows->where('status', $status))
            ->when(trim((string) ($filters['query'] ?? '')), function ($rows, $query) use ($orders) {
                $query = mb_strtolower($query);

                return $rows->filter(fn (CarrierBooking $booking) => str_contains(mb_strtolower((string) $booking->reference . ' ' . $booking->tracking_number . ' ' . data_get($orders->get($booking->order_uuid), 'public_id')), $query));
            })
            ->take(max(1, min(500, (int) ($filters['limit'] ?? 200))));
        $month = CarrierBooking::where('company_uuid', $company)->where('created_at', '>=', now()->subDays(30))->where('status', TrackingStatus::DELIVERED)->get(['carrier', 'carrier_name', 'meta', 'closed_at', 'status']);

        return [
            'bookings' => $shown->map(fn (CarrierBooking $booking) => self::present($booking) + ['order' => data_get($orders->get($booking->order_uuid), 'public_id')])->values()->all(),
            'summary'  => self::summary($all, $month),
            'is_ready' => true,
        ];
    }

    /** @param Collection<int, CarrierBooking> $period  @param Collection<int, CarrierBooking> $delivered the last 30 days' delivered bookings */
    public static function summary(Collection $period, Collection $delivered): array
    {
        $paid    = $period->filter(fn (CarrierBooking $booking) => $booking->reference && $booking->status !== TrackingStatus::CANCELLED);
        $onTime  = fn (Collection $rows) => ($timed = $rows->filter(fn (CarrierBooking $booking) => data_get($booking->meta, 'promised_at') && $booking->closed_at))->count()
            ? (int) round(100 * $timed->filter(fn (CarrierBooking $booking) => !$booking->closed_at->gt(Carbon::parse(data_get($booking->meta, 'promised_at'))->addMinutes(5)))->count() / $timed->count())
            : null;

        return [
            'out_now'    => $period->filter->isOpen()->count(),
            'waiting'    => $period->filter->isProposal()->count(),
            'finding'    => $period->filter(fn (CarrierBooking $booking) => $booking->isOpen() && in_array($booking->status, [TrackingStatus::PENDING, CarrierBooking::UNANSWERED], true))->count(),
            'spent'      => (int) $paid->sum('cost'),
            'charged'    => (int) $paid->sum('customer_price'),
            'margin'     => (int) $paid->sum(fn (CarrierBooking $booking) => (int) $booking->margin()),
            'currency'   => $paid->first()?->currency ?? $period->first()?->currency,
            // by the carriers: the ones somebody here called off are not their doing
            'cancelled'  => $period->where('status', TrackingStatus::CANCELLED)->filter(fn (CarrierBooking $booking) => $booking->reference && !data_get($booking->meta, 'cancelled_here'))->count(),
            'on_time'    => $onTime($delivered),
            'by_carrier' => $delivered->groupBy('carrier')->map(fn (Collection $rows, $carrier) => ['carrier' => $carrier, 'carrier_name' => $rows->first()->carrier_name, 'delivered' => $rows->count(), 'on_time' => $onTime($rows)])->values()->all(),
        ];
    }
}
