<?php

namespace Fleetbase\FleetOps\Orchestration\Support;

use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Why each vehicle in a plan run could not take an order.
 *
 * The greedy engine asks this class, vehicle by vehicle, whether an order fits
 * (blocker()) and reports the answers it got. After an engine that does not
 * explain itself (VROOM's solver, the capacity engine) the controller calls
 * explain(), which checks every vehicle in the run against every unplaced order:
 * location, capacity left after the run's own assignments, skills, the driver's
 * shift against the order's window, and stop limits.
 *
 * One detail per vehicle:
 *
 *   { vehicle_id, driver_id, vehicle_label, driver_name, reason, message }
 *
 * `message` names the vehicle and its driver, e.g.
 * "GBB-1001 (Ava Driver): full — 8 of 10 kg used, this order needs 4 kg".
 *
 * Orders and vehicles are read duck-typed (data_get), so engines and tests can
 * pass plain objects as well as models.
 */
class UnplacedDiagnosis
{
    /** Capacity dimensions in the order of the demand vector: [kg, litres, pallets, parcels]. */
    protected const DIMENSIONS = [
        ['name' => 'weight', 'unit' => 'kg'],
        ['name' => 'volume', 'unit' => 'm³'],
        ['name' => 'pallet', 'unit' => 'pallets'],
        ['name' => 'parcel', 'unit' => 'parcels'],
    ];

    /**
     * The top-level reason code a detail reason counts toward when every vehicle
     * failed the same way.
     */
    protected const OVERALL = [
        'vehicle_full'            => 'capacity_exceeded',
        'vehicle_too_small'       => 'capacity_exceeded',
        'vehicle_no_capacity'     => 'capacity_exceeded',
        'missing_required_skills' => 'missing_required_skills',
        'outside_driver_shift'    => 'outside_driver_shift',
        'vehicle_no_location'     => 'vehicle_no_location',
        'max_tasks_exceeded'      => 'max_tasks_exceeded',
        'single_order_limit'      => 'no_available_vehicle',
        'invalid_order'           => 'invalid_order',
        'not_feasible'            => 'not_feasible',
    ];

    protected array $options;

    /**
     * Which checks apply:
     *   capacity      — remaining capacity against the order's demand
     *   skills        — required skills (the vehicle's and its driver's; the driver's only with ignore_vehicle_constraints)
     *   shift         — the driver's shift (or vehicle window) against the order's window
     *   location      — the vehicle needs a start location (VROOM routing)
     *   max_tasks     — the vehicle's stop limit
     *   single_order  — a vehicle takes one order only (greedy without allow_multi_order)
     *   zero_capacity_unlimited — a capacity dimension of 0 means "not set" rather than "none" (greedy)
     *   shift_day     — 'order' looks the shift up on the order's day, 'now' on today (as VROOM's payload does)
     */
    protected array $rules;

    /** Shift lookups by vehicle id and day. */
    protected array $shifts = [];

    public function __construct(array $options = [], array $rules = [])
    {
        $this->options = $options;
        $ignoreVehicle = (bool) ($options['ignore_vehicle_constraints'] ?? false);

        $this->rules = array_merge([
            'capacity'                => !$ignoreVehicle && (bool) ($options['respect_capacity'] ?? true),
            'skills'                  => (bool) ($options['respect_skills'] ?? true),
            'vehicle_skills'          => !$ignoreVehicle,
            'shift'                   => true,
            'location'                => false,
            'max_tasks'               => true,
            'single_order'            => false,
            'zero_capacity_unlimited' => false,
            'shift_day'               => 'order',
        ], $rules);
    }

    /**
     * The checks an engine applies, so the diagnosis explains what that engine
     * actually refused.
     */
    public static function forEngine(?string $engine, array $result, array $options): static
    {
        $summary       = is_array($result['summary'] ?? null) ? $result['summary'] : [];
        $capacityOnly  = ($summary['allocation_strategy'] ?? $options['allocation_strategy'] ?? null) === 'capacity_only';
        $ignoreVehicle = (bool) ($options['ignore_vehicle_constraints'] ?? false);

        return match ($engine) {
            'greedy' => new static($options, [
                'single_order'            => !(bool) ($options['allow_multi_order'] ?? true),
                'zero_capacity_unlimited' => true,
            ]),
            'capacity' => new static($options, ['shift' => false]),
            // VROOM's routing payload always carries capacity and skills; only
            // ignore_vehicle_constraints drops them. Its shift is today's.
            'vroom' => $capacityOnly
                ? new static($options, ['shift_day' => 'now'])
                : new static($options, [
                    'capacity'  => !$ignoreVehicle,
                    'skills'    => true,
                    'location'  => true,
                    'shift_day' => 'now',
                ]),
            default => new static($options),
        };
    }

    // ── Profiles ──────────────────────────────────────────────────────────────

    /**
     * What the checks need to know about a vehicle, with its capacity still free
     * (`remaining`) and its order count (`assigned`), both updated by consume().
     */
    public function vehicle($vehicle): array
    {
        $driver   = data_get($vehicle, 'driver');
        $capacity = OrchestrationPayloadBuilder::capacityVector($vehicle);
        $location = ConsolidatedPickup::resolveStart($vehicle, $this->options)['location'];
        $start    = $location ? [(float) $location->getLat(), (float) $location->getLng()] : null;
        $maxTasks = data_get($vehicle, 'max_tasks');

        return [
            'model'          => $vehicle,
            'id'             => data_get($vehicle, 'public_id'),
            'driver_id'      => data_get($driver, 'public_id'),
            'has_driver'     => $driver !== null,
            'label'          => static::vehicleLabel($vehicle),
            'driver_name'    => static::driverName($driver),
            'capacity'       => $capacity,
            'remaining'      => $capacity,
            'vehicle_skills' => static::skillNames(data_get($vehicle, 'skills'), data_get($vehicle, 'custom_fields')),
            'driver_skills'  => $driver ? static::skillNames(data_get($driver, 'skills'), data_get($driver, 'custom_fields')) : [],
            'location'       => $start,
            'max_tasks'      => is_numeric($maxTasks) && (int) $maxTasks > 0 ? (int) $maxTasks : null,
            'assigned'       => 0,
        ];
    }

    /**
     * What the checks need to know about an order.
     */
    public function order($order): array
    {
        $payload = data_get($order, 'payload');

        return [
            'id'          => (string) data_get($order, 'public_id'),
            'has_payload' => $payload !== null,
            'demand'      => OrchestrationPayloadBuilder::demand($order),
            'skills'      => static::skillNames(data_get($order, 'required_skills'), data_get($order, 'custom_fields')),
            'window'      => static::orderWindow($order),
        ];
    }

    /**
     * Take an order's demand off a vehicle's remaining capacity.
     */
    public function consume(array &$vehicle, array $order): void
    {
        foreach ($order['demand'] as $index => $amount) {
            $vehicle['remaining'][$index] = max(0, ($vehicle['remaining'][$index] ?? 0) - $amount);
        }
        $vehicle['assigned']++;
    }

    // ── Checks ────────────────────────────────────────────────────────────────

    /**
     * Why this vehicle cannot take this order, or null when it can.
     *
     * @return array{reason: string, message: string, short: string}|null
     */
    public function blocker(array $vehicle, array $order): ?array
    {
        if ($this->rules['single_order'] && $vehicle['assigned'] > 0) {
            return $this->block('single_order_limit', 'already has its one order (one order per vehicle)', 'already has its one order');
        }

        if ($this->rules['location'] && $vehicle['location'] === null) {
            return $this->block('vehicle_no_location', 'no location — neither the vehicle nor its driver has a position, so it could not be routed', 'has no location');
        }

        if ($this->rules['max_tasks'] && $vehicle['max_tasks'] !== null && $vehicle['assigned'] >= $vehicle['max_tasks']) {
            return $this->block('max_tasks_exceeded', sprintf('has reached its limit of %d stops', $vehicle['max_tasks']), 'has no stops left');
        }

        if ($this->rules['skills'] && !empty($order['skills'])) {
            $blocked = $this->skillsBlocker($vehicle, $order['skills']);
            if ($blocked) {
                return $blocked;
            }
        }

        if ($this->rules['capacity']) {
            $blocked = $this->capacityBlocker($vehicle, $order['demand']);
            if ($blocked) {
                return $blocked;
            }
        }

        if ($this->rules['shift'] && $order['window'] !== null) {
            $blocked = $this->shiftBlocker($vehicle, $order['window']);
            if ($blocked) {
                return $blocked;
            }
        }

        return null;
    }

    protected function skillsBlocker(array $vehicle, array $required): ?array
    {
        $useVehicle = $this->rules['vehicle_skills'];
        $has        = $useVehicle ? array_merge($vehicle['vehicle_skills'], $vehicle['driver_skills']) : $vehicle['driver_skills'];
        $hasKeys    = array_map([OrchestrationPayloadBuilder::class, 'skillKey'], $has);
        $missing    = array_values(array_filter($required, fn ($skill) => !in_array(OrchestrationPayloadBuilder::skillKey($skill), $hasKeys, true)));
        if (empty($missing)) {
            return null;
        }

        $list = static::listWords($missing);
        $noun = count($missing) === 1 ? 'skill' : 'skills';
        $who  = match (true) {
            !$useVehicle && $vehicle['has_driver'] => 'driver lacks',
            !$useVehicle                           => 'no driver to bring',
            $vehicle['has_driver']                 => 'neither the vehicle nor its driver has',
            default                                => 'vehicle (no driver) lacks',
        };

        return $this->block('missing_required_skills', sprintf('%s %s %s', $who, $noun, $list), 'lacks ' . $list);
    }

    protected function capacityBlocker(array $vehicle, array $demand): ?array
    {
        foreach (self::DIMENSIONS as $index => $dimension) {
            $need = (int) ($demand[$index] ?? 0);
            if ($need <= 0) {
                continue;
            }

            $capacity  = (int) ($vehicle['capacity'][$index] ?? 0);
            $remaining = (int) ($vehicle['remaining'][$index] ?? 0);
            if ($capacity <= 0 && $this->rules['zero_capacity_unlimited']) {
                continue;
            }
            if ($need <= $remaining) {
                continue;
            }

            $needText = static::amount($need, $index);
            if ($capacity <= 0) {
                return $this->block('vehicle_no_capacity', sprintf('no %s capacity set (0 %s), this order needs %s', $dimension['name'], $dimension['unit'], $needText), sprintf('has no %s capacity set', $dimension['name']));
            }
            if ($need > $capacity) {
                return $this->block('vehicle_too_small', sprintf('too small — holds %s, this order needs %s', static::amount($capacity, $index), $needText), 'is too small');
            }

            $used = $capacity - $remaining;

            return $this->block('vehicle_full', sprintf('full — %s of %s used, this order needs %s', static::number($used, $index), static::amount($capacity, $index), $needText), 'is full');
        }

        return null;
    }

    protected function shiftBlocker(array $vehicle, array $window): ?array
    {
        [$windowStart, $windowEnd] = $window;
        $day                       = $this->rules['shift_day'] === 'now' ? Carbon::now() : $windowStart;
        $shift                     = $this->shiftFor($vehicle, $day);
        if ($shift === null) {
            return null;
        }

        [$shiftStart, $shiftEnd, $kind] = $shift;
        $sameDay                        = $shiftStart->isSameDay($windowStart);
        $shiftText                      = static::range($shiftStart, $shiftEnd, !$sameDay);
        $windowText                     = static::range($windowStart, $windowEnd, !$sameDay);

        if ($shiftEnd->lt($windowStart)) {
            return $this->block('outside_driver_shift', sprintf("%s %s ends before the order's window %s", $kind, $shiftText, $windowText), 'is off shift then');
        }
        if ($shiftStart->gt($windowEnd)) {
            return $this->block('outside_driver_shift', sprintf("%s %s starts after the order's window %s", $kind, $shiftText, $windowText), 'is off shift then');
        }

        return null;
    }

    /**
     * The window the vehicle works in, as the payload builder reads it: the
     * driver's own window, else the driver's shift on that day, else the
     * vehicle's window. [start, end, 'shift'|'window'] or null.
     */
    protected function shiftFor(array $vehicle, Carbon $day): ?array
    {
        $key = $vehicle['id'] . '|' . $day->toDateString();
        if (array_key_exists($key, $this->shifts)) {
            return $this->shifts[$key];
        }

        $model  = $vehicle['model'];
        $driver = data_get($model, 'driver');
        $shift  = null;

        $driverStart = static::date(data_get($driver, 'time_window_start'));
        $driverEnd   = static::date(data_get($driver, 'time_window_end'));
        if ($driverStart && $driverEnd) {
            $shift = [$driverStart, $driverEnd, "driver's window"];
        } elseif ($driver && method_exists($driver, 'activeShiftFor')) {
            try {
                $item  = $driver->activeShiftFor($day);
                $start = static::date(data_get($item, 'start_at'));
                $end   = static::date(data_get($item, 'end_at'));
                if ($start && $end) {
                    $shift = [$start, $end, 'shift'];
                }
            } catch (\Throwable) {
                $shift = null;
            }
        }

        if ($shift === null) {
            $vehicleStart = static::date(data_get($model, 'time_window_start'));
            $vehicleEnd   = static::date(data_get($model, 'time_window_end'));
            if ($vehicleStart && $vehicleEnd) {
                $shift = [$vehicleStart, $vehicleEnd, "vehicle's window"];
            }
        }

        return $this->shifts[$key] = $shift;
    }

    protected function block(string $reason, string $message, string $short): array
    {
        return ['reason' => $reason, 'message' => $message, 'short' => $short];
    }

    /**
     * The public detail for a vehicle that could not take an order.
     */
    public function detail(array $vehicle, array $blocker): array
    {
        $who = $vehicle['label'] . ($vehicle['driver_name'] ? ' (' . $vehicle['driver_name'] . ')' : '');

        return [
            'vehicle_id'    => $vehicle['id'],
            'driver_id'     => $vehicle['driver_id'],
            'vehicle_label' => $vehicle['label'],
            'driver_name'   => $vehicle['driver_name'],
            'reason'        => $blocker['reason'],
            'message'       => $who . ': ' . $blocker['message'],
            'short'         => $blocker['short'],
        ];
    }

    // ── After a run ───────────────────────────────────────────────────────────

    /**
     * Add `details` to every reason that has none, and a message summarising
     * them. An order an engine left unexplained also gets the reason every
     * vehicle shares, when they share one.
     *
     * @param array<string, array> $reasons UnassignedReasons::fromResult() output
     */
    public static function explain(array $reasons, array $result, Collection $orders, Collection $vehicles, array $options, ?string $engine): array
    {
        if (empty($reasons) || $vehicles->isEmpty()) {
            return $reasons;
        }

        $diagnosis = static::forEngine($engine, $result, $options);
        $byOrder   = $orders->keyBy(fn ($order) => (string) data_get($order, 'public_id'));
        $profiles  = [];
        $pool      = [];
        foreach ($vehicles->values() as $vehicle) {
            $pool[(string) data_get($vehicle, 'public_id')] = $diagnosis->vehicle($vehicle);
        }

        // What the run already put on each vehicle.
        foreach ((array) ($result['assignments'] ?? []) as $assignment) {
            $vehicleId = (string) ($assignment['vehicle_id'] ?? '');
            $order     = $byOrder->get((string) ($assignment['order_id'] ?? ''));
            if (!isset($pool[$vehicleId]) || !$order) {
                continue;
            }
            $orderId              = (string) data_get($order, 'public_id');
            $profiles[$orderId] ??= $diagnosis->order($order);
            $diagnosis->consume($pool[$vehicleId], $profiles[$orderId]);
        }

        $default = UnassignedReasons::ENGINE_DEFAULTS[$engine] ?? 'not_placed';
        foreach ($reasons as $orderId => $entry) {
            if (!empty($entry['details'])) {
                continue;
            }

            $orderId      = (string) $orderId;
            $order        = $byOrder->get($orderId);
            $orderBlocker = $diagnosis->orderBlocker($order, $entry);
            if (!$orderBlocker) {
                $profiles[$orderId] ??= $diagnosis->order($order);
            }
            $details = [];
            foreach ($pool as $vehicle) {
                $blocker   = $orderBlocker ?? $diagnosis->blocker($vehicle, $profiles[$orderId]);
                $details[] = $diagnosis->detail($vehicle, $blocker ?? $diagnosis->unexplained($engine));
            }

            $reasons[$orderId] = static::entry($entry['reason'] === $default ? static::overallReason($details, $entry['reason']) : $entry['reason'], $details, $entry['reason'] === 'invalid_order' ? $entry['message'] : null);
        }

        return $reasons;
    }

    /**
     * A problem with the order itself, which every vehicle shares.
     */
    protected function orderBlocker($order, array $entry): ?array
    {
        if (($entry['reason'] ?? null) === 'invalid_order') {
            $message = rtrim((string) ($entry['message'] ?? ''), '.');

            return $this->block('invalid_order', 'the order itself cannot be planned — ' . lcfirst($message), $message);
        }
        if (!$order) {
            return $this->block('invalid_order', 'the order was not found in this run', 'not found');
        }
        if ($this->rules['capacity'] && data_get($order, 'payload') === null) {
            return $this->block('invalid_order', 'the order has no payload, so its size is unknown', 'has no payload');
        }

        return null;
    }

    /**
     * What to say for a vehicle that passes every check the engine applies.
     */
    protected function unexplained(?string $engine): array
    {
        if ($engine === 'vroom') {
            return $this->block('not_feasible', 'passes the capacity, skills and shift checks, but the solver could not fit this order into its route (travel time, time windows or stop limits)', 'could not fit it into its route');
        }

        return $this->block('not_feasible', 'passes the capacity, skills and shift checks, but the engine did not place this order on it', 'was not given it');
    }

    // ── Wording ───────────────────────────────────────────────────────────────

    /**
     * A reason entry with its details and a message summarising them.
     */
    public static function entry(string $reason, array $details, ?string $message = null): array
    {
        return [
            'reason'  => $reason,
            'message' => $message ?? static::summarise($details) ?? UnassignedReasons::describe($reason)['message'],
            'details' => array_map(fn (array $detail) => array_diff_key($detail, ['short' => true]), $details),
        ];
    }

    /**
     * The top-level code when every vehicle failed the same way, else $fallback.
     */
    public static function overallReason(array $details, string $fallback): string
    {
        $codes = array_values(array_unique(array_map(fn (array $detail) => self::OVERALL[$detail['reason']] ?? $fallback, $details)));

        return count($codes) === 1 ? $codes[0] : $fallback;
    }

    /**
     * "Neither vehicle fits: GBB-1001 is full, GBB-1002 lacks cold-chain.".
     */
    public static function summarise(array $details): ?string
    {
        $count = count($details);
        if ($count === 0) {
            return null;
        }

        $lead = match ($count) {
            1       => 'The only vehicle doesn\'t fit',
            2       => 'Neither vehicle fits',
            default => sprintf('None of the %d vehicles fits', $count),
        };

        $shorts = array_values(array_unique(array_map(fn (array $detail) => $detail['short'] ?? $detail['reason'], $details)));
        if ($count > 1 && count($shorts) === 1) {
            $all = $count === 2 ? 'both' : 'all';

            return sprintf('%s: %s %s.', $lead, $all, static::plural($shorts[0]));
        }

        $parts = array_map(fn (array $detail) => $detail['vehicle_label'] . ' ' . ($detail['short'] ?? $detail['reason']), array_slice($details, 0, 4));
        if ($count > 4) {
            $parts[] = sprintf('and %d more', $count - 4);
        }

        return sprintf('%s: %s.', $lead, implode(', ', $parts));
    }

    /**
     * "is full" → "are full", "lacks x" → "lack x", "has no y" → "have no y".
     */
    protected static function plural(string $short): string
    {
        return preg_replace(['/^is /', '/^has /', '/^lacks /', '/^was /'], ['are ', 'have ', 'lack ', 'were '], $short);
    }

    public static function vehicleLabel($vehicle): string
    {
        foreach (['plate_number', 'name', 'display_name', 'call_sign', 'internal_id', 'public_id'] as $key) {
            $value = data_get($vehicle, $key);
            if (is_scalar($value) && trim((string) $value) !== '') {
                return trim((string) $value);
            }
        }

        return 'Vehicle';
    }

    public static function driverName($driver): ?string
    {
        if (!$driver) {
            return null;
        }

        try {
            $name = data_get($driver, 'name');
        } catch (\Throwable) {
            $name = null;
        }

        return is_scalar($name) && trim((string) $name) !== '' ? trim((string) $name) : null;
    }

    /**
     * Skill names as they are stored: the skills list, plus custom fields set to
     * true (what OrchestrationPayloadBuilder::resolveSkills() hashes).
     */
    public static function skillNames($skills, $customFields = []): array
    {
        if (is_string($skills)) {
            $decoded = json_decode($skills, true);
            $skills  = is_array($decoded) ? $decoded : [$skills];
        }

        $names = [];
        foreach (is_iterable($skills) ? $skills : [] as $skill) {
            if (is_string($skill) && $skill !== '') {
                $names[] = $skill;
            }
        }
        foreach (is_iterable($customFields) ? $customFields : [] as $key => $value) {
            if ($value === true || $value === 'true' || $value === '1' || $value === 1) {
                $names[] = (string) $key;
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * The order's window as the payload builder sends it to VROOM: its explicit
     * window, else four hours from scheduled_at. [Carbon start, Carbon end] or null.
     */
    public static function orderWindow($order): ?array
    {
        $start = static::date(data_get($order, 'time_window_start'));
        $end   = static::date(data_get($order, 'time_window_end'));
        if ($start && $end) {
            return [$start, $end];
        }

        $scheduled = static::date(data_get($order, 'scheduled_at'));

        return $scheduled ? [$scheduled, $scheduled->copy()->addHours(4)] : null;
    }

    protected static function date($value): ?Carbon
    {
        if ($value instanceof \DateTimeInterface) {
            return Carbon::instance($value);
        }
        if (is_string($value) && $value !== '') {
            try {
                return Carbon::parse($value);
            } catch (\Throwable) {
                return null;
            }
        }

        return null;
    }

    protected static function range(Carbon $start, Carbon $end, bool $withDate): string
    {
        $prefix = $withDate ? $start->format('M j') . ' ' : '';

        return $prefix . $start->format('H:i') . '–' . $end->format('H:i');
    }

    /**
     * A capacity value in its unit: kg, m³ (stored as litres), pallets, parcels.
     */
    protected static function amount(int $value, int $index): string
    {
        return static::number($value, $index) . ' ' . self::DIMENSIONS[$index]['unit'];
    }

    protected static function number(int $value, int $index): string
    {
        if ($index === 1) {
            return rtrim(rtrim(number_format($value / 1000, 3, '.', ''), '0'), '.');
        }

        return (string) $value;
    }

    protected static function listWords(array $words): string
    {
        if (count($words) <= 1) {
            return (string) ($words[0] ?? '');
        }

        $last = array_pop($words);

        return implode(', ', $words) . ' and ' . $last;
    }
}
