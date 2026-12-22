<?php

namespace Fleetbase\FleetOps\Support\Telematics\Providers;

use Illuminate\Support\Carbon;

/**
 * Class SamsaraProvider.
 *
 * Samsara telematics provider implementation.
 * https://www.samsara.com/
 */
class SamsaraProvider extends AbstractProvider
{
    public const REGIONS = [
        'us' => 'https://api.samsara.com',
        'eu' => 'https://api.eu.samsara.com',
    ];

    /** Samsara refuses a signed webhook older than this, and so does Fleet-Ops. */
    public const SIGNATURE_TOLERANCE_SECONDS = 300;

    protected string $baseUrl        = 'https://api.samsara.com';
    protected int $requestsPerMinute = 60;

    public static function baseUrlFor(array $credentials): string
    {
        $region = strtolower(trim((string) ($credentials['region'] ?? 'us')));

        return self::REGIONS[$region] ?? self::REGIONS['us'];
    }

    protected function prepareAuthentication(): void
    {
        $this->baseUrl = static::baseUrlFor($this->credentials);
        $this->headers = [
            'Authorization' => 'Bearer ' . $this->credentials['api_token'],
            'Accept'        => 'application/json',
        ];
    }

    public function testConnection(array $credentials): array
    {
        try {
            $this->credentials = $credentials;
            $this->prepareAuthentication();

            // Test by fetching user info
            $response = $this->request('GET', '/fleet/users');

            return [
                'success'  => true,
                'message'  => 'Connection successful',
                'metadata' => [
                    'users_count' => count($response['data'] ?? []),
                ],
            ];
        } catch (\Exception $e) {
            return [
                'success'  => false,
                'message'  => $e->getMessage(),
                'metadata' => [],
            ];
        }
    }

    public function fetchDevices(array $options = []): array
    {
        $limit  = $options['limit'] ?? 100;
        $cursor = $options['cursor'] ?? null;

        $params = ['limit' => $limit];
        if ($cursor) {
            $params['after'] = $cursor;
        }

        $response = $this->request('GET', '/fleet/vehicles', $params);

        $devices    = $this->withLatestGps($response['data'] ?? []);
        $nextCursor = $response['pagination']['endCursor'] ?? null;
        $hasMore    = $response['pagination']['hasNextPage'] ?? false;

        return [
            'devices'     => $devices,
            'next_cursor' => $hasMore ? $nextCursor : null,
            'has_more'    => $hasMore,
        ];
    }

    /**
     * Each vehicle's latest GPS reading, merged into the inventory so a sync moves vehicles.
     * A refused stats call keeps the vehicles without positions.
     */
    protected function withLatestGps(array $vehicles): array
    {
        $ids = array_values(array_filter(array_map(fn ($vehicle) => is_array($vehicle) ? ($vehicle['id'] ?? null) : null, $vehicles)));
        if (!$ids) {
            return $vehicles;
        }

        try {
            $stats = $this->request('GET', '/fleet/vehicles/stats', ['types' => 'gps', 'vehicleIds' => implode(',', $ids)]);
        } catch (\Throwable) {
            return $vehicles;
        }

        $gps = [];
        foreach ($stats['data'] ?? [] as $stat) {
            if (isset($stat['id'], $stat['gps']) && is_array($stat['gps'])) {
                $gps[(string) $stat['id']] = $stat['gps'];
            }
        }

        return array_map(function ($vehicle) use ($gps) {
            $id = is_array($vehicle) && isset($vehicle['id']) ? (string) $vehicle['id'] : null;

            return $id !== null && isset($gps[$id]) && !isset($vehicle['gps']) ? array_merge($vehicle, ['gps' => $gps[$id]]) : $vehicle;
        }, $vehicles);
    }

    public function fetchDeviceDetails(string $externalId): array
    {
        $response = $this->request('GET', "/fleet/vehicles/{$externalId}");

        return $response['data'] ?? [];
    }

    public function normalizeDevice(array $payload): array
    {
        $position = $this->extractPosition($payload);

        return [
            'device_id'      => $payload['id'] ?? null,
            'external_id'    => $payload['id'] ?? null,
            'name'           => $payload['name'] ?? 'Unknown Device',
            'provider'       => 'samsara',
            'model'          => $payload['make'] ?? $payload['model'] ?? null,
            'vin'            => $payload['vin'] ?? null,
            'serial_number'  => $payload['serial'] ?? $payload['serialNumber'] ?? null,
            'license_plate'  => $payload['licensePlate'] ?? null,
            'status'         => $this->normalizeStatus($payload),
            'online'         => $this->resolveOnline($payload),
            'last_seen_at'   => $this->parseTimestamp($payload['time'] ?? data_get($payload, 'location.time') ?? data_get($payload, 'gps.time') ?? null),
            'location'       => [
                'lat' => $position['lat'] ?? null,
                'lng' => $position['lng'] ?? null,
            ],
            'speed'      => $this->extractSpeed($payload),
            'heading'    => $this->extractHeading($payload),
            'altitude'   => $this->extractAltitude($payload),
            'odometer'   => data_get($payload, 'odometerMeters') ?? data_get($payload, 'obdOdometerMeters.value'),
            'fuel_level' => data_get($payload, 'fuelPercent.value') ?? data_get($payload, 'fuelPercent'),
            'meta'       => [
                'raw'             => $payload,
                'provider_status' => array_filter([
                    'status'         => $payload['status'] ?? null,
                    'gateway_status' => data_get($payload, 'gateway.status'),
                    'online'         => $payload['online'] ?? $payload['isOnline'] ?? data_get($payload, 'gateway.online'),
                ], fn ($value) => $value !== null),
            ],
        ];
    }

    public function normalizeEvent(array $payload): array
    {
        $position = $this->extractPosition($payload);
        $deviceId = data_get($payload, 'vehicle.id') ?? $payload['vehicleId'] ?? $payload['id'] ?? null;

        return [
            'external_id' => $payload['id'] ?? $deviceId,
            'device_id'   => $deviceId,
            'event_type'  => $payload['eventType'] ?? 'vehicle_update',
            'occurred_at' => $this->parseTimestamp($payload['time'] ?? data_get($payload, 'location.time') ?? data_get($payload, 'gps.time') ?? null) ?? now(),
            'online'      => $this->resolveOnline($payload),
            'location'    => [
                'lat' => $position['lat'] ?? null,
                'lng' => $position['lng'] ?? null,
            ],
            'speed'      => $this->extractSpeed($payload),
            'heading'    => $this->extractHeading($payload),
            'altitude'   => $this->extractAltitude($payload),
            'odometer'   => data_get($payload, 'odometerMeters') ?? data_get($payload, 'obdOdometerMeters.value'),
            'fuel_level' => data_get($payload, 'fuelPercent.value') ?? data_get($payload, 'fuelPercent'),
            'meta'       => [
                'raw'             => $payload,
                'provider_status' => array_filter([
                    'status'         => $payload['status'] ?? null,
                    'gateway_status' => data_get($payload, 'gateway.status'),
                    'online'         => $payload['online'] ?? $payload['isOnline'] ?? data_get($payload, 'gateway.online'),
                ], fn ($value) => $value !== null),
            ],
        ];
    }

    public function normalizeSensor(array $payload): array
    {
        return [
            'sensor_type' => $payload['sensorType'] ?? 'generic',
            'value'       => $payload['value'] ?? null,
            'unit'        => $payload['unit'] ?? null,
            'recorded_at' => $payload['time'] ?? now(),
            'meta'        => $payload,
        ];
    }

    public function validateWebhookSignature(string $payload, string $signature, array $credentials): bool
    {
        if (!isset($credentials['webhook_secret'])) {
            return true;
        }

        $expectedSignature = hash_hmac('sha256', $payload, $credentials['webhook_secret']);

        return hash_equals($expectedSignature, $signature);
    }

    /**
     * Samsara webhooks come in two shapes: the event format (`eventType` with `data`, one
     * object or a list) and the alert format (`eventType: Alert` with `event.device`).
     */
    public function processWebhook(array $payload, array $headers = []): array
    {
        $devices = [];
        $events  = [];
        $type    = (string) ($payload['eventType'] ?? '');

        if ($type === 'Alert' && is_array($payload['event'] ?? null)) {
            $alert  = $payload['event'];
            $device = $alert['device'] ?? $alert['vehicle'] ?? [];
            if (is_array($device) && isset($device['id'])) {
                $devices[] = $this->normalizeDevice($device);
            }
            $events[] = $this->normalizeAlert($payload, $alert, is_array($device) ? ($device['id'] ?? null) : null);

            return ['devices' => $devices, 'events' => $events, 'sensors' => []];
        }

        $data  = $payload['data'] ?? null;
        $items = is_array($data) ? (array_is_list($data) ? $data : [$data]) : [];

        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            if (isset($item['vehicle']) && is_array($item['vehicle'])) {
                $devices[]         = $this->normalizeDevice($item['vehicle']);
                $item['vehicleId'] = $item['vehicle']['id'] ?? null;
            }

            if (str_starts_with($type, 'Alert') || isset($item['alertConditionDescription'])) {
                $events[] = $this->normalizeAlert($payload, $item, $item['vehicleId'] ?? null);
                continue;
            }

            $event = $this->normalizeEvent($item);
            if ($type !== '' && !isset($item['eventType'])) {
                $event['event_type'] = $type;
            }
            if (isset($payload['eventId']) && count($items) === 1 && !isset($item['id'])) {
                $event['external_id'] = $payload['eventId'];
            }
            $events[] = $event;
        }

        return [
            'devices' => $devices,
            'events'  => $events,
            'sensors' => [],
        ];
    }

    protected function normalizeAlert(array $payload, array $alert, $deviceId): array
    {
        $title    = $alert['alertConditionDescription'] ?? $alert['summary'] ?? 'Samsara alert';
        $resolved = (bool) ($alert['resolved'] ?? false);
        $startMs  = $alert['startMs'] ?? $payload['eventMs'] ?? null;

        return [
            'external_id' => $payload['eventId'] ?? $alert['id'] ?? null,
            'device_id'   => $deviceId !== null ? (string) $deviceId : null,
            'event_type'  => 'alert',
            'severity'    => $resolved ? 'info' : 'warning',
            'message'     => $title,
            'state'       => $resolved ? 'resolved' : 'open',
            'occurred_at' => ($startMs ? Carbon::createFromTimestampMs((int) $startMs) : Carbon::now())->toDateTimeString(),
            'location'    => ['lat' => null, 'lng' => null],
            'meta'        => array_filter([
                'title'   => $title,
                'summary' => $alert['summary'] ?? null,
                'details' => $alert['details'] ?? null,
                'url'     => $alert['incidentUrl'] ?? null,
                'raw'     => $payload,
            ], fn ($value) => $value !== null),
        ];
    }

    /**
     * Samsara signs `v1:<timestamp>:<body>` with the base64-decoded secret and sends
     * `X-Samsara-Signature: v1=<hex>` with `X-Samsara-Timestamp`. Null when the connection
     * has no secret, so the webhook controller accepts it as before.
     */
    public function webhookSignatureMatches(string $body, array $headers, array $credentials): ?bool
    {
        $secret = $credentials['webhook_secret'] ?? null;
        if (!is_string($secret) || trim($secret) === '') {
            return null;
        }

        $signature = static::headerValue($headers, 'x-samsara-signature');
        $timestamp = static::headerValue($headers, 'x-samsara-timestamp');
        if (!$signature || !$timestamp || !str_starts_with($signature, 'v1=') || !ctype_digit($timestamp)) {
            return false;
        }

        if (abs(time() - (int) $timestamp) > self::SIGNATURE_TOLERANCE_SECONDS) {
            return false;
        }

        $decoded = base64_decode($secret, true);
        foreach (array_unique(array_filter([$decoded !== false ? $decoded : null, $secret])) as $key) {
            if (hash_equals('v1=' . hash_hmac('sha256', 'v1:' . $timestamp . ':' . $body, $key), $signature)) {
                return true;
            }
        }

        return false;
    }

    protected static function headerValue(array $headers, string $name): ?string
    {
        foreach ($headers as $key => $value) {
            if (strtolower((string) $key) === $name) {
                $value = is_array($value) ? ($value[0] ?? null) : $value;

                return $value === null ? null : (string) $value;
            }
        }

        return null;
    }

    public function getCredentialSchema(): array
    {
        return [
            [
                'name'        => 'api_token',
                'label'       => 'API Token',
                'type'        => 'password',
                'placeholder' => 'Enter your Samsara API token',
                'required'    => true,
                'validation'  => 'required|string|min:20',
            ],
            [
                'name'        => 'webhook_secret',
                'label'       => 'Webhook Secret (Optional)',
                'type'        => 'password',
                'placeholder' => 'Enter webhook secret for signature validation',
                'required'    => false,
            ],
            [
                'name'          => 'region',
                'label'         => 'Region (us or eu)',
                'type'          => 'text',
                'placeholder'   => 'us',
                'default_value' => 'us',
                'required'      => false,
                'advanced'      => true,
            ],
        ];
    }

    public function supportsWebhooks(): bool
    {
        return true;
    }

    protected function extractPosition(array $payload): array
    {
        $position = $payload['location']
            ?? $payload['gps']
            ?? $payload['currentLocation']
            ?? $payload['lastKnownLocation']
            ?? data_get($payload, 'vehicle.location')
            ?? [];

        return [
            'lat' => $position['latitude'] ?? $position['lat'] ?? null,
            'lng' => $position['longitude'] ?? $position['lng'] ?? null,
        ];
    }

    protected function extractSpeed(array $payload): mixed
    {
        return data_get($payload, 'location.speedMilesPerHour')
            ?? data_get($payload, 'location.speed')
            ?? data_get($payload, 'gps.speedMilesPerHour')
            ?? data_get($payload, 'speedMilesPerHour')
            ?? data_get($payload, 'speed');
    }

    protected function extractHeading(array $payload): mixed
    {
        return data_get($payload, 'location.headingDegrees')
            ?? data_get($payload, 'location.heading')
            ?? data_get($payload, 'gps.headingDegrees')
            ?? data_get($payload, 'headingDegrees')
            ?? data_get($payload, 'heading');
    }

    protected function extractAltitude(array $payload): mixed
    {
        return data_get($payload, 'location.altitudeMeters')
            ?? data_get($payload, 'gps.altitudeMeters')
            ?? data_get($payload, 'altitudeMeters')
            ?? data_get($payload, 'altitude');
    }

    protected function parseTimestamp($value): ?string
    {
        if (!$value) {
            return null;
        }

        return Carbon::parse($value)->toDateTimeString();
    }

    protected function resolveOnline(array $payload): ?bool
    {
        $value = $payload['online'] ?? $payload['isOnline'] ?? data_get($payload, 'gateway.online') ?? null;

        if ($value === null) {
            return $this->extractPosition($payload)['lat'] !== null;
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? (bool) $value;
    }

    protected function normalizeStatus(array $payload): string
    {
        $status = strtolower((string) ($payload['status'] ?? data_get($payload, 'gateway.status') ?? 'active'));

        return in_array($status, ['inactive', 'offline', 'deactivated'], true) ? 'inactive' : 'active';
    }
}
