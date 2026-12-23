<?php

namespace Fleetbase\FleetOps\Http\Controllers\Api\v1;

use Fleetbase\FleetOps\Http\Controllers\Api\v1\Concerns\ResolvesOwnDriver;
use Fleetbase\FleetOps\Models\CashHandover;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Support\CashHandovers;
use Fleetbase\FleetOps\Support\DriverDaySummary;
use Fleetbase\FleetOps\Support\DriverPay;
use Fleetbase\Http\Controllers\Controller;
use Fleetbase\Models\File;
use Fleetbase\Support\Utils;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * A driver's cash on delivery, their hand-overs at the depot, and their pay.
 *
 *   GET  /v1/drivers/{id}/cash              what they hold, per order, and hand-overs waiting for the depot
 *   GET  /v1/drivers/{id}/cash-receivers    who at the organization may take it (at the cash desk today first)
 *   GET  /v1/drivers/{id}/earnings          pay per job for a period (only when the organization shows pay)
 *   GET  /v1/drivers/{id}/payouts           payout weeks, newest first
 *   GET  /v1/cash-handovers?driver=         their hand-overs, newest first
 *   GET  /v1/cash-handovers/{id}
 *   POST /v1/cash-handovers                 hand cash in: confirmed by the depot person's code or signature, or left for the console
 *   POST /v1/cash-handovers/{id}/confirm    confirm a waiting hand-over with the code or a signature after all
 *
 * A driver's own token reaches only their own records (RestrictDriverToken).
 */
class CashHandoverController extends Controller
{
    use ResolvesOwnDriver;

    public function cash(string $id)
    {
        $driver = $this->ownDriver($id);
        if (!$driver) {
            return response()->apiError('Driver resource not found.', 404);
        }

        return response()->json(CashHandovers::summaryFor($driver));
    }

    public function receivers(string $id)
    {
        $driver = $this->ownDriver($id);
        if (!$driver) {
            return response()->apiError('Driver resource not found.', 404);
        }

        return response()->json(['receivers' => CashHandovers::receivers($driver->company_uuid)]);
    }

    public function earnings(string $id, Request $request)
    {
        $driver = $this->ownDriver($id);
        if (!$driver) {
            return response()->apiError('Driver resource not found.', 404);
        }
        $period = (string) $request->input('period', 'week');
        if (!in_array($period, ['today', 'week', 'last_week', 'month'], true)) {
            return response()->apiError('The period must be one of: today, week, last_week, month.', 422);
        }
        $timezone = $request->input('timezone');
        if (filled($timezone) && !DriverDaySummary::isTimezone($timezone)) {
            return response()->apiError('The timezone must be a name such as Asia/Singapore.', 422);
        }

        return response()->json(DriverPay::earnings($driver, $period, $timezone));
    }

    public function payouts(string $id, Request $request)
    {
        $driver = $this->ownDriver($id);
        if (!$driver) {
            return response()->apiError('Driver resource not found.', 404);
        }
        $timezone = $request->input('timezone');
        if (filled($timezone) && !DriverDaySummary::isTimezone($timezone)) {
            return response()->apiError('The timezone must be a name such as Asia/Singapore.', 422);
        }

        return response()->json(DriverPay::payouts($driver, $timezone));
    }

    public function query(Request $request)
    {
        $driver = $request->filled('driver') ? $this->ownDriver((string) $request->input('driver')) : static::callerDriver();
        $query  = CashHandover::where('company_uuid', session('company'))->with(['driver', 'receivedBy', 'signature'])->latest();
        if ($driver) {
            $query->where('driver_uuid', $driver->uuid);
        } elseif ($request->filled('driver')) {
            return response()->apiError('Driver resource not found.', 404);
        }
        if ($request->filled('status')) {
            $query->whereIn('status', array_intersect(explode(',', (string) $request->input('status')), CashHandover::STATUSES));
        }
        $limit = min(100, max(1, (int) $request->input('limit', 30)));

        return response()->json(['cash_handovers' => $query->limit($limit)->get()->map(fn ($handover) => CashHandovers::present($handover))->values()]);
    }

    public function find(string $id)
    {
        $handover = $this->ownHandover($id);
        if (!$handover) {
            return response()->apiError('Cash hand-over not found.', 404);
        }

        return response()->json(CashHandovers::present($handover));
    }

    public function create(Request $request)
    {
        $driver = $request->filled('driver') ? $this->ownDriver((string) $request->input('driver')) : static::callerDriver();
        if (!$driver) {
            return response()->apiError('Name the driver handing the cash in.', 422);
        }

        $method = (string) $request->input('method', 'code');
        if (!in_array($method, ['code', 'signature', 'console'], true)) {
            return response()->apiError('The method must be one of: code, signature, console.', 422);
        }

        $receiver = CashHandovers::receiver($driver->company_uuid, $request->input('received_by'));
        if ($method !== 'console' && !$receiver) {
            return response()->apiError('Choose who at the depot is taking the cash.', 422);
        }

        // The orders: those named, else everything the driver holds; each must be theirs and not handed in.
        $held   = CashHandovers::heldOrders($driver)->keyBy('id');
        $wanted = collect((array) $request->input('orders', []))->map(fn ($id) => is_array($id) ? ($id['id'] ?? null) : $id)->filter()->unique()->values();
        if ($wanted->isEmpty()) {
            $wanted = $held->keys();
        }
        $unknown = $wanted->reject(fn ($id) => $held->has($id))->values();
        if ($unknown->isNotEmpty()) {
            return response()->json(['error' => 'Some of these orders are not cash you hold, or were handed in already.', 'code' => 'orders_not_held', 'orders' => $unknown], 422);
        }
        $rows = $wanted->map(fn ($id) => $held->get($id))->values();
        if ($rows->isEmpty()) {
            return response()->apiError('There is no cash to hand in.', 422);
        }
        $currencies = $rows->pluck('currency')->filter()->unique()->values();
        $currency   = $request->input('currency') ?: $currencies->first();
        if ($currencies->count() > 1 && !$request->filled('currency')) {
            return response()->apiError('Hand in one currency at a time: name the currency.', 422);
        }
        $rows     = $rows->filter(fn ($row) => !$row['currency'] || !$currency || $row['currency'] === $currency)->values();
        $expected = (int) $rows->sum('amount');

        if ($method === 'code' && !CashHandovers::checkCode($driver->company_uuid, $receiver->uuid, $request->input('code'))) {
            return response()->json(['error' => 'That is not ' . $receiver->name . "'s code. Ask them for the code on their cash screen.", 'code' => 'wrong_code'], 422);
        }

        // What the depot counted, if they entered it, against what the app says.
        $count   = CashHandovers::countFor($driver->company_uuid, $driver->uuid);
        $counted = $request->filled('amount_counted') ? (int) Utils::numbersOnly($request->input('amount_counted')) : ($count ? (int) $count['amount'] : null);
        $accept  = Utils::castBoolean($request->input('accept_difference', false));
        if ($method !== 'console' && $counted !== null && $counted !== $expected && !$accept) {
            return response()->json([
                'error'           => 'The depot counted a different amount.',
                'code'            => 'count_differs',
                'amount_expected' => $expected,
                'amount_counted'  => $counted,
                'difference'      => $counted - $expected,
                'currency'        => $currency,
                'counted_by'      => $count['by_name'] ?? $receiver?->name,
            ], 409);
        }

        $signature = null;
        if ($method === 'signature') {
            $signature = $this->storeSignature((string) $request->input('signature', ''), $driver);
            if (!$signature) {
                return response()->apiError('Ask them to sign on your phone first.', 422);
            }
        }

        $handover = DB::transaction(function () use ($driver, $receiver, $method, $rows, $currency, $expected, $counted, $signature, $request) {
            $status   = $method === 'console' ? 'waiting' : CashHandovers::statusFor($expected, $counted);
            $handover = CashHandover::create([
                'company_uuid'        => $driver->company_uuid,
                'driver_uuid'         => $driver->uuid,
                'received_by_uuid'    => $receiver?->uuid,
                'received_by_name'    => $receiver?->name,
                'method'              => $method,
                'status'              => $status,
                'currency'            => $currency,
                'amount_expected'     => $expected,
                'amount_counted'      => $method === 'console' ? null : ($counted ?? $expected),
                'difference'          => $method === 'console' ? null : (($counted ?? $expected) - $expected),
                'orders'              => $rows->all(),
                'signature_file_uuid' => $signature?->uuid,
                'note'                => $request->input('note'),
                'handed_at'           => $request->filled('handed_at') ? \Illuminate\Support\Carbon::parse($request->input('handed_at')) : now(),
                'confirmed_at'        => $method === 'console' ? null : now(),
            ]);
            static::markOrders($handover);

            return $handover;
        });

        if ($method !== 'console') {
            CashHandovers::clearCount($driver->company_uuid, $driver->uuid);
            // A code is good for one hand-over.
            if ($method === 'code') {
                CashHandovers::rotateCode($driver->company_uuid, $receiver->uuid);
            }
        }

        return response()->json(CashHandovers::present($handover->load(['driver', 'receivedBy', 'signature'])), 201);
    }

    /** A waiting hand-over, confirmed on the driver's phone after all: the code, or a signature. */
    public function confirm(string $id, Request $request)
    {
        $handover = $this->ownHandover($id);
        if (!$handover) {
            return response()->apiError('Cash hand-over not found.', 404);
        }
        if ($handover->status !== 'waiting') {
            return response()->json(CashHandovers::present($handover));
        }

        $driver   = $handover->driver;
        $receiver = CashHandovers::receiver($handover->company_uuid, $request->input('received_by')) ?? $handover->receivedBy;
        if (!$receiver) {
            return response()->apiError('Choose who at the depot is taking the cash.', 422);
        }
        $method = (string) $request->input('method', $request->filled('signature') ? 'signature' : 'code');
        if ($method === 'code' && !CashHandovers::checkCode($handover->company_uuid, $receiver->uuid, $request->input('code'))) {
            return response()->json(['error' => 'That is not ' . $receiver->name . "'s code. Ask them for the code on their cash screen.", 'code' => 'wrong_code'], 422);
        }

        $count   = CashHandovers::countFor($handover->company_uuid, $handover->driver_uuid);
        $counted = $request->filled('amount_counted') ? (int) Utils::numbersOnly($request->input('amount_counted')) : ($count ? (int) $count['amount'] : null);
        if ($counted !== null && $counted !== (int) $handover->amount_expected && !Utils::castBoolean($request->input('accept_difference', false))) {
            return response()->json([
                'error'           => 'The depot counted a different amount.',
                'code'            => 'count_differs',
                'amount_expected' => (int) $handover->amount_expected,
                'amount_counted'  => $counted,
                'difference'      => $counted - (int) $handover->amount_expected,
                'currency'        => $handover->currency,
                'counted_by'      => $count['by_name'] ?? $receiver->name,
            ], 409);
        }

        if ($method === 'signature') {
            $signature = $this->storeSignature((string) $request->input('signature', ''), $driver);
            if (!$signature) {
                return response()->apiError('Ask them to sign on your phone first.', 422);
            }
            $handover->signature_file_uuid = $signature->uuid;
        }

        $amount                     = $counted ?? (int) $handover->amount_expected;
        $handover->method           = $method;
        $handover->received_by_uuid = $receiver->uuid;
        $handover->received_by_name = $receiver->name;
        $handover->amount_counted   = $amount;
        $handover->difference       = $amount - (int) $handover->amount_expected;
        $handover->status           = CashHandovers::statusFor((int) $handover->amount_expected, $amount);
        $handover->confirmed_at     = now();
        if ($request->filled('note')) {
            $handover->note = trim(($handover->note ? $handover->note . "\n" : '') . $request->input('note'));
        }
        $handover->save();
        static::markOrders($handover);
        CashHandovers::clearCount($handover->company_uuid, $handover->driver_uuid);
        if ($method === 'code') {
            CashHandovers::rotateCode($handover->company_uuid, $receiver->uuid);
        }

        return response()->json(CashHandovers::present($handover->fresh(['driver', 'receivedBy', 'signature'])));
    }

    /** "Handed in" on each order, so the order itself says where its cash went. */
    public static function markOrders(CashHandover $handover): void
    {
        $orders = Order::whereIn('uuid', $handover->orderUuids())->get();
        foreach ($orders as $order) {
            $meta                  = (array) $order->meta;
            $meta['cash_handover'] = ['id' => $handover->public_id, 'status' => $handover->status, 'at' => optional($handover->confirmed_at ?? $handover->handed_at)->toISOString()];
            $order->meta           = $meta;
            $order->saveQuietly();
            if (method_exists($order, 'invalidateApiCache')) {
                $order->invalidateApiCache();
            }
        }
    }

    protected function ownHandover(string $id): ?CashHandover
    {
        $handover = CashHandover::where('company_uuid', session('company'))
            ->where(fn ($q) => $q->where('public_id', $id)->orWhere('uuid', $id))
            ->with(['driver', 'receivedBy', 'signature'])
            ->first();
        if (!$handover) {
            return null;
        }
        $driver = static::callerDriver();
        if (static::callerIsPerson() && $driver && $handover->driver_uuid !== $driver->uuid) {
            return null;
        }

        return $handover;
    }

    /** The depot person's signature, a PNG drawn on the driver's phone. */
    protected function storeSignature(string $data, Driver $driver): ?File
    {
        $raw = base64_decode(preg_replace('#^data:image/\w+;base64,#', '', $data), true);
        if (!$raw || strlen($raw) < 100) {
            return null;
        }
        $disk   = config('filesystems.default');
        $bucket = config('filesystems.disks.' . $disk . '.bucket', config('filesystems.disks.s3.bucket'));
        $path   = 'uploads/' . $driver->company_uuid . '/cash-handovers/' . Str::uuid() . '.png';
        Storage::disk($disk)->put($path, $raw);

        return File::create([
            'company_uuid'      => $driver->company_uuid,
            'uploader_uuid'     => session('user'),
            'name'              => basename($path),
            'original_filename' => basename($path),
            'extension'         => 'png',
            'content_type'      => 'image/png',
            'path'              => $path,
            'bucket'            => $bucket,
            'type'              => 'signature',
            'size'              => strlen($raw),
        ]);
    }
}
