<?php

namespace Fleetbase\FleetOps\Http\Controllers\Internal\v1;

use Fleetbase\Carriers\Accounts;
use Fleetbase\FleetOps\Models\CarrierBooking;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Support\CarrierDispatch;
use Fleetbase\FleetOps\Support\CarrierOverflow;
use Fleetbase\FleetOps\Support\CarrierPriceChanged;
use Fleetbase\FleetOps\Traits\AuthorizesMethods;
use Fleetbase\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Carriers in Fleet-Ops: the accounts, what they would charge for an order,
 * sending an order to one, and the bookings.
 *
 * Whatever goes wrong comes back as a sentence a dispatcher can act on,
 * with status 400; the carrier's own words are passed on as they are.
 */
class CarrierController extends Controller
{
    use AuthorizesMethods;

    public function __construct()
    {
        $this->authorizeMethods([
            'index'         => 'list carrier',
            'saveAccount'   => ['create carrier', 'update carrier'],
            'testAccount'   => 'update carrier',
            'removeAccount' => 'delete carrier',
            'quotes'        => 'book-with carrier',
            'draftQuotes'   => 'book-with carrier',
            'book'          => 'book-with carrier',
            'cancel'        => 'book-with carrier',
            'refresh'       => 'list carrier',
            'forOrder'      => 'list carrier',
            'bookings'      => 'list carrier',
            'positions'     => 'list carrier',
            'rules'         => 'list carrier',
            'saveRule'      => ['create carrier', 'update carrier'],
            'removeRule'    => 'delete carrier',
            'approvals'     => 'list carrier',
            'approve'       => 'book-with carrier',
            'skip'          => 'book-with carrier',
        ]);
    }

    /** The installed carriers and the organization's accounts. */
    public function index(): JsonResponse
    {
        return response()->json(CarrierDispatch::page());
    }

    public function saveAccount(Request $request, ?string $id = null): JsonResponse
    {
        return $this->answer(fn () => ['account' => CarrierDispatch::shape(CarrierDispatch::saveAccount((array) $request->input('account', $request->all()), $id))]);
    }

    public function testAccount(string $id): JsonResponse
    {
        return $this->answer(function () use ($id) {
            $account = Accounts::find($id);
            Accounts::test($account);

            return ['account' => CarrierDispatch::shape($account->refresh())];
        });
    }

    public function removeAccount(string $id): JsonResponse
    {
        return $this->answer(function () use ($id) {
            Accounts::remove($id);

            return ['status' => 'ok'];
        });
    }

    /** What each carrier would charge for an order, and the order's bookings so far. */
    public function quotes(string $order): JsonResponse
    {
        return $this->answer(function () use ($order) {
            $order = $this->order($order);

            return ['offers' => CarrierDispatch::quotes($order), 'contacts' => CarrierDispatch::contacts($order)];
        });
    }

    /** What each carrier would charge for an order that is still being written. */
    public function draftQuotes(Request $request): JsonResponse
    {
        return $this->answer(function () use ($request) {
            $order = CarrierDispatch::draft((array) $request->input('order', []));

            return ['offers' => CarrierDispatch::quotes($order), 'contacts' => CarrierDispatch::contacts($order)];
        });
    }

    /**
     * Sends an order to a carrier: at a `rate` the quotes gave for this order, or to a `service` at today's price
     * when the price was seen before the order existed (`seen`, in minor units). A price that went up since comes
     * back with status 409 and the new offer.
     */
    public function book(Request $request, string $order): JsonResponse
    {
        return $this->answer(function () use ($request, $order) {
            $order = $this->order($order);
            try {
                $booking = $request->filled('service')
                    ? CarrierDispatch::bookService($order, (string) $request->input('account'), (string) $request->input('service'), $request->filled('seen') ? (int) $request->input('seen') : null)
                    : CarrierDispatch::book($order, (string) $request->input('account'), (array) $request->input('rate', []));
            } catch (CarrierPriceChanged $changed) {
                return response()->json(['errors' => [$changed->getMessage()], 'price_changed' => true, 'seen' => $changed->seen, 'offer' => $changed->offer], 409);
            }

            return ['booking' => CarrierDispatch::present($booking)];
        });
    }

    public function forOrder(string $order): JsonResponse
    {
        return $this->answer(fn () => ['bookings' => CarrierDispatch::ofOrder($this->order($order))->map(fn (CarrierBooking $booking) => CarrierDispatch::present($booking))->all()]);
    }

    public function cancel(Request $request, string $id): JsonResponse
    {
        return $this->answer(fn () => ['booking' => CarrierDispatch::present(CarrierDispatch::cancel($this->booking($id), $request->input('reason')))]);
    }

    /** Asks the carrier where the booking stands now. */
    public function refresh(string $id): JsonResponse
    {
        return $this->answer(fn () => ['booking' => CarrierDispatch::present(CarrierDispatch::refresh($this->booking($id)))]);
    }

    public function bookings(Request $request): JsonResponse
    {
        return response()->json(CarrierDispatch::bookings($request->only(['days', 'carrier', 'status', 'query', 'limit'])));
    }

    /** Where the carriers' drivers are now, for the live map: the open bookings that have a position. */
    public function positions(): JsonResponse
    {
        $open = CarrierDispatch::ready() ? CarrierBooking::with('account')->where('company_uuid', session('company'))->whereNull('closed_at')->whereNotNull('position')->latest('id')->limit(500)->get() : collect();
        $ids  = Order::whereIn('uuid', $open->pluck('order_uuid')->all())->get(['uuid', 'public_id'])->keyBy('uuid');

        return response()->json(['positions' => $open->map(fn (CarrierBooking $booking) => CarrierDispatch::present($booking) + ['order' => data_get($ids->get($booking->order_uuid), 'public_id')])->values()->all()]);
    }

    /** The overflow rules, in the order they are tried. */
    public function rules(): JsonResponse
    {
        return response()->json(['rules' => CarrierOverflow::rules()->map(fn ($rule) => CarrierOverflow::present($rule))->all(), 'is_ready' => CarrierOverflow::ready()]);
    }

    public function saveRule(Request $request, ?string $id = null): JsonResponse
    {
        return $this->answer(fn () => ['rule' => CarrierOverflow::present(CarrierOverflow::save((array) $request->input('rule', $request->all()), $id))]);
    }

    public function removeRule(string $id): JsonResponse
    {
        return $this->answer(function () use ($id) {
            CarrierOverflow::remove($id);

            return ['status' => 'ok'];
        });
    }

    /** The bookings a rule would make and may not without a dispatcher's yes. */
    public function approvals(): JsonResponse
    {
        $waiting = CarrierOverflow::proposals();
        $ids     = Order::whereIn('uuid', $waiting->pluck('order_uuid')->all())->get(['uuid', 'public_id'])->keyBy('uuid');

        return response()->json(['approvals' => $waiting->map(fn (CarrierBooking $proposal) => CarrierDispatch::present($proposal) + ['order' => data_get($ids->get($proposal->order_uuid), 'public_id'), 'rule' => data_get($proposal->meta, 'rule_name')])->values()->all()]);
    }

    public function approve(string $id): JsonResponse
    {
        return $this->answer(function () use ($id) {
            try {
                return ['booking' => CarrierDispatch::present(CarrierOverflow::approve($this->booking($id)))];
            } catch (CarrierPriceChanged $changed) {
                return response()->json(['errors' => [$changed->getMessage()], 'price_changed' => true, 'seen' => $changed->seen, 'offer' => $changed->offer], 409);
            }
        });
    }

    public function skip(string $id): JsonResponse
    {
        return $this->answer(fn () => ['booking' => CarrierDispatch::present(CarrierOverflow::skip($this->booking($id)))]);
    }

    protected function order(string $id): Order
    {
        return Order::where('company_uuid', session('company'))->where(fn ($where) => $where->where('uuid', $id)->orWhere('public_id', $id))->firstOrFail();
    }

    protected function booking(string $id): CarrierBooking
    {
        return CarrierBooking::where('company_uuid', session('company'))->where(fn ($where) => $where->where('uuid', $id)->orWhere('public_id', $id))->firstOrFail();
    }

    protected function answer(callable $work): JsonResponse
    {
        try {
            $result = $work();

            return $result instanceof JsonResponse ? $result : response()->json($result);
        } catch (ModelNotFoundException) {
            return response()->json(['errors' => ['That is not here any more.']], 404);
        } catch (\RuntimeException $refused) {
            return response()->json(['errors' => [$refused->getMessage()]], 400);
        }
    }
}
