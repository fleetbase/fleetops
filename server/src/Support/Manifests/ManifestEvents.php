<?php

namespace Fleetbase\FleetOps\Support\Manifests;

use Fleetbase\FleetOps\Models\Manifest;
use Fleetbase\FleetOps\Models\ManifestEvent;
use Fleetbase\FleetOps\Models\ManifestStop;
use Fleetbase\FleetOps\Support\DriverToken;
use Illuminate\Support\Facades\Log;

/**
 * Writes a manifest's history (`manifest_events`).
 *
 * Who made a change is read from the request when there is one: a driver's own token
 * names the driver, a console session the user. Writing history never fails the change
 * it records.
 */
class ManifestEvents
{
    public const SOURCE_DRIVER       = 'driver';
    public const SOURCE_DISPATCH     = 'dispatch';
    public const SOURCE_ORCHESTRATOR = 'orchestrator';
    public const SOURCE_ORDER_FLOW   = 'order_flow';
    public const SOURCE_SYSTEM       = 'system';
    public const SOURCE_BACKFILL     = 'backfill';

    public const TYPE_CREATED      = 'created';
    public const TYPE_STOP_ADDED   = 'stop_added';
    public const TYPE_STOP_REMOVED = 'stop_removed';
    public const TYPE_STOP_STATUS  = 'stop_status';
    public const TYPE_STOP_MOVED   = 'stop_moved';
    public const TYPE_SEQUENCED    = 'sequenced';
    public const TYPE_STATUS       = 'status';
    public const TYPE_REBUILT      = 'rebuilt';

    public static function record(Manifest $manifest, string $type, string $source, ?ManifestStop $stop = null, ?array $before = null, ?array $after = null, array $extra = []): ?ManifestEvent
    {
        try {
            [$userUuid, $driverUuid] = static::actor();

            $event = ManifestEvent::create([
                'company_uuid'       => $manifest->company_uuid,
                'manifest_uuid'      => $manifest->uuid,
                'manifest_stop_uuid' => $stop?->uuid,
                'type'               => $type,
                'source'             => $source,
                'user_uuid'          => $extra['user_uuid'] ?? $userUuid,
                'driver_uuid'        => $extra['driver_uuid'] ?? $driverUuid,
                'revision'           => $manifest->revision,
                'before'             => $before,
                'after'              => $after,
                'distance_delta_m'   => $extra['distance_delta_m'] ?? null,
                'duration_delta_s'   => $extra['duration_delta_s'] ?? null,
                'meta'               => $extra['meta'] ?? null,
                'created_at'         => now(),
            ]);

            // Collected for the one `manifest.changed` the request sends (ManifestBroadcasts).
            ManifestBroadcasts::noted($manifest, $event);

            return $event;
        } catch (\Throwable $e) {
            Log::warning('Manifest event not recorded', ['manifest' => $manifest->public_id, 'type' => $type, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /** What a stop looks like in an event's before / after. */
    public static function snapshot(ManifestStop $stop): array
    {
        return array_filter([
            'id'       => $stop->public_id,
            'order'    => $stop->order_uuid,
            'kind'     => $stop->kind,
            'role'     => $stop->role,
            'place'    => $stop->place_uuid,
            'waypoint' => $stop->waypoint_uuid,
            'status'   => $stop->status,
            'sequence' => $stop->sequence,
            'label'    => $stop->label,
        ], fn ($value) => $value !== null);
    }

    /** [user uuid, driver uuid] of whoever is making the request, when anyone is. */
    public static function actor(): array
    {
        try {
            $userUuid   = session('user') ?: null;
            $driverUuid = DriverToken::isPersonToken() ? DriverToken::driver()?->uuid : null;

            return [$userUuid, $driverUuid];
        } catch (\Throwable) {
            return [null, null];
        }
    }

    /** The source for a change made from the current request: the driver's app or dispatch. */
    public static function requestSource(): string
    {
        try {
            // No route: a command, a queued job, the scheduler.
            if (!request()->route()) {
                return static::SOURCE_SYSTEM;
            }

            return DriverToken::isPersonToken() && DriverToken::driver() ? static::SOURCE_DRIVER : static::SOURCE_DISPATCH;
        } catch (\Throwable) {
            return static::SOURCE_SYSTEM;
        }
    }
}
