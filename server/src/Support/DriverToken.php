<?php

namespace Fleetbase\FleetOps\Support;

use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Entity;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\Vehicle;
use Fleetbase\Support\Auth;
use Illuminate\Http\Request;

/**
 * The one answer to "is this public API request made with a driver's own token, and
 * which driver?".
 *
 * A driver signs in to the Navigator app (`POST v1/drivers/login`, `verify-code`,
 * onboarding) and gets a Sanctum personal access token for their user. Core
 * authenticates that token on the public API and marks the request as signed with a
 * person's token (`Auth::personalAccessToken()`), whether or not the organization has
 * an API key. The driver is that user's driver profile in the organization the
 * session is signed in to.
 *
 * An organization's API key is never a driver token: it is not narrowed by anything
 * here. A person's token that is not a driver's (no driver profile in the
 * organization) is not a driver token either.
 *
 * Answers are kept on the request, so asking again costs nothing and nothing outlives
 * the request (Octane).
 */
class DriverToken
{
    protected const PERSON_ATTRIBUTE = 'fleetops.person_token';
    protected const DRIVER_ATTRIBUTE = 'fleetops.token_driver';

    /** Whether the request is signed with a person's own token rather than an organization's API key. */
    public static function isPersonToken(?Request $request = null): bool
    {
        $request = $request ?? request();
        if (!$request instanceof Request) {
            return false;
        }

        if ($request->attributes->has(static::PERSON_ATTRIBUTE)) {
            return (bool) $request->attributes->get(static::PERSON_ATTRIBUTE);
        }

        $isPerson = static::detectPersonToken($request);
        $request->attributes->set(static::PERSON_ATTRIBUTE, $isPerson);

        return $isPerson;
    }

    /** The driver whose own token signed the request, or null for an API key or a person who is not a driver here. */
    public static function driver(?Request $request = null): ?Driver
    {
        $request = $request ?? request();
        if (!$request instanceof Request || !static::isPersonToken($request)) {
            return null;
        }

        if ($request->attributes->has(static::DRIVER_ATTRIBUTE)) {
            return $request->attributes->get(static::DRIVER_ATTRIBUTE) ?: null;
        }

        $driver = null;
        if (session('user') && session('company')) {
            $driver = Driver::where('user_uuid', session('user'))->where('company_uuid', session('company'))->first();
        }
        $request->attributes->set(static::DRIVER_ATTRIBUTE, $driver ?: false);

        return $driver;
    }

    /** Whether the request is signed with a driver's own token. */
    public static function isDriver(?Request $request = null): bool
    {
        return static::driver($request) !== null;
    }

    /** Whether an identifier (public id or uuid) names the driver itself. */
    public static function names(Driver $driver, ?string $id): bool
    {
        return is_string($id) && $id !== '' && ($id === $driver->public_id || $id === $driver->uuid);
    }

    /** Whether the order is the driver's: assigned to them. */
    public static function ownsOrder(Driver $driver, ?Order $order): bool
    {
        return $order !== null && $order->driver_assigned_uuid !== null && $order->driver_assigned_uuid === $driver->uuid;
    }

    /** Whether the order is an adhoc order no one holds yet: one the driver may look at and accept or decline. */
    public static function isOpenOffer(?Order $order): bool
    {
        return $order !== null && (bool) $order->adhoc && $order->driver_assigned_uuid === null && $order->status !== 'canceled';
    }

    /** Whether the entity is an item of one of the driver's orders. */
    public static function ownsEntity(Driver $driver, ?Entity $entity): bool
    {
        if (!$entity || !$entity->payload_uuid) {
            return false;
        }

        return Order::where('payload_uuid', $entity->payload_uuid)->where('driver_assigned_uuid', $driver->uuid)->exists();
    }

    /** Whether the vehicle is the one the driver is assigned to. */
    public static function ownsVehicle(Driver $driver, ?Vehicle $vehicle): bool
    {
        return $vehicle !== null && $driver->vehicle_uuid !== null && $driver->vehicle_uuid === $vehicle->uuid;
    }

    /**
     * Core marks a request signed with a person's token. Against an older core, which
     * marked it only when the organization had no API key, the bearer is looked up.
     */
    protected static function detectPersonToken(Request $request): bool
    {
        if (method_exists(Auth::class, 'personalAccessToken')) {
            return Auth::personalAccessToken($request) !== null;
        }

        // An older core without Auth::personalAccessToken. Unreachable with the core this
        // package requires, which has it.
        // @codeCoverageIgnoreStart
        if (session('is_sanctum_token')) {
            return true;
        }

        $bearer = $request->bearerToken();
        if (!is_string($bearer) || !str_contains($bearer, '|')) {
            return false;
        }

        try {
            return \Laravel\Sanctum\PersonalAccessToken::findToken($bearer) !== null;
        } catch (\Throwable $e) {
            return false;
        }
        // @codeCoverageIgnoreEnd
    }
}
