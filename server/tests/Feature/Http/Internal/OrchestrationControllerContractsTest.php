<?php

use Fleetbase\FleetOps\Http\Controllers\Internal\v1\OrchestrationController;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Manifest;
use Fleetbase\FleetOps\Models\ManifestStop;
use Fleetbase\FleetOps\Models\OrchestrationRun;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\OrderConfig;
use Fleetbase\FleetOps\Models\Payload;
use Fleetbase\FleetOps\Models\Place;
use Fleetbase\FleetOps\Models\Vehicle;
use Fleetbase\FleetOps\Orchestration\Contracts\OrchestrationEngineInterface;
use Fleetbase\FleetOps\Orchestration\Engines\DriverAssignmentEngine;
use Fleetbase\FleetOps\Orchestration\Engines\GreedyOrchestrationEngine;
use Fleetbase\FleetOps\Orchestration\Engines\RouteSequencingEngine;
use Fleetbase\FleetOps\Orchestration\OrchestrationEngineRegistry;
use Fleetbase\FleetOps\Support\Dispatch\ManifestPublisher;
use Fleetbase\Models\CustomField;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class FleetOpsOrchestrationCommitControllerProbe extends OrchestrationController
{
    public array $vehicles                                   = [];
    public array $drivers                                    = [];
    public array $orders                                     = [];
    public array $manifests                                  = [];
    public array $manifestStops                              = [];
    public array $waypointUpdates                            = [];
    public array $transactions                               = [];
    public array $fieldConfigs                               = [];
    public array $fallbackCustomFields                       = [];
    public array $vehiclesByUuid                             = [];
    public array $driverMap                                  = [];
    public ?FleetOpsOrchestrationQueryFake $orderQuery       = null;
    public ?FleetOpsOrchestrationQueryFake $vehicleQuery     = null;
    public ?FleetOpsDriverAssignmentEngineFake $driverEngine = null;
    public ?FleetOpsRouteSequencingEngineFake $routeEngine   = null;
    public string $engineSetting                             = 'greedy';
    public bool $throwOnCreateManifest                       = false;
    public int $transactionLevel                             = 0;
    public array $planRuns                                   = [];
    public array $committedRuns                              = [];
    public ?FleetOpsManifestPublisherFake $publisher         = null;

    protected function recordPlanRun(array $attributes): ?OrchestrationRun
    {
        $this->planRuns[] = $attributes;
        $run              = new OrchestrationRun();
        $run->setRawAttributes(['public_id' => 'plan_' . count($this->planRuns)], true);

        return $run;
    }

    protected function markPlanRunCommitted(mixed $planRunId, ?string $companyUuid): void
    {
        $this->committedRuns[] = [$planRunId, $companyUuid];
    }

    public array $runManifests = [];

    protected function recordPlanRunManifests(mixed $planRunId, ?string $companyUuid, array $manifestIds): void
    {
        $this->runManifests[] = [$planRunId, $companyUuid, $manifestIds];
    }

    protected function manifestPublisher(): ManifestPublisher
    {
        return $this->publisher ??= new FleetOpsManifestPublisherFake();
    }

    protected function companyUuid(): ?string
    {
        return 'company-uuid';
    }

    protected function orchestratorOrdersQuery(?string $companyUuid): mixed
    {
        return $this->orderQuery ??= new FleetOpsOrchestrationQueryFake();
    }

    protected function companyTimezone(?string $companyUuid): string
    {
        return 'UTC';
    }

    protected function orchestrationRunOrdersQuery(?string $companyUuid): mixed
    {
        return $this->orderQuery ??= new FleetOpsOrchestrationQueryFake();
    }

    protected function orchestrationRunVehiclesQuery(?string $companyUuid): mixed
    {
        return $this->vehicleQuery ??= new FleetOpsOrchestrationQueryFake();
    }

    protected function driversByPublicId(array $publicIds)
    {
        return collect($this->driverMap)->only($publicIds);
    }

    protected function vehicleByPublicIdWithDriver(string $publicId): ?Vehicle
    {
        return $this->vehicles[$publicId] ?? null;
    }

    protected function vehicleByUuidWithDriver(string $uuid): ?Vehicle
    {
        return $this->vehiclesByUuid[$uuid] ?? null;
    }

    protected function orchestratorEngineSetting(): string
    {
        return $this->engineSetting;
    }

    protected function driverAssignmentEngine(): DriverAssignmentEngine
    {
        return $this->driverEngine ??= new FleetOpsDriverAssignmentEngineFake();
    }

    protected function routeSequencingEngine(): RouteSequencingEngine
    {
        return $this->routeEngine ??= new FleetOpsRouteSequencingEngineFake();
    }

    protected function beginOrchestrationTransaction(): void
    {
        $this->transactions[] = 'begin';
        $this->transactionLevel++;
    }

    protected function commitOrchestrationTransaction(): void
    {
        $this->transactions[]   = 'commit';
        $this->transactionLevel = max(0, $this->transactionLevel - 1);
    }

    protected function rollBackOrchestrationTransaction(): void
    {
        $this->transactions[]   = 'rollback';
        $this->transactionLevel = max(0, $this->transactionLevel - 1);
    }

    protected function orchestrationTransactionLevel(): int
    {
        return $this->transactionLevel;
    }

    protected function findVehicleByPublicId(string $publicId): ?Vehicle
    {
        return $this->vehicles[$publicId] ?? null;
    }

    protected function findDriverByPublicId(string $publicId): ?Driver
    {
        return $this->drivers[$publicId] ?? null;
    }

    protected function findOrderByPublicId(string $publicId): ?Order
    {
        return $this->orders[$publicId] ?? null;
    }

    protected function createManifest(array $attributes): Manifest
    {
        if ($this->throwOnCreateManifest) {
            throw new RuntimeException('manifest boom');
        }

        $manifest = new Manifest();
        $manifest->setRawAttributes(array_merge([
            'uuid'      => 'manifest-' . (count($this->manifests) + 1),
            'public_id' => 'manifest_public_' . (count($this->manifests) + 1),
        ], $attributes), true);
        $this->manifests[] = $attributes;

        return $manifest;
    }

    protected function createManifestStop(array $attributes): ManifestStop
    {
        $stop = new ManifestStop();
        $stop->setRawAttributes($attributes, true);
        $this->manifestStops[] = $attributes;

        return $stop;
    }

    protected function updateWaypointSequence(string $payloadUuid, string $waypointPublicId, int|string $sequence): void
    {
        $this->waypointUpdates[] = [$payloadUuid, $waypointPublicId, $sequence];
    }

    /*
     * A commit now puts the plan on the driver's open manifest for the day when
     * there is one, and turns every point of an order into a stop (ManifestBuilder).
     * Here no driver has a manifest yet, and an order's points are not read, so
     * each order gets the one drop-off stop it falls back to.
     */
    public array $settled = [];

    /** An order's points by public id, for tests that commit pickups as well (none by default). */
    public array $orderPoints = [];

    protected function manifestBuilder(): Fleetbase\FleetOps\Support\Manifests\ManifestBuilder
    {
        return new class($this->orderPoints) extends Fleetbase\FleetOps\Support\Manifests\ManifestBuilder {
            public function __construct(private array $fakeOrderPoints = [])
            {
            }

            public function pointsFor(Order $order, bool $withReturn = false): array
            {
                return $this->fakeOrderPoints[$order->public_id] ?? [];
            }
        };
    }

    protected function openManifestFor(Driver $driver, string $date): ?Manifest
    {
        return null;
    }

    protected function existingManifestStops(Manifest $manifest)
    {
        return collect();
    }

    protected function resequenceStop(ManifestStop $stop, int $sequence): void
    {
    }

    protected function settleCommittedManifest(Manifest $manifest, int $planned): void
    {
        $this->settled[] = [$manifest->public_id, $planned];
    }

    protected function getOrderConfigFieldConfigs(string $companyUuid)
    {
        return collect($this->fieldConfigs);
    }

    protected function getCustomFieldsForOrderConfig(string $orderConfigUuid)
    {
        return collect($this->fallbackCustomFields[$orderConfigUuid] ?? []);
    }
}

class FleetOpsManifestPublisherFake extends ManifestPublisher
{
    public array $calls = [];

    public function publish(Manifest $manifest, string $source = 'dispatch'): bool
    {
        $this->calls[] = ['publish', $manifest->public_id];
        $manifest->setRawAttributes(array_merge($manifest->getAttributes(), ['status' => 'published']), true);

        return true;
    }

    public function schedule(Manifest $manifest, Illuminate\Support\Carbon $at): bool
    {
        $this->calls[] = ['schedule', $manifest->public_id, $at->toIso8601String()];

        return $manifest->public_id !== 'manifest_public_2';
    }
}

class FleetOpsOrchestrationCommitOrderFake extends Order
{
    public bool $saved = false;

    public function save(array $options = []): bool
    {
        $this->saved = true;

        return true;
    }
}

class FleetOpsOrchestrationQueryFake
{
    public array $calls = [];

    public function __construct(public Collection $results = new Collection())
    {
    }

    public function __call(string $method, array $arguments): self
    {
        $this->calls[] = [$method, $arguments];

        foreach ($arguments as $argument) {
            // `with([...])` nests its constraint closures one level down inside the
            // eager-load map, so descend into array arguments as well
            foreach ($argument instanceof Closure ? [$argument] : (is_array($argument) ? $argument : []) as $candidate) {
                if ($candidate instanceof Closure) {
                    $candidate($this);
                }
            }
        }

        return $this;
    }

    public function get(): Collection
    {
        $this->calls[] = ['get', []];

        return $this->results;
    }

    public function first(): mixed
    {
        $this->calls[] = ['first', []];

        return $this->results->first();
    }
}

class FleetOpsDriverAssignmentEngineFake extends DriverAssignmentEngine
{
    public array $calls = [];

    public function assign(Collection $orders, Collection $vehicles, array $options = []): array
    {
        $this->calls[] = compact('orders', 'vehicles', 'options');

        return [
            'assignments' => [[
                'order_id'   => $orders->first()?->public_id,
                'vehicle_id' => $vehicles->first()?->public_id,
                'driver_id'  => $orders->first()?->driverAssigned?->public_id,
                'sequence'   => null,
            ]],
            'unassigned'  => [],
            'summary'     => ['engine' => 'driver_assignment_fake'],
        ];
    }
}

class FleetOpsRouteSequencingEngineFake extends RouteSequencingEngine
{
    public array $calls = [];

    public function sequence(Collection $orders, array $options = []): array
    {
        $this->calls[] = compact('orders', 'options');

        return [
            'assignments' => [[
                'order_id'   => $orders->first()?->public_id,
                'vehicle_id' => $orders->first()?->vehicle?->public_id,
                'driver_id'  => $orders->first()?->vehicle?->driver?->public_id,
                'sequence'   => 1,
            ]],
            'unassigned'  => [],
            'summary'     => ['engine' => 'route_sequence_fake'],
        ];
    }
}

class FleetOpsThrowingOrchestrationEngineFake implements OrchestrationEngineInterface
{
    public function allocate(Collection $orders, Collection $vehicles, array $options = []): array
    {
        throw new RuntimeException('orchestration unavailable');
    }

    public function getName(): string
    {
        return 'Throwing Engine';
    }

    public function getIdentifier(): string
    {
        return 'throwing';
    }
}

function fleetopsOrchestrationController(): OrchestrationController
{
    $registry = new OrchestrationEngineRegistry();
    $registry->register(new GreedyOrchestrationEngine());

    return new OrchestrationController($registry);
}

function fleetopsOrchestrationCommitController(): FleetOpsOrchestrationCommitControllerProbe
{
    $registry = new OrchestrationEngineRegistry();
    $registry->register(new GreedyOrchestrationEngine());

    return new FleetOpsOrchestrationCommitControllerProbe($registry);
}

function fleetopsOrchestrationVehicle(string $publicId = 'vehicle_public'): Vehicle
{
    $vehicle = new Vehicle();
    $vehicle->setRawAttributes([
        'uuid'      => $publicId . '-uuid',
        'public_id' => $publicId,
    ], true);

    return $vehicle;
}

function fleetopsOrchestrationDriver(string $publicId = 'driver_public'): Driver
{
    $driver = new Driver();
    $driver->setRawAttributes([
        'uuid'      => $publicId . '-uuid',
        'public_id' => $publicId,
    ], true);

    return $driver;
}

function fleetopsOrchestrationOrder(string $publicId, ?string $dropoffUuid = 'dropoff-uuid'): FleetOpsOrchestrationCommitOrderFake
{
    $dropoff = new Place();
    $dropoff->setRawAttributes(['uuid' => $dropoffUuid], true);

    $payload = new Payload();
    $payload->setRawAttributes(['uuid' => 'payload-' . $publicId], true);
    $payload->setRelation('dropoff', $dropoff);
    // the run resolves route stops, so every stop relation is set up front
    $payload->setRelation('pickup', null);
    $payload->setRelation('waypoints', collect());

    $order = new FleetOpsOrchestrationCommitOrderFake();
    $order->setRawAttributes([
        'uuid'         => $publicId . '-uuid',
        'public_id'    => $publicId,
        'payload_uuid' => $payload->uuid,
    ], true);
    $order->setRelation('payload', $payload);

    return $order;
}

function fleetopsOrchestrationOrderConfig(string $uuid, string $publicId, array $attributes = [], array $customFields = []): OrderConfig
{
    $config = new OrderConfig();
    $config->setRawAttributes(array_merge([
        'uuid'      => $uuid,
        'public_id' => $publicId,
        'name'      => Str::headline($publicId),
        'key'       => Str::slug($publicId, '_'),
    ], $attributes), true);
    $config->setRelation('customFields', collect($customFields));

    return $config;
}

function fleetopsOrchestrationCustomField(array $attributes): CustomField
{
    $field = new CustomField();
    $field->setRawAttributes($attributes, true);

    return $field;
}

function callOrchestrationControllerHelper(OrchestrationController $controller, string $method, mixed ...$arguments): mixed
{
    $reflection = new ReflectionMethod(OrchestrationController::class, $method);
    $reflection->setAccessible(true);

    return $reflection->invoke($controller, ...$arguments);
}

test('orchestration orders endpoint applies workbench filters and caps limits', function () {
    $controller             = fleetopsOrchestrationCommitController();
    $controller->orderQuery = new FleetOpsOrchestrationQueryFake();
    $request                = Request::create('/orchestrator/orders', 'GET', [
        'unassigned' => '1',
        'limit'      => 1500,
    ]);
    app()->instance('request', $request);

    $response = $controller->orders($request);

    $methods    = array_column($controller->orderQuery->calls, 0);
    $limitCalls = array_values(array_filter(
        $controller->orderQuery->calls,
        fn ($call) => $call[0] === 'limit'
    ));
    $whereNullCalls = array_values(array_filter(
        $controller->orderQuery->calls,
        fn ($call) => $call[0] === 'whereNull'
    ));
    $withoutCalls = array_values(array_filter(
        $controller->orderQuery->calls,
        fn ($call) => $call[0] === 'without'
    ));

    expect($response->getStatusCode())->toBe(200)
        ->and($response->getData(true))->toBe(['orders' => []])
        ->and($methods)->toContain('whereHas', 'whereNotNull', 'orWhereHas', 'with', 'limit', 'get')
        ->and($limitCalls[0][1])->toBe([1000])
        ->and($whereNullCalls)->toContain(['whereNull', ['vehicle_assigned_uuid']])
        // the assigned driver and vehicle are eager loaded with their heavy
        // relations trimmed off, so the workbench payload stays lean
        ->and($withoutCalls)->toBe([
            ['without', [['jobs', 'currentJob']]],
            ['without', [['fleets', 'vendor']]],
        ]);
});

test('orchestration run reports empty criteria and preview delegates to run', function () {
    $vehicle = fleetopsOrchestrationVehicle();
    $vehicle->setRelation('driver', fleetopsOrchestrationDriver());

    $controller               = fleetopsOrchestrationCommitController();
    $controller->orderQuery   = new FleetOpsOrchestrationQueryFake();
    $controller->vehicleQuery = new FleetOpsOrchestrationQueryFake(collect([$vehicle]));

    $response = $controller->run(Request::create('/orchestrator/run', 'POST', [
        'scheduled_date'    => '2026-11-28',
        'mode'              => 'allocate',
        'prior_assignments' => [
            ['order_id' => 'order_taken', 'vehicle_id' => 'vehicle_one'],
        ],
    ]));

    $preview = $controller->preview(Request::create('/orchestrator/preview', 'GET', [
        'scheduled_date' => '2026-11-28',
        'mode'           => 'assign_vehicles',
    ]));

    $orderMethods = array_column($controller->orderQuery->calls, 0);

    expect($response->getStatusCode())->toBe(200)
        ->and($response->getData(true))->toBe([
            'message'            => 'No orders found for the given criteria.',
            'assignments'        => [],
            'unassigned'         => [],
            'unassigned_reasons' => [],
            'plan_run_id'        => null,
            'scheduled_date'     => '2026-11-28',
        ])
        ->and($controller->planRuns)->toBe([])
        ->and($preview->getData(true)['message'])->toBe('No orders found for the given criteria.')
        ->and($orderMethods)->toContain('whereNull', 'whereNotIn', 'get');
});

test('orchestration run reports unavailable vehicles with selected order ids', function () {
    $order                    = fleetopsOrchestrationOrder('order_one');
    $controller               = fleetopsOrchestrationCommitController();
    $controller->orderQuery   = new FleetOpsOrchestrationQueryFake(collect([$order]));
    $controller->vehicleQuery = new FleetOpsOrchestrationQueryFake();

    $response = $controller->run(Request::create('/orchestrator/run', 'POST', [
        'mode'        => 'assign_vehicles',
        'order_ids'   => ['order_one'],
        'vehicle_ids' => ['vehicle_missing'],
    ]));

    $orderMethods   = array_column($controller->orderQuery->calls, 0);
    $vehicleMethods = array_column($controller->vehicleQuery->calls, 0);

    expect($response->getStatusCode())->toBe(200)
        ->and($response->getData(true))->toBe([
            'message'            => 'No available vehicles found.',
            'assignments'        => [],
            'unassigned'         => ['order_one'],
            'unassigned_reasons' => ['order_one' => ['reason' => 'no_available_vehicle', 'message' => 'No vehicle was available for this order.']],
            'plan_run_id'        => 'plan_1',
            'scheduled_date'     => null,
        ])
        ->and($controller->planRuns[0])->toMatchArray([
            'company_uuid'       => 'company-uuid',
            'mode'               => 'assign_vehicles',
            'engine'             => null,
            'order_ids'          => ['order_one'],
            'unassigned'         => ['order_one'],
            'unassigned_reasons' => ['order_one' => ['reason' => 'no_available_vehicle', 'message' => 'No vehicle was available for this order.']],
        ])
        ->and($orderMethods)->toContain('whereIn')
        ->and($vehicleMethods)->toContain('whereIn');
});

test('orchestration assign drivers augments orders from prior assignments before engine dispatch', function () {
    $order   = fleetopsOrchestrationOrder('order_one');
    $driver  = fleetopsOrchestrationDriver('driver_one');
    $vehicle = fleetopsOrchestrationVehicle('vehicle_one');
    $vehicle->setRelation('driver', fleetopsOrchestrationDriver('old_driver'));

    $controller                          = fleetopsOrchestrationCommitController();
    $controller->orderQuery              = new FleetOpsOrchestrationQueryFake(collect([$order]));
    $controller->vehicleQuery            = new FleetOpsOrchestrationQueryFake(collect([$vehicle]));
    $controller->vehicles['vehicle_one'] = $vehicle;
    $controller->driverMap               = ['driver_one' => $driver];
    $controller->driverEngine            = new FleetOpsDriverAssignmentEngineFake();

    $response = $controller->run(Request::create('/orchestrator/run', 'POST', [
        'scheduled_date'    => '2026-11-28',
        'mode'              => 'assign_drivers',
        'options'           => ['respect_skills' => false],
        'prior_assignments' => [
            [
                'order_id'   => 'order_one',
                'vehicle_id' => 'vehicle_one',
                'driver_id'  => 'driver_one',
            ],
        ],
    ]));

    $payload = $response->getData(true);

    expect($response->getStatusCode())->toBe(200)
        ->and($payload['summary'])->toBe(['engine' => 'driver_assignment_fake'])
        ->and($order->vehicle_assigned_uuid)->toBe('vehicle_one-uuid')
        ->and($order->driver_assigned_uuid)->toBe('driver_one-uuid')
        ->and($order->vehicle->driver->public_id)->toBe('driver_one')
        ->and($order->driverAssigned->public_id)->toBe('driver_one')
        ->and($controller->driverEngine->calls[0]['options'])->toBe(['respect_skills' => false]);
});

test('orchestration optimize routes hydrates missing vehicle relations before sequencing', function () {
    $order                        = fleetopsOrchestrationOrder('order_one');
    $order->vehicle_assigned_uuid = 'vehicle-one-uuid';

    $driver        = fleetopsOrchestrationDriver('driver_one');
    $vehicle       = fleetopsOrchestrationVehicle('vehicle_one');
    $vehicle->uuid = 'vehicle-one-uuid';
    $vehicle->setRelation('driver', $driver);

    $controller                                     = fleetopsOrchestrationCommitController();
    $controller->orderQuery                         = new FleetOpsOrchestrationQueryFake(collect([$order]));
    $controller->vehicleQuery                       = new FleetOpsOrchestrationQueryFake(collect([$vehicle]));
    $controller->vehiclesByUuid['vehicle-one-uuid'] = $vehicle;
    $controller->routeEngine                        = new FleetOpsRouteSequencingEngineFake();

    $response = $controller->run(Request::create('/orchestrator/run', 'POST', [
        'scheduled_date' => '2026-11-28',
        'mode'           => 'optimize_routes',
    ]));

    $payload = $response->getData(true);

    // greedy (the probe's configured engine) cannot sequence stops, so the
    // built-in sequencer runs and the summary says so without raising a warning
    expect($response->getStatusCode())->toBe(200)
        ->and($payload['summary'])->toMatchArray([
            'engine'           => 'route_sequence_fake',
            'requested_engine' => 'greedy',
        ])
        ->and($payload['summary']['fallback_reason'])->toContain('does not sequence stops')
        ->and($payload)->not->toHaveKey('warning')
        ->and($order->relationLoaded('vehicle'))->toBeTrue()
        ->and($order->vehicle->driver->public_id)->toBe('driver_one')
        ->and($controller->routeEngine->calls)->toHaveCount(1);
});

test('orchestration run returns structured engine failures', function () {
    $registry = new OrchestrationEngineRegistry();
    $registry->register(new FleetOpsThrowingOrchestrationEngineFake());

    $controller               = new FleetOpsOrchestrationCommitControllerProbe($registry);
    $controller->orderQuery   = new FleetOpsOrchestrationQueryFake(collect([fleetopsOrchestrationOrder('order_one')]));
    $controller->vehicleQuery = new FleetOpsOrchestrationQueryFake(collect([fleetopsOrchestrationVehicle('vehicle_one')]));

    $response = $controller->run(Request::create('/orchestrator/run', 'POST', [
        'scheduled_date'    => '2026-11-28',
        'options'           => ['engine' => 'throwing'],
    ]));

    expect($response->getStatusCode())->toBe(503)
        ->and($response->getData(true))->toMatchArray([
            'error'  => 'orchestration unavailable',
            'engine' => 'throwing',
        ]);
});

test('orchestration controller exposes engines and rejects empty commits before persistence', function () {
    $controller = fleetopsOrchestrationController();

    $engines = $controller->engines();
    $commit  = $controller->commit(Request::create('/orchestrator/commit', 'POST', [
        'assignments' => [],
    ]));

    expect($engines->getData(true))->toBe([
        'engines' => [
            [
                'id'    => 'greedy',
                'name'  => 'Greedy (built-in)',
            ],
        ],
    ])
        ->and($commit->getStatusCode())->toBe(422)
        ->and($commit->getData(true))->toBe(['error' => 'No assignments provided.']);
});

test('orchestration controller maps order config card fields with fallback lookups', function () {
    session(['company' => 'company-uuid']);

    $controller = fleetopsOrchestrationCommitController();

    $controller->fieldConfigs = [
        fleetopsOrchestrationOrderConfig('config-loaded', 'config_loaded', [
            'name' => 'Loaded Config',
            'key'  => 'loaded',
        ], [
            fleetopsOrchestrationCustomField([
                'name'     => 'eta_window',
                'label'    => 'ETA Window',
                'type'     => 'datetime',
                'required' => 1,
            ]),
            fleetopsOrchestrationCustomField([
                'name'     => null,
                'label'    => 'Special Instructions',
                'type'     => null,
                'required' => 0,
            ]),
        ]),
        fleetopsOrchestrationOrderConfig('config-fallback', 'config_fallback', [
            'name' => 'Fallback Config',
            'key'  => 'fallback',
        ]),
        fleetopsOrchestrationOrderConfig('config-empty', 'config_empty', [
            'name' => 'Empty Config',
            'key'  => 'empty',
        ]),
    ];

    $controller->fallbackCustomFields['config-fallback'] = [
        fleetopsOrchestrationCustomField([
            'name'     => 'dock_code',
            'label'    => null,
            'type'     => 'text',
            'required' => true,
        ]),
    ];

    $payload = $controller->orderConfigFields()->getData(true);

    expect($payload)->toBe([
        'configs' => [
            [
                'id'     => 'config_loaded',
                'uuid'   => 'config-loaded',
                'name'   => 'Loaded Config',
                'key'    => 'loaded',
                'fields' => [
                    [
                        'key'      => 'eta_window',
                        'label'    => 'ETA Window',
                        'type'     => 'datetime',
                        'required' => true,
                    ],
                    [
                        'key'      => 'special_instructions',
                        'label'    => 'Special Instructions',
                        'type'     => 'text',
                        'required' => false,
                    ],
                ],
            ],
            [
                'id'     => 'config_fallback',
                'uuid'   => 'config-fallback',
                'name'   => 'Fallback Config',
                'key'    => 'fallback',
                'fields' => [
                    [
                        'key'      => 'dock_code',
                        'label'    => 'dock_code',
                        'type'     => 'text',
                        'required' => true,
                    ],
                ],
            ],
        ],
    ]);
});

test('orchestration commit creates manifests stops assignments and waypoint ordering', function () {
    session(['company' => 'company-uuid']);

    $controller                          = fleetopsOrchestrationCommitController();
    $controller->vehicles['vehicle_one'] = fleetopsOrchestrationVehicle('vehicle_one');
    $controller->drivers['driver_one']   = fleetopsOrchestrationDriver('driver_one');
    $first                               = fleetopsOrchestrationOrder('order_b');
    $second                              = fleetopsOrchestrationOrder('order_a');
    $controller->orders                  = [
        'order_a' => $second,
        'order_b' => $first,
    ];

    $response = $controller->commit(Request::create('/orchestrator/commit', 'POST', [
        'scheduled_date' => '2026-08-01',
        'assignments'    => [
            [
                'order_id'          => 'missing_vehicle_order',
                'distance'          => 100,
                'duration'          => 10,
            ],
            [
                'vehicle_id'        => 'missing_vehicle',
                'order_id'          => 'missing_vehicle_order',
                'distance'          => 100,
                'duration'          => 10,
            ],
            [
                'vehicle_id'        => 'vehicle_one',
                'driver_id'         => 'driver_one',
                'order_id'          => 'missing_order',
                'sequence'          => 9,
                'distance'          => 300,
                'duration'          => 30,
            ],
            [
                'vehicle_id'        => 'vehicle_one',
                'driver_id'         => 'driver_one',
                'order_id'          => 'order_b',
                'sequence'          => 2,
                'arrival'           => 1785542400,
                'distance'          => 200,
                'duration'          => 20,
                'waypoint_sequence' => ['waypoint_b', 'waypoint_c'],
            ],
            [
                'vehicle_id'        => 'vehicle_one',
                'driver_id'         => 'driver_one',
                'order_id'          => 'order_a',
                'sequence'          => 1,
                'distance'          => 100,
                'duration'          => 10,
            ],
        ],
    ]));

    $payload = $response->getData(true);

    expect($response->getStatusCode())->toBe(200)
        ->and($payload['committed'])->toBe(['order_a', 'order_b'])
        ->and($payload['failed'])->toContain('missing_vehicle_order', 'missing_order')
        ->and($payload['manifests'])->toBe(['manifest_public_1'])
        ->and($controller->transactions)->toBe(['begin', 'commit'])
        ->and($controller->manifests)->toHaveCount(1)
        ->and($controller->manifests[0])->toMatchArray([
            'company_uuid'     => 'company-uuid',
            'vehicle_uuid'     => 'vehicle_one-uuid',
            'driver_uuid'      => 'driver_one-uuid',
            'scheduled_date'   => '2026-08-01',
            'total_distance_m' => 600,
            'total_duration_s' => 60,
            'stop_count'       => 3,
        ])
        ->and(array_column($controller->manifestStops, 'order_uuid'))->toBe(['order_a-uuid', 'order_b-uuid'])
        ->and($controller->manifestStops[1]['estimated_arrival']->timestamp)->toBe(1785542400)
        ->and($controller->waypointUpdates)->toBe([
            ['payload-order_b', 'waypoint_b', 0],
            ['payload-order_b', 'waypoint_c', 1],
        ])
        ->and($first->saved)->toBeTrue()
        ->and($first->vehicle_assigned_uuid)->toBe('vehicle_one-uuid')
        ->and($first->driver_assigned_uuid)->toBe('driver_one-uuid')
        ->and($first->is_route_optimized)->toBeTrue()
        ->and($second->saved)->toBeTrue()
        ->and($second->manifest_uuid)->toBe('manifest-1')
        // The manifest is settled once, with the stops planned on it.
        ->and($controller->settled)->toBe([['manifest_public_1', 2]])
        ->and($controller->committedRuns)->toBe([[null, 'company-uuid']])
        ->and($controller->publisher)->toBeNull();
});

test('orchestration commit books a publish for each new route and reports the ones it could not book', function () {
    session(['company' => 'company-uuid']);

    $controller                          = fleetopsOrchestrationCommitController();
    $controller->vehicles['vehicle_one'] = fleetopsOrchestrationVehicle('vehicle_one');
    $controller->vehicles['vehicle_two'] = fleetopsOrchestrationVehicle('vehicle_two');
    $controller->orders                  = ['order_a' => fleetopsOrchestrationOrder('order_a'), 'order_b' => fleetopsOrchestrationOrder('order_b')];

    $payload = $controller->commit(Request::create('/orchestrator/commit', 'POST', [
        'scheduled_date' => '2026-08-01',
        'plan_run_id'    => 'plan_1',
        'publish'        => true,
        'publish_at'     => '2026-08-01T05:00:00+00:00',
        'assignments'    => [
            ['vehicle_id' => 'vehicle_one', 'order_id' => 'order_a'],
            ['vehicle_id' => 'vehicle_two', 'order_id' => 'order_b'],
        ],
    ]))->getData(true);

    // A booked time wins over `publish`; the second booking is refused by the fake.
    expect($payload['scheduled'])->toBe(['manifest_public_1'])
        ->and($payload['published'])->toBe([])
        ->and($controller->publisher->calls)->toBe([
            ['schedule', 'manifest_public_1', '2026-08-01T05:00:00+00:00'],
            ['schedule', 'manifest_public_2', '2026-08-01T05:00:00+00:00'],
        ])
        ->and($controller->committedRuns)->toBe([['plan_1', 'company-uuid']])
        // The run keeps the routes its commit wrote.
        ->and($controller->runManifests)->toBe([['plan_1', 'company-uuid', ['manifest_public_1', 'manifest_public_2']]])
        // An order without a time is dated at the start of the plan's day.
        ->and($controller->orders['order_a']->getAttributes()['scheduled_at'])->toStartWith('2026-08-01 00:00:00');
});

test('orchestration commit rolls back and reports persistence failures', function () {
    session(['company' => 'company-uuid']);

    $controller                          = fleetopsOrchestrationCommitController();
    $controller->vehicles['vehicle_one'] = fleetopsOrchestrationVehicle('vehicle_one');
    $controller->throwOnCreateManifest   = true;

    $response = $controller->commit(Request::create('/orchestrator/commit', 'POST', [
        'assignments' => [[
            'vehicle_id' => 'vehicle_one',
            'order_id'   => 'order_a',
        ]],
    ]));

    expect($response->getStatusCode())->toBe(500)
        ->and($response->getData(true))->toBe(['error' => 'Commit failed: manifest boom'])
        ->and($controller->transactions)->toBe(['begin', 'rollback']);
});

test('orchestration import helpers build place points and entity payloads from rows', function () {
    $controller = fleetopsOrchestrationController();

    $place = callOrchestrationControllerHelper($controller, 'buildPlaceData', [
        'pickup_name'        => 'Warehouse',
        'pickup_street1'     => '1 Depot Way',
        'pickup_street2'     => 'Dock 4',
        'pickup_city'        => 'Singapore',
        'pickup_state'       => 'SG',
        'pickup_postal_code' => '018956',
        'pickup_country'     => 'SG',
        'pickup_phone'       => '+6512345678',
        'pickup_lat'         => '1.3001',
        'pickup_lng'         => '103.8002',
    ], 'pickup');

    $emptyPoint = callOrchestrationControllerHelper($controller, 'buildLocationPoint', '', '103.8');
    $zeroPoint  = callOrchestrationControllerHelper($controller, 'buildLocationPoint', '0', '0');
    $point      = callOrchestrationControllerHelper($controller, 'buildLocationPoint', '1.5', '103.9');
    $empty      = callOrchestrationControllerHelper($controller, 'buildEntityData', [], 'company-uuid');
    $entity     = callOrchestrationControllerHelper($controller, 'buildEntityData', [
        'entity_name'            => 'Parcel',
        'entity_type'            => 'box',
        'entity_description'     => 'Fragile parts',
        'entity_sku'             => 'SKU-1',
        'entity_barcode'         => 'BAR-1',
        'entity_internal_id'     => 'INT-1',
        'entity_declared_value'  => '12.34',
        'entity_currency'        => 'SGD',
        'entity_price'           => '15.5',
        'entity_sale_price'      => '14.5',
        'entity_weight'          => '2.75',
        'entity_weight_unit'     => 'kg',
        'entity_length'          => '10',
        'entity_width'           => '20',
        'entity_height'          => '30',
        'entity_dimensions_unit' => 'cm',
    ], 'company-uuid');

    expect($place)->toBe([
        'name'        => 'Warehouse',
        'street1'     => '1 Depot Way',
        'street2'     => 'Dock 4',
        'city'        => 'Singapore',
        'province'    => 'SG',
        'postal_code' => '018956',
        'country'     => 'SG',
        'phone'       => '+6512345678',
        'location'    => 'POINT(103.8002 1.3001)',
    ])
        ->and($emptyPoint)->toBeNull()
        ->and($zeroPoint)->toBeNull()
        ->and($point)->toBe('POINT(103.9 1.5)')
        ->and($empty)->toBeNull()
        ->and($entity)->toMatchArray([
            'company_uuid'    => 'company-uuid',
            'name'            => 'Parcel',
            'type'            => 'box',
            'description'     => 'Fragile parts',
            'sku'             => 'SKU-1',
            'barcode'         => 'BAR-1',
            'internal_id'     => 'INT-1',
            // Money is read in major units and kept in minor units (SGD cents).
            'declared_value'  => 1234,
            'currency'        => 'SGD',
            'price'           => 1550,
            'sale_price'      => 1450,
            'weight'          => 2.75,
            'weight_unit'     => 'kg',
            'length'          => 10.0,
            'width'           => 20.0,
            'height'          => 30.0,
            'dimensions_unit' => 'cm',
        ]);
});

class FleetOpsPublicOrchestrationProbe extends Fleetbase\FleetOps\Http\Controllers\Api\v1\OrchestrationController
{
    public ?FleetOpsOrchestrationQueryFake $orderQuery   = null;
    public ?FleetOpsOrchestrationQueryFake $vehicleQuery = null;

    protected function companyUuid(): ?string
    {
        return 'company-uuid';
    }

    protected function companyTimezone(?string $companyUuid): string
    {
        return 'UTC';
    }

    protected function orchestrationRunOrdersQuery(?string $companyUuid): mixed
    {
        return $this->orderQuery ??= new FleetOpsOrchestrationQueryFake();
    }

    protected function orchestrationRunVehiclesQuery(?string $companyUuid): mixed
    {
        return $this->vehicleQuery ??= new FleetOpsOrchestrationQueryFake();
    }

    public function callSanitize(mixed $payload): mixed
    {
        return $this->sanitizePublicPayload($payload);
    }
}

test('public orchestration wrappers sanitize run and commit payloads', function () {
    $registry = new OrchestrationEngineRegistry();
    $registry->register(new GreedyOrchestrationEngine());
    $controller = new FleetOpsPublicOrchestrationProbe($registry);

    $run = $controller->run(Request::create('/v1/orchestration/run', 'POST', [
        'scheduled_date' => '2026-11-28', 'mode' => 'assign_vehicles']));
    expect($run->getStatusCode())->toBe(200)
        ->and($run->getData(true)['message'] ?? '')->toContain('No orders');

    $commit = $controller->commit(Request::create('/v1/orchestration/commit', 'POST', []));
    expect($commit)->not->toBeNull();

    // Internal identifier keys are stripped recursively from public payloads
    $sanitized = $controller->callSanitize(['uuid' => 'x', 'nested' => ['company_uuid' => 'y', 'name' => 'keep'], 'name' => 'top']);
    expect($sanitized)->not->toHaveKey('uuid')
        ->and($sanitized['nested'] ?? [])->not->toHaveKey('company_uuid')
        ->and($sanitized['name'] ?? null)->toBe('top');
});

test('run modes scope orders by vehicle assignment and drivers by public id', function () {
    // optimize only considers orders that already have a vehicle assigned
    $optimize               = fleetopsOrchestrationCommitController();
    $optimize->orderQuery   = new FleetOpsOrchestrationQueryFake();
    $optimize->vehicleQuery = new FleetOpsOrchestrationQueryFake();
    $optimize->run(Request::create('/orchestrator/run', 'POST', [
        'scheduled_date' => '2026-11-28', 'mode' => 'optimize']));
    expect(array_column($optimize->orderQuery->calls, 0))->toContain('whereNotNull');

    // standalone assign_drivers takes every driverless order regardless of vehicle
    $assign               = fleetopsOrchestrationCommitController();
    $assign->orderQuery   = new FleetOpsOrchestrationQueryFake();
    $assign->vehicleQuery = new FleetOpsOrchestrationQueryFake();
    $assign->run(Request::create('/orchestrator/run', 'POST', [
        'scheduled_date' => '2026-11-28', 'mode' => 'assign_drivers']));
    expect(array_column($assign->orderQuery->calls, 0))->toContain('whereNull');

    // driver ids narrow the vehicle pool through the driver relation
    $order                  = fleetopsOrchestrationOrder('order_one');
    $byDriver               = fleetopsOrchestrationCommitController();
    $byDriver->orderQuery   = new FleetOpsOrchestrationQueryFake(collect([$order]));
    $byDriver->vehicleQuery = new FleetOpsOrchestrationQueryFake();
    $byDriver->run(Request::create('/orchestrator/run', 'POST', [
        'scheduled_date'    => '2026-11-28',
        'mode'              => 'assign_vehicles',
        'driver_ids'        => ['driver_one'],
    ]));
    expect(array_column($byDriver->vehicleQuery->calls, 0))->toContain('whereHas');
});

test('assign drivers skips orders without a prior assignment entry', function () {
    $matched   = fleetopsOrchestrationOrder('order_one');
    $unmatched = fleetopsOrchestrationOrder('order_two');
    $driver    = fleetopsOrchestrationDriver('driver_one');
    $vehicle   = fleetopsOrchestrationVehicle('vehicle_one');
    $vehicle->setRelation('driver', fleetopsOrchestrationDriver('old_driver'));

    $controller                          = fleetopsOrchestrationCommitController();
    $controller->orderQuery              = new FleetOpsOrchestrationQueryFake(collect([$matched, $unmatched]));
    $controller->vehicleQuery            = new FleetOpsOrchestrationQueryFake(collect([$vehicle]));
    $controller->vehicles['vehicle_one'] = $vehicle;
    $controller->driverMap               = ['driver_one' => $driver];
    $controller->driverEngine            = new FleetOpsDriverAssignmentEngineFake();

    $controller->run(Request::create('/orchestrator/run', 'POST', [
        'scheduled_date'    => '2026-11-28',
        'mode'              => 'assign_drivers',
        'prior_assignments' => [
            ['order_id' => 'order_one', 'vehicle_id' => 'vehicle_one', 'driver_id' => 'driver_one'],
        ],
    ]));

    // Only the order named in prior_assignments is augmented
    expect($matched->vehicle_assigned_uuid)->toBe('vehicle_one-uuid')
        ->and($unmatched->vehicle_assigned_uuid)->toBeNull();
});

class FleetOpsSolverEngineFake implements OrchestrationEngineInterface
{
    public array $calls = [];

    public function allocate(Collection $orders, Collection $vehicles, array $options = []): array
    {
        $this->calls[] = compact('orders', 'vehicles', 'options');
        $vehicle       = $vehicles->first();

        return [
            'assignments' => $orders->values()->map(fn ($order, $index) => [
                'order_id'       => $order->public_id,
                'vehicle_id'     => $vehicle->public_id,
                'driver_id'      => null,
                'sequence'       => $index + 1,
                'arrival'        => 1778918400 + $index,
                'duration'       => 600,
                'distance'       => 4200,
                'route_distance' => 4200,
                'route_duration' => 600,
            ])->all(),
            'unassigned'  => [],
            'summary'     => ['cost' => 600],
        ];
    }

    public function getName(): string
    {
        return 'VROOM';
    }

    public function getIdentifier(): string
    {
        return 'vroom';
    }
}

function fleetopsOrchestrationAssignedOrder(string $publicId, ?string $vehicleUuid, ?Vehicle $vehicle = null): FleetOpsOrchestrationCommitOrderFake
{
    $order                        = fleetopsOrchestrationOrder($publicId);
    $order->vehicle_assigned_uuid = $vehicleUuid;
    if ($vehicle) {
        $order->setRelation('vehicle', $vehicle);
    }

    return $order;
}

test('orchestration run falls back to greedy and reports why when the selected engine is unavailable', function () {
    $registry = new OrchestrationEngineRegistry();
    $registry->register(new GreedyOrchestrationEngine());
    $registry->register(new FleetOpsThrowingOrchestrationEngineFake());

    $vehicle = fleetopsOrchestrationVehicle('vehicle_one');
    $vehicle->setRelation('driver', fleetopsOrchestrationDriver('driver_one'));

    $controller                = new FleetOpsOrchestrationCommitControllerProbe($registry);
    $controller->engineSetting = 'throwing';
    $controller->orderQuery    = new FleetOpsOrchestrationQueryFake(collect([fleetopsOrchestrationOrder('order_one'), fleetopsOrchestrationOrder('order_two')]));
    $controller->vehicleQuery  = new FleetOpsOrchestrationQueryFake(collect([$vehicle]));

    // an empty engine option defers to the organization's selected engine
    $response = $controller->run(Request::create('/orchestrator/run', 'POST', [
        'scheduled_date'    => '2026-11-28',
        'mode'              => 'assign_vehicles',
        'options'           => ['engine' => ''],
    ]));

    $payload = $response->getData(true);

    expect($response->getStatusCode())->toBe(200)
        ->and($payload['summary'])->toMatchArray([
            'engine'           => 'greedy',
            'requested_engine' => 'throwing',
            'fallback_reason'  => 'orchestration unavailable',
            'metrics'          => 'estimated',
            'distance'         => 0,
            'duration'         => 0,
        ])
        ->and($payload['warning'])->toBe('The "greedy" engine was used instead of "throwing": orchestration unavailable')
        // the fallback still routes every order onto the one vehicle
        ->and(array_column($payload['assignments'], 'order_id'))->toBe(['order_one', 'order_two'])
        ->and($payload['assignments'][0])->toHaveKeys(['arrival', 'route_distance', 'route_duration']);
});

test('orchestration optimize routes runs the selected solver once per vehicle', function () {
    $solver   = new FleetOpsSolverEngineFake();
    $registry = new OrchestrationEngineRegistry();
    $registry->register(new GreedyOrchestrationEngine());
    $registry->register($solver);

    $vehicle       = fleetopsOrchestrationVehicle('vehicle_one');
    $vehicle->uuid = 'vehicle-one-uuid';

    $controller                = new FleetOpsOrchestrationCommitControllerProbe($registry);
    $controller->engineSetting = 'vroom';
    $controller->orderQuery    = new FleetOpsOrchestrationQueryFake(collect([
        fleetopsOrchestrationAssignedOrder('order_one', 'vehicle-one-uuid', $vehicle),
        fleetopsOrchestrationAssignedOrder('order_two', 'vehicle-one-uuid', $vehicle),
        // a vehicle that can no longer be found, and an order with no vehicle
        fleetopsOrchestrationAssignedOrder('order_ghost', 'ghost-uuid'),
        fleetopsOrchestrationAssignedOrder('order_loose', null),
    ]));
    $controller->vehicleQuery = new FleetOpsOrchestrationQueryFake(collect([$vehicle]));

    $response = $controller->run(Request::create('/orchestrator/run', 'POST', [
        'scheduled_date'    => '2026-11-28',
        'mode'              => 'optimize_routes',
        'options'           => ['allocation_strategy' => 'capacity_only'],
    ]));

    $payload = $response->getData(true);

    expect($response->getStatusCode())->toBe(200)
        ->and($solver->calls)->toHaveCount(1)
        ->and($solver->calls[0]['vehicles']->all())->toBe([$vehicle])
        ->and($solver->calls[0]['orders']->pluck('public_id')->all())->toBe(['order_one', 'order_two'])
        // sequencing always needs a routed solve, whatever the phase asked for
        ->and($solver->calls[0]['options']['allocation_strategy'])->toBe('route_aware')
        ->and(array_column($payload['assignments'], 'arrival'))->toBe([1778918400, 1778918401])
        ->and($payload['unassigned'])->toBe(['order_ghost', 'order_loose'])
        ->and($payload['summary'])->toBe([
            'engine'     => 'vroom',
            'assigned'   => 2,
            'unassigned' => 2,
            'distance'   => 4200,
            'duration'   => 600,
            'metrics'    => 'engine',
        ])
        ->and($payload)->not->toHaveKey('warning');
});

test('orchestration optimize routes falls back to the route sequencer with a warning', function (string $engineSetting, string $reason) {
    $registry = new OrchestrationEngineRegistry();
    $registry->register(new GreedyOrchestrationEngine());
    $registry->register(new FleetOpsThrowingOrchestrationEngineFake());

    $vehicle       = fleetopsOrchestrationVehicle('vehicle_one');
    $vehicle->uuid = 'vehicle-one-uuid';
    $vehicle->setRelation('driver', fleetopsOrchestrationDriver('driver_one'));

    $controller                = new FleetOpsOrchestrationCommitControllerProbe($registry);
    $controller->engineSetting = $engineSetting;
    $controller->orderQuery    = new FleetOpsOrchestrationQueryFake(collect([fleetopsOrchestrationAssignedOrder('order_one', 'vehicle-one-uuid', $vehicle)]));
    $controller->vehicleQuery  = new FleetOpsOrchestrationQueryFake(collect([$vehicle]));

    $payload = $controller->run(Request::create('/orchestrator/run', 'POST', [
        'scheduled_date' => '2026-11-28', 'mode' => 'optimize_routes']))->getData(true);

    expect($controller->routeEngine->calls)->toHaveCount(1)
        ->and($payload['summary'])->toMatchArray([
            'engine'           => 'route_sequence_fake',
            'requested_engine' => $engineSetting,
            'fallback_reason'  => $reason,
        ])
        ->and($payload['warning'])->toContain($reason);
})->with([
    'unavailable solver' => ['throwing', 'orchestration unavailable'],
    'unregistered'       => ['missing', 'No orchestration engine is registered as "missing".'],
]);

/*
 * Consolidated pickup (pickups_first, start_at = home_hub).
 */

function fleetopsConsolidatedPoint(string $role, string $placeUuid): array
{
    return ['key' => $role . ':', 'kind' => ManifestStop::KIND_ORDER_POINT, 'role' => $role, 'place_uuid' => $placeUuid, 'waypoint_uuid' => null, 'planned_duration_s' => null];
}

function fleetopsConsolidatedPlace(string $publicId, float $lat, float $lng): Place
{
    $place = new Place();
    $place->setRawAttributes(['uuid' => $publicId . '-uuid', 'public_id' => $publicId, 'location' => new Fleetbase\LaravelMysqlSpatial\Types\Point($lat, $lng)], true);

    return $place;
}

function fleetopsConsolidatedOrder(string $publicId, Place $pickup, Place $dropoff): FleetOpsOrchestrationCommitOrderFake
{
    $order = fleetopsOrchestrationOrder($publicId);
    $order->payload->setRelation('pickup', $pickup);
    $order->payload->setRelation('dropoff', $dropoff);
    $order->payload->setRelation('waypointMarkers', collect());
    $order->payload->setRelation('entities', collect());

    return $order;
}

test('orchestration commit keeps pickups first and a hub\'s pickups together in the engine\'s loading order', function () {
    session(['company' => 'company-uuid']);

    $controller                          = fleetopsOrchestrationCommitController();
    $controller->vehicles['vehicle_one'] = fleetopsOrchestrationVehicle('vehicle_one');
    foreach (['order_a' => 'hub-uuid', 'order_b' => 'hub-uuid', 'order_c' => 'hub-two-uuid'] as $orderId => $hubUuid) {
        $controller->orders[$orderId]      = fleetopsOrchestrationOrder($orderId);
        $controller->orderPoints[$orderId] = [fleetopsConsolidatedPoint('pickup', $hubUuid), fleetopsConsolidatedPoint('dropoff', 'drop-' . $orderId)];
    }

    $response = $controller->commit(Request::create('/orchestrator/commit', 'POST', [
        'scheduled_date' => '2026-12-14',
        'assignments'    => [
            ['vehicle_id' => 'vehicle_one', 'order_id' => 'order_a', 'sequence' => 1, 'pickup_sequence' => 1, 'pickup_position' => 2, 'pickup_place_id' => 'hub', 'pickup_arrival' => 1785542400],
            ['vehicle_id' => 'vehicle_one', 'order_id' => 'order_b', 'sequence' => 2, 'pickup_sequence' => 1, 'pickup_position' => 3, 'pickup_place_id' => 'hub'],
            ['vehicle_id' => 'vehicle_one', 'order_id' => 'order_c', 'sequence' => 3, 'pickup_sequence' => 1, 'pickup_position' => 1, 'pickup_place_id' => 'hub_two'],
        ],
    ]));

    $stops = array_map(fn ($stop) => $stop['role'] . ':' . $stop['order_uuid'] . '@' . $stop['place_uuid'], $controller->manifestStops);

    expect($response->getStatusCode())->toBe(200)
        ->and($stops)->toBe([
            // the loads: hub two, then the hub's two pickups one after the other
            'pickup:order_c-uuid@hub-two-uuid',
            'pickup:order_a-uuid@hub-uuid',
            'pickup:order_b-uuid@hub-uuid',
            // then the deliveries in sequence
            'dropoff:order_a-uuid@drop-order_a',
            'dropoff:order_b-uuid@drop-order_b',
            'dropoff:order_c-uuid@drop-order_c',
        ])
        ->and(array_column($controller->manifestStops, 'sequence'))->toBe([1, 2, 3, 4, 5, 6])
        ->and($controller->manifestStops[1]['estimated_arrival']->timestamp)->toBe(1785542400);
});

test('orchestration run with pickups first and home hubs reorders an assignment-only engine\'s routes and reports each start', function () {
    $hub  = fleetopsConsolidatedPlace('place_hub', 1.30, 103.80);
    $home = fleetopsConsolidatedPlace('place_home', 1.29, 103.79);

    $vehicle                  = fleetopsOrchestrationVehicle('vehicle_one');
    $vehicle->home_place_uuid = $home->uuid;
    $vehicle->setRelation('homePlace', $home);
    $vehicle->setRelation('driver', null);

    $controller               = fleetopsOrchestrationCommitController();
    $controller->orderQuery   = new FleetOpsOrchestrationQueryFake(collect([
        fleetopsConsolidatedOrder('order_one', $hub, fleetopsConsolidatedPlace('drop_one', 1.35, 103.85)),
        fleetopsConsolidatedOrder('order_two', $hub, fleetopsConsolidatedPlace('drop_two', 1.40, 103.90)),
    ]));
    $controller->vehicleQuery = new FleetOpsOrchestrationQueryFake(collect([$vehicle]));

    $payload = $controller->run(Request::create('/orchestrator/run', 'POST', [
        'scheduled_date' => '2026-12-14',
        'mode'           => 'assign_vehicles',
        'options'        => ['engine' => 'greedy', 'allow_multi_order' => true, 'pickups_first' => true, 'start_at' => 'home_hub'],
    ]))->getData(true);

    $byId = collect($payload['assignments'])->keyBy('order_id');

    expect($byId->map(fn ($a) => [$a['pickup_sequence'], $a['pickup_position'], $a['pickup_place_id']])->all())->toBe([
        'order_one' => [1, 1, 'place_hub'],
        'order_two' => [1, 2, 'place_hub'],
    ])
        // timings were estimated for the reordered route, from the home hub
        ->and($byId['order_one']['arrival'])->not->toBeNull()
        ->and($payload['summary']['metrics'])->toBe('estimated')
        ->and($payload['summary']['pickups_first'])->toMatchArray(['enabled' => true, 'honoured' => false])
        ->and($payload['summary']['pickups_first']['routes']['vehicle_one']['loads'])->toBe([
            ['position' => 1, 'place_id' => 'place_hub', 'place_uuid' => 'place_hub-uuid', 'order_ids' => ['order_one', 'order_two']],
        ])
        ->and($payload['summary']['start_at'])->toBe([
            'mode'     => 'home_hub',
            'vehicles' => [['vehicle_id' => 'vehicle_one', 'start' => 'home_hub', 'place_id' => 'place_home', 'fallback' => false]],
        ])
        ->and(array_column($payload['summary']['warnings'], 'code'))->toBe(['pickups_first_reordered'])
        // the plan run stores the summary the dispatcher saw
        ->and($controller->planRuns[0]['summary']['pickups_first']['honoured'])->toBeFalse();
});

test('orchestration optimize routes carries each vehicle\'s pickups-first result and warnings into the summary', function () {
    $solver = new class implements OrchestrationEngineInterface {
        public function allocate(Collection $orders, Collection $vehicles, array $options = []): array
        {
            $vehicle = $vehicles->first();

            return [
                'assignments' => [['order_id' => $orders->first()->public_id, 'vehicle_id' => $vehicle->public_id, 'driver_id' => null, 'sequence' => 1, 'pickup_sequence' => 1, 'pickup_position' => 1, 'pickup_place_id' => 'place_hub', 'pickup_place_uuid' => 'place_hub-uuid', 'arrival' => 1778918400, 'route_distance' => 10, 'route_duration' => 10]],
                'unassigned'  => [],
                'summary'     => ['pickups_first' => ['enabled' => true, 'honoured' => true, 'estimated_routes' => [$vehicle->public_id]], 'warnings' => [['code' => 'pickups_first_loading_estimated', 'vehicle_ids' => [$vehicle->public_id], 'message' => 'estimated']]],
            ];
        }

        public function getName(): string
        {
            return 'VROOM';
        }

        public function getIdentifier(): string
        {
            return 'vroom';
        }
    };
    $registry = new OrchestrationEngineRegistry();
    $registry->register(new GreedyOrchestrationEngine());
    $registry->register($solver);

    $vehicle       = fleetopsOrchestrationVehicle('vehicle_one');
    $vehicle->uuid = 'vehicle-one-uuid';

    $controller                = new FleetOpsOrchestrationCommitControllerProbe($registry);
    $controller->engineSetting = 'vroom';
    $controller->orderQuery    = new FleetOpsOrchestrationQueryFake(collect([fleetopsOrchestrationAssignedOrder('order_one', 'vehicle-one-uuid', $vehicle)]));
    $controller->vehicleQuery  = new FleetOpsOrchestrationQueryFake(collect([$vehicle]));

    $payload = $controller->run(Request::create('/orchestrator/run', 'POST', [
        'scheduled_date' => '2026-12-14', 'mode' => 'optimize_routes', 'options' => ['pickups_first' => true]]))->getData(true);

    expect($payload['summary']['pickups_first'])->toMatchArray(['enabled' => true, 'honoured' => true, 'estimated_routes' => ['vehicle_one']])
        ->and($payload['summary']['warnings'][0]['code'])->toBe('pickups_first_loading_estimated')
        // the engine's own loading order is kept
        ->and($payload['assignments'][0]['arrival'])->toBe(1778918400)
        ->and($payload['summary']['pickups_first']['routes']['vehicle_one']['loads'][0]['order_ids'])->toBe(['order_one']);
});
