<?php

namespace Fleetbase\FleetOps\Support;

use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\Vehicle;
use Fleetbase\FleetOps\Models\Waypoint;
use Fleetbase\Models\Schedule;
use Fleetbase\Models\ScheduleAvailability;
use Fleetbase\Models\ScheduleException;
use Fleetbase\Models\ScheduleItem;
use Fleetbase\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * A driver's shifts and availability as the Navigator app reads them.
 *
 * Shifts are the ScheduleItems dispatch plans for the driver in the console's
 * scheduler. When dispatch changes one, the change is noted on it until the
 * driver has seen it (Observers\ScheduleItemShiftObserver).
 *
 * What the driver says about when they can work is a request, never a change:
 *   - the hours they can work each weekday are kept as ScheduleAvailability
 *     rows (one per weekday, `meta.kind = weekly_hours`), `meta.status` pending
 *     until dispatch approves or declines them in the console;
 *   - time away is a ScheduleException of type `time_off`, pending until
 *     dispatch approves or rejects it in the console.
 */
class DriverShifts
{
    public const WEEKDAYS = [1 => 'MO', 2 => 'TU', 3 => 'WE', 4 => 'TH', 5 => 'FR', 6 => 'SA', 7 => 'SU'];

    /** Monday of the week the weekly hours are filed under; only its weekday matters. */
    protected const REFERENCE_MONDAY = '2001-01-01';

    /** The timezone the app asked in when it is a real one, else the driver's, their organization's or the server's. */
    public static function timezone(Driver $driver, ?string $asked = null): string
    {
        if (DriverDaySummary::isTimezone($asked)) {
            return $asked;
        }

        $driver->loadMissing('user');
        foreach ([data_get($driver, 'user.timezone'), data_get($driver->company()->first(['uuid', 'timezone']), 'timezone'), config('app.timezone')] as $timezone) {
            if (DriverDaySummary::isTimezone($timezone)) {
                return $timezone;
            }
        }

        return 'UTC';
    }

    /** The driver's shifts that touch a window, earliest first. Cancelled shifts are left out. */
    public static function between(Driver $driver, Carbon $from, Carbon $to): Collection
    {
        return ScheduleItem::where('assignee_uuid', $driver->uuid)
            ->where('start_at', '<', $to)
            ->where(fn ($query) => $query->whereNull('end_at')->orWhere('end_at', '>', $from))
            ->where('status', '!=', 'cancelled')
            ->orderBy('start_at')
            ->get();
    }

    /** Today's shift: the one running now, else the first of today's that has not ended, else today's last. */
    public static function todayFor(Driver $driver, string $timezone, ?Carbon $now = null): ?ScheduleItem
    {
        $now   = $now ?? Carbon::now();
        $start = $now->copy()->setTimezone($timezone)->startOfDay()->utc();
        $items = static::between($driver, $start, $start->copy()->addDay());
        if ($items->isEmpty()) {
            return null;
        }

        return $items->first(fn ($item) => $item->start_at <= $now && (!$item->end_at || $item->end_at >= $now))
            ?? $items->first(fn ($item) => !$item->end_at || $item->end_at >= $now)
            ?? $items->last();
    }

    /** The next shift that has not started. */
    public static function nextFor(Driver $driver, ?Carbon $now = null): ?ScheduleItem
    {
        return ScheduleItem::where('assignee_uuid', $driver->uuid)
            ->where('start_at', '>', $now ?? Carbon::now())
            ->where('status', '!=', 'cancelled')
            ->orderBy('start_at')
            ->first();
    }

    /**
     * The week (or any range of days) of shifts for the app.
     */
    public static function forRange(Driver $driver, string $timezone, string $fromDate, string $toDate): array
    {
        $now   = Carbon::now();
        $from  = Carbon::createFromFormat('Y-m-d', $fromDate, $timezone)->startOfDay();
        $to    = Carbon::createFromFormat('Y-m-d', $toDate, $timezone)->endOfDay();
        $items = static::between($driver, $from->copy()->utc(), $to->copy()->utc());

        $driver->loadMissing('vehicle');
        $shifts = $items->map(fn (ScheduleItem $item) => static::present($item, $driver, $timezone, $now))->values();

        $planned = $items->sum(fn ($item) => $item->start_at && $item->end_at ? max(0, $item->end_at->getTimestamp() - $item->start_at->getTimestamp() - static::breakSeconds($item)) : 0);
        $worked  = $shifts->sum(fn ($shift) => (int) ($shift['worked_s'] ?? 0));

        $today = static::todayFor($driver, $timezone, $now);
        $next  = static::nextFor($driver, $now);

        return [
            'timezone' => $timezone,
            'from'     => $from->toDateString(),
            'to'       => $to->toDateString(),
            'as_of'    => $now->toIso8601String(),
            'shifts'   => $shifts->all(),
            'week'     => ['shifts' => $items->count(), 'planned_s' => $planned, 'worked_s' => $worked],
            'today'    => $today ? static::present($today, $driver, $timezone, $now) : null,
            'next'     => $next ? static::present($next, $driver, $timezone, $now) : null,
        ];
    }

    /**
     * One shift as the app shows it.
     */
    public static function present(ScheduleItem $item, Driver $driver, string $timezone, ?Carbon $now = null): array
    {
        $now     = $now ?? Carbon::now();
        $meta    = is_array($item->meta) ? $item->meta : [];
        $started = $item->start_at && $item->start_at <= $now;
        $ended   = $item->end_at && $item->end_at < $now;

        $state = 'upcoming';
        if ($item->status === 'cancelled') {
            $state = 'cancelled';
        } elseif ($ended || $item->status === 'completed') {
            $state = 'done';
        } elseif ($started) {
            $state = 'on_shift';
        }

        // Time on duty on the shift's day, for a shift that has begun.
        $worked    = null;
        $startedAt = null;
        if ($started && $item->start_at) {
            $day       = $item->start_at->copy()->setTimezone($timezone)->startOfDay();
            $duty      = DriverDuty::within($driver, $day->copy()->utc(), $day->copy()->addDay()->utc());
            $worked    = $duty['seconds'];
            $startedAt = $duty['first_at'] ? $duty['first_at']->toIso8601String() : null;
        }

        $vehicle = $item->resource instanceof Vehicle ? $item->resource : ($state !== 'done' ? $driver->vehicle : null);
        $change  = data_get($meta, 'dispatch_change');
        $isToday = $item->start_at && $item->start_at->copy()->setTimezone($timezone)->isSameDay($now->copy()->setTimezone($timezone));

        return [
            'id'          => $item->public_id,
            'start_at'    => $item->start_at?->toIso8601String(),
            'end_at'      => $item->end_at?->toIso8601String(),
            'date'        => $item->start_at?->copy()->setTimezone($timezone)->toDateString(),
            'status'      => $item->status,
            'state'       => $state,
            'title'       => data_get($meta, 'title'),
            'notes'       => data_get($meta, 'notes'),
            'depot'       => static::depotOf($meta),
            'vehicle'     => $vehicle ? ['id' => $vehicle->public_id, 'name' => $vehicle->display_name ?? $vehicle->name ?? null, 'plate' => $vehicle->plate_number] : null,
            'break'       => static::breakOf($item, $meta),
            'started_at'  => $startedAt,
            'worked_s'    => $worked,
            'work'        => $isToday && $state !== 'done' ? static::workOn($driver, $item->start_at->copy()->setTimezone($timezone)) : null,
            'changed'     => is_array($change) && empty($change['seen_at']) ? [
                'at'            => $change['at'] ?? null,
                'by'            => $change['by'] ?? null,
                'from_start_at' => $change['from_start_at'] ?? null,
                'from_end_at'   => $change['from_end_at'] ?? null,
                'from_status'   => $change['from_status'] ?? null,
            ] : null,
        ];
    }

    /** The driver saw what dispatch changed: the mark comes off. */
    public static function markSeen(ScheduleItem $item): void
    {
        $meta   = is_array($item->meta) ? $item->meta : [];
        $change = data_get($meta, 'dispatch_change');
        if (!is_array($change) || !empty($change['seen_at'])) {
            return;
        }
        $change['seen_at']       = Carbon::now()->toIso8601String();
        $meta['dispatch_change'] = $change;
        $item->meta              = $meta;
        $item->saveQuietly();
    }

    /** One of the driver's own shifts, by public id or uuid. */
    public static function ownShift(Driver $driver, string $id): ?ScheduleItem
    {
        return ScheduleItem::where('assignee_uuid', $driver->uuid)
            ->where(fn ($query) => $query->where('public_id', $id)->orWhere('uuid', $id))
            ->first();
    }

    protected static function depotOf(array $meta): ?array
    {
        $name = data_get($meta, 'depot.name') ?? data_get($meta, 'depot') ?? data_get($meta, 'location');

        return is_string($name) && $name !== '' ? ['name' => $name] : null;
    }

    protected static function breakOf(ScheduleItem $item, array $meta): ?array
    {
        if ($item->break_start_at && $item->break_end_at) {
            return ['start_at' => $item->break_start_at->toIso8601String(), 'end_at' => $item->break_end_at->toIso8601String(), 'minutes' => (int) round(($item->break_end_at->getTimestamp() - $item->break_start_at->getTimestamp()) / 60)];
        }
        $minutes = data_get($meta, 'break_minutes');

        return is_numeric($minutes) && $minutes > 0 ? ['start_at' => null, 'end_at' => null, 'minutes' => (int) $minutes] : null;
    }

    protected static function breakSeconds(ScheduleItem $item): int
    {
        return $item->break_start_at && $item->break_end_at ? max(0, $item->break_end_at->getTimestamp() - $item->break_start_at->getTimestamp()) : 0;
    }

    /** The orders on the driver's day and their waypoints, for "12 waypoints in 3 orders". */
    protected static function workOn(Driver $driver, Carbon $localDay): ?array
    {
        $from   = $localDay->copy()->startOfDay()->utc();
        $to     = $localDay->copy()->endOfDay()->utc();
        $orders = Order::where('company_uuid', $driver->company_uuid)
            ->where('driver_assigned_uuid', $driver->uuid)
            ->whereNotIn('status', ['canceled', 'completed', 'expired'])
            ->where(fn ($query) => $query->whereBetween('scheduled_at', [$from, $to])->orWhere(fn ($query) => $query->whereNull('scheduled_at')->where('started', 1)))
            ->get(['uuid', 'payload_uuid']);

        if ($orders->isEmpty()) {
            return null;
        }

        $payloads  = $orders->pluck('payload_uuid')->filter()->values();
        $waypoints = $payloads->isEmpty() ? 0 : Waypoint::whereIn('payload_uuid', $payloads)->count();
        if ($waypoints === 0) {
            $waypoints = \Fleetbase\FleetOps\Models\Payload::whereIn('uuid', $payloads)->get(['pickup_uuid', 'dropoff_uuid'])->sum(fn ($payload) => ($payload->pickup_uuid ? 1 : 0) + ($payload->dropoff_uuid ? 1 : 0));
        }

        return ['orders' => $orders->count(), 'waypoints' => $waypoints];
    }

    /* ── Availability ─────────────────────────────────────────────────────── */

    /**
     * The hours the driver can work each weekday (as dispatch last approved them),
     * a request waiting for dispatch, and time away.
     */
    public static function availability(Driver $driver, string $timezone): array
    {
        $rows = ScheduleAvailability::where('subject_uuid', $driver->uuid)
            ->where('meta->kind', 'weekly_hours')
            ->orderBy('created_at')
            ->get();

        $approved = $rows->filter(fn ($row) => in_array(data_get($row->meta, 'status', 'approved'), ['approved'], true));
        $pending  = $rows->filter(fn ($row) => data_get($row->meta, 'status') === 'pending');
        $declined = $rows->filter(fn ($row) => data_get($row->meta, 'status') === 'rejected')->sortByDesc(fn ($row) => data_get($row->meta, 'reviewed_at'));

        $request  = null;
        if ($pending->isNotEmpty()) {
            $request = static::weeklyRequest($pending, 'pending');
        } elseif ($declined->isNotEmpty()) {
            $lastDeclined = $declined->first();
            $approvedAt   = $approved->max(fn ($row) => data_get($row->meta, 'reviewed_at') ?? $row->created_at?->toIso8601String());
            // A decline is shown until something newer was approved.
            if (!$approvedAt || data_get($lastDeclined->meta, 'reviewed_at') >= $approvedAt) {
                $request = static::weeklyRequest($declined->where('meta.request', data_get($lastDeclined->meta, 'request')), 'rejected');
            }
        }

        $since    = Carbon::now()->subDays(60);
        $timeAway = ScheduleException::where('subject_uuid', $driver->uuid)
            ->where('type', 'time_off')
            ->where('status', '!=', 'cancelled')
            ->where(fn ($query) => $query->whereNull('end_at')->orWhere('end_at', '>=', $since))
            ->orderBy('start_at')
            ->get()
            ->map(fn (ScheduleException $exception) => static::presentTimeAway($exception, $timezone))
            ->values()
            ->all();

        return [
            'timezone'  => $timezone,
            'weekly'    => static::weekOf($approved),
            'request'   => $request,
            'time_away' => $timeAway,
        ];
    }

    /**
     * Ask dispatch for these weekly hours. Replaces a request still waiting.
     *
     * @param array $days [{day: 1..7, available: bool, from: 'HH:MM', to: 'HH:MM'}]
     */
    public static function requestWeekly(Driver $driver, array $days, string $timezone): void
    {
        static::withdrawWeekly($driver);

        $request = (string) Str::uuid();
        $sentAt  = Carbon::now()->toIso8601String();
        foreach (static::normalizeDays($days) as $day => $hours) {
            $date = Carbon::parse(static::REFERENCE_MONDAY)->addDays($day - 1)->toDateString();
            ScheduleAvailability::create([
                'subject_type' => Driver::class,
                'subject_uuid' => $driver->uuid,
                'start_at'     => $date . ' ' . ($hours['from'] ?? '00:00') . ':00',
                'end_at'       => $date . ' ' . ($hours['to'] ?? '23:59') . ':00',
                'is_available' => $hours['available'],
                'rrule'        => 'FREQ=WEEKLY;BYDAY=' . static::WEEKDAYS[$day],
                'reason'       => null,
                'meta'         => [
                    'kind'         => 'weekly_hours',
                    'source'       => 'driver',
                    'status'       => 'pending',
                    'request'      => $request,
                    'sent_at'      => $sentAt,
                    'day'          => $day,
                    'from'         => $hours['from'],
                    'to'           => $hours['to'],
                    'timezone'     => $timezone,
                    'company_uuid' => $driver->company_uuid,
                ],
            ]);
        }
    }

    /** Take back a request still waiting for dispatch. */
    public static function withdrawWeekly(Driver $driver): int
    {
        return ScheduleAvailability::where('subject_uuid', $driver->uuid)
            ->where('meta->kind', 'weekly_hours')
            ->where('meta->status', 'pending')
            ->get()
            ->each->delete()
            ->count();
    }

    /** Dispatch's answer to a weekly hours request. */
    public static function reviewWeekly(Driver $driver, bool $approve, ?string $reviewerUuid = null, ?string $reason = null): bool
    {
        $pending = ScheduleAvailability::where('subject_uuid', $driver->uuid)->where('meta->kind', 'weekly_hours')->where('meta->status', 'pending')->get();
        if ($pending->isEmpty()) {
            return false;
        }

        if ($approve) {
            ScheduleAvailability::where('subject_uuid', $driver->uuid)
                ->where('meta->kind', 'weekly_hours')
                ->where(fn ($query) => $query->where('meta->status', 'approved')->orWhereNull('meta->status'))
                ->get()
                ->each->delete();
        }

        foreach ($pending as $row) {
            $meta                     = is_array($row->meta) ? $row->meta : [];
            $meta['status']           = $approve ? 'approved' : 'rejected';
            $meta['reviewed_at']      = Carbon::now()->toIso8601String();
            $meta['reviewed_by_uuid'] = $reviewerUuid;
            if (!$approve && $reason) {
                $meta['decline_reason'] = $reason;
            }
            $row->meta = $meta;
            $row->save();
        }

        return true;
    }

    /** Ask dispatch for days away, from one date to another (inclusive, in the driver's timezone). */
    public static function requestTimeAway(Driver $driver, string $fromDate, string $toDate, string $timezone, ?string $reason = null): ScheduleException
    {
        $schedule = static::scheduleOf($driver, $timezone);

        return ScheduleException::create([
            'company_uuid'  => $driver->company_uuid,
            'subject_type'  => Driver::class,
            'subject_uuid'  => $driver->uuid,
            'schedule_uuid' => $schedule?->uuid,
            'start_at'      => Carbon::createFromFormat('Y-m-d', $fromDate, $timezone)->startOfDay()->utc(),
            'end_at'        => Carbon::createFromFormat('Y-m-d', $toDate, $timezone)->endOfDay()->utc(),
            'type'          => 'time_off',
            'status'        => 'pending',
            'reason'        => $reason ? Str::limit($reason, 250, '') : null,
            'meta'          => ['source' => 'driver', 'timezone' => $timezone],
        ]);
    }

    public static function ownTimeAway(Driver $driver, string $id): ?ScheduleException
    {
        return ScheduleException::where('subject_uuid', $driver->uuid)
            ->where(fn ($query) => $query->where('public_id', $id)->orWhere('uuid', $id))
            ->first();
    }

    public static function presentTimeAway(ScheduleException $exception, string $timezone): array
    {
        $reviewer = $exception->reviewed_by_uuid ? User::where('uuid', $exception->reviewed_by_uuid)->value('name') : null;

        return [
            'id'             => $exception->public_id ?? $exception->uuid,
            'from'           => $exception->start_at?->copy()->setTimezone($timezone)->toDateString(),
            'to'             => $exception->end_at?->copy()->setTimezone($timezone)->toDateString(),
            'status'         => $exception->status,
            'reason'         => $exception->reason,
            'sent_at'        => $exception->created_at?->toIso8601String(),
            'reviewed_at'    => $exception->reviewed_at?->toIso8601String(),
            'reviewed_by'    => $reviewer,
            'decline_reason' => data_get($exception->meta, 'decline_reason') ?? ($exception->status === 'rejected' ? $exception->notes : null),
            'from_driver'    => data_get($exception->meta, 'source') === 'driver',
        ];
    }

    /** The driver's schedule, made as a draft (as the console does) when they have none. */
    public static function scheduleOf(Driver $driver, string $timezone): ?Schedule
    {
        $schedule = Schedule::where('subject_uuid', $driver->uuid)->orderByRaw("status = 'active' desc")->latest('created_at')->first();
        if ($schedule) {
            return $schedule;
        }

        try {
            return Schedule::create([
                'company_uuid' => $driver->company_uuid,
                'subject_type' => Driver::class,
                'subject_uuid' => $driver->uuid,
                'name'         => trim(($driver->name ?? 'Driver') . ' Schedule'),
                'timezone'     => $timezone,
                'status'       => 'draft',
            ]);
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    protected static function weeklyRequest(Collection $rows, string $status): array
    {
        $first = $rows->first();

        return [
            'status'         => $status,
            'sent_at'        => data_get($first?->meta, 'sent_at'),
            'reviewed_at'    => data_get($first?->meta, 'reviewed_at'),
            'reviewed_by'    => ($uuid = data_get($first?->meta, 'reviewed_by_uuid')) ? User::where('uuid', $uuid)->value('name') : null,
            'decline_reason' => data_get($first?->meta, 'decline_reason'),
            'days'           => static::weekOf($rows),
        ];
    }

    /** Seven days, Monday first; a day with nothing on record is null (not said). */
    protected static function weekOf(Collection $rows): array
    {
        $byDay = [];
        foreach ($rows as $row) {
            $day = (int) data_get($row->meta, 'day');
            if ($day >= 1 && $day <= 7) {
                $byDay[$day] = ['day' => $day, 'available' => (bool) $row->is_available, 'from' => data_get($row->meta, 'from'), 'to' => data_get($row->meta, 'to')];
            }
        }

        return array_map(fn ($day) => $byDay[$day] ?? ['day' => $day, 'available' => null, 'from' => null, 'to' => null], array_keys(static::WEEKDAYS));
    }

    /** @return array<int, array{available: bool, from: ?string, to: ?string}> */
    public static function normalizeDays(array $days): array
    {
        $week = [];
        foreach ($days as $entry) {
            $day = (int) data_get($entry, 'day');
            if ($day < 1 || $day > 7) {
                continue;
            }
            $available = filter_var(data_get($entry, 'available', true), FILTER_VALIDATE_BOOLEAN);
            $from      = static::clock(data_get($entry, 'from'));
            $to        = static::clock(data_get($entry, 'to'));
            if ($available && (!$from || !$to)) {
                continue;
            }
            $week[$day] = ['available' => $available, 'from' => $available ? $from : null, 'to' => $available ? $to : null];
        }
        ksort($week);

        return $week;
    }

    protected static function clock($value): ?string
    {
        return is_string($value) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value) ? $value : (is_string($value) && $value === '24:00' ? '23:59' : null);
    }
}
