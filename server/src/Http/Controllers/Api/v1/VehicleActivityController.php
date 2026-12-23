<?php

namespace Fleetbase\FleetOps\Http\Controllers\Api\v1;

use Fleetbase\FleetOps\Http\Controllers\Api\v1\Concerns\ResolvesOwnDriver;
use Fleetbase\FleetOps\Http\Resources\v1\AssetConnection as AssetConnectionResource;
use Fleetbase\FleetOps\Http\Resources\v1\FuelReport as FuelReportResource;
use Fleetbase\FleetOps\Http\Resources\v1\InspectionSubmission as InspectionSubmissionResource;
use Fleetbase\FleetOps\Http\Resources\v1\Issue as IssueResource;
use Fleetbase\FleetOps\Http\Resources\v1\WorkOrder as WorkOrderResource;
use Fleetbase\FleetOps\Models\AssetConnection;
use Fleetbase\FleetOps\Models\FuelReport;
use Fleetbase\FleetOps\Models\InspectionSubmission;
use Fleetbase\FleetOps\Models\Issue;
use Fleetbase\FleetOps\Models\Vehicle;
use Fleetbase\FleetOps\Models\WorkOrder;
use Fleetbase\Http\Controllers\Controller;
use Fleetbase\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * A vehicle's logbook: every check, fill-up, issue, repair and trailer change,
 * newest first, with who did it.
 *
 *   GET /v1/vehicles/{id}/activity?kind=check,fuel,issue,repair,trailer&before=<ISO time>&limit=50
 *
 * Each event carries the record it is about, in the same shape its own endpoint
 * answers with (an inspection submission, a fuel report, an issue, a work order,
 * a trailer connection), so the app can open it without another read. Trailer
 * changes come from the vehicle's towing connections, which nothing else
 * returns per vehicle: one `attached` event when a trailer was coupled and one
 * `detached` when it was uncoupled.
 *
 * A driver's own token reaches only the vehicle they are assigned to.
 */
class VehicleActivityController extends Controller
{
    use ResolvesOwnDriver;
    public const KINDS = ['check', 'fuel', 'issue', 'repair', 'trailer'];

    public function index(Request $request, string $id)
    {
        $vehicle = static::companyVehicle($id);
        if (!$vehicle || !static::callerMayUseVehicle($vehicle)) {
            return response()->apiError('Vehicle resource not found.', 404);
        }

        $limit  = max(1, min(100, (int) $request->input('limit', 50)));
        $kinds  = array_values(array_intersect(static::KINDS, array_filter(array_map('trim', explode(',', (string) $request->input('kind', implode(',', static::KINDS)))))));
        $before = null;
        if ($request->filled('before')) {
            try {
                $before = Carbon::parse($request->input('before'));
            } catch (\Throwable $e) {
                return response()->apiError('`before` is not a date.', 422);
            }
        }

        $events = [];
        foreach ($kinds as $kind) {
            foreach ($this->{$kind}($vehicle, $before, $limit) as $event) {
                $events[] = $event;
            }
        }

        usort($events, fn ($a, $b) => strcmp((string) $b['at'], (string) $a['at']));
        $events = array_slice($events, 0, $limit);

        // Names of the people who did each thing, in one read.
        $users  = User::whereIn('uuid', array_values(array_unique(array_filter(array_column($events, 'by_uuid')))))->get()->keyBy('uuid');
        $me     = session('user');
        $events = array_map(function (array $event) use ($users, $me) {
            $uuid = $event['by_uuid'];
            unset($event['by_uuid']);
            $event['by'] = $uuid ? ['name' => optional($users->get($uuid))->name, 'you' => $me !== null && $uuid === $me] : null;

            return $event;
        }, $events);

        return response()->json([
            'events'   => $events,
            // Where to read on from: the time of the oldest event answered.
            'next'     => count($events) === $limit ? end($events)['at'] : null,
        ]);
    }

    protected function check(Vehicle $vehicle, ?Carbon $before, int $limit): array
    {
        $query = InspectionSubmission::where('company_uuid', $vehicle->company_uuid)
            ->where('vehicle_uuid', $vehicle->uuid)
            ->whereNotNull('submitted_at')
            ->with(['form', 'vehicle', 'driver'])
            ->orderBy('submitted_at', 'desc');
        if ($before) {
            $query->where('submitted_at', '<', $before);
        }

        return $query->limit($limit)->get()->map(fn (InspectionSubmission $submission) => [
            'id'      => 'check:' . $submission->public_id,
            'kind'    => 'check',
            'action'  => $submission->has_failures || $submission->result === 'failed' ? 'failed' : 'passed',
            'at'      => static::iso($submission->submitted_at),
            'by_uuid' => $submission->submitted_by_uuid,
            'record'  => (new InspectionSubmissionResource($submission))->resolve(),
        ])->all();
    }

    protected function fuel(Vehicle $vehicle, ?Carbon $before, int $limit): array
    {
        $query = FuelReport::where('company_uuid', $vehicle->company_uuid)
            ->where('vehicle_uuid', $vehicle->uuid)
            ->orderBy('created_at', 'desc');
        if ($before) {
            $query->where('created_at', '<', $before);
        }

        return $query->limit($limit)->get()->map(fn (FuelReport $report) => [
            'id'      => 'fuel:' . $report->public_id,
            'kind'    => 'fuel',
            'action'  => 'filled',
            'at'      => static::iso($report->created_at),
            'by_uuid' => $report->reported_by_uuid,
            'record'  => (new FuelReportResource($report))->resolve(),
        ])->all();
    }

    protected function issue(Vehicle $vehicle, ?Carbon $before, int $limit): array
    {
        $query = Issue::where('company_uuid', $vehicle->company_uuid)
            ->where('vehicle_uuid', $vehicle->uuid)
            ->orderBy('created_at', 'desc');
        if ($before) {
            $query->where('created_at', '<', $before);
        }

        return $query->limit($limit)->get()->map(fn (Issue $issue) => [
            'id'      => 'issue:' . $issue->public_id,
            'kind'    => 'issue',
            'action'  => 'reported',
            'at'      => static::iso($issue->created_at),
            'by_uuid' => $issue->reported_by_uuid,
            'record'  => (new IssueResource($issue))->resolve(),
        ])->all();
    }

    protected function repair(Vehicle $vehicle, ?Carbon $before, int $limit): array
    {
        $query = WorkOrder::where('company_uuid', $vehicle->company_uuid)
            ->where('target_uuid', $vehicle->uuid)
            ->with(['target', 'assignee'])
            ->orderBy('created_at', 'desc');
        if ($before) {
            $query->where('created_at', '<', $before);
        }

        return $query->limit($limit)->get()->map(fn (WorkOrder $workOrder) => [
            'id'      => 'repair:' . $workOrder->public_id,
            'kind'    => 'repair',
            'action'  => in_array($workOrder->status, ['closed', 'completed', 'done'], true) ? 'completed' : 'booked',
            'at'      => static::iso($workOrder->opened_at ?? $workOrder->created_at),
            'by_uuid' => $workOrder->created_by_uuid,
            'record'  => (new WorkOrderResource($workOrder))->resolve(),
        ])->all();
    }

    protected function trailer(Vehicle $vehicle, ?Carbon $before, int $limit): array
    {
        $connections = AssetConnection::where('company_uuid', $vehicle->company_uuid)
            ->where('connector_uuid', $vehicle->uuid)
            ->with(['vehicle', 'trailer'])
            ->orderBy('connected_at', 'desc')
            ->limit($limit)
            ->get();

        $events = [];
        foreach ($connections as $connection) {
            $record = (new AssetConnectionResource($connection))->resolve();
            if ($connection->disconnected_at && (!$before || $connection->disconnected_at->lt($before))) {
                $events[] = [
                    'id'      => 'trailer:' . $connection->public_id . ':detached',
                    'kind'    => 'trailer',
                    'action'  => 'detached',
                    'at'      => static::iso($connection->disconnected_at),
                    'by_uuid' => $connection->updated_by_uuid,
                    'record'  => $record,
                ];
            }
            if ($connection->connected_at && (!$before || $connection->connected_at->lt($before))) {
                $events[] = [
                    'id'      => 'trailer:' . $connection->public_id . ':attached',
                    'kind'    => 'trailer',
                    'action'  => 'attached',
                    'at'      => static::iso($connection->connected_at),
                    'by_uuid' => $connection->created_by_uuid,
                    'record'  => $record,
                ];
            }
        }

        return $events;
    }

    protected static function iso($value): ?string
    {
        return $value ? Carbon::parse($value)->toISOString() : null;
    }
}
