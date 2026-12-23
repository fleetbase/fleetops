<?php

namespace Fleetbase\FleetOps\Http\Controllers\Internal\v1;

use Fleetbase\Attributes\SkipAuthorizationCheck;
use Fleetbase\FleetOps\Exceptions\DeviceAlreadyAttachedException;
use Fleetbase\FleetOps\Exports\VehicleExport;
use Fleetbase\FleetOps\Http\Controllers\FleetOpsController;
use Fleetbase\FleetOps\Http\Resources\v1\Index\Order as IndexOrderResource;
use Fleetbase\FleetOps\Imports\VehicleImport;
use Fleetbase\FleetOps\Models\Device;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Equipment;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\Vehicle;
use Fleetbase\FleetOps\Support\ListPreload;
use Fleetbase\FleetOps\Support\VehicleDocuments;
use Fleetbase\Http\Requests\ExportRequest;
use Fleetbase\Http\Requests\ImportRequest;
use Fleetbase\Models\File;
use Fleetbase\Support\Resolve;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Facades\Excel;

class VehicleController extends FleetOpsController
{
    /**
     * Permissions for methods AuthorizationGuard cannot map to a schema action (see FleetOpsController).
     *
     * @var array<string, string|string[]>
     */
    protected array $methodPermissions = [
        'unassignDriver'  => 'assign-driver-for vehicle',
        'unassignOrders'  => 'update vehicle',
        'attachDevice'    => 'update vehicle',
        'detachDevice'    => 'update vehicle',
        'attachEquipment' => 'update vehicle',
        'detachEquipment' => 'update vehicle',
        'documents'       => 'view vehicle',
        'storeDocument'   => 'update vehicle',
        'updateDocument'  => 'update vehicle',
        'deleteDocument'  => 'update vehicle',
    ];

    /**
     * The resource to query.
     *
     * @var string
     */
    public $resource = 'vehicle';

    protected function preloadList(Collection $records): void
    {
        ListPreload::vehicles($records);
    }

    /**
     * Handle post save transactions.
     */
    public function afterSave(Request $request, Vehicle $vehicle, array $input = [])
    {
        if ($this->hasDriverInput($request)) {
            $this->syncDriverAssignment($vehicle, $this->driverIdentifierFromRequest($request));
        }

        $customFieldValues = $request->inputArray('vehicle.custom_field_values');
        if ($customFieldValues) {
            $vehicle->syncCustomFieldValues($customFieldValues);
        }
    }

    protected function hasDriverInput(Request $request): bool
    {
        $payload = $request->all();

        return Arr::has($payload, 'vehicle.driver_uuid')
            || Arr::has($payload, 'vehicle.driver.uuid')
            || Arr::has($payload, 'vehicle.driver.id')
            || Arr::has($payload, 'driver_uuid')
            || Arr::has($payload, 'driver');
    }

    protected function driverIdentifierFromRequest(Request $request): ?string
    {
        $payload = $request->all();
        $driver  = data_get($payload, 'vehicle.driver') ?? data_get($payload, 'driver');

        return data_get($payload, 'vehicle.driver_uuid')
            ?? data_get($payload, 'vehicle.driver.uuid')
            ?? data_get($payload, 'vehicle.driver.id')
            ?? (is_string($driver) ? $driver : null)
            ?? data_get($payload, 'driver_uuid')
            ?? data_get($payload, 'driver.uuid')
            ?? data_get($payload, 'driver.id');
    }

    protected function syncDriverAssignment(Vehicle $vehicle, ?string $identifier): void
    {
        if (empty($identifier)) {
            $vehicle->unassignDriver();

            return;
        }

        $driver = Driver::withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where(function ($query) use ($identifier) {
                $query->where('uuid', $identifier)->orWhere('public_id', $identifier);
            })
            ->when(session('company'), fn ($query, $company) => $query->where('company_uuid', $company))
            ->first();

        if ($driver) {
            $vehicle->assignDriver($driver);
            $vehicle->setRelation('driver', $driver);
        }
    }

    public function assignDriver(Request $request, string $id): JsonResponse
    {
        $request->validate(['driver' => 'required|string']);

        $vehicle = $this->findVehicle($id);
        $driver  = $this->findDriver($request->input('driver'));

        $vehicle->assignDriver($driver);
        $vehicle->load(['driver', 'devices']);

        return response()->json([
            'status'  => 'ok',
            'message' => 'Driver assigned to vehicle.',
            'vehicle' => $vehicle,
        ]);
    }

    #[SkipAuthorizationCheck]
    public function unassignDriver(string $id): JsonResponse
    {
        $vehicle = $this->findVehicle($id);
        $vehicle->unassignDriver();
        $vehicle->load(['driver', 'devices']);

        return response()->json([
            'status'  => 'ok',
            'message' => 'Driver unassigned from vehicle.',
            'vehicle' => $vehicle,
        ]);
    }

    public function assignedOrders(string $id): JsonResponse
    {
        $vehicle = $this->findVehicle($id);
        $orders  = Order::where('vehicle_assigned_uuid', $vehicle->uuid)
            ->where('company_uuid', session('company'))
            ->with(['payload', 'trackingNumber', 'orderConfig', 'driverAssigned', 'vehicleAssigned'])
            ->orderByRaw('uuid = ? desc', [$this->activeOrderUuid($vehicle)])
            ->latest()
            ->get();

        return response()->json([
            'status'  => 'ok',
            'vehicle' => $vehicle->fresh(['driver', 'devices']),
            'orders'  => IndexOrderResource::collection($orders)->resolve(),
            'current' => $this->activeOrderUuid($vehicle),
            'count'   => $orders->count(),
        ]);
    }

    #[SkipAuthorizationCheck]
    public function unassignOrders(Request $request, string $id): JsonResponse
    {
        $request->validate([
            'orders'   => 'required|array|min:1',
            'orders.*' => 'required|string',
        ]);

        $vehicle = $this->findVehicle($id);
        $ids     = collect($request->input('orders'))->filter()->unique()->values();
        $orders  = Order::where('vehicle_assigned_uuid', $vehicle->uuid)
            ->where('company_uuid', session('company'))
            ->where(function ($query) use ($ids) {
                $query->whereIn('uuid', $ids)->orWhereIn('public_id', $ids);
            })
            ->get();

        if ($orders->isEmpty()) {
            return response()->error('No assigned orders were selected for this vehicle.');
        }

        DB::transaction(function () use ($orders): void {
            Order::whereIn('uuid', $orders->pluck('uuid'))->update([
                'vehicle_assigned_uuid' => null,
                'updated_at'            => now(),
            ]);
        });
        Order::invalidateApiCacheManually(session('company'));

        return response()->json([
            'status'  => 'ok',
            'message' => 'Vehicle unassigned from selected orders.',
            'vehicle' => $vehicle->fresh(['driver', 'devices']),
            'orders'  => IndexOrderResource::collection($orders->fresh(['driverAssigned', 'vehicleAssigned']))->resolve(),
            'count'   => $orders->count(),
        ]);
    }

    /**
     * The vehicle's papers: the current ones soonest to end first (`documents`), a
     * slot per kind of paper the vehicle needs (`slots`), the papers that fill no
     * slot (`other`), the papers renewals replaced (`history`), and the
     * organisation's kinds. See VehicleDocuments::sheet().
     */
    public function documents(string $id): JsonResponse
    {
        $vehicle = $this->resolveVehicle($id);
        if (!$vehicle) {
            return response()->error('Vehicle not found.', 404);
        }

        return response()->json(VehicleDocuments::sheet($vehicle));
    }

    /**
     * Files a paper on the vehicle: `file` is a file already uploaded (its id),
     * with what the paper says — kind_id (or document_type from older clients),
     * title, number, issuer, holder, issued_at, expires_at, notes — and, to renew
     * a paper, `replaces`: the paper it renews, which is then kept as history.
     */
    public function storeDocument(Request $request, string $id): JsonResponse
    {
        $vehicle = $this->resolveVehicle($id);
        if (!$vehicle) {
            return response()->error('Vehicle not found.', 404);
        }

        $fileId = (string) $request->input('file');
        $file   = $fileId === '' ? null : File::where('company_uuid', session('company'))
            ->where(fn ($q) => $q->where('uuid', $fileId)->orWhere('public_id', $fileId))
            ->first();
        if (!$file) {
            return response()->error('Upload the paper first.', 422);
        }

        try {
            VehicleDocuments::describe($vehicle, $file, $request->only(VehicleDocuments::ATTRIBUTES));
        } catch (\InvalidArgumentException $e) {
            return response()->error($e->getMessage(), 422);
        }

        return $this->documents($id);
    }

    public function updateDocument(Request $request, string $id, string $document): JsonResponse
    {
        $vehicle = $this->resolveVehicle($id);
        $file    = $vehicle ? VehicleDocuments::find($vehicle, $document) : null;
        if (!$file) {
            return response()->error('Paper not found.', 404);
        }

        try {
            VehicleDocuments::describe($vehicle, $file, $request->only(VehicleDocuments::ATTRIBUTES));
        } catch (\InvalidArgumentException $e) {
            return response()->error($e->getMessage(), 422);
        }

        return $this->documents($id);
    }

    public function deleteDocument(string $id, string $document): JsonResponse
    {
        $vehicle = $this->resolveVehicle($id);
        $file    = $vehicle ? VehicleDocuments::find($vehicle, $document) : null;
        if (!$file) {
            return response()->error('Paper not found.', 404);
        }
        $file->delete();

        return $this->documents($id);
    }

    #[SkipAuthorizationCheck]
    public function attachDevice(Request $request, string $id): JsonResponse
    {
        $request->validate(['device' => 'required|string']);

        $deviceId = $request->input('device');
        $vehicle  = $this->resolveVehicle($id);
        $device   = $this->resolveDevice($deviceId);

        if (!$vehicle) {
            $this->logDeviceAttachmentLookupFailure('attach-device', 'vehicle', $id, $deviceId);

            return response()->error('Vehicle not found or not available for this organization.', 404);
        }

        if (!$device) {
            $this->logDeviceAttachmentLookupFailure('attach-device', 'device', $id, $deviceId);

            return response()->error('Device not found or not available for this organization.', 404);
        }

        try {
            $device->attachTo($vehicle);
            $device->load(['telematic', 'warranty', 'attachable']);
            $vehicle->load(['driver', 'devices']);
        } catch (DeviceAlreadyAttachedException $e) {
            return response()->error($e->getMessage(), 409);
        } catch (\Throwable $e) {
            $this->logDeviceAttachmentFailure('attach-device', $vehicle, $device, $e);

            return response()->error('Unable to attach device to vehicle. Please try again or contact support.', 500);
        }

        return response()->json([
            'status'  => 'ok',
            'message' => 'Device attached to vehicle.',
            'device'  => $device,
            'vehicle' => $vehicle,
        ]);
    }

    #[SkipAuthorizationCheck]
    public function detachDevice(Request $request, string $id): JsonResponse
    {
        $request->validate(['device' => 'required|string']);

        $deviceId = $request->input('device');
        $vehicle  = $this->resolveVehicle($id);
        $device   = $this->resolveDevice($deviceId);

        if (!$vehicle) {
            $this->logDeviceAttachmentLookupFailure('detach-device', 'vehicle', $id, $deviceId);

            return response()->error('Vehicle not found or not available for this organization.', 404);
        }

        if (!$device) {
            $this->logDeviceAttachmentLookupFailure('detach-device', 'device', $id, $deviceId);

            return response()->error('Device not found or not available for this organization.', 404);
        }

        if ($device->attachable_uuid !== $vehicle->uuid) {
            return response()->error('This device is not attached to the selected vehicle.');
        }

        try {
            $device->detach();
            $device->load(['telematic', 'warranty', 'attachable']);
            $vehicle->load(['driver', 'devices']);
        } catch (\Throwable $e) {
            $this->logDeviceAttachmentFailure('detach-device', $vehicle, $device, $e);

            return response()->error('Unable to detach device from vehicle. Please try again or contact support.', 500);
        }

        return response()->json([
            'status'  => 'ok',
            'message' => 'Device detached from vehicle.',
            'device'  => $device,
            'vehicle' => $vehicle,
        ]);
    }

    /**
     * Attach equipment to the vehicle. Equipment can only be equipped to one asset at a
     * time, so attaching moves it from any previous vehicle or trailer.
     */
    #[SkipAuthorizationCheck]
    public function attachEquipment(Request $request, string $id): JsonResponse
    {
        $request->validate(['equipment' => 'required|string']);

        $vehicle   = $this->resolveVehicle($id);
        $equipment = $this->resolveEquipment($request->input('equipment'));

        if (!$vehicle) {
            return response()->error('Vehicle not found or not available for this organization.', 404);
        }

        if (!$equipment) {
            return response()->error('Equipment not found or not available for this organization.', 404);
        }

        DB::transaction(function () use ($equipment, $vehicle) {
            Equipment::where('uuid', $equipment->uuid)->lockForUpdate()->firstOrFail()->update(['equipable_type' => Vehicle::class, 'equipable_uuid' => $vehicle->uuid]);
        });

        return response()->json([
            'status'    => 'ok',
            'message'   => 'Equipment attached to vehicle.',
            'vehicle'   => Resolve::httpResourceForModel($vehicle->fresh(['equipments'])),
            'equipment' => Resolve::httpResourceForModel($equipment->fresh(['equipable'])),
        ]);
    }

    #[SkipAuthorizationCheck]
    public function detachEquipment(Request $request, string $id): JsonResponse
    {
        $request->validate(['equipment' => 'required|string']);

        $vehicle   = $this->resolveVehicle($id);
        $equipment = $this->resolveEquipment($request->input('equipment'));

        if (!$vehicle) {
            return response()->error('Vehicle not found or not available for this organization.', 404);
        }

        if (!$equipment) {
            return response()->error('Equipment not found or not available for this organization.', 404);
        }

        if ($equipment->equipable_uuid !== $vehicle->uuid || $equipment->equipable_type !== Vehicle::class) {
            return response()->error('This equipment is not attached to the selected vehicle.', 422);
        }

        DB::transaction(fn () => Equipment::where('uuid', $equipment->uuid)->lockForUpdate()->update(['equipable_type' => null, 'equipable_uuid' => null]));

        return response()->json([
            'status'    => 'ok',
            'message'   => 'Equipment detached from vehicle.',
            'vehicle'   => Resolve::httpResourceForModel($vehicle->fresh(['equipments'])),
            'equipment' => Resolve::httpResourceForModel($equipment->fresh(['equipable'])),
        ]);
    }

    protected function findVehicle(string $id): Vehicle
    {
        return Vehicle::where(function ($query) use ($id) {
            $query->where('uuid', $id)->orWhere('public_id', $id);
        })
            ->where('company_uuid', session('company'))
            ->firstOrFail();
    }

    protected function resolveVehicle(string $id): ?Vehicle
    {
        return Vehicle::where(function ($query) use ($id) {
            $query->where('uuid', $id)->orWhere('public_id', $id);
        })
            ->where('company_uuid', session('company'))
            ->first();
    }

    protected function findDriver(string $id): Driver
    {
        return Driver::where(function ($query) use ($id) {
            $query->where('uuid', $id)->orWhere('public_id', $id);
        })
            ->where('company_uuid', session('company'))
            ->firstOrFail();
    }

    protected function resolveEquipment(string $id): ?Equipment
    {
        return Equipment::where(function ($query) use ($id) {
            $query->where('uuid', $id)->orWhere('public_id', $id);
        })
            ->where('company_uuid', session('company'))
            ->first();
    }

    protected function resolveDevice(string $id): ?Device
    {
        return Device::where(function ($query) use ($id) {
            $query->where('uuid', $id)->orWhere('public_id', $id);
        })
            ->where('company_uuid', session('company'))
            ->first();
    }

    protected function logDeviceAttachmentLookupFailure(string $action, string $missingResource, string $vehicleId, ?string $deviceId): void
    {
        Log::warning('Vehicle device attachment lookup failed', [
            'action'           => $action,
            'missing_resource' => $missingResource,
            'vehicle_id'       => $vehicleId,
            'device_id'        => $deviceId,
            'company_uuid'     => session('company'),
            'request_id'       => request()->headers->get('X-Request-ID') ?? request()->headers->get('X-Correlation-ID'),
        ]);
    }

    protected function logDeviceAttachmentFailure(string $action, Vehicle $vehicle, Device $device, \Throwable $exception): void
    {
        Log::error('Vehicle device attachment failed', [
            'action'          => $action,
            'vehicle_uuid'    => $vehicle->uuid,
            'vehicle_id'      => $vehicle->public_id,
            'device_uuid'     => $device->uuid,
            'device_id'       => $device->public_id,
            'company_uuid'    => session('company'),
            'request_id'      => request()->headers->get('X-Request-ID') ?? request()->headers->get('X-Correlation-ID'),
            'exception_class' => get_class($exception),
            'exception'       => $exception->getMessage(),
        ]);
    }

    protected function activeOrderUuid(Vehicle $vehicle): ?string
    {
        $vehicle->loadMissing('driver.currentOrder');

        return data_get($vehicle, 'driver.currentOrder.uuid') ?? data_get($vehicle->lastKnownPosition(), 'order_uuid');
    }

    protected function findDevice(string $id): Device
    {
        return Device::where(function ($query) use ($id) {
            $query->where('uuid', $id)->orWhere('public_id', $id);
        })
            ->where('company_uuid', session('company'))
            ->firstOrFail();
    }

    /**
     * Get all status options for an vehicle.
     *
     * @return \Illuminate\Http\Response
     */
    public function statuses()
    {
        $statuses = DB::table('vehicles')
            ->select('status')
            ->where('company_uuid', session('company'))
            ->distinct()
            ->get()
            ->pluck('status')
            ->filter()
            ->values();

        return response()->json($statuses);
    }

    /**
     * Get all avatar options for an vehicle.
     *
     * @return \Illuminate\Http\Response
     */
    public function avatars()
    {
        $options = Vehicle::getAvatarOptions(function ($query) {
            $query->where('company_uuid', session('company'));
        });

        return response()->json($options);
    }

    /**
     * Export the vehicles to excel or csv.
     *
     * @return \Illuminate\Http\Response
     */
    public static function export(ExportRequest $request)
    {
        $format       = $request->input('format', 'xlsx');
        $selections   = $request->inputArray('selections');
        $fileName     = trim(Str::slug('vehicles-' . date('Y-m-d-H:i')) . '.' . $format);

        return Excel::download(new VehicleExport($selections), $fileName);
    }

    /**
     * Process import files (excel,csv) into Fleetbase order data.
     *
     * @return \Illuminate\Http\Response
     */
    public function import(ImportRequest $request)
    {
        $disk           = $request->input('disk', config('filesystems.default'));
        $files          = $request->resolveFilesFromIds();
        $importedCount  = 0;

        foreach ($files as $file) {
            try {
                $import = new VehicleImport();
                Excel::import($import, $file->path, $disk);
                $importedCount += $import->imported;
            } catch (\Throwable $e) {
                return response()->error('Invalid file, unable to proccess.');
            }
        }

        return response()->json(['status' => 'ok', 'message' => 'Import completed', 'imported' => $importedCount]);
    }
}
