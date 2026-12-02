<?php

namespace Fleetbase\FleetOps\Http\Controllers\Api\v1;

use Fleetbase\FleetOps\Models\Contact;
use Fleetbase\FleetOps\Support\DriverOrders;
use Fleetbase\FleetOps\Support\DriverToken;
use Fleetbase\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * GET /v1/navigator/customers/search?query=&limit= — customers a driver may name on a new
 * order of their own (allowDriverCreateOrders), for the order or for one of its waypoints.
 *
 * The organisation's contacts search (`GET contacts`) is closed to drivers. This one answers
 * only what the driver needs to pick a customer: an id, a name, a phone and an email, and
 * only of the organisation's contacts of type `customer`.
 *
 *   - With a query (2 to 120 characters): customers whose name, phone or email contains it.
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

        $contacts = mb_strlen($query) >= 2
            ? $this->matching($companyUuid, $query, $limit)
            : ($driver ? $this->recentOf($driver, $limit) : collect());

        return response()->json(['data' => $contacts->map(fn (Contact $contact) => static::row($contact))->values()]);
    }

    /** The organisation's customers whose name, phone or email contains the query. */
    protected function matching(string $companyUuid, string $query, int $limit)
    {
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower($query)) . '%';

        return static::customers($companyUuid)
            ->where(function (Builder $q) use ($like) {
                $q->whereRaw('LOWER(contacts.name) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(contacts.phone) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(contacts.email) LIKE ?', [$like]);
            })
            ->orderBy('contacts.name')
            ->limit($limit)
            ->get();
    }

    /**
     * The customers of the driver's latest orders (created by them in the app, or assigned to
     * them) and of those orders' waypoints, most recent first.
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
            ->where('customer_type', 'like', '%Contact%')
            ->orderBy('order')
            ->get(['payload_uuid', 'customer_uuid'])
            ->groupBy('payload_uuid');

        $uuids = [];
        foreach ($orders as $order) {
            if ($order->customer_uuid && str_contains((string) $order->customer_type, 'Contact')) {
                $uuids[$order->customer_uuid] = true;
            }
            foreach ($byPayload->get($order->payload_uuid, []) as $waypoint) {
                $uuids[$waypoint->customer_uuid] = true;
            }
        }
        $uuids = array_keys($uuids);
        if (!$uuids) {
            return collect();
        }

        $found = static::customers($driver->company_uuid)->whereIn('contacts.uuid', $uuids)->get()->keyBy('uuid');

        return collect($uuids)->map(fn ($uuid) => $found->get($uuid))->filter()->take($limit)->values();
    }

    /** The organisation's contacts of type `customer`, not deleted. */
    protected static function customers(string $companyUuid): Builder
    {
        return Contact::query()
            ->where('contacts.company_uuid', $companyUuid)
            ->where('contacts.type', 'customer')
            ->whereNull('contacts.deleted_at')
            ->select(['contacts.uuid', 'contacts.public_id', 'contacts.name', 'contacts.phone', 'contacts.email']);
    }

    /** Only what a driver needs to pick a customer. */
    protected static function row(Contact $contact): array
    {
        return [
            'id'    => $contact->public_id,
            'name'  => $contact->name,
            'phone' => $contact->phone ?: null,
            'email' => $contact->email ?: null,
        ];
    }
}
