<?php

namespace Fleetbase\FleetOps\Support;

use Fleetbase\FleetOps\Models\CarrierBooking;
use Fleetbase\FleetOps\Models\CarrierRule;
use Fleetbase\FleetOps\Models\Order;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * Overflow: orders that nobody of one's own took go to a carrier by rule.
 *
 * An order first waits for the organization's own drivers (a dispatcher,
 * the Orchestrator, or whoever accepts an open offer) for as long as the
 * rule says. Then the rule asks its carriers for prices and picks one. A
 * price within the rule's approval limit and the day's budget is booked at
 * once; anything else becomes a proposal that waits for a dispatcher's yes
 * or no, with the reason beside it. A rule never spends more than a person
 * allowed it to, and it never dead-ends silently: what it could not place
 * is written on the order.
 */
class CarrierOverflow
{
    /** An order a rule could not place is looked at again after this long. */
    public const RETRY_MINUTES = 10;

    /** And given up after this many looks, until somebody changes it. */
    public const TRIES = 3;

    /** Orders older than this are not picked up any more. */
    public const HORIZON_HOURS = 24;

    protected static ?bool $ready = null;

    public static function ready(): bool
    {
        if (static::$ready === null) {
            static::$ready = CarrierDispatch::ready() && Schema::hasTable('carrier_rules');
        }

        return static::$ready;
    }

    public static function flush(): void
    {
        static::$ready = null;
        CarrierDispatch::flush();
    }

    /* ── Rules ────────────────────────────────────────────────────────── */

    /** @return Collection<int, CarrierRule> the organization's rules, in the order they are tried */
    public static function rules(?string $companyUuid = null): Collection
    {
        return self::ready() ? CarrierRule::where('company_uuid', $companyUuid ?? session('company'))->orderBy('sort')->orderBy('id')->get() : collect();
    }

    public static function find(string $id): CarrierRule
    {
        return CarrierRule::where('company_uuid', session('company'))->where(fn ($where) => $where->where('uuid', $id)->orWhere('public_id', $id))->firstOrFail();
    }

    /** A rule as the browser gets it, with what it spent today. */
    public static function present(CarrierRule $rule): array
    {
        return [
            'id'             => $rule->public_id, 'uuid' => $rule->uuid, 'name' => $rule->name, 'is_enabled' => (bool) $rule->is_enabled, 'sort' => (int) $rule->sort, 'wait_minutes' => (int) $rule->wait_minutes,
            'conditions'     => (object) (array) $rule->conditions, 'accounts' => array_values((array) $rule->accounts), 'pick' => $rule->pick,
            'approval_limit' => $rule->approval_limit, 'daily_budget' => $rule->daily_budget, 'currency' => $rule->currency, 'spent_today' => self::spentToday($rule),
        ];
    }

    /**
     * @param array{name?: ?string, is_enabled?: mixed, sort?: mixed, wait_minutes?: mixed, conditions?: array, accounts?: array, pick?: ?string, approval_limit?: mixed, daily_budget?: mixed, currency?: ?string} $data amounts in minor units; an empty amount means none
     *
     * @throws \RuntimeException with words for the form
     */
    public static function save(array $data, ?string $id = null): CarrierRule
    {
        if (!self::ready()) {
            throw new \RuntimeException('The carrier tables are not there yet. An administrator has to run the migrations first.');
        }
        $rule = $id ? self::find($id) : new CarrierRule(['company_uuid' => session('company'), 'is_enabled' => true, 'wait_minutes' => 15, 'pick' => 'cheapest', 'sort' => (int) CarrierRule::where('company_uuid', session('company'))->max('sort') + 1]);
        $name = trim((string) ($data['name'] ?? $rule->name ?? ''));
        if ($name === '' || mb_strlen($name) > 80) {
            throw new \RuntimeException('Give the rule a name of up to 80 characters.');
        }
        $rule->name                                                = $name;
        array_key_exists('is_enabled', $data) && $rule->is_enabled = (bool) $data['is_enabled'];
        array_key_exists('sort', $data) && $rule->sort             = (int) $data['sort'];
        if (array_key_exists('wait_minutes', $data)) {
            if (!is_numeric($data['wait_minutes']) || (int) $data['wait_minutes'] < 0 || (int) $data['wait_minutes'] > 1440) {
                throw new \RuntimeException('The wait is a number of minutes from 0 to 1440.');
            }
            $rule->wait_minutes = (int) $data['wait_minutes'];
        }
        if (array_key_exists('pick', $data)) {
            if (!in_array($data['pick'], CarrierRule::PICKS, true)) {
                throw new \RuntimeException('Pick the cheapest, the fastest, or the first carrier that can.');
            }
            $rule->pick = $data['pick'];
        }
        foreach (['approval_limit' => 'The approval limit', 'daily_budget' => 'The day’s budget'] as $key => $label) {
            if (!array_key_exists($key, $data)) {
                continue;
            }
            $value = $data[$key];
            if ($value !== null && $value !== '' && (!is_numeric($value) || (int) $value < 0)) {
                throw new \RuntimeException("{$label} is an amount of 0 or more, or empty.");
            }
            $rule->{$key} = $value === null || $value === '' ? null : (int) $value;
        }
        array_key_exists('currency', $data) && $rule->currency = $data['currency'] ? strtoupper(substr((string) $data['currency'], 0, 3)) : null;
        array_key_exists('accounts', $data) && $rule->accounts = array_values(array_unique(array_filter((array) $data['accounts'], 'is_string')));
        if (array_key_exists('conditions', $data)) {
            $given            = (array) $data['conditions'];
            $time             = fn ($value) => is_string($value) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value) ? $value : null;
            $rule->conditions = array_filter([
                'order_types' => array_values(array_filter((array) ($given['order_types'] ?? []), 'is_string')),
                'max_weight'  => is_numeric($given['max_weight'] ?? null) && (float) $given['max_weight'] > 0 ? (float) $given['max_weight'] : null,
                'from'        => $time($given['from'] ?? null),
                'until'       => $time($given['until'] ?? null),
            ], fn ($value) => $value !== null && $value !== []);
        }
        $rule->save();

        return $rule;
    }

    public static function remove(string $id): void
    {
        self::find($id)->delete();
    }

    /** What the rule's bookings cost since midnight. Minor units. */
    public static function spentToday(CarrierRule $rule): int
    {
        return (int) CarrierBooking::where('company_uuid', $rule->company_uuid)->where('created_at', '>=', now()->startOfDay())->whereNotNull('reference')->where('status', '!=', 'cancelled')
            ->get(['cost', 'meta'])->filter(fn (CarrierBooking $booking) => data_get($booking->meta, 'rule') === $rule->public_id)->sum('cost');
    }

    /* ── Running ──────────────────────────────────────────────────────── */

    /**
     * Looks at every organization's waiting orders once.
     *
     * @return array{booked: int, proposed: int, unplaced: int}
     */
    public static function run(): array
    {
        $done = ['booked' => 0, 'proposed' => 0, 'unplaced' => 0];
        if (!self::ready()) {
            return $done;
        }
        foreach (CarrierRule::where('is_enabled', true)->orderBy('sort')->orderBy('id')->get()->groupBy('company_uuid') as $companyUuid => $rules) {
            // the carriers' accounts are read for the organization the orders belong to
            session(['company' => $companyUuid, 'user' => null]);
            self::retire((string) $companyUuid);
            foreach (self::waiting((string) $companyUuid, $rules) as $order) {
                $rule = null;
                try {
                    $rule = $rules->first(fn (CarrierRule $rule) => self::matches($rule, $order));
                    $rule && $done[self::place($rule, $order)]++;
                } catch (\Throwable $failed) {
                    // one order failing must not keep the others from being placed
                    report($failed);
                    self::unplaced($order, $rule, 'Something went wrong while asking the carriers.');
                    $done['unplaced']++;
                }
            }
        }

        return $done;
    }

    /** Proposals whose order was assigned, finished or cancelled meanwhile are over. */
    protected static function retire(string $companyUuid): void
    {
        $proposals = CarrierBooking::where('company_uuid', $companyUuid)->where('status', CarrierBooking::PROPOSED)->whereNull('closed_at')->get();
        if ($proposals->isEmpty()) {
            return;
        }
        $still = (CarrierDispatch::$orders)::withoutGlobalScopes()->whereIn('uuid', $proposals->pluck('order_uuid')->all())->whereNull('driver_assigned_uuid')->whereNull('deleted_at')->where('status', 'created')->pluck('uuid')->all();
        foreach ($proposals->whereNotIn('order_uuid', $still) as $proposal) {
            $proposal->forceFill(['status' => CarrierBooking::SKIPPED, 'status_note' => 'The order was placed another way.', 'closed_at' => now()])->save();
        }
    }

    /**
     * The orders that have waited long enough for somebody of one's own: created, nobody assigned, not with a
     * carrier, no proposal waiting, and not looked at too recently or too often.
     *
     * @param Collection<int, CarrierRule> $rules
     *
     * @return Collection<int, Order>
     */
    public static function waiting(string $companyUuid, Collection $rules): Collection
    {
        $soonest = now()->subMinutes((int) $rules->min('wait_minutes'));
        $orders  = (CarrierDispatch::$orders)::withoutGlobalScopes()->where('company_uuid', $companyUuid)->where('status', 'created')->whereNull('driver_assigned_uuid')->whereNull('deleted_at')
            ->where('created_at', '>=', now()->subHours(self::HORIZON_HOURS))->where('created_at', '<=', $soonest)->oldest('created_at')->limit(200)->get();
        $busy = CarrierBooking::whereIn('order_uuid', $orders->pluck('uuid')->all())->whereNull('closed_at')->pluck('order_uuid')->all();

        return $orders->reject(function (Order $order) use ($busy) {
            $looked = (array) data_get($order->meta, 'carrier_rule', []);

            return in_array($order->uuid, $busy, true)
                || ($order->scheduled_at && Carbon::parse($order->scheduled_at)->isFuture())
                || (int) ($looked['tries'] ?? 0) >= self::TRIES
                || (!empty($looked['at']) && Carbon::parse($looked['at'])->gt(now()->subMinutes(self::RETRY_MINUTES)));
        })->values();
    }

    /** Whether a rule is for an order: it waited as long as the rule says, and fits what the rule is narrowed to. */
    public static function matches(CarrierRule $rule, Order $order): bool
    {
        $since = $order->scheduled_at ? Carbon::parse($order->scheduled_at) : $order->created_at;
        if (!$since || $since->gt(now()->subMinutes((int) $rule->wait_minutes))) {
            return false;
        }
        $only = (array) $rule->conditions;
        if (!empty($only['order_types']) && !in_array($order->type, $only['order_types'], true)) {
            return false;
        }
        $clock = !empty($only['from']) || !empty($only['until']) ? self::clock($rule) : '';
        if ((!empty($only['from']) && $clock < $only['from']) || (!empty($only['until']) && $clock > $only['until'])) {
            return false;
        }
        if (!empty($only['max_weight'])) {
            $order->loadMissing('payload.entities');
            $weight = CarrierDispatch::request($order)->weight();

            return $weight === null || $weight <= (float) $only['max_weight'];
        }

        return true;
    }

    /** The time of day where the organization is, as HH:MM: a rule's hours are the organization's, not the server's. */
    public static function clock(CarrierRule $rule): string
    {
        $zone = data_get(\Fleetbase\Models\Company::where('uuid', $rule->company_uuid)->first(), 'timezone');
        try {
            return now()->setTimezone($zone ?: (string) config('app.timezone', 'UTC'))->format('H:i');
        } catch (\Throwable) {
            // a time zone nobody knows: the server's clock
            return now()->format('H:i');
        }
    }

    /**
     * Asks the rule's carriers about an order and books or proposes the one the rule picks.
     *
     * @return string `booked`, `proposed` or `unplaced`
     */
    public static function place(CarrierRule $rule, Order $order): string
    {
        try {
            $offers = CarrierDispatch::quotes($order);
        } catch (\RuntimeException $cannot) {
            return self::unplaced($order, $rule, $cannot->getMessage());
        }
        $named  = array_values((array) $rule->accounts);
        $choice = self::choose($rule, collect($offers)->filter(fn (array $offer) => !$offer['cannot'] && (!$named || in_array($offer['account'], $named, true))));
        if (!$choice) {
            $reasons = collect($offers)->filter(fn (array $offer) => $offer['cannot'] && (!$named || in_array($offer['account'], $named, true)))->pluck('cannot')->unique()->implode(' ');

            return self::unplaced($order, $rule, $reasons ?: 'No carrier account is switched on for this rule.');
        }
        [$offer, $rate] = $choice;
        $why            = self::needsAsking($rule, $rate);
        if ($why === null) {
            try {
                $booking = CarrierDispatch::book($order, $offer['account'], $rate, CarrierBooking::BY_RULE);
            } catch (\RuntimeException $refused) {
                return self::unplaced($order, $rule, $refused->getMessage());
            }
            $booking->forceFill(['meta' => array_merge((array) $booking->meta, ['rule' => $rule->public_id, 'rule_name' => $rule->name])])->save();

            return 'booked';
        }
        CarrierBooking::create([
            'company_uuid'      => $order->company_uuid, 'order_uuid' => $order->uuid, 'carrier_account_uuid' => \Fleetbase\Carriers\Accounts::find($offer['account'])->uuid, 'carrier' => $offer['carrier'], 'carrier_name' => $offer['carrier_name'],
            'request_reference' => 'proposal-' . $order->public_id . '-' . now()->getTimestamp() . '-' . substr(md5((string) $offer['account'] . $rate['service']), 0, 6), 'service' => $rate['service'], 'service_name' => $rate['service_name'], 'status' => CarrierBooking::PROPOSED, 'status_note' => $why,
            'cost'              => $rate['amount'], 'customer_price' => $rate['customer_price'], 'currency' => $rate['currency'], 'booked_by' => CarrierBooking::BY_RULE, 'status_at' => now(),
            'arrives_at'        => empty($rate['arrives_at']) ? null : Carbon::parse($rate['arrives_at'])->setTimezone((string) config('app.timezone', 'UTC')),
            'meta'              => ['rule' => $rule->public_id, 'rule_name' => $rule->name, 'promised_at' => $rate['arrives_at'] ?? null],
        ]);

        return 'proposed';
    }

    /**
     * The offer and rate a rule picks from the accounts that can take the order.
     *
     * @param Collection<int, array> $offers
     *
     * @return array{0: array, 1: array}|null
     */
    public static function choose(CarrierRule $rule, Collection $offers): ?array
    {
        $named = array_values((array) $rule->accounts);
        $all   = $offers->flatMap(fn (array $offer) => collect($offer['rates'])->map(fn (array $rate) => [$offer, $rate]));
        if ($all->isEmpty()) {
            return null;
        }
        $cheapest = fn (Collection $rates) => $rates->sortBy(fn (array $pair) => $pair[1]['amount'])->first();

        return match ($rule->pick) {
            // the carriers in the order the rule names them (as the accounts are listed when it names none): the first one's best price
            'first'   => $cheapest($all->filter(fn (array $pair) => $pair[0]['account'] === ($named ? collect($named)->first(fn ($id) => $offers->contains('account', $id)) : $offers->first()['account']))),
            // the soonest promise; a carrier that promises no time comes last; the cheaper of two equal promises
            'fastest' => $all->sortBy(fn (array $pair) => [empty($pair[1]['arrives_at']) ? PHP_INT_MAX : Carbon::parse($pair[1]['arrives_at'])->getTimestamp(), $pair[1]['amount']])->first(),
            default   => $cheapest($all),
        };
    }

    /** Why a dispatcher has to say yes to a price, or null when the rule may book it. */
    public static function needsAsking(CarrierRule $rule, array $rate): ?string
    {
        $money = fn (int $amount) => $rate['currency'] . ' ' . number_format($amount / 100, 2);
        if ($rule->approval_limit === null) {
            return 'This rule asks before every booking.';
        }
        if ($rate['amount'] > $rule->approval_limit) {
            return 'Over ' . $money($rule->approval_limit) . ' an order.';
        }
        if ($rule->daily_budget !== null && self::spentToday($rule) + $rate['amount'] > $rule->daily_budget) {
            return 'Over the day’s budget of ' . $money($rule->daily_budget) . '.';
        }

        return null;
    }

    /** The rule could not place the order: that is written on it, and it is looked at again later, a few times. */
    protected static function unplaced(Order $order, ?CarrierRule $rule, string $why): string
    {
        $looked = (array) data_get($order->meta, 'carrier_rule', []);
        $tries  = (int) ($looked['tries'] ?? 0) + 1;
        $order->forceFill(['meta' => array_merge((array) $order->meta, ['carrier_rule' => ['at' => now()->toIso8601String(), 'tries' => $tries, 'rule' => $rule?->name, 'note' => mb_substr($why, 0, 300)]])])->saveQuietly();
        if ($tries >= self::TRIES && $order->tracking_number_uuid) {
            try {
                $order->insertActivity(new \Fleetbase\FleetOps\Flow\Activity(['code' => 'carrier_unplaced', 'status' => 'No carrier took this order' . ($rule ? " ({$rule->name})" : ''), 'details' => mb_substr($why, 0, 300)]), $order->getLastLocation());
            } catch (\Throwable $failed) {
                report($failed);
            }
        }

        return 'unplaced';
    }

    /* ── A dispatcher's yes or no ─────────────────────────────────────── */

    /** @return Collection<int, CarrierBooking> the proposals that wait, the oldest first */
    public static function proposals(): Collection
    {
        return self::ready() ? CarrierBooking::with('account')->where('company_uuid', session('company'))->where('status', CarrierBooking::PROPOSED)->whereNull('closed_at')->oldest('id')->get() : collect();
    }

    /**
     * Books a proposal at today's price. A price that went up since is put on the proposal and asked about again;
     * saying yes once does not raise the rule's limit for other orders.
     *
     * @throws CarrierPriceChanged
     * @throws \RuntimeException
     */
    public static function approve(CarrierBooking $proposal): CarrierBooking
    {
        if (!$proposal->isProposal()) {
            throw new \RuntimeException('That proposal is not waiting any more.');
        }
        $order = (CarrierDispatch::$orders)::withoutGlobalScopes()->where('uuid', $proposal->order_uuid)->first();
        if (!$order || !$proposal->account) {
            $proposal->forceFill(['status' => CarrierBooking::SKIPPED, 'status_note' => 'The order or the account is not there any more.', 'closed_at' => now()])->save();
            throw new \RuntimeException('The order or the carrier account is not there any more.');
        }
        try {
            $booking = CarrierDispatch::bookService($order, $proposal->account->public_id, (string) $proposal->service, (int) $proposal->cost, CarrierBooking::BY_PERSON);
        } catch (CarrierPriceChanged $changed) {
            $rate = $changed->offer['rates'][0];
            $proposal->forceFill(['cost' => $rate['amount'], 'customer_price' => $rate['customer_price'], 'status_note' => 'The price went up since this was proposed.'])->save();
            throw $changed;
        }
        $booking->forceFill(['meta' => array_merge((array) $booking->meta, array_intersect_key((array) $proposal->meta, ['rule' => 1, 'rule_name' => 1]) + ['approved' => true])])->save();

        return $booking;
    }

    public static function skip(CarrierBooking $proposal): CarrierBooking
    {
        if ($proposal->isProposal()) {
            $proposal->forceFill(['status' => CarrierBooking::SKIPPED, 'status_note' => 'Skipped by a dispatcher.', 'closed_at' => now()])->save();
            // not proposed again by itself: somebody looked and said no
            $order = (CarrierDispatch::$orders)::withoutGlobalScopes()->where('uuid', $proposal->order_uuid)->first();
            $order?->forceFill(['meta' => array_merge((array) $order->meta, ['carrier_rule' => ['at' => now()->toIso8601String(), 'tries' => self::TRIES, 'rule' => data_get($proposal->meta, 'rule_name'), 'note' => 'Skipped by a dispatcher.']])])->saveQuietly();
        }

        return $proposal;
    }
}
