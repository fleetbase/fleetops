<?php

namespace Fleetbase\FleetOps\Http\Controllers\Api\v1;

use Fleetbase\FleetOps\Models\Contact;
use Fleetbase\FleetOps\Models\Vendor;
use Fleetbase\FleetOps\Support\DriverOrders;
use Fleetbase\FleetOps\Support\DriverToken;
use Fleetbase\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * GET /v1/navigator/customers/search?query=&limit= — customers a driver may name on a new
 * order of their own (allowDriverCreateOrders), for the order or for one of its waypoints.
 *
 * The organisation's contacts search (`GET contacts`) is closed to drivers. This one answers
 * only what the driver needs to pick a customer: an id, a name, a phone, an email and its
 * kind (`contact`, with the contact's own `type`, or `vendor`), of the organisation's
 * contacts of any type (not a driver's own record) and its vendors: an order's or a
 * waypoint's customer may be either.
 *
 *   - With a query (2 to 120 characters): contacts and vendors whose name, phone or email
 *     contains it, by name.
 *   - With a shorter one, or none: the driver's own recent customers, those of the orders
 *     they created or were given (and of those orders' waypoints), most recent first. An
 *     API key has no "own" customers and gets none.
 *
 * Open to a driver's own token only when the organisation lets drivers create orders
 * (RestrictDriverToken: `driver-creates-orders`, the same 403 `driver_create_not_allowed`
 * as a create), and to API keys.
 */
class NavigatorCustomerController extends Controller
{
    public const LIMIT     = 8;
    public const MAX_LIMIT = 20;

    /** How many of the driver's latest orders their recent customers are taken from. */
    public const RECENT_ORDERS = 100;

    public function search(Request $request)
    {
        $companyUuid = session('company');
        if (!$companyUuid) {
            return response()->apiError('No organisation.', 401);
        }

        $driver = DriverToken::driver($request);
        // RestrictDriverToken has refused already; this keeps the rule when the route is reached another way.
        if ($driver && ($refusal = DriverOrders::notAllowed($driver))) {
            return $refusal;
        }

        $query = mb_substr(trim((string) $request->input('query', '')), 0, 120);
        $limit = max(1, min(static::MAX_LIMIT, (int) $request->input('limit', static::LIMIT)));

        $customers = mb_strlen($query) >= 2
            ? $this->matching($companyUuid, $query, $limit)
            : ($driver ? $this->recentOf($driver, $limit) : collect());

        return response()->json(['data' => $customers->map(fn (Model $customer) => static::row($customer))->values()]);
    }

    /** The organisation's contacts and vendors whose name, phone or email contains the query, by name. */
    protected function matching(string $companyUuid, string $query, int $limit)
    {
        $like    = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower($query)) . '%';
        $matches = fn (string $table) => function (Builder $q) use ($table, $like) {
            $q->whereRaw("LOWER({$table}.name) LIKE ?", [$like])
                ->orWhereRaw("LOWER({$table}.phone) LIKE ?", [$like])
                ->orWhereRaw("LOWER({$table}.email) LIKE ?", [$like]);
        };

        $contacts = static::contacts($companyUuid)->where($matches('contacts'))->orderBy('contacts.name')->limit($limit)->get();
        $vendors  = static::vendors($companyUuid)->where($matches('vendors'))->orderBy('vendors.name')->limit($limit)->get();

        return $contacts->concat($vendors)
            ->sortBy(fn (Model $customer) => mb_strtolower((string) $customer->name))
            ->take($limit)
            ->values();
    }

    /**
     * The customers (contacts or vendors) of the driver's latest orders (created by them in
     * the app, or assigned to them) and of those orders' waypoints, most recent first.
     */
    protected function recentOf($driver, int $limit)
    {
        $orders = DB::table('orders')
            ->where('company_uuid', $driver->company_uuid)
            ->whereNull('deleted_at')
            ->where(fn ($q) => $q->where('driver_assigned_uuid', $driver->uuid)->orWhere('meta->created_by_driver', $driver->public_id))
            ->orderByDesc('created_at')
            ->limit(static::RECENT_ORDERS)
            ->get(['uuid', 'payload_uuid', 'customer_uuid', 'customer_type']);
        if ($orders->isEmpty()) {
            return collect();
        }

        $byPayload = DB::table('waypoints')
            ->whereIn('payload_uuid', $orders->pluck('payload_uuid')->filter()->unique()->values())
            ->whereNull('deleted_at')
            ->whereNotNull('customer_uuid')
            ->where(fn ($q) => $q->where('customer_type', 'like', '%Contact%')->orWhere('customer_type', 'like', '%Vendor%'))
            ->orderBy('order')
            ->get(['payload_uuid', 'customer_uuid', 'customer_type'])
            ->groupBy('payload_uuid');

        // uuid => 'contact' | 'vendor', in the order first seen.
        $seen = [];
        $note = function ($uuid, $type) use (&$seen) {
            $kind = static::kindOf($type);
            if ($uuid && $kind && !isset($seen[$uuid])) {
                $seen[$uuid] = $kind;
            }
        };
        foreach ($orders as $order) {
            $note($order->customer_uuid, $order->customer_type);
            foreach ($byPayload->get($order->payload_uuid, []) as $waypoint) {
                $note($waypoint->customer_uuid, $waypoint->customer_type);
            }
        }
        if (!$seen) {
            return collect();
        }

        $kinds    = collect($seen);
        $contacts = static::contacts($driver->company_uuid)->whereIn('contacts.uuid', $kinds->filter(fn ($k) => $k === 'contact')->keys()->all())->get()->keyBy('uuid');
        $vendors  = static::vendors($driver->company_uuid)->whereIn('vendors.uuid', $kinds->filter(fn ($k) => $k === 'vendor')->keys()->all())->get()->keyBy('uuid');

        return $kinds->map(fn ($kind, $uuid) => $kind === 'vendor' ? $vendors->get($uuid) : $contacts->get($uuid))
            ->filter()
            ->take($limit)
            ->values();
    }

    /** 'contact' or 'vendor' from a stored customer_type (any spelling of the class), else null. */
    protected static function kindOf(?string $type): ?string
    {
        $type = strtolower((string) $type);

        return match (true) {
            str_contains($type, 'contact') => 'contact',
            str_contains($type, 'vendor')  => 'vendor',
            default                        => null,
        };
    }

    /** The organisation's contacts a driver may pick (any type, not a driver's own record). */
    protected static function contacts(string $companyUuid): Builder
    {
        return DriverOrders::pickableContacts($companyUuid)
            ->select(['contacts.uuid', 'contacts.public_id', 'contacts.name', 'contacts.phone', 'contacts.email', 'contacts.type']);
    }

    /** The organisation's vendors, not deleted. */
    protected static function vendors(string $companyUuid): Builder
    {
        return DriverOrders::pickableVendors($companyUuid)
            ->select(['vendors.uuid', 'vendors.public_id', 'vendors.name', 'vendors.phone', 'vendors.email']);
    }

    /** Only what a driver needs to pick a customer. */
    protected static function row(Model $customer): array
    {
        $row = [
            'id'    => $customer->public_id,
            'name'  => $customer->name,
            'phone' => $customer->phone ?: null,
            'email' => $customer->email ?: null,
            'kind'  => $customer instanceof Vendor ? 'vendor' : 'contact',
        ];
        if ($customer instanceof Contact) {
            $row['type'] = $customer->type ?: null;
        }

        return $row;
    }
}
