<?php

namespace Fleetbase\FleetOps\Http\Controllers\Api\v1;

use Fleetbase\FleetOps\Http\Controllers\Api\v1\Concerns\ResolvesOwnDriver;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Support\DriverBreaks;
use Fleetbase\FleetOps\Support\DriverHours;
use Fleetbase\FleetOps\Support\DriverShifts;
use Fleetbase\FleetOps\Support\NavigatorSettings;
use Fleetbase\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * A driver's shifts, the hours they can work, their breaks and their hours
 * against the organization's drivers' hours rules (the Navigator app's Home
 * shift strip, My shifts, My hours today and On break screens).
 *
 *   GET    /v1/drivers/{id}/shifts?from=YYYY-MM-DD&to=YYYY-MM-DD&timezone=Area/City
 *   POST   /v1/drivers/{id}/shifts/{shift}/seen
 *   GET    /v1/drivers/{id}/availability
 *   POST   /v1/drivers/{id}/availability           { days: [{ day: 1..7, available, from: HH:MM, to: HH:MM }] }
 *   DELETE /v1/drivers/{id}/availability/request
 *   POST   /v1/drivers/{id}/time-away              { from: YYYY-MM-DD, to: YYYY-MM-DD, reason? }
 *   DELETE /v1/drivers/{id}/time-away/{request}
 *   GET    /v1/drivers/{id}/hours?timezone=Area/City
 *   POST   /v1/drivers/{id}/break/start            { started_at?, planned_minutes? }
 *   POST   /v1/drivers/{id}/break/end              { ended_at? }
 *
 * What the driver sends about when they can work is a request dispatch
 * approves or declines in the console; it never changes a shift by itself.
 * An organization's API key reaches any of its drivers; a driver's own token
 * reaches only their own (RestrictDriverToken `self`, and ownDriver() here).
 */
class DriverShiftController extends Controller
{
    use ResolvesOwnDriver;

    public function shifts(string $id, Request $request)
    {
        $driver = $this->ownDriver($id);
        if (!$driver) {
            return response()->apiError('Driver resource not found.', 404);
        }

        $timezone = DriverShifts::timezone($driver, $request->input('timezone'));
        $from     = $this->date($request->input('from'));
        $to       = $this->date($request->input('to'));
        if (($request->filled('from') && !$from) || ($request->filled('to') && !$to)) {
            return response()->apiError('from and to must be days written as YYYY-MM-DD.', 422);
        }

        // This week, Monday to Sunday, unless asked for other days.
        $monday = Carbon::now($timezone)->startOfWeek(Carbon::MONDAY);
        $from   = $from ?? $monday->toDateString();
        $to     = $to ?? Carbon::createFromFormat('Y-m-d', $from, $timezone)->addDays(6)->toDateString();
        if ($to < $from || Carbon::parse($from)->diffInDays(Carbon::parse($to)) > 62) {
            return response()->apiError('Ask for at most two months of shifts, from a day before to.', 422);
        }

        return response()->json(DriverShifts::forRange($driver, $timezone, $from, $to));
    }

    public function seen(string $id, string $shift)
    {
        $driver = $this->ownDriver($id);
        if (!$driver) {
            return response()->apiError('Driver resource not found.', 404);
        }

        $item = DriverShifts::ownShift($driver, $shift);
        if (!$item) {
            return response()->apiError('Shift resource not found.', 404);
        }

        DriverShifts::markSeen($item);

        return response()->json(DriverShifts::present($item->fresh(), $driver, DriverShifts::timezone($driver, request()->input('timezone'))));
    }

    public function availability(string $id, Request $request)
    {
        $driver = $this->ownDriver($id);
        if (!$driver) {
            return response()->apiError('Driver resource not found.', 404);
        }

        return response()->json(DriverShifts::availability($driver, DriverShifts::timezone($driver, $request->input('timezone'))));
    }

    public function requestAvailability(string $id, Request $request)
    {
        $driver = $this->ownDriver($id);
        if (!$driver) {
            return response()->apiError('Driver resource not found.', 404);
        }
        if (!$this->shiftsOn($driver)) {
            return response()->apiError('Your organization does not take availability from the app.', 403);
        }

        $days = DriverShifts::normalizeDays((array) $request->input('days', []));
        if (!$days) {
            return response()->apiError('Send days: [{ day: 1 to 7 (Monday first), available, from: HH:MM, to: HH:MM }].', 422);
        }
        foreach ($days as $day => $hours) {
            if ($hours['available'] && $hours['from'] >= $hours['to']) {
                return response()->apiError('Each day\'s hours must end after they start.', 422);
            }
        }

        $timezone = DriverShifts::timezone($driver, $request->input('timezone'));
        DriverShifts::requestWeekly($driver, array_map(fn ($day, $hours) => ['day' => $day] + $hours, array_keys($days), $days), $timezone);

        return response()->json(DriverShifts::availability($driver, $timezone));
    }

    public function withdrawAvailability(string $id, Request $request)
    {
        $driver = $this->ownDriver($id);
        if (!$driver) {
            return response()->apiError('Driver resource not found.', 404);
        }

        DriverShifts::withdrawWeekly($driver);

        return response()->json(DriverShifts::availability($driver, DriverShifts::timezone($driver, $request->input('timezone'))));
    }

    public function requestTimeAway(string $id, Request $request)
    {
        $driver = $this->ownDriver($id);
        if (!$driver) {
            return response()->apiError('Driver resource not found.', 404);
        }
        if (!$this->shiftsOn($driver)) {
            return response()->apiError('Your organization does not take time away from the app.', 403);
        }

        $from = $this->date($request->input('from'));
        $to   = $this->date($request->input('to', $request->input('from')));
        if (!$from || !$to || $to < $from) {
            return response()->apiError('Send from and to as days written as YYYY-MM-DD, to on or after from.', 422);
        }

        $timezone = DriverShifts::timezone($driver, $request->input('timezone'));
        if ($to < Carbon::now($timezone)->toDateString()) {
            return response()->apiError('Time away has to end today or later.', 422);
        }
        if (Carbon::parse($from)->diffInDays(Carbon::parse($to)) > 366) {
            return response()->apiError('Ask for at most a year away at a time.', 422);
        }

        $reason = $request->input('reason');
        DriverShifts::requestTimeAway($driver, $from, $to, $timezone, is_string($reason) ? trim($reason) : null);

        return response()->json(DriverShifts::availability($driver, $timezone));
    }

    public function withdrawTimeAway(string $id, string $timeAway, Request $request)
    {
        $driver = $this->ownDriver($id);
        if (!$driver) {
            return response()->apiError('Driver resource not found.', 404);
        }

        $exception = DriverShifts::ownTimeAway($driver, $timeAway);
        if (!$exception) {
            return response()->apiError('Time away resource not found.', 404);
        }
        // Once dispatch has answered, it is theirs to change.
        if ($exception->status !== 'pending') {
            return response()->apiError('Dispatch has already answered this request. Message dispatch to change it.', 409);
        }

        $exception->update(['status' => 'cancelled']);

        return response()->json(DriverShifts::availability($driver, DriverShifts::timezone($driver, $request->input('timezone'))));
    }

    public function hours(string $id, Request $request)
    {
        $driver = $this->ownDriver($id);
        if (!$driver) {
            return response()->apiError('Driver resource not found.', 404);
        }

        $clocks = DriverHours::clocks($driver, $request->input('timezone'));

        // An organization that holds its drivers to no rules: no clocks, said plainly.
        return response()->json($clocks ?? ['rules' => null]);
    }

    public function startBreak(string $id, Request $request)
    {
        $driver = $this->ownDriver($id);
        if (!$driver) {
            return response()->apiError('Driver resource not found.', 404);
        }
        if (!NavigatorSettings::allowsDriverBreaks($driver->company_uuid)) {
            return response()->apiError('Your organization does not take breaks from the app.', 403);
        }

        $planned = $request->input('planned_minutes');
        $break   = DriverBreaks::start($driver, $request->input('started_at'), is_numeric($planned) ? (int) $planned : null);

        return response()->json($this->breakState($driver->fresh(), $break));
    }

    public function endBreak(string $id, Request $request)
    {
        $driver = $this->ownDriver($id);
        if (!$driver) {
            return response()->apiError('Driver resource not found.', 404);
        }

        $break = DriverBreaks::end($driver, $request->input('ended_at'));

        return response()->json($this->breakState($driver->fresh(), $break));
    }

    protected function breakState(Driver $driver, $break): array
    {
        return [
            'on_break'         => (bool) $driver->break_started_at,
            'break_started_at' => $driver->break_started_at?->toIso8601String(),
            'break'            => $break ? [
                'id'              => $break->uuid,
                'started_at'      => $break->started_at?->toIso8601String(),
                'ended_at'        => $break->ended_at?->toIso8601String(),
                'planned_minutes' => $break->planned_minutes,
            ] : null,
        ];
    }

    protected function shiftsOn(Driver $driver): bool
    {
        try {
            return (bool) NavigatorSettings::get($driver->company_uuid)['driverShifts'];
        } catch (\Throwable $e) {
            return true;
        }
    }

    protected function date($value): ?string
    {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) || !checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4))) {
            return null;
        }

        return $value;
    }
}
