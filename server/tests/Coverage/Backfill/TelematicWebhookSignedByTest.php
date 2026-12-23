<?php

use Fleetbase\FleetOps\Contracts\TelematicProviderInterface;
use Fleetbase\FleetOps\Http\Controllers\TelematicWebhookController;
use Fleetbase\FleetOps\Models\Device;
use Fleetbase\FleetOps\Models\DeviceEvent;
use Fleetbase\FleetOps\Models\Telematic;
use Fleetbase\FleetOps\Support\Telematics\Providers\SamsaraProvider;
use Fleetbase\FleetOps\Support\Telematics\TelematicProviderRegistry;
use Fleetbase\FleetOps\Support\Telematics\TelematicService;
use Fleetbase\Support\IdempotencyManager;
use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\Eloquent\Model as EloquentModel;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Http\Request;

/*
 * A provider that signs its own webhooks (Samsara) names the connection whose secret signed
 * one that carries no integration id, and a webhook its connection's secret did not sign is
 * refused.
 */

class CovBackfillSignedByRegistry extends TelematicProviderRegistry
{
    public function __construct(private TelematicProviderInterface $provider)
    {
    }

    public function resolve(string $key): TelematicProviderInterface
    {
        return $this->provider;
    }
}

class CovBackfillSignedByService extends TelematicService
{
    public ?Telematic $resolved = null;
    public array $events        = [];

    public function __construct()
    {
    }

    public function resolveWebhookTelematic(string $providerKey, array $payload = [], array $headers = [], ?string $integrationId = null): ?Telematic
    {
        return $this->resolved;
    }

    public function getCredentials(Telematic $telematic): array
    {
        return ['webhook_secret' => base64_encode('secret-of-' . $telematic->uuid)];
    }

    public function linkDevice(Telematic $telematic, array $deviceData): Device
    {
        return (new Device())->forceFill(['uuid' => 'device-' . $deviceData['device_id']]);
    }

    public function storeDeviceEvent(Telematic $telematic, array $eventData, ?Device $device = null): DeviceEvent
    {
        $this->events[] = [$telematic->uuid, $eventData['device_id'] ?? null];

        return new DeviceEvent();
    }
}

class CovBackfillSignedByIdempotency extends IdempotencyManager
{
    public function __construct()
    {
    }

    public function isDuplicate(string $key): bool
    {
        return false;
    }

    public function markProcessed(string $key): void
    {
    }
}

afterEach(function () {
    EloquentModel::unsetConnectionResolver();
});

function covBackfillSignedByBoot(array $telematics): void
{
    $connection = new SQLiteConnection(new PDO('sqlite::memory:'));
    $resolver   = new ConnectionResolver(['default' => $connection, 'mysql' => $connection]);
    $resolver->setDefaultConnection('mysql');
    EloquentModel::setConnectionResolver($resolver);
    $connection->getSchemaBuilder()->create('telematics', function ($blueprint) {
        $blueprint->increments('id');
        foreach (['uuid', 'public_id', 'company_uuid', 'name', 'provider', 'credentials', 'meta'] as $column) {
            $blueprint->string($column)->nullable();
        }
        $blueprint->timestamps();
        $blueprint->timestamp('deleted_at')->nullable();
    });
    foreach ($telematics as $uuid => $provider) {
        $connection->table('telematics')->insert(['uuid' => $uuid, 'public_id' => 'telematic_' . $uuid, 'company_uuid' => 'company-1', 'provider' => $provider]);
    }
}

/** A Samsara webhook signed with the secret of the given connection. */
function covBackfillSignedByRequest(string $signedBy): Request
{
    $body      = json_encode(['eventId' => 'evt-1', 'eventType' => 'VehicleLocationUpdated', 'data' => ['vehicle' => ['id' => '42', 'name' => 'Van'], 'location' => ['latitude' => 51.5, 'longitude' => -0.1], 'time' => '2026-12-22T08:00:00Z']]);
    $timestamp = (string) time();

    return Request::create('/webhooks/telematics/samsara', 'POST', [], [], [], [
        'CONTENT_TYPE'             => 'application/json',
        'HTTP_X_SAMSARA_TIMESTAMP' => $timestamp,
        'HTTP_X_SAMSARA_SIGNATURE' => 'v1=' . hash_hmac('sha256', 'v1:' . $timestamp . ':' . $body, 'secret-of-' . $signedBy),
    ], $body);
}

function covBackfillSignedByController(CovBackfillSignedByService $service): TelematicWebhookController
{
    return new TelematicWebhookController(new CovBackfillSignedByRegistry(new SamsaraProvider()), $service, new CovBackfillSignedByIdempotency());
}

test('a webhook without an integration id goes to the one connection whose secret signed it', function () {
    covBackfillSignedByBoot(['t-1' => 'samsara', 't-2' => 'samsara', 't-3' => 'geotab']);
    $service = new CovBackfillSignedByService();

    $response = covBackfillSignedByController($service)->handle(covBackfillSignedByRequest('t-2'), 'samsara');

    expect($response->getStatusCode())->toBe(200)
        ->and($response->getData(true))->toBe(['status' => 'processed'])
        ->and($service->events)->toBe([['t-2', '42']]);
});

test('a webhook signed by none of the provider\'s connections is not placed', function () {
    covBackfillSignedByBoot(['t-1' => 'samsara', 't-3' => 'geotab']);
    $service = new CovBackfillSignedByService();

    // t-3 signed it, but it is not a Samsara connection
    $response = covBackfillSignedByController($service)->handle(covBackfillSignedByRequest('t-3'), 'samsara');

    expect($response->getStatusCode())->toBe(422)
        ->and($response->getData(true))->toBe(['error' => 'Unable to resolve telematic integration'])
        ->and($service->events)->toBe([]);
});

test('a webhook its resolved connection\'s secret did not sign is refused', function () {
    covBackfillSignedByBoot(['t-1' => 'samsara']);
    $service           = new CovBackfillSignedByService();
    $service->resolved = Telematic::where('uuid', 't-1')->first();

    $forged = covBackfillSignedByController($service)->handle(covBackfillSignedByRequest('someone-else'), 'samsara');
    $signed = covBackfillSignedByController($service)->handle(covBackfillSignedByRequest('t-1'), 'samsara');

    expect($forged->getStatusCode())->toBe(403)
        ->and($forged->getData(true))->toBe(['error' => 'Invalid signature'])
        ->and($signed->getStatusCode())->toBe(200)
        ->and($service->events)->toBe([['t-1', '42']]);
});
