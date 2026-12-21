<?php

namespace Fleetbase\FleetOps\Http\Controllers\Internal\v1;

use Fleetbase\Carriers\Accounts;
use Fleetbase\FleetOps\Models\CarrierBooking;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Support\CarrierDispatch;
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
            'book'          => 'book-with carrier',
            'cancel'        => 'book-with carrier',
            'refresh'       => 'list carrier',
            'forOrder'      => 'list carrier',
            'bookings'      => 'list carrier',
            'positions'     => 'list carrier',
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
        return $this->answer(fn () => ['offers' => CarrierDispatch::quotes($this->order($order))]);
    }

    public function book(Request $request, string $order): JsonResponse
    {
        return $this->answer(fn () => ['booking' => CarrierDispatch::present(CarrierDispatch::book($this->order($order), (string) $request->input('account'), (array) $request->input('rate', [])))]);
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
            return response()->json($work());
        } catch (ModelNotFoundException) {
            return response()->json(['errors' => ['That is not here any more.']], 404);
        } catch (\RuntimeException $refused) {
            return response()->json(['errors' => [$refused->getMessage()]], 400);
        }
    }
}
