<?php

namespace Fleetbase\FleetOps\Support;

use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\DriverDutyPeriod;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * A driver's hours against their organization's drivers' hours rules: how long
 * they can drive before a break, how much driving is left today, how long they
 * have been on duty and how much of the week is used.
 *
 * What is counted:
 *   - On duty: the driver's online periods (Support\DriverDuty). A day of duty
 *     starts after a rest long enough to count as a daily rest.
 *   - Driving: worked out from the positions the app reports while online, by
 *     speed. It is a guide for the driver, not a tachograph record.
 *   - Breaks: the breaks the driver took (Support\DriverBreaks) and any time off
 *     duty inside the day. Under the US rules any 30 minutes not driving counts.
 *
 * The rules are the organization's choice (NavigatorSettings `hoursOfServiceRules`).
 */
class DriverHours
{
    /** Slots the day is cut into when working out what the driver was doing. */
    protected const SLOT = 60;

    /** Faster than this between two positions is driving (9 km/h). */
    protected const DRIVING_SPEED_MS = 2.5;

    /** Two positions further apart than this are not joined: the phone was not reporting. */
    protected const MAX_GAP_S = 300;

    /** A stop shorter than this between two stretches of driving is part of the driving (lights, junctions). */
    protected const BRIDGE_S = 120;

    public const RULE_SETS = [
        // Regulation (EC) 561/2006 and the GB domestic retained version.
        'eu' => [
            'key'                      => 'eu',
            'break_after_s'            => 16200,   // 4 h 30 driving
            'break_length_s'           => 2700,    // 45 min
            'break_split_s'            => [900, 1800], // or 15 then 30
            'break_any_non_driving'    => false,
            'daily_driving_s'          => 32400,   // 9 h
            'daily_driving_extended_s' => 36000, // 10 h
            'extended_days_per_week'   => 2,
            'duty_window_s'            => 46800,   // 13 h: 24 h less the 11 h daily rest
            'daily_rest_s'             => 39600,   // 11 h
            'reduced_rest_s'           => 32400,   // 9 h
            'weekly_s'                 => 201600,  // 56 h driving
            'weekly_kind'              => 'driving_week',
            'fortnight_s'              => 324000,  // 90 h over two weeks
        ],
        // US FMCSA property-carrying rules (49 CFR 395).
        'us_fmcsa' => [
            'key'                      => 'us_fmcsa',
            'break_after_s'            => 28800,   // 8 h driving
            'break_length_s'           => 1800,    // 30 min
            'break_split_s'            => null,
            'break_any_non_driving'    => true,
            'daily_driving_s'          => 39600,   // 11 h
            'daily_driving_extended_s' => null,
            'extended_days_per_week'   => null,
            'duty_window_s'            => 50400,   // 14 h
            'daily_rest_s'             => 36000,   // 10 h
            'reduced_rest_s'           => 36000,
            'weekly_s'                 => 252000,  // 70 h on duty in 8 days
            'weekly_kind'              => 'duty_8_days',
            'fortnight_s'              => null,
        ],
    ];

    /** The organization's rule set, or null when it does not hold its drivers to one. */
    public static function rulesFor(?string $companyUuid): ?array
    {
        $key = NavigatorSettings::hoursRules($companyUuid);

        return static::RULE_SETS[$key] ?? null;
    }

    /**
     * The driver's clocks now. Null when the organization has no rule set.
     */
    public static function clocks(Driver $driver, ?string $timezone = null, ?Carbon $now = null): ?array
    {
        $rules = static::rulesFor($driver->company_uuid);
        if (!$rules) {
            return null;
        }

        $now      = ($now ?? Carbon::now())->copy()->utc();
        $timezone = DriverShifts::timezone($driver, $timezone);

        // A driver found online with no record of it gets one (as the day summary does).
        DriverDuty::reconcile($driver);

        // ── The day of duty: the online periods since the last daily rest ──
        $periods = DriverDutyPeriod::where('driver_uuid', $driver->uuid)
            ->where('started_at', '<', $now)
            ->where(fn ($query) => $query->whereNull('ended_at')->orWhere('ended_at', '>', $now->copy()->subDays(9)))
            ->orderBy('started_at')
            ->get(['started_at', 'ended_at'])
            ->map(fn ($period) => [$period->started_at->getTimestamp(), min(($period->ended_at ?? $now)->getTimestamp(), $now->getTimestamp())])
            ->filter(fn ($pair) => $pair[1] >= $pair[0])
            ->values()
            ->all();

        $blocks = [];
        foreach ($periods as [$start, $end]) {
            $last = count($blocks) - 1;
            if ($last >= 0 && $start - $blocks[$last]['end'] < $rules['reduced_rest_s']) {
                $blocks[$last]['end']       = max($blocks[$last]['end'], $end);
                $blocks[$last]['periods'][] = [$start, $end];
                continue;
            }
            $blocks[] = ['start' => $start, 'end' => $end, 'periods' => [[$start, $end]]];
        }

        $current  = end($blocks) ?: null;
        $previous = count($blocks) > 1 ? $blocks[count($blocks) - 2] : null;
        // Off duty for a full rest: the next day of duty has not begun.
        if ($current && !$driver->online && $now->getTimestamp() - $current['end'] >= $rules['reduced_rest_s']) {
            $previous = $current;
            $current  = null;
        }

        $dutyStart = $current ? $current['start'] : null;
        $nowTs     = $now->getTimestamp();

        // ── What each minute of the day was: driving, other work, a break ──
        $slots    = [];
        $segments = [];
        if ($dutyStart !== null) {
            $base  = $dutyStart;
            $count = max(1, (int) ceil(($nowTs - $base) / static::SLOT));
            $slots = array_fill(0, $count, 'break');
            foreach ($current['periods'] as [$start, $end]) {
                static::paint($slots, $base, $start, $end, 'work');
            }
            foreach (static::drivingIntervals($driver, Carbon::createFromTimestamp($dutyStart), $now) as [$start, $end]) {
                static::paint($slots, $base, $start, $end, 'driving');
            }
            foreach (DriverBreaks::within($driver, Carbon::createFromTimestamp($dutyStart), $now) as [$start, $end]) {
                static::paint($slots, $base, $start, $end, 'break');
            }
            $segments = static::runs($slots, $base);
        }

        // ── Driving since the last break that counts ──
        $drivenSinceBreak = 0;
        $firstPartTaken   = false;
        $lastBreak        = null;
        foreach ($segments as $segment) {
            $length = $segment['to'] - $segment['from'];
            $pause  = $segment['kind'] === 'break' || ($rules['break_any_non_driving'] && $segment['kind'] === 'work');
            if ($segment['kind'] === 'driving') {
                $drivenSinceBreak += $length;
                continue;
            }
            if (!$pause) {
                continue;
            }
            $counts = 'none';
            if ($length >= $rules['break_length_s']) {
                $counts = 'full';
            } elseif ($rules['break_split_s'] && $firstPartTaken && $length >= $rules['break_split_s'][1]) {
                $counts = 'second_part';
            } elseif ($rules['break_split_s'] && !$firstPartTaken && $length >= $rules['break_split_s'][0]) {
                $counts = 'first_part';
            }
            if ($counts === 'full' || $counts === 'second_part') {
                $drivenSinceBreak = 0;
                $firstPartTaken   = false;
            } elseif ($counts === 'first_part') {
                $firstPartTaken = true;
            }
            // A pause the driver chose, or a long enough one, is "your last break"; a stop at a door is not.
            if ($counts !== 'none' || $length >= 600) {
                $lastBreak = ['started_at' => static::iso($segment['from']), 'ended_at' => static::iso($segment['to']), 'seconds' => $length, 'counts' => $counts];
            }
        }
        // A break running now: the time so far is already in the segments; say what it will count as at its end.
        $onBreak = DriverBreaks::current($driver);

        $breakLeft = max(0, $rules['break_after_s'] - $drivenSinceBreak);
        $needed    = $firstPartTaken && $rules['break_split_s'] ? $rules['break_split_s'][1] : $rules['break_length_s'];

        // ── Today, the duty window, the week ──
        $drivenToday   = array_sum(array_map(fn ($segment) => $segment['kind'] === 'driving' ? $segment['to'] - $segment['from'] : 0, $segments));
        $dutyElapsed   = $dutyStart !== null ? $nowTs - $dutyStart : 0;
        $localNow      = $now->copy()->setTimezone($timezone);
        $weekStart     = $localNow->copy()->startOfWeek(Carbon::MONDAY);
        $todayStart    = $localNow->copy()->startOfDay();

        $extended = null;
        $week     = null;
        if ($rules['weekly_kind'] === 'driving_week') {
            $pastDays     = static::drivingByDay($driver, $timezone, $weekStart->copy()->subWeek(), $todayStart);
            $thisWeekPast = 0;
            $lastWeek     = 0;
            $longDays     = 0;
            foreach ($pastDays as $date => $seconds) {
                if ($date >= $weekStart->toDateString()) {
                    $thisWeekPast += $seconds;
                    if ($seconds > $rules['daily_driving_s']) {
                        $longDays++;
                    }
                } else {
                    $lastWeek += $seconds;
                }
            }
            $today    = static::drivingSeconds($driver, $todayStart->copy()->utc(), $now);
            $used     = $thisWeekPast + $today;
            $week     = [
                'kind'      => 'driving_week',
                'used_s'    => $used,
                'limit_s'   => $rules['weekly_s'],
                'left_s'    => max(0, $rules['weekly_s'] - $used),
                'fortnight' => $rules['fortnight_s'] ? ['used_s' => $used + $lastWeek, 'limit_s' => $rules['fortnight_s'], 'left_s' => max(0, $rules['fortnight_s'] - $used - $lastWeek)] : null,
            ];
            if ($rules['daily_driving_extended_s']) {
                $extended = ['limit_s' => $rules['daily_driving_extended_s'], 'per_week' => $rules['extended_days_per_week'], 'used' => $longDays];
            }
        } else {
            $duty = DriverDuty::within($driver, $now->copy()->subDays(8), $now);
            $used = (int) ($duty['seconds'] ?? 0);
            $week = ['kind' => 'duty_8_days', 'used_s' => $used, 'limit_s' => $rules['weekly_s'], 'left_s' => max(0, $rules['weekly_s'] - $used), 'fortnight' => null];
        }

        // An extension is only there to take while the week has one left.
        $dailyLimit = $rules['daily_driving_s'];

        $shift     = DriverShifts::todayFor($driver, $timezone, $now);
        $windowEnd = $dutyStart !== null ? $dutyStart + $rules['duty_window_s'] : null;
        $shiftEnd  = $shift && $shift->end_at ? $shift->end_at->getTimestamp() : null;
        $restFrom  = $shiftEnd ?? $windowEnd;

        $lastRest = null;
        if ($previous && $dutyStart !== null) {
            $seconds  = $dutyStart - $previous['end'];
            $lastRest = ['seconds' => $seconds, 'required_s' => $rules['daily_rest_s'], 'reduced_s' => $rules['reduced_rest_s'] !== $rules['daily_rest_s'] ? $rules['reduced_rest_s'] : null, 'enough' => $seconds >= $rules['daily_rest_s']];
        }

        return [
            'rules'           => $rules,
            'as_of'           => $now->toIso8601String(),
            'timezone'        => $timezone,
            'source'          => 'phone',
            'online'          => (bool) $driver->online,
            'on_duty'         => $dutyStart !== null,
            'duty_started_at' => $dutyStart !== null ? static::iso($dutyStart) : null,
            'on_break'        => $onBreak ? ['started_at' => $onBreak->started_at->toIso8601String(), 'planned_minutes' => $onBreak->planned_minutes] : null,
            'break'           => [
                'driven_s'         => $drivenSinceBreak,
                'limit_s'          => $rules['break_after_s'],
                'left_s'           => $breakLeft,
                'due_at'           => $dutyStart !== null ? static::iso($nowTs + $breakLeft) : null,
                'needed_s'         => $needed,
                'split_available'  => (bool) $rules['break_split_s'] && !$firstPartTaken,
                'first_part_taken' => $firstPartTaken,
                'last'             => $lastBreak,
            ],
            'day'            => [
                'driven_s' => $drivenToday,
                'limit_s'  => $dailyLimit,
                'left_s'   => max(0, $dailyLimit - $drivenToday),
                'extended' => $extended,
            ],
            'duty'           => [
                'elapsed_s'  => $dutyElapsed,
                'limit_s'    => $rules['duty_window_s'],
                'left_s'     => max(0, $rules['duty_window_s'] - $dutyElapsed),
                'ends_at'    => $windowEnd ? static::iso($windowEnd) : null,
                'rest_until' => $restFrom ? static::iso($restFrom + $rules['daily_rest_s']) : null,
            ],
            'week'           => $week,
            'last_rest'      => $lastRest,
            'timeline'       => [
                'from'     => $dutyStart !== null ? static::iso($dutyStart) : null,
                'to'       => $now->toIso8601String(),
                'segments' => array_map(fn ($segment) => ['kind' => $segment['kind'], 'from' => static::iso($segment['from']), 'to' => static::iso($segment['to'])], $segments),
            ],
            'shift'          => $shift ? ['id' => $shift->public_id, 'start_at' => $shift->start_at?->toIso8601String(), 'end_at' => $shift->end_at?->toIso8601String()] : null,
        ];
    }

    /**
     * Seconds driven between two moments, from the positions the app reported.
     */
    public static function drivingSeconds(Driver $driver, Carbon $from, Carbon $to): int
    {
        return array_sum(array_map(fn ($pair) => $pair[1] - $pair[0], static::drivingIntervals($driver, $from, $to)));
    }

    /**
     * Seconds driven on each whole day from `$from` up to (not including) `$until`,
     * in the driver's timezone. A day that is over does not change, so its figure
     * is kept for a week.
     *
     * @return array<string, int> YYYY-MM-DD => seconds
     */
    public static function drivingByDay(Driver $driver, string $timezone, Carbon $from, Carbon $until): array
    {
        $days = [];
        for ($day = $from->copy()->startOfDay(); $day->lessThan($until); $day->addDay()) {
            $date        = $day->toDateString();
            $start       = $day->copy()->utc();
            $end         = $day->copy()->addDay()->utc();
            $days[$date] = (int) Cache::remember(
                'fleetops:driver-driving:' . $driver->uuid . ':' . $timezone . ':' . $date,
                now()->addDays(8),
                fn () => static::drivingSeconds($driver, $start, $end)
            );
        }

        return $days;
    }

    /**
     * When the driver was driving between two moments, as pairs of unix seconds.
     *
     * @return array<int, array{0: int, 1: int}>
     */
    public static function drivingIntervals(Driver $driver, Carbon $from, Carbon $to): array
    {
        if (!$driver->uuid || $to->lessThanOrEqualTo($from)) {
            return [];
        }

        $rows = DB::table('positions')
            ->where('subject_uuid', $driver->uuid)
            ->where('created_at', '>=', $from->copy()->utc())
            ->where('created_at', '<=', $to->copy()->utc())
            ->whereNull('deleted_at')
            ->orderBy('created_at')
            ->orderBy('id')
            ->limit(DriverDaySummary::MAX_POSITIONS)
            ->get([DB::raw('UNIX_TIMESTAMP(created_at) as at'), 'speed', DB::raw('ST_Y(coordinates) as lat'), DB::raw('ST_X(coordinates) as lng')]);

        $intervals = [];
        $previous  = null;
        foreach ($rows as $row) {
            $lat = (float) $row->lat;
            $lng = (float) $row->lng;
            // A driver with no fix yet is stored at 0,0; that is not a place they were.
            if ($lat === 0.0 && $lng === 0.0) {
                continue;
            }
            $at = (int) $row->at;
            if ($previous) {
                $gap = $at - $previous['at'];
                if ($gap > 0 && $gap <= static::MAX_GAP_S) {
                    $speed    = static::metres($previous['lat'], $previous['lng'], $lat, $lng) / $gap;
                    $reported = is_numeric($row->speed) ? (float) $row->speed : -1;
                    if (max($speed, $reported) >= static::DRIVING_SPEED_MS) {
                        $last = count($intervals) - 1;
                        if ($last >= 0 && $previous['at'] - $intervals[$last][1] <= static::BRIDGE_S) {
                            $intervals[$last][1] = $at;
                        } else {
                            $intervals[] = [$previous['at'], $at];
                        }
                    }
                }
            }
            $previous = ['at' => $at, 'lat' => $lat, 'lng' => $lng];
        }

        return $intervals;
    }

    protected static function metres(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $rad  = M_PI / 180;
        $dLat = ($lat2 - $lat1) * $rad;
        $dLng = ($lng2 - $lng1) * $rad;
        $a    = sin($dLat / 2) ** 2 + cos($lat1 * $rad) * cos($lat2 * $rad) * sin($dLng / 2) ** 2;

        return 6371000 * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }

    protected static function paint(array &$slots, int $base, int $start, int $end, string $kind): void
    {
        $count = count($slots);
        $first = max(0, (int) floor(($start - $base) / static::SLOT));
        $last  = min($count - 1, (int) ceil(($end - $base) / static::SLOT) - 1);
        for ($i = $first; $i <= $last; $i++) {
            $slots[$i] = $kind;
        }
    }

    /** Runs of the same kind, as segments in unix seconds. */
    protected static function runs(array $slots, int $base): array
    {
        $runs = [];
        foreach ($slots as $i => $kind) {
            $last = count($runs) - 1;
            if ($last >= 0 && $runs[$last]['kind'] === $kind) {
                $runs[$last]['to'] = $base + ($i + 1) * static::SLOT;
                continue;
            }
            $runs[] = ['kind' => $kind, 'from' => $base + $i * static::SLOT, 'to' => $base + ($i + 1) * static::SLOT];
        }
        // The last slot ends now, not at the end of its minute.
        if ($runs) {
            $runs[count($runs) - 1]['to'] = min($runs[count($runs) - 1]['to'], time());
        }

        return $runs;
    }

    protected static function iso(int $timestamp): string
    {
        return Carbon::createFromTimestamp($timestamp)->utc()->toIso8601String();
    }
}
