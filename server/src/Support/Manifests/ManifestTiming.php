<?php

namespace Fleetbase\FleetOps\Support\Manifests;

use Carbon\Carbon;

/**
 * How a route (manifest) is doing against its plan, stop by stop: the Scope › Routes tab
 * (fleetbase/fleetbase#377) shows each stop as on time, delayed, not visited, current or
 * upcoming, and each route as scheduled, in progress, delayed or completed.
 *
 * A stop is judged on its planned arrival (`estimated_arrival`) and its actual arrival:
 *  - completed: on time, or delayed when it arrived more than GRACE_S after the plan;
 *  - skipped: not visited;
 *  - the first open stop (or the one arrived at): current, delayed once its plan has passed;
 *  - any other open stop: upcoming, delayed once its plan has passed.
 * A stop with no plan is never late.
 *
 * Works on plain stop values (status, estimated_arrival, actual_arrival), so it needs no
 * database: ManifestDispatchController::day passes the loaded stops.
 */
class ManifestTiming
{
    /** How late a stop may be and still count as on time, in seconds. */
    public const GRACE_S = 300;

    public const ON_TIME     = 'on_time';
    public const DELAYED     = 'delayed';
    public const NOT_VISITED = 'not_visited';
    public const CURRENT     = 'current';
    public const UPCOMING    = 'upcoming';

    public const STATE_SCHEDULED   = 'scheduled';
    public const STATE_IN_PROGRESS = 'in_progress';
    public const STATE_DELAYED     = 'delayed';
    public const STATE_COMPLETED   = 'completed';

    /**
     * Each stop's timing, in the stops' order, and the route's state.
     *
     * @param iterable    $stops          Each with status, estimated_arrival and actual_arrival (object or array)
     * @param string|null $manifestStatus The manifest's own status
     *
     * @return array{stops: array<int, array{timing: string, late_s: int}>, state: string, late_s: int}
     */
    public static function of(iterable $stops, ?string $manifestStatus = null, ?Carbon $now = null): array
    {
        $now     = $now ?? now();
        $list    = [];
        $current = null;

        foreach ($stops as $stop) {
            $list[] = $stop;
        }

        foreach ($list as $index => $stop) {
            if (static::value($stop, 'status') === 'arrived') {
                $current = $index;
                break;
            }
        }
        if ($current === null) {
            foreach ($list as $index => $stop) {
                if (!static::isDone($stop)) {
                    $current = $index;
                    break;
                }
            }
        }

        $timings = [];
        $lateNow = 0;
        foreach ($list as $index => $stop) {
            $timing    = static::stop($stop, $index === $current, $now);
            $timings[] = $timing;
            // How late the route runs now: its open stops' lateness, not the stops it has already made up.
            if (!static::isDone($stop)) {
                $lateNow = max($lateNow, $timing['late_s']);
            }
        }

        return [
            'stops'  => $timings,
            'state'  => static::state($list, $manifestStatus, $lateNow),
            'late_s' => $lateNow,
        ];
    }

    /**
     * One stop's timing.
     *
     * @return array{timing: string, late_s: int}
     */
    public static function stop($stop, bool $isCurrent, ?Carbon $now = null): array
    {
        $now     = $now ?? now();
        $status  = static::value($stop, 'status');
        $planned = static::time(static::value($stop, 'estimated_arrival'));
        $actual  = static::time(static::value($stop, 'actual_arrival'));

        if ($status === 'skipped') {
            return ['timing' => self::NOT_VISITED, 'late_s' => 0];
        }

        if ($status === 'completed') {
            $late = $planned && $actual ? max(0, $actual->getTimestamp() - $planned->getTimestamp()) : 0;

            return ['timing' => $late > self::GRACE_S ? self::DELAYED : self::ON_TIME, 'late_s' => $late];
        }

        // Arrived (and still there) is judged on when it arrived; an open stop on how far past its plan it is now.
        $at   = $status === 'arrived' && $actual ? $actual : $now;
        $late = $planned ? max(0, $at->getTimestamp() - $planned->getTimestamp()) : 0;
        if ($late > self::GRACE_S) {
            return ['timing' => self::DELAYED, 'late_s' => $late];
        }

        return ['timing' => $isCurrent ? self::CURRENT : self::UPCOMING, 'late_s' => 0];
    }

    protected static function state(array $stops, ?string $manifestStatus, int $lateNow): string
    {
        if ($manifestStatus === 'completed' || ($stops && count(array_filter($stops, fn ($stop) => !static::isDone($stop))) === 0)) {
            return self::STATE_COMPLETED;
        }

        $started = in_array($manifestStatus, ['in_progress', 'active'], true)
            || count(array_filter($stops, fn ($stop) => static::isDone($stop) || static::value($stop, 'status') === 'arrived')) > 0;

        if (!$started) {
            return $lateNow > self::GRACE_S ? self::STATE_DELAYED : self::STATE_SCHEDULED;
        }

        return $lateNow > self::GRACE_S ? self::STATE_DELAYED : self::STATE_IN_PROGRESS;
    }

    protected static function isDone($stop): bool
    {
        return in_array(static::value($stop, 'status'), ['completed', 'skipped'], true);
    }

    protected static function value($stop, string $key)
    {
        return is_array($stop) ? ($stop[$key] ?? null) : ($stop->{$key} ?? null);
    }

    protected static function time($value): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            return $value instanceof Carbon ? $value : Carbon::parse($value);
        } catch (\Throwable $e) {
            return null;
        }
    }
}
