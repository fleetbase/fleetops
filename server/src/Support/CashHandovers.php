<?php

namespace Fleetbase\FleetOps\Support;

use Fleetbase\FleetOps\Models\CashHandover;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\Payload;
use Fleetbase\FleetOps\Models\Place;
use Fleetbase\FleetOps\Models\TrackingNumber;
use Fleetbase\Models\CompanyUser;
use Fleetbase\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Cash on delivery from the driver's hand to the depot.
 *
 *   - What a driver holds: every order of theirs paid in cash (they recorded
 *     taking it, or it was completed with cash on delivery) that no hand-over
 *     covers yet.
 *   - The depot's code: each console user at the cash desk has a four-digit
 *     code (Ledger › Payments › Cash desk) that a driver types on their phone to say who
 *     took the money. It is good for the rest of the day and changes once used.
 *   - The depot's count: the person at the desk may enter what they counted for
 *     a driver before the driver confirms; a count that differs from what the
 *     app says comes back to the driver to send with a note or count again.
 *
 * The app never decides who owes what: a difference is recorded, nothing else.
 */
class CashHandovers
{
    /** How far back an order paid in cash is still looked for. */
    public const LOOKBACK_DAYS = 45;

    /** How long a depot count waits for the driver's confirmation. */
    public const COUNT_TTL_SECONDS = 12 * 3600;

    /* -- What the driver holds. ---------------------------------------------- */

    /**
     * The driver's orders paid in cash and not handed in, oldest first.
     *
     * @return Collection<int, array{uuid: string, id: string, tracking_number: string|null, place: string|null, amount: int, currency: string|null, collected_at: string|null}>
     */
    public static function heldOrders(Driver $driver): Collection
    {
        $since  = now()->subDays(static::LOOKBACK_DAYS);
        $orders = Order::query()
            ->setEagerLoads([])
            ->where('company_uuid', $driver->company_uuid)
            ->where('driver_assigned_uuid', $driver->uuid)
            ->where('updated_at', '>=', $since)
            ->whereNotNull('payload_uuid')
            ->where(fn ($query) => $query->where('status', 'completed')->orWhere('meta', 'like', '%cash_collected%'))
            ->toBase()
            ->get(['uuid', 'public_id', 'payload_uuid', 'tracking_number_uuid', 'status', 'meta', 'updated_at']);

        if ($orders->isEmpty()) {
            return collect();
        }

        $handedIn = static::handedInOrderUuids($driver);
        $payloads = Payload::query()->setEagerLoads([])->whereIn('uuid', $orders->pluck('payload_uuid')->unique())->toBase()
            ->get(['uuid', 'cod_amount', 'cod_currency', 'cod_payment_method', 'dropoff_uuid'])->keyBy('uuid');

        $rows = $orders
            ->reject(fn ($order) => in_array($order->uuid, $handedIn, true))
            ->map(function ($order) use ($payloads) {
                $meta    = is_string($order->meta) ? (json_decode($order->meta, true) ?: []) : (array) $order->meta;
                $taken   = data_get($meta, 'cash_collected');
                $payload = $payloads->get($order->payload_uuid);
                if (is_array($taken) && (int) ($taken['amount'] ?? 0) > 0) {
                    return [
                        'order'        => $order,
                        'amount'       => (int) $taken['amount'],
                        'currency'     => $taken['currency'] ?? $payload?->cod_currency,
                        'collected_at' => $taken['at'] ?? null,
                        'dropoff_uuid' => $payload?->dropoff_uuid,
                    ];
                }
                // Completed with cash on delivery, though the driver never said so in the app.
                if ($order->status === 'completed' && $payload && (int) $payload->cod_amount > 0 && in_array(strtolower((string) $payload->cod_payment_method), ['', 'cash', 'cod'], true)) {
                    return [
                        'order'        => $order,
                        'amount'       => (int) $payload->cod_amount,
                        'currency'     => $payload->cod_currency,
                        'collected_at' => null,
                        'dropoff_uuid' => $payload->dropoff_uuid,
                    ];
                }

                return null;
            })
            ->filter()
            ->values();

        if ($rows->isEmpty()) {
            return collect();
        }

        $places   = Place::query()->setEagerLoads([])->whereIn('uuid', $rows->pluck('dropoff_uuid')->filter()->unique())->toBase()->get(['uuid', 'name', 'street1'])->keyBy('uuid');
        $tracking = TrackingNumber::query()->setEagerLoads([])->whereIn('uuid', $rows->pluck('order.tracking_number_uuid')->filter()->unique())->toBase()->pluck('tracking_number', 'uuid');

        return $rows
            ->map(function (array $row) use ($places, $tracking) {
                $place = $row['dropoff_uuid'] ? $places->get($row['dropoff_uuid']) : null;

                return [
                    'uuid'            => $row['order']->uuid,
                    'id'              => $row['order']->public_id,
                    'tracking_number' => $tracking->get($row['order']->tracking_number_uuid),
                    'place'           => $place ? ($place->name ?: $place->street1) : null,
                    'amount'          => $row['amount'],
                    'currency'        => $row['currency'] ?: null,
                    'collected_at'    => $row['collected_at'] ?: Carbon::parse($row['order']->updated_at)->toISOString(),
                ];
            })
            ->sortBy('collected_at')
            ->values();
    }

    /** Uuids of the driver's orders a hand-over already covers. */
    public static function handedInOrderUuids(Driver $driver): array
    {
        return CashHandover::query()
            ->where('company_uuid', $driver->company_uuid)
            ->where('driver_uuid', $driver->uuid)
            ->where('created_at', '>=', now()->subDays(static::LOOKBACK_DAYS + 30))
            ->get(['orders'])
            ->flatMap(fn (CashHandover $handover) => $handover->orderUuids())
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Held cash per currency: [{currency, amount, orders}].
     */
    public static function totals(Collection $held): array
    {
        return $held
            ->groupBy(fn ($row) => (string) ($row['currency'] ?? ''))
            ->map(fn (Collection $group, string $currency) => [
                'currency' => $currency !== '' ? $currency : null,
                'amount'   => (int) $group->sum('amount'),
                'orders'   => $group->count(),
            ])
            ->values()
            ->all();
    }

    /**
     * Everything the driver's phone needs about cash: what they hold, what they
     * handed over that the depot has not confirmed, and recent hand-ins.
     */
    public static function summaryFor(Driver $driver): array
    {
        $held    = static::heldOrders($driver);
        $waiting = CashHandover::where('company_uuid', $driver->company_uuid)->where('driver_uuid', $driver->uuid)->where('status', 'waiting')->latest()->get();

        return [
            'held'    => static::totals($held),
            'orders'  => $held->map(fn ($row) => collect($row)->except('uuid')->all())->values()->all(),
            'waiting' => $waiting->map(fn ($handover) => static::present($handover))->values()->all(),
            // What the depot counted for the driver, before the driver confirms: shown on the phone when it differs.
            'count'   => ($count = static::countFor($driver->company_uuid, $driver->uuid)) ? ['amount' => (int) $count['amount'], 'by_name' => $count['by_name'], 'at' => $count['at']] : null,
        ];
    }

    /* -- The depot's code. ---------------------------------------------------- */

    protected static function codeKey(string $companyUuid, string $userUuid): string
    {
        return 'fleetops:cash-code:' . $companyUuid . ':' . $userUuid;
    }

    protected static function deskKey(string $companyUuid): string
    {
        return 'fleetops:cash-desk:' . $companyUuid;
    }

    /** The console user's code for today, made when first asked for. */
    public static function codeFor(string $companyUuid, string $userUuid): array
    {
        $stored = Cache::get(static::codeKey($companyUuid, $userUuid));
        if (is_array($stored) && isset($stored['code'], $stored['expires_at']) && Carbon::parse($stored['expires_at'])->isFuture()) {
            return $stored;
        }

        return static::rotateCode($companyUuid, $userUuid);
    }

    /** A new code for the console user, good until the end of the day (at least eight hours). */
    public static function rotateCode(string $companyUuid, string $userUuid): array
    {
        // The end of the organization's day, not the server's.
        $timezone = \Fleetbase\Models\Company::where('uuid', $companyUuid)->value('timezone');
        $expires  = DriverDaySummary::isTimezone($timezone) ? now($timezone)->endOfDay()->utc() : now()->endOfDay();
        if ($expires->diffInHours(now(), true) < 8) {
            $expires = now()->addHours(8);
        }
        $record = ['code' => str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT), 'expires_at' => $expires->toISOString()];
        Cache::put(static::codeKey($companyUuid, $userUuid), $record, $expires);

        // Who is at the cash desk: listed first when a driver picks who took the cash.
        $desk            = (array) Cache::get(static::deskKey($companyUuid), []);
        $desk[$userUuid] = $record['expires_at'];
        Cache::put(static::deskKey($companyUuid), array_filter($desk, fn ($until) => Carbon::parse($until)->isFuture()), now()->addDay());

        return $record;
    }

    /** Whether `code` is the console user's current code. */
    public static function checkCode(string $companyUuid, string $userUuid, ?string $code): bool
    {
        $stored = Cache::get(static::codeKey($companyUuid, $userUuid));
        if (!is_array($stored) || !isset($stored['code']) || !$code) {
            return false;
        }

        return hash_equals((string) $stored['code'], preg_replace('/\D/', '', (string) $code)) && Carbon::parse($stored['expires_at'])->isFuture();
    }

    /** Uuids of the console users with a live code, so at the cash desk today. */
    public static function atDesk(string $companyUuid): array
    {
        $desk = (array) Cache::get(static::deskKey($companyUuid), []);

        return array_keys(array_filter($desk, fn ($until) => Carbon::parse($until)->isFuture()));
    }

    /* -- The depot's count. --------------------------------------------------- */

    protected static function countKey(string $companyUuid, string $driverUuid): string
    {
        return 'fleetops:cash-count:' . $companyUuid . ':' . $driverUuid;
    }

    public static function recordCount(string $companyUuid, string $driverUuid, int $amount, User $by): array
    {
        $record = ['amount' => $amount, 'by_uuid' => $by->uuid, 'by_name' => $by->name, 'at' => now()->toISOString()];
        Cache::put(static::countKey($companyUuid, $driverUuid), $record, static::COUNT_TTL_SECONDS);

        return $record;
    }

    public static function countFor(string $companyUuid, string $driverUuid): ?array
    {
        $record = Cache::get(static::countKey($companyUuid, $driverUuid));

        return is_array($record) ? $record : null;
    }

    public static function clearCount(string $companyUuid, string $driverUuid): void
    {
        Cache::forget(static::countKey($companyUuid, $driverUuid));
    }

    /* -- Who may take it. ----------------------------------------------------- */

    /**
     * The people a driver may hand cash to: the organization's console users,
     * those at the cash desk today first. Names and pictures only.
     */
    public static function receivers(string $companyUuid): array
    {
        $atDesk    = static::atDesk($companyUuid);
        $userUuids = CompanyUser::where('company_uuid', $companyUuid)->where(fn ($q) => $q->whereNull('status')->orWhere('status', 'active'))->pluck('user_uuid');
        $users     = User::query()->whereIn('uuid', $userUuids)->notManaged()->whereNull('deleted_at')->orderBy('name')->limit(200)->get();

        return $users
            ->map(fn (User $user) => [
                'id'         => $user->public_id,
                'name'       => $user->name,
                'avatar_url' => $user->avatar_url,
                'at_desk'    => in_array($user->uuid, $atDesk, true),
            ])
            ->sortBy(fn ($row) => ($row['at_desk'] ? '0' : '1') . strtolower((string) $row['name']))
            ->values()
            ->all();
    }

    public static function receiver(string $companyUuid, ?string $id): ?User
    {
        if (!$id) {
            return null;
        }
        $user = User::where(fn ($q) => $q->where('public_id', $id)->orWhere('uuid', $id))->first();
        if (!$user || !CompanyUser::where('company_uuid', $companyUuid)->where('user_uuid', $user->uuid)->exists()) {
            return null;
        }

        return $user;
    }

    /* -- Reading one. --------------------------------------------------------- */

    public static function statusFor(int $expected, ?int $counted): string
    {
        if ($counted === null || $counted === $expected) {
            return 'confirmed';
        }

        return $counted < $expected ? 'short' : 'over';
    }

    /** A hand-over as the app and the console read it. */
    public static function present(CashHandover $handover): array
    {
        $driver = $handover->relationLoaded('driver') ? $handover->driver : $handover->driver()->first();

        return [
            'id'               => $handover->public_id,
            'status'           => $handover->status,
            'method'           => $handover->method,
            'currency'         => $handover->currency,
            'amount_expected'  => (int) $handover->amount_expected,
            'amount_counted'   => $handover->amount_counted !== null ? (int) $handover->amount_counted : null,
            'difference'       => $handover->difference !== null ? (int) $handover->difference : null,
            'orders'           => collect((array) $handover->orders)->map(fn ($row) => collect($row)->except('uuid')->all())->values()->all(),
            'driver'           => $driver ? ['id' => $driver->public_id, 'name' => $driver->name] : null,
            'received_by'      => $handover->received_by_name ? ['id' => optional($handover->receivedBy)->public_id, 'name' => $handover->received_by_name] : null,
            'note'             => $handover->note,
            'depot_note'       => $handover->depot_note,
            'signature_url'    => optional($handover->signature)->url,
            'handed_at'        => optional($handover->handed_at)->toISOString(),
            'confirmed_at'     => optional($handover->confirmed_at)->toISOString(),
            'created_at'       => optional($handover->created_at)->toISOString(),
        ];
    }
}
