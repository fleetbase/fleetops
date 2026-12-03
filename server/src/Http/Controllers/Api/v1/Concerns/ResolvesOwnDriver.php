<?php

namespace Fleetbase\FleetOps\Http\Controllers\Api\v1\Concerns;

use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Vehicle;

/**
 * Finds a driver for endpoints that hold something personal to that driver.
 *
 * An organization's API key reaches any of its drivers. A driver signed in with
 * their own token reaches only themselves.
 */
trait ResolvesOwnDriver
{
    /** Whether the caller is a person signed in with their own token, not an organization's key. */
    protected static function callerIsPerson(): bool
    {
        // One answer for the whole API, whether or not the organization has an API key.
        return \Fleetbase\FleetOps\Support\DriverToken::isPersonToken();
    }

    /** The driver record of the person signed in, in the organization they are signed in to. */
    protected static function callerDriver(): ?Driver
    {
        return \Fleetbase\FleetOps\Support\DriverToken::driver();
    }

    /**
     * Whether the caller may act on this vehicle as its driver.
     *
     * An organization's API key, or a person in the organization who is not one
     * of its drivers, is not narrowed here. A driver signed in with their own
     * token reaches only the vehicle they are assigned to.
     */
    protected static function callerMayUseVehicle(Vehicle $vehicle): bool
    {
        $driver = static::callerDriver();
        if (!$driver) {
            return true;
        }

        return $driver->vehicle_uuid !== null && $driver->vehicle_uuid === $vehicle->uuid;
    }

    /** A vehicle of the caller's organization, by public id or uuid. */
    protected static function companyVehicle(string $id): ?Vehicle
    {
        return Vehicle::where('company_uuid', session('company'))
            ->where(function ($query) use ($id) {
                $query->where('public_id', $id)->orWhere('uuid', $id);
            })
            ->first();
    }

    protected function ownDriver(string $id): ?Driver
    {
        try {
            $driver = Driver::findRecordOrFail($id);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return null;
        }

        if (session('company') && $driver->company_uuid !== session('company')) {
            return null;
        }
        if (static::callerIsPerson() && $driver->user_uuid !== session('user')) {
            return null;
        }

        return $driver;
    }
}
