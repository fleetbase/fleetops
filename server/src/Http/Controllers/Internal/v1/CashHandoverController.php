<?php

namespace Fleetbase\FleetOps\Http\Controllers\Internal\v1;

use Fleetbase\FleetOps\Http\Controllers\Api\v1\CashHandoverController as DriverCashHandoverController;
use Fleetbase\FleetOps\Models\CashHandover;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Notifications\CashHandoverConfirmed;
use Fleetbase\FleetOps\Support\CashHandovers;
use Fleetbase\FleetOps\Support\DriverPay;
use Fleetbase\Http\Controllers\Controller;
use Fleetbase\Models\User;
use Fleetbase\Support\Utils;
use Illuminate\Http\Request;

/**
 * The depot's cash desk. Its console page is Ledger › Payments › Cash desk; Ledger's
 * Driver cash page reads hand-overs too, and posts each confirmed one to the books.
 *
 *   GET  fleet-ops/cash-handovers/desk               my code, drivers holding cash, hand-overs waiting, recent ones
 *   POST fleet-ops/cash-handovers/desk/code          a new code
 *   POST fleet-ops/cash-handovers/desk/count         what I counted for a driver, before they confirm on their phone
 *   POST fleet-ops/cash-handovers/{id}/confirm       confirm a waiting hand-over, with what was counted
 *   POST fleet-ops/cash-handovers/{id}/dispute       question one
 *   GET|POST fleet-ops/settings/driver-pay-settings  whether drivers see pay, the pay rule, the payout day
 */
class CashHandoverController extends Controller
{
    protected function me(): ?User
    {
        return User::where('uuid', session('user'))->first();
    }

    public function desk(Request $request)
    {
        $company = session('company');
        $me      = $this->me();
        $code    = $me ? CashHandovers::codeFor($company, $me->uuid) : null;

        // Drivers who finished or recorded cash on an order lately; each one's held cash worked out in full.
        $driverUuids = Order::query()->setEagerLoads([])
            ->where('company_uuid', $company)
            ->whereNotNull('driver_assigned_uuid')
            ->where('updated_at', '>=', now()->subDays(CashHandovers::LOOKBACK_DAYS))
            ->where(fn ($q) => $q->where('status', 'completed')->orWhere('meta', 'like', '%cash_collected%'))
            ->distinct()
            ->limit(300)
            ->pluck('driver_assigned_uuid');

        $holding = Driver::whereIn('uuid', $driverUuids)->where('company_uuid', $company)->get()
            ->map(function (Driver $driver) use ($company) {
                $held = CashHandovers::heldOrders($driver);
                if ($held->isEmpty()) {
                    return null;
                }

                return [
                    'id'     => $driver->public_id,
                    'name'   => $driver->name,
                    'held'   => CashHandovers::totals($held),
                    'orders' => $held->map(fn ($row) => collect($row)->except('uuid')->all())->values()->all(),
                    'count'  => CashHandovers::countFor($company, $driver->uuid),
                ];
            })
            ->filter()
            ->sortBy('name')
            ->values();

        $waiting = CashHandover::where('company_uuid', $company)->where('status', 'waiting')->with(['driver', 'receivedBy', 'signature'])->latest()->limit(100)->get();
        $recent  = CashHandover::where('company_uuid', $company)->where('status', '!=', 'waiting')->with(['driver', 'receivedBy', 'signature'])->latest()->limit(50)->get();

        return response()->json([
            'code'    => $code,
            'me'      => $me ? ['id' => $me->public_id, 'name' => $me->name] : null,
            'holding' => $holding,
            'waiting' => $waiting->map(fn ($h) => CashHandovers::present($h))->values(),
            'recent'  => $recent->map(fn ($h) => CashHandovers::present($h))->values(),
        ]);
    }

    public function rotateCode()
    {
        $me = $this->me();
        if (!$me) {
            return response()->error('Sign in again.', 401);
        }

        return response()->json(['code' => CashHandovers::rotateCode(session('company'), $me->uuid)]);
    }

    public function count(Request $request)
    {
        $me     = $this->me();
        $driver = Driver::where('company_uuid', session('company'))->where(fn ($q) => $q->where('public_id', $request->input('driver'))->orWhere('uuid', $request->input('driver')))->first();
        if (!$me || !$driver) {
            return response()->error('Driver not found.', 404);
        }
        if (!$request->filled('amount')) {
            CashHandovers::clearCount(session('company'), $driver->uuid);

            return response()->json(['count' => null]);
        }
        $amount = (int) Utils::numbersOnly($request->input('amount'));

        return response()->json(['count' => CashHandovers::recordCount(session('company'), $driver->uuid, $amount, $me)]);
    }

    public function confirm(string $id, Request $request)
    {
        $handover = $this->handover($id);
        if (!$handover) {
            return response()->error('Cash hand-over not found.', 404);
        }
        if ($handover->status !== 'waiting') {
            return response()->error('This hand-over was confirmed already.', 422);
        }
        $me      = $this->me();
        $counted = $request->filled('amount_counted') ? (int) Utils::numbersOnly($request->input('amount_counted')) : (int) $handover->amount_expected;

        $handover->amount_counted   = $counted;
        $handover->difference       = $counted - (int) $handover->amount_expected;
        $handover->status           = CashHandovers::statusFor((int) $handover->amount_expected, $counted);
        $handover->received_by_uuid = $handover->received_by_uuid ?? $me?->uuid;
        $handover->received_by_name = $handover->received_by_name ?? $me?->name;
        $handover->depot_note       = $request->input('depot_note', $handover->depot_note);
        $handover->confirmed_at     = now();
        $handover->save();
        DriverCashHandoverController::markOrders($handover);
        $this->tellDriver($handover);

        return response()->json(CashHandovers::present($handover->fresh(['driver', 'receivedBy', 'signature'])));
    }

    public function dispute(string $id, Request $request)
    {
        $handover = $this->handover($id);
        if (!$handover) {
            return response()->error('Cash hand-over not found.', 404);
        }
        $handover->status     = 'disputed';
        $handover->depot_note = $request->input('depot_note', $handover->depot_note);
        $handover->save();
        DriverCashHandoverController::markOrders($handover);
        $this->tellDriver($handover);

        return response()->json(CashHandovers::present($handover->fresh(['driver', 'receivedBy', 'signature'])));
    }

    public function getPaySettings()
    {
        return response()->json(['driverPaySettings' => DriverPay::settings(session('company'))]);
    }

    public function savePaySettings(Request $request)
    {
        return response()->json(['driverPaySettings' => DriverPay::save(session('company'), (array) $request->input('driverPaySettings', []))]);
    }

    protected function handover(string $id): ?CashHandover
    {
        return CashHandover::where('company_uuid', session('company'))->where(fn ($q) => $q->where('public_id', $id)->orWhere('uuid', $id))->with(['driver', 'receivedBy', 'signature'])->first();
    }

    protected function tellDriver(CashHandover $handover): void
    {
        try {
            $driver = $handover->driver;
            if ($driver) {
                $amount = Utils::moneyFormat((int) ($handover->amount_counted ?? $handover->amount_expected), $handover->currency ?: 'USD');
                $driver->notify(new CashHandoverConfirmed($handover, $amount));
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
