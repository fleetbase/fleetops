<?php

namespace Fleetbase\FleetOps\Http\Resources\v1\Compact;

use Fleetbase\FleetOps\Support\DeviceSummary;
use Fleetbase\FleetOps\Support\TrailerSummary;
use Fleetbase\FleetOps\Support\Utils;
use Fleetbase\Http\Resources\FleetbaseResource;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

/**
 * The vehicle a driver is in, with what a list row or a map card shows of it.
 *
 * Sent in place of the whole vehicle when the console asks for a compact list or map
 * (see CompactRequest). `meta._index_resource` tells the console to load the whole
 * vehicle before it opens or edits it.
 */
class Vehicle extends FleetbaseResource
{
    protected const COLUMNS = ['id', 'company_uuid', 'vendor_uuid', 'photo_uuid', 'internal_id', 'name', 'plate_number', 'serial_number', 'call_sign', 'vin', 'make', 'model', 'year', 'trim', 'type', 'class', 'color'];

    /**
     * @param Request $request
     */
    public function toArray($request): array
    {
        // A driver's query reads only some of the vehicle's columns. The others are left out rather
        // than sent as null, which would blank them on a vehicle the console already holds.
        $columns = Arr::only($this->resource->getAttributes(), self::COLUMNS);

        return [
            ...$columns,
            'uuid'          => $this->uuid,
            'public_id'     => $this->public_id,
            'display_name'  => $this->display_name,
            'photo_url'     => $this->photo_url,
            'avatar_url'    => $this->avatar_url,
            'status'        => $this->status,
            'online'        => (bool) $this->online,
            'location'      => Utils::castPoint($this->location),
            'heading'       => (int) data_get($this, 'heading', 0),
            'altitude'      => (int) data_get($this, 'altitude', 0),
            'speed'         => (int) data_get($this, 'speed', 0),
            'devices'       => $this->whenLoaded('devices', fn () => DeviceSummary::collection($this->devices)),
            'trailers'      => $this->whenLoaded('currentTrailers', fn () => TrailerSummary::collection($this->currentTrailers)),
            // The vehicle's own meta stays in it, so a save made from this copy loses nothing.
            'meta'          => array_merge((array) data_get($this, 'meta'), ['_index_resource' => true]),
            'updated_at'    => $this->updated_at,
            'created_at'    => $this->created_at,
        ];
    }
}
