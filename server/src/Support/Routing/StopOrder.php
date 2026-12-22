<?php

namespace Fleetbase\FleetOps\Support\Routing;

/**
 * The best order for one route's stops, on a matrix of drive times.
 *
 * Keeping to the windows, a late stop weighs more than any detour, then how late it is, then when
 * the route ends; without the windows only the driving counts. A pickup stays ahead of every stop
 * that comes after it now, as what is collected there may be for any of them.
 *
 * Up to EXACT_STOPS stops every order is tried. With more it starts from the order as it is, and
 * moves and turns parts of it until nothing gets better or the time is up.
 */
class StopOrder
{
    public const EXACT_STOPS = 8;
    public const TIME_LIMIT  = 2.0;

    protected const LATE_STOP   = 100000.0;
    protected const LATE_SECOND = 10.0;

    /**
     * @param array<int, array{pickup?: bool, hold?: ?string, opens?: ?int, closes?: ?int, service?: int}> $stops     as they are now; `opens` and `closes` in
     *                                                                                                                seconds from the start, `hold` is `first`, `last` or null
     * @param array<int, array<int, float>>                                                                $durations between the points: the start (0) and then the stops
     */
    public function __construct(protected array $stops, protected array $durations, protected bool $keepsWindows = true)
    {
        $this->stops = array_values($stops);
    }

    /** @return int[] the stops' places in $stops, in the best order found */
    public function best(): array
    {
        $current = array_keys($this->stops);

        return count($current) <= static::EXACT_STOPS ? $this->everyOrder($current) : $this->search($current);
    }

    /**
     * @param int[] $order
     *
     * @return array{cost: float, driving: float, late: int, ends: float}
     */
    public function measure(array $order): array
    {
        $state = ['at' => 0, 'time' => 0.0, 'driving' => 0.0, 'late' => 0, 'charge' => 0.0];
        foreach ($order as $stop) {
            $state = $this->visit($state, $stop);
        }

        return ['cost' => $this->cost($state), 'driving' => $state['driving'], 'late' => $state['late'], 'ends' => $state['time']];
    }

    protected function visit(array $state, int $stop): array
    {
        $drive  = (float) ($this->durations[$state['at']][$stop + 1] ?? 0);
        $time   = $state['time'] + $drive;
        $closes = $this->stops[$stop]['closes'] ?? null;
        $opens  = $this->stops[$stop]['opens'] ?? null;
        $lateBy = $closes === null ? 0 : max(0, $time - $closes);

        return [
            'at'      => $stop + 1,
            'time'    => max($time, $opens ?? $time) + (float) ($this->stops[$stop]['service'] ?? 0),
            'driving' => $state['driving'] + $drive,
            'late'    => $state['late'] + ($lateBy > 0 ? 1 : 0),
            'charge'  => $state['charge'] + ($lateBy > 0 ? static::LATE_STOP + $lateBy * static::LATE_SECOND : 0),
        ];
    }

    protected function cost(array $state): float
    {
        // The driving breaks a tie between two orders that end at the same time.
        return $this->keepsWindows ? $state['charge'] + $state['time'] + $state['driving'] / 1000 : $state['driving'];
    }

    /** Whether $stop may be visited while $left are still to come after it. */
    protected function mayGo(int $stop, array $left): bool
    {
        $hold = $this->stops[$stop]['hold'] ?? null;
        foreach ($left as $other) {
            if ($other === $stop) {
                continue;
            }
            $otherHold = $this->stops[$other]['hold'] ?? null;
            if ($hold === 'last' || $otherHold === 'first' || ($other < $stop && !empty($this->stops[$other]['pickup']))) {
                return false;
            }
        }

        return true;
    }

    protected function isAllowed(array $order): bool
    {
        foreach ($order as $index => $stop) {
            if (!$this->mayGo($stop, array_slice($order, $index))) {
                return false;
            }
        }

        return true;
    }

    protected function everyOrder(array $current): array
    {
        $best  = $current;
        $least = $this->measure($current)['cost'];

        $try = function (array $state, array $order, array $left) use (&$try, &$best, &$least): void {
            if (!$left) {
                $best  = $order;
                $least = $this->cost($state);

                return;
            }
            foreach ($left as $index => $stop) {
                if (!$this->mayGo($stop, $left)) {
                    continue;
                }
                $next = $this->visit($state, $stop);
                // Going on only adds to it.
                if ($this->cost($next) >= $least - 0.001) {
                    continue;
                }
                $rest = $left;
                unset($rest[$index]);
                $try($next, [...$order, $stop], $rest);
            }
        };
        $try(['at' => 0, 'time' => 0.0, 'driving' => 0.0, 'late' => 0, 'charge' => 0.0], [], $current);

        return $best;
    }

    protected function search(array $current): array
    {
        $until = microtime(true) + static::TIME_LIMIT;
        $least = $this->measure($current)['cost'];
        $count = count($current);

        do {
            $improved = false;
            for ($from = 0; $from < $count; $from++) {
                for ($to = 0; $to < $count; $to++) {
                    if ($from === $to || microtime(true) > $until) {
                        continue;
                    }
                    foreach ($this->variants($current, $from, $to) as $order) {
                        $cost = $this->measure($order)['cost'];
                        if ($cost < $least - 0.001 && $this->isAllowed($order)) {
                            [$current, $least, $improved] = [$order, $cost, true];
                        }
                    }
                }
            }
        } while ($improved && microtime(true) < $until);

        return $current;
    }

    /** One stop moved to another place, and the part between the two turned around. */
    protected function variants(array $order, int $from, int $to): array
    {
        $moved = $order;
        $stop  = array_splice($moved, $from, 1);
        array_splice($moved, $to, 0, $stop);
        if ($from > $to) {
            return [$moved];
        }

        $turned = $order;
        array_splice($turned, $from, $to - $from + 1, array_reverse(array_slice($order, $from, $to - $from + 1)));

        return [$moved, $turned];
    }
}
