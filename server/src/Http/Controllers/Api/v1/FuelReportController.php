<?php

namespace Fleetbase\FleetOps\Http\Controllers\Api\v1;

use Fleetbase\FleetOps\Http\Controllers\Api\v1\Concerns\ResolvesOwnDriver;
use Fleetbase\FleetOps\Http\Requests\CreateFuelReportRequest;
use Fleetbase\FleetOps\Http\Requests\UpdateFuelReportRequest;
use Fleetbase\FleetOps\Http\Resources\v1\FuelReport as DeletedFuelReport;
use Fleetbase\FleetOps\Http\Resources\v1\FuelReport as FuelReportResource;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\FuelReport;
use Fleetbase\FleetOps\Models\Vehicle;
use Fleetbase\FleetOps\Support\InspectionFileStore;
use Fleetbase\Http\Controllers\Controller;
use Fleetbase\Models\File;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

class FuelReportController extends Controller
{
    use ResolvesOwnDriver;

    /** The file type a receipt photo is kept as. */
    public const RECEIPT_TYPE = 'fuel_receipt';

    /** The most receipt photos one report keeps (a slip, both sides). */
    public const MAX_RECEIPTS = 2;

    /**
     * Creates a new Fleetbase FuelReport resource.
     *
     * @param \Fleetbase\Http\Requests\CreateFuelReportRequest $request
     *
     * @return \Fleetbase\Http\Resources\Entity
     */
    public function create(CreateFuelReportRequest $request)
    {
        // get request input
        $input = $request->only([
            'location',
            'odometer',
            'volume',
            'metric_unit',
            'amount',
            'currency',
            'status',
        ]);

        // Find driver who is reporting
        try {
            $driver = $this->findDriverRecord($request->input('driver'));
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $exception) {
            return $this->jsonResponse(
                [
                    'error' => 'Driver reporting fuel report not found.',
                ],
                404
            );
        }

        // A driver signed in with their own token files fuel for themselves only.
        if (!$this->mayActAsDriver($driver)) {
            return $this->jsonResponse(['error' => 'Driver reporting fuel report not found.'], 404);
        }

        // The vehicle filled up: the one named, else the one the driver is assigned.
        $vehicleUuid = $driver->vehicle_uuid;
        if ($request->filled('vehicle')) {
            $vehicle = $this->findCompanyVehicle((string) $request->input('vehicle'), $driver->company_uuid);
            if (!$vehicle) {
                return $this->jsonResponse(['error' => 'Vehicle not found.'], 404);
            }
            $vehicleUuid = $vehicle->uuid;
        }

        // get the user uuid
        $input['company_uuid']      = $driver->company_uuid;
        $input['driver_uuid']       = $driver->uuid;
        $input['reported_by_uuid']  = $driver->user_uuid;
        $input['vehicle_uuid']      = $vehicleUuid;
        $input                      = array_merge($input, $this->driverDetails($request));

        // create the fuel report
        $fuelReport = $this->createFuelReport($input);

        // The receipt, sent with the report so a fill-up kept for signal keeps its photo too.
        $this->storeReceipts($fuelReport, (array) $request->input('photos', []), $driver->user_uuid);

        // response the driver resource
        return $this->fuelReportResource($fuelReport->load('files'));
    }

    /**
     * Updates new Fleetbase FuelReport resource.
     *
     * @param string                                           $id
     * @param \Fleetbase\Http\Requests\UpdateFuelReportRequest $request
     *
     * @return \Fleetbase\Http\Resources\FuelReport
     */
    public function update($id, UpdateFuelReportRequest $request)
    {
        // find for the fuel report
        try {
            $fuelReport = $this->findFuelReportRecord($id);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $exception) {
            return $this->jsonResponse(
                [
                    'error' => 'FuelReport resource not found.',
                ],
                404
            );
        }

        // A driver signed in with their own token changes only the reports they filed.
        if (!$this->callerOwnsReport($fuelReport)) {
            return $this->jsonResponse(['error' => 'FuelReport resource not found.'], 404);
        }

        $input = $request->only([
            'location',
            'odometer',
            'volume',
            'metric_unit',
            'amount',
            'currency',
            'status',
        ]);

        if ($request->filled('vehicle')) {
            $vehicle = $this->findCompanyVehicle((string) $request->input('vehicle'), $fuelReport->company_uuid);
            if (!$vehicle) {
                return $this->jsonResponse(['error' => 'Vehicle not found.'], 404);
            }
            $input['vehicle_uuid'] = $vehicle->uuid;
        }

        // update the fuel report
        $fuelReport->update(array_merge($input, $this->driverDetails($request, $fuelReport)));

        // A receipt sent with a change replaces the one the report had (the driver took it again).
        if ($request->has('photos')) {
            $this->replaceReceipts($fuelReport, (array) $request->input('photos', []), $fuelReport->reported_by_uuid);
        }

        // response the fuel report resource
        return $this->fuelReportResource($fuelReport->load('files'));
    }

    /**
     * Query for Fleetbase FuelReport resources.
     *
     * @return \Fleetbase\Http\Resources\FleetCollection
     */
    public function query(Request $request)
    {
        $results = $this->queryFuelReports($request);

        // One query for every report's receipts, so a list can show which
        // fills have one without asking report by report.
        if ($results instanceof \Illuminate\Database\Eloquent\Collection) {
            $results->load('files');
        }

        return $this->fuelReportResourceCollection($results);
    }

    /**
     * Finds a single Fleetbase FuelReport resources.
     *
     * @return \Fleetbase\Http\Resources\ContactCollection
     */
    public function find($id)
    {
        // find for the fuel report
        try {
            $fuelReport = $this->findFuelReportRecord($id);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $exception) {
            return $this->jsonResponse(
                [
                    'error' => 'FuelReport resource not found.',
                ],
                404
            );
        }

        // response the fuel report resource
        return $this->fuelReportResource($fuelReport->load('files'));
    }

    /**
     * Deletes a Fleetbase FuelReport resources.
     *
     * @return \Fleetbase\Http\Resources\FleetCollection
     */
    public function delete($id)
    {
        // find for the driver
        try {
            $fuelReport = $this->findFuelReportRecord($id);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $exception) {
            return $this->jsonResponse(
                [
                    'error' => 'FuelReport resource not found.',
                ],
                404
            );
        }

        // A driver signed in with their own token removes only the reports they filed.
        if (!$this->callerOwnsReport($fuelReport)) {
            return $this->jsonResponse(['error' => 'FuelReport resource not found.'], 404);
        }

        // delete the fuel report
        $fuelReport->delete();

        // response the fuel report resource
        return $this->deletedFuelReportResource($fuelReport);
    }

    /**
     * The station, fuel type and note a driver may write, as model attributes.
     *
     * The table has `report` for free text and nothing for the other two, so
     * station and fuel type go into `meta` beside what is already there — a
     * report matched to a fuel card keeps its `source` and `provider`. A field
     * the request does not mention is left alone; one sent empty is cleared.
     */
    protected function driverDetails(Request $request, ?FuelReport $fuelReport = null): array
    {
        $details = [];

        if ($request->exists('note')) {
            $details['report'] = filled($request->input('note')) ? trim((string) $request->input('note')) : null;
        }

        $meta    = (array) ($fuelReport?->meta ?? []);
        $changed = false;
        foreach (['station', 'fuel_type'] as $key) {
            if (!$request->exists($key)) {
                continue;
            }

            $changed = true;
            if (filled($request->input($key))) {
                $meta[$key] = trim((string) $request->input($key));
            } else {
                unset($meta[$key]);
            }
        }

        // When the fill-up happened (the receipt's time), kept as ISO 8601.
        if ($request->exists('filled_at')) {
            $changed = true;
            $at      = null;
            if (filled($request->input('filled_at'))) {
                try {
                    $at = Carbon::parse((string) $request->input('filled_at'))->toIso8601String();
                } catch (\Throwable $e) {
                    $at = null;
                }
            }
            if ($at) {
                $meta['filled_at'] = $at;
            } else {
                unset($meta['filled_at']);
            }
        }

        // What the app's checks noticed, for dispatch to see; replaced as a whole.
        if ($request->exists('flags')) {
            $changed = true;
            $flags   = array_values(array_unique(array_filter(array_map(fn ($flag) => is_string($flag) ? Str::limit(trim($flag), 64, '') : null, (array) $request->input('flags', [])))));
            if ($flags) {
                $meta['flags'] = $flags;
            } else {
                unset($meta['flags']);
            }
        }

        if ($changed) {
            $details['meta'] = $meta;
        }

        return $details;
    }

    /** Whether the caller may file for this driver: an organization's key may, a driver only for themselves. */
    protected function mayActAsDriver(Driver $driver): bool
    {
        if (session('company') && $driver->company_uuid !== session('company')) {
            return false;
        }

        return !static::callerIsPerson() || $driver->user_uuid === session('user');
    }

    /** Whether the caller may change or remove this report: an organization's key may, a driver only their own. */
    protected function callerOwnsReport(FuelReport $fuelReport): bool
    {
        if (!static::callerIsPerson()) {
            return true;
        }

        $driver = static::callerDriver();

        return $driver !== null && $fuelReport->driver_uuid === $driver->uuid;
    }

    /** A vehicle of the organization, by public id or uuid. */
    protected function findCompanyVehicle(string $id, ?string $companyUuid): ?Vehicle
    {
        return Vehicle::where('company_uuid', $companyUuid)
            ->where(function ($query) use ($id) {
                $query->where('public_id', $id)->orWhere('uuid', $id);
            })
            ->first();
    }

    /**
     * Files the receipt photos sent with a report on it, as the reporter's.
     * At most two; anything that is not an image in base64 is skipped.
     */
    protected function storeReceipts(FuelReport $fuelReport, array $photos, ?string $uploaderUuid): int
    {
        $stored = 0;
        foreach (array_slice(array_values(array_filter($photos, 'is_string')), 0, static::MAX_RECEIPTS) as $photo) {
            try {
                $data        = $photo;
                $contentType = null;
                if (preg_match('/^data:(?<type>[^;]+);base64,(?<data>.+)$/s', $photo, $matches)) {
                    $contentType = $matches['type'];
                    $data        = $matches['data'];
                }

                $data        = (string) preg_replace('/\s+/', '', $data);
                $contentType = $contentType ?? InspectionFileStore::sniffContentType($data);
                if (!Str::startsWith($contentType, 'image/')) {
                    continue;
                }

                $extension = Str::after($contentType, 'image/') === 'png' ? 'png' : 'jpg';
                $file      = File::createFromBase64($data, 'fuel-receipt-' . Str::lower(Str::random(12)) . '.' . $extension, 'fuel-reports/' . $fuelReport->uuid, static::RECEIPT_TYPE, $contentType);
                if (!$file instanceof File) {
                    continue;
                }

                $file->company_uuid  = $fuelReport->company_uuid;
                $file->uploader_uuid = $uploaderUuid ?? $file->uploader_uuid;
                $file->setSubject($fuelReport, static::RECEIPT_TYPE);
                $stored++;
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Unable to store a receipt sent with a fuel report', ['fuel_report' => $fuelReport->public_id, 'error' => $e->getMessage()]);
            }
        }

        return $stored;
    }

    /** The receipt taken again: the old photos go, the new ones are kept. An empty list removes them. */
    protected function replaceReceipts(FuelReport $fuelReport, array $photos, ?string $uploaderUuid): void
    {
        $fuelReport->files()->get()->each(fn ($file) => $file->delete());
        $this->storeReceipts($fuelReport, $photos, $uploaderUuid);
    }

    protected function findDriverRecord(?string $id): Driver
    {
        return Driver::findRecordOrFail($id);
    }

    protected function createFuelReport(array $input): FuelReport
    {
        return FuelReport::create($input);
    }

    protected function findFuelReportRecord(string $id): FuelReport
    {
        return FuelReport::findRecordOrFail($id);
    }

    protected function queryFuelReports(Request $request)
    {
        return FuelReport::queryWithRequest($request);
    }

    protected function fuelReportResource(FuelReport $fuelReport)
    {
        return new FuelReportResource($fuelReport);
    }

    protected function fuelReportResourceCollection($results)
    {
        return FuelReportResource::collection($results);
    }

    protected function deletedFuelReportResource(FuelReport $fuelReport)
    {
        return new DeletedFuelReport($fuelReport);
    }

    protected function jsonResponse(array $payload, int $status)
    {
        return response()->json($payload, $status);
    }
}
