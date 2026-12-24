<?php

namespace Fleetbase\FleetOps\Support\Dispatch;

use Fleetbase\FleetOps\Support\DriverDaySummary;
use Fleetbase\Models\Company;
use Illuminate\Support\Carbon;

/**
 * The day a plan or route is for, as `Y-m-d`.
 *
 * Strict on purpose: `2026-11-31` or `tomorrow` would otherwise be read by
 * Carbon as some other day, and a route dated for the wrong day reaches the
 * wrong shift without anyone noticing.
 */
class DispatchDate
{
    public static function normalize(mixed $value): ?string
    {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        [$year, $month, $day] = array_map('intval', explode('-', $value));

        return checkdate($month, $day, $year) ? $value : null;
    }

    /**
     * When a day (`Y-m-d`) starts and ends in a time zone, in the server's, as times are stored:
     * the date of a stored time is the server's day (UTC), which starts at 08:00 in Singapore.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    public static function bounds(string $day, string $timezone): array
    {
        $start   = Carbon::createFromFormat('!Y-m-d', $day, $timezone);
        $storage = config('app.timezone') ?: 'UTC';

        return [$start->copy()->setTimezone($storage), $start->copy()->endOfDay()->setTimezone($storage)];
    }

    /** The organization's time zone, else the server's. */
    public static function companyTimezone(?string $companyUuid): string
    {
        $timezone = $companyUuid ? Company::where('uuid', $companyUuid)->value('timezone') : null;

        return DriverDaySummary::isTimezone($timezone) ? $timezone : (config('app.timezone') ?: 'UTC');
    }

    /**
     * A moment sent by a client (ISO 8601 or anything Carbon reads), or null.
     */
    public static function moment(mixed $value): ?Carbon
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (\Throwable $exception) {
            return null;
        }
    }
}
