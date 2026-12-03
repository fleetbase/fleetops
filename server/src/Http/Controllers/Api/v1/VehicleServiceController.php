<?php

namespace Fleetbase\FleetOps\Http\Controllers\Api\v1;

use Fleetbase\FleetOps\Http\Controllers\Api\v1\Concerns\ResolvesOwnDriver;
use Fleetbase\FleetOps\Models\MaintenanceSchedule;
use Fleetbase\FleetOps\Models\Vehicle;
use Fleetbase\Http\Controllers\Controller;
use Illuminate\Support\Carbon;

/**
 * When a vehicle is next due for service, from the maintenance schedules the
 * organization keeps for it in the console.
 *
 *   GET /v1/vehicles/{id}/maintenance-schedules — the vehicle's active schedules, soonest due first
 *
 * Each schedule says what it is ("Service A"), when it is next due by date,
 * odometer or engine hours (whichever the schedule counts), and how far off
 * that is from the vehicle's current reading. A driver's own token reaches only
 * the vehicle they are assigned to.
 */
class VehicleServiceController extends Controller
{
    use ResolvesOwnDriver;

    public function index(string $id)
    {
        $vehicle = static::companyVehicle($id);
        if (!$vehicle || !static::callerMayUseVehicle($vehicle)) {
            return response()->apiError('Vehicle resource not found.', 404);
        }

        $schedules = MaintenanceSchedule::without(['subject', 'defaultAssignee'])
            ->where('company_uuid', $vehicle->company_uuid)
            ->where('subject_uuid', $vehicle->uuid)
            ->where('status', 'active')
            ->get()
            ->map(fn (MaintenanceSchedule $schedule) => static::present($schedule, $vehicle))
            ->sort(function (array $a, array $b) {
                // Due now first; then by the nearer of date and distance, as each schedule counts.
                if ($a['is_due'] !== $b['is_due']) {
                    return $a['is_due'] ? -1 : 1;
                }
                $da = $a['due_in_days'] ?? PHP_INT_MAX;
                $db = $b['due_in_days'] ?? PHP_INT_MAX;
                if ($da !== $db) {
                    return $da <=> $db;
                }

                return ($a['due_in_distance'] ?? PHP_INT_MAX) <=> ($b['due_in_distance'] ?? PHP_INT_MAX);
            })
            ->values();

        return response()->json(['schedules' => $schedules, 'next' => $schedules->first()]);
    }

    protected static function present(MaintenanceSchedule $schedule, Vehicle $vehicle): array
    {
        $odometer = is_numeric($vehicle->odometer) ? (int) $vehicle->odometer : null;
        $dueDate  = $schedule->next_due_date ? Carbon::parse($schedule->next_due_date) : null;

        return [
            'id'                    => $schedule->public_id,
            'name'                  => $schedule->name,
            'type'                  => $schedule->type,
            'status'                => $schedule->status,
            'interval_method'       => $schedule->interval_method,
            'interval_value'        => $schedule->interval_value,
            'interval_unit'         => $schedule->interval_unit,
            'interval_distance'     => $schedule->interval_distance,
            'interval_engine_hours' => $schedule->interval_engine_hours,
            'last_service_date'     => $schedule->last_service_date ? Carbon::parse($schedule->last_service_date)->toDateString() : null,
            'last_service_odometer' => $schedule->last_service_odometer,
            'next_due_date'         => $dueDate?->toDateString(),
            'next_due_odometer'     => $schedule->next_due_odometer,
            'next_due_engine_hours' => $schedule->next_due_engine_hours,
            'odometer'              => $odometer,
            'odometer_unit'         => $vehicle->odometer_unit ?: 'km',
            'due_in_days'           => $dueDate ? (int) Carbon::today()->diffInDays($dueDate->copy()->startOfDay(), false) : null,
            'due_in_distance'       => $schedule->next_due_odometer && $odometer !== null ? (int) $schedule->next_due_odometer - $odometer : null,
            'is_due'                => $schedule->isDue($odometer),
        ];
    }
}
