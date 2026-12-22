<?php

namespace Fleetbase\FleetOps\Tracking;

use Fleetbase\FleetOps\Models\Place;
use Fleetbase\FleetOps\Models\Waypoint;
use Fleetbase\FleetOps\Support\Utils;
use Fleetbase\LaravelMysqlSpatial\Types\Point;

class TrackingStop implements \JsonSerializable
{
    public function __construct(
        public ?string $uuid,
        public ?string $publicId,
        public string $type,
        public ?string $status,
        public ?Place $place,
        public ?Waypoint $waypoint = null,
        public bool $completed = false,
        public ?int $sequence = null,
        public ?string $trackingNumberUuid = null,
        public ?string $statusAt = null,
    ) {
    }

    public function point(): ?Point
    {
        try {
            return Utils::getPointFromMixed($this->place);
        } catch (\Throwable) {
            return null;
        }
    }

    public function toArray(): array
    {
        $point = $this->point();

        return [
            'uuid'                 => $this->uuid,
            'public_id'            => $this->publicId,
            'type'                 => $this->type,
            'status'               => $this->status,
            // When it got this status: for a completed stop, when it was done.
            'status_at'            => $this->statusAt,
            'completed'            => $this->completed,
            'sequence'             => $this->sequence,
            'tracking_number_uuid' => $this->trackingNumberUuid,
            // When this stop is wanted, where the order says: a waypoint's own window.
            'time_window_start'    => data_get($this->waypoint, 'time_window_start'),
            'time_window_end'      => data_get($this->waypoint, 'time_window_end'),
            'service_time'         => data_get($this->waypoint, 'service_time'),
            'address'              => data_get($this->place, 'address'),
            'name'                 => data_get($this->place, 'name'),
            'location'             => $point ? [
                'type'        => 'Point',
                'coordinates' => [$point->getLng(), $point->getLat()],
            ] : null,
            'latitude'             => $point ? $point->getLat() : null,
            'longitude'            => $point ? $point->getLng() : null,
        ];
    }

    public function jsonSerialize(): mixed
    {
        return $this->toArray();
    }
}
