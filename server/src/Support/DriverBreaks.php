<?php

namespace Fleetbase\FleetOps\Support;

use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\DriverBreak;
use Illuminate\Support\Carbon;

/**
 * A driver's breaks: starting one, ending one, and the one they are on now.
 *
 * While a break runs the driver stays online and keeps sharing their location,
 * but `drivers.break_started_at` is set: dispatch sees the driver on a break and
 * no new offers are sent to them (Support\DriverMatching). Every break is kept
 * in `driver_breaks`, so the hours a driver has driven since their last break
 * are counted on the server (Support\DriverHours) and survive a phone change.
 *
 * The phone says when a break started and ended. A break started with no
 * signal is sent later, and the time it was taken is what counts, not when it
 * reached the server; a time in the future or from long ago is not believed.
 */
class DriverBreaks
{
    /** The furthest back a phone's own time for a break is believed. */
    public const MAX_BACKDATE_HOURS = 16;

    public static function current(Driver $driver): ?DriverBreak
    {
        if (!$driver->uuid) {
            return null;
        }

        return DriverBreak::where('driver_uuid', $driver->uuid)->whereNull('ended_at')->latest('started_at')->first();
    }

    /**
     * Start a break, or keep the one already running (starting twice is the same
     * break: a request sent again after no answer must not make a second).
     */
    public static function start(Driver $driver, $at = null, ?int $plannedMinutes = null): DriverBreak
    {
        $at = static::believable($at);

        $open = static::current($driver);
        if ($open) {
            if ($plannedMinutes && !$open->planned_minutes) {
                $open->update(['planned_minutes' => $plannedMinutes]);
            }
            static::mark($driver, $open->started_at);

            return $open;
        }

        $break = DriverBreak::create([
            'company_uuid'    => $driver->company_uuid,
            'driver_uuid'     => $driver->uuid,
            'started_at'      => $at,
            'planned_minutes' => $plannedMinutes ? max(1, min(600, $plannedMinutes)) : null,
        ]);

        // A driver who is off duty is not shown on a break; the record is kept for their hours.
        if ($driver->online) {
            static::mark($driver, $at);
        }

        return $break;
    }

    /**
     * End the break that is running. Ending when there is none is not an error:
     * the second of two requests for the same tap finds it already ended.
     */
    public static function end(Driver $driver, $at = null): ?DriverBreak
    {
        $at   = static::believable($at);
        $open = static::current($driver);

        if ($open) {
            $open->update(['ended_at' => $at->lessThan($open->started_at) ? $open->started_at : $at]);
        }
        static::mark($driver, null);

        return $open ? $open->fresh() : DriverBreak::where('driver_uuid', $driver->uuid)->latest('started_at')->first();
    }

    /** Close a break left running, for a driver going off duty. */
    public static function closeOpen(Driver $driver, ?Carbon $at = null): void
    {
        if (!$driver->uuid) {
            return;
        }

        try {
            DriverBreak::where('driver_uuid', $driver->uuid)->whereNull('ended_at')->update(['ended_at' => $at ?? Carbon::now()]);
            if ($driver->break_started_at) {
                $driver->break_started_at = null;
                $driver->saveQuietly();
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * Breaks that touch a window, oldest first, each clipped to it. A break still
     * running counts up to `$to`.
     *
     * @return array<int, array{0: int, 1: int}> pairs of unix seconds
     */
    public static function within(Driver $driver, Carbon $from, Carbon $to): array
    {
        return DriverBreak::where('driver_uuid', $driver->uuid)
            ->where('started_at', '<', $to)
            ->where(fn ($query) => $query->whereNull('ended_at')->orWhere('ended_at', '>', $from))
            ->orderBy('started_at')
            ->get()
            ->map(function (DriverBreak $break) use ($from, $to) {
                $start = max($break->started_at->getTimestamp(), $from->getTimestamp());
                $end   = min(($break->ended_at ?? $to)->getTimestamp(), $to->getTimestamp());

                return [$start, $end];
            })
            ->filter(fn ($pair) => $pair[1] > $pair[0])
            ->values()
            ->all();
    }

    protected static function mark(Driver $driver, ?Carbon $at): void
    {
        $current = $driver->break_started_at;
        if (($current === null && $at === null) || ($current && $at && $current->equalTo($at))) {
            return;
        }

        $driver->break_started_at = $at;
        $driver->saveQuietly();
        $driver->invalidateApiCache();
    }

    /** The phone's time when it is believable, else now. */
    public static function believable($at): Carbon
    {
        $now = Carbon::now();
        if (!$at) {
            return $now;
        }

        try {
            $time = Carbon::parse($at)->utc();
        } catch (\Throwable $e) {
            return $now;
        }

        if ($time->greaterThan($now->copy()->addMinutes(2)) || $time->lessThan($now->copy()->subHours(static::MAX_BACKDATE_HOURS))) {
            return $now;
        }

        return $time->greaterThan($now) ? $now : $time;
    }
}
