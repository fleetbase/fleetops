<?php

namespace Fleetbase\FleetOps\Support;

/**
 * Compact identity of a telematics device for parent payloads (vehicle listings and map
 * popovers). A device's `meta` holds its provider's last readings, some 30 KB each.
 */
class DeviceSummary
{
    public static function compact($device): array
    {
        return [
            'id'            => $device->uuid,
            'uuid'          => $device->uuid,
            'public_id'     => $device->public_id,
            'name'          => $device->name,
            'display_name'  => $device->display_name,
            'device_id'     => $device->device_id,
            'serial_number' => $device->serial_number,
            'imei'          => $device->imei,
            'provider'      => $device->provider,
            'status'        => $device->status,
        ];
    }

    /**
     * Compact every device in a loaded collection.
     */
    public static function collection(iterable $devices): array
    {
        return collect($devices)->map(fn ($device) => static::compact($device))->values()->all();
    }
}
