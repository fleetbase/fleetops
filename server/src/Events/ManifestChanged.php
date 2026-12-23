<?php

namespace Fleetbase\FleetOps\Events;

use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Manifest;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Carbon;

/**
 * A manifest (a driver's route) changed: its revision moved, or a driver proposed a change
 * for dispatch to approve.
 *
 * Broadcast as `manifest.changed` on the driver's channels (`driver.{public_id}`,
 * `driver.{uuid}`) and the company's (`company.{uuid}`), with:
 *
 *   manifest_id   the manifest's public id
 *   revision      its revision now
 *   reason        what happened: sequenced, stop_added, stop_removed, stop_moved, stop_status,
 *                 stop_pinned, stop_unpinned, rebuilt, proposed, proposal_approved,
 *                 proposal_declined, reverted, …
 *   by            who: driver | dispatch | system | orchestrator
 *   moved_count   how many waypoints changed place (0 when none did)
 *   summary       one line a person can read ("Dispatch reordered your route · 3 waypoints moved")
 *   notice        whether the driver should be told (a banner, a push): true when someone
 *                 other than the driver changed the shape of the route
 *   pending_proposals  driver proposals waiting for dispatch on this manifest
 *
 * Fired once per manifest per request (ManifestBroadcasts collects a burst of changes and
 * sends one event when the request ends).
 */
class ManifestChanged implements ShouldBroadcast
{
    use Dispatchable;
    use InteractsWithSockets;

    public string $eventId;
    public string $sentAt;
    public array $channelNames = [];
    public array $data         = [];

    public function __construct(Manifest $manifest, array $data)
    {
        $this->eventId      = uniqid('event_');
        $this->sentAt       = Carbon::now()->toDateTimeString();
        $this->channelNames = static::channelNamesFor($manifest);
        $this->data         = $data;
    }

    public static function channelNamesFor(Manifest $manifest): array
    {
        $channels = [];
        // A draft is not the driver's yet: only the company hears about it.
        if ($manifest->driver_uuid && $manifest->status !== Manifest::STATUS_DRAFT) {
            $publicId = Driver::where('uuid', $manifest->driver_uuid)->withoutGlobalScopes()->value('public_id');
            if ($publicId) {
                $channels[] = 'driver.' . $publicId;
            }
            $channels[] = 'driver.' . $manifest->driver_uuid;
        }
        if ($manifest->company_uuid) {
            $channels[] = 'company.' . $manifest->company_uuid;
        }

        return array_values(array_unique($channels));
    }

    public function broadcastOn(): array
    {
        return array_map(fn (string $name) => new Channel($name), $this->channelNames);
    }

    public function broadcastAs(): string
    {
        return 'manifest.changed';
    }

    public function broadcastWith(): array
    {
        return [
            'id'          => $this->eventId,
            'api_version' => config('api.version'),
            'event'       => $this->broadcastAs(),
            'created_at'  => $this->sentAt,
            'data'        => $this->data,
        ];
    }
}
