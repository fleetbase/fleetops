<?php

namespace Fleetbase\FleetOps\Http\Controllers\Internal\v1;

use Fleetbase\Attributes\SkipAuthorizationCheck;
use Fleetbase\Exceptions\FleetbaseRequestValidationException;
use Fleetbase\FleetOps\Events\EntityActivityChanged;
use Fleetbase\FleetOps\Events\EntityCompleted;
use Fleetbase\FleetOps\Events\OrderDispatchFailed;
use Fleetbase\FleetOps\Events\OrderStarted;
use Fleetbase\FleetOps\Events\WaypointActivityChanged;
use Fleetbase\FleetOps\Events\WaypointCompleted;
use Fleetbase\FleetOps\Exceptions\OrderEditLockedException;
use Fleetbase\FleetOps\Exports\OrderExport;
use Fleetbase\FleetOps\Flow\Activity;
use Fleetbase\FleetOps\Http\Controllers\FleetOpsController;
use Fleetbase\FleetOps\Http\Requests\BulkDispatchRequest;
use Fleetbase\FleetOps\Http\Requests\CancelOrderRequest;
use Fleetbase\FleetOps\Http\Requests\Internal\CreateOrderRequest;
use Fleetbase\FleetOps\Http\Resources\v1\Index\Order as OrderIndexResource;
use Fleetbase\FleetOps\Http\Resources\v1\Order as OrderResource;
use Fleetbase\FleetOps\Http\Resources\v1\Proof as ProofResource;
use Fleetbase\FleetOps\Http\Resources\v1\PublicOrderTracking;
use Fleetbase\FleetOps\Imports\OrdersImport;
use Fleetbase\FleetOps\Jobs\FinalizeInternalOrderCreation;
use Fleetbase\FleetOps\Jobs\NotifyBulkAssignedDriver;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Entity;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\OrderConfig;
use Fleetbase\FleetOps\Models\Payload;
use Fleetbase\FleetOps\Models\Place;
use Fleetbase\FleetOps\Models\Proof;
use Fleetbase\FleetOps\Models\ServiceQuote;
use Fleetbase\FleetOps\Models\TrackingStatus;
use Fleetbase\FleetOps\Models\Vehicle;
use Fleetbase\FleetOps\Models\Waypoint;
use Fleetbase\FleetOps\Notifications\OrderPing;
use Fleetbase\FleetOps\Support\ActivitySteps;
use Fleetbase\FleetOps\Support\AdhocDispatch\AdhocDispatch;
use Fleetbase\FleetOps\Support\AssignCandidates;
use Fleetbase\FleetOps\Support\DeliveryAttempts;
use Fleetbase\FleetOps\Support\Dispatch\RouteReassignment;
use Fleetbase\FleetOps\Support\LabelPdf;
use Fleetbase\FleetOps\Support\ListPreload;
use Fleetbase\FleetOps\Support\Manifests\ManifestSequencer;
use Fleetbase\FleetOps\Support\OrderEdit;
use Fleetbase\FleetOps\Support\ResolvesOrderServiceStops;
use Fleetbase\FleetOps\Support\Routing\MatrixProvider;
use Fleetbase\FleetOps\Support\Routing\StopOrder;
use Fleetbase\FleetOps\Support\Utils;
use Fleetbase\Http\Requests\ExportRequest;
use Fleetbase\LaravelMysqlSpatial\Types\Point;
use Fleetbase\Models\File;
use Fleetbase\Models\Type;
use Fleetbase\Models\User;
use Fleetbase\Support\Auth;
use Fleetbase\Support\TemplateString;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Facades\Excel;

class OrderController extends FleetOpsController
{
    use ResolvesOrderServiceStops;

    /**
     * The one answer the public tracking lookup gives for any number it cannot resolve.
     */
    public const TRACKING_LOOKUP_ERROR = 'No order found using tracking number provided.';

    /**
     * Permissions for methods AuthorizationGuard cannot map to a schema action (see FleetOpsController).
     *
     * @var array<string, string|string[]>
     */
    protected array $methodPermissions = [
        'editOrderRoute'   => 'update-route-for order',
        'importFromFiles'  => 'import order',
        'bulkCancel'       => 'cancel order',
        'bulkDispatch'     => 'dispatch order',
        'bulkAssignDriver' => 'assign-driver-for order',
        'dispatchOrder'    => 'dispatch order',
        'scheduleOrder'    => 'schedule order',
    ];

    /**
     * The resource to query.
     *
     * @var string
     */
    public $resource = 'order';

    /**
     * The lightweight resource for index/list views.
     *
     * @var string
     */
    public $indexResource = OrderIndexResource::class;

    protected function preloadList(Collection $records): void
    {
        ListPreload::orders($records);
    }

    /**
     * Handle order waypoint changes if any.
     */
    public function onAfterUpdate($request, $order)
    {
        $uploads = $request->inputArray('order.files');
        if ($uploads) {
            $order->attachFiles($uploads);
        }

        $waypoints = $request->inputArray('order.payload.waypoints');
        if ($waypoints) {
            $order->loadMissing('payload');
            $order->payload->updateWaypoints($waypoints);
        }

        $customFieldValues = $request->inputArray('order.custom_field_values');
        if ($customFieldValues) {
            $order->syncCustomFieldValues($customFieldValues);
        }
    }

    /**
     * Creates a record with request payload.
     *
     * @return \Illuminate\Http\Response
     */
    public function createRecord(Request $request)
    {
        // Create validation request
        $createOrderRequest  = CreateOrderRequest::createFrom($request);
        $rules               = $createOrderRequest->rules();

        // Manually validate request
        $validator = Validator::make($request->input('order'), $rules);
        if ($validator->fails()) {
            return $createOrderRequest->responseWithErrors($validator);
        }

        try {
            $record = $this->model->createRecordFromRequest(
                $request,
                function ($request, &$input) {
                    $serviceQuote = ServiceQuote::resolveFromRequest($request);

                    $this->normalizeCustomerType($input);
                    $this->refuseOtherCompanysAssignments($input);

                    // if service quote is applied, resolve it
                    if ($serviceQuote instanceof ServiceQuote && $serviceQuote->fromIntegratedVendor()) {
                        // create order with integrated vendor, then resume fleetbase order creation
                        try {
                            $integratedVendorOrder = $serviceQuote->integratedVendor->api()->createOrderFromServiceQuote($serviceQuote, $request);
                        } catch (\Exception $e) {
                            return response()->error($e->getMessage());
                        }

                        $input['integrated_vendor_order'] = $integratedVendorOrder;
                    }

                    // Normalize order config + type. Invalid explicit configs must
                    // not silently fall back to the default transport config.
                    $hasExplicitOrderConfig = !empty($input['order_config_uuid']);
                    $hasExplicitOrderType   = !empty($input['type']);
                    $resolvedOrderConfig    = OrderConfig::resolveFromIdentifier([$input['order_config_uuid'] ?? null, $input['type'] ?? null]);

                    if (!$resolvedOrderConfig && $hasExplicitOrderConfig) {
                        throw new FleetbaseRequestValidationException(['order_config_uuid' => 'The selected order config is invalid.']);
                    }

                    if (!$resolvedOrderConfig && !$hasExplicitOrderType) {
                        $resolvedOrderConfig = OrderConfig::defaultOrCreate();
                    }

                    if ($resolvedOrderConfig) {
                        $input['order_config_uuid'] = $resolvedOrderConfig->uuid;
                        $input['type']              = $resolvedOrderConfig->key;
                    } elseif (!isset($input['type'])) {
                        $input['type'] = 'transport';
                    }

                    // a configured lifecycle always starts at its initial activity; otherwise
                    // if no status is set its default to `created`
                    if ($resolvedOrderConfig && $resolvedOrderConfig->hasConfiguredLifecycle()) {
                        $input['status'] = $resolvedOrderConfig->getInitialStatusCode();
                        if (!$resolvedOrderConfig->allowsDispatch()) {
                            $input['dispatched'] = false;
                            $input['adhoc']      = false;
                        }
                    } elseif (!isset($input['status'])) {
                        $input['status'] = 'created';
                    }

                    // Ensure orchestrator_priority is never null — the column is NOT NULL
                    // and the DB default is bypassed when Eloquent receives an explicit null.
                    if (!isset($input['orchestrator_priority']) || !is_numeric($input['orchestrator_priority'])) {
                        $input['orchestrator_priority'] = 50;
                    }
                },
                function (&$request, Order &$order, &$requestInput) {
                    $input                   = $request->input('order');
                    $isIntegratedVendorOrder = isset($requestInput['integrated_vendor_order']);
                    $serviceQuote            = ServiceQuote::resolveFromRequest($request);

                    $route               = Utils::get($input, 'route');
                    $payload             = Utils::get($input, 'payload');
                    $waypoints           = Utils::get($input, 'payload.waypoints');
                    $entities            = Utils::get($input, 'payload.entities');
                    $uploads             = Utils::get($input, 'files', []);
                    $customFieldValues   = Utils::get($input, 'custom_field_values', []);
                    $orderConfig         = $order->config();
                    $hasLifecycle        = $orderConfig && $orderConfig->hasConfiguredLifecycle();

                    // save order route & payload with request input
                    $order
                        ->setRoute($route)
                        ->setStatus($hasLifecycle ? $orderConfig->getInitialStatusCode() : 'created', false)
                        ->insertPayload($payload)
                        ->insertWaypoints($waypoints)
                        ->insertEntities($entities);

                    // If order creation includes files assosciate each to this order
                    $order->attachFiles($uploads);

                    // save custom field values
                    if (is_array($customFieldValues)) {
                        $order->syncCustomFieldValues($customFieldValues);
                    }

                    // if it's integrated vendor order apply to meta
                    if ($isIntegratedVendorOrder) {
                        $order->updateMeta(
                            [
                                'integrated_vendor'       => Utils::get($requestInput['integrated_vendor_order'], 'metadata.integrated_vendor'),
                                'integrated_vendor_order' => $requestInput['integrated_vendor_order'],
                            ]
                        );
                    }

                    // Check dispatch flag with backward compatibility (default true).
                    // Configs with a lifecycle that disables dispatch are never dispatched.
                    $shouldDispatch = isset($input['dispatched']) ? (bool) $input['dispatched'] : true;
                    if ($hasLifecycle && !$orderConfig->allowsDispatch()) {
                        $shouldDispatch = false;
                    }

                    // dispatch if flagged true, otherwise ensure order stays in created state
                    if ($shouldDispatch) {
                        $order->firstDispatchWithActivity();
                    }

                    // set driving distance and time
                    $order->setPreliminaryDistanceAndTime();

                    // if service quote attached purchase
                    $order->purchaseServiceQuote($serviceQuote);

                    FinalizeInternalOrderCreation::dispatch($order->uuid)->afterCommit();
                }
            );

            // Surface early error responses (e.g. integrated vendor failures) as-is
            if ($record instanceof \Illuminate\Http\JsonResponse) {
                return $record;
            }

            // Reload payload and tracking number
            $record->load(['payload', 'trackingNumber']);

            return ['order' => new $this->resource($record)];
        } catch (QueryException $e) {
            return response()->error(app()->hasDebugModeEnabled() ? $e->getMessage() : 'Error occurred while trying to create a ' . $this->resourceSingularlName);
        } catch (FleetbaseRequestValidationException $e) {
            return response()->error($e->getErrors());
        } catch (\Exception $e) {
            return response()->error($e->getMessage());
        }
    }

    /**
     * Resolve the concrete polymorphic customer type from the submitted UUID.
     */
    protected function normalizeCustomerType(array &$input): void
    {
        $customerUuid = data_get($input, 'customer_uuid') ?? data_get($input, 'customer.uuid');
        if (!$customerUuid) {
            return;
        }

        $customer = Utils::getUuid(
            ['contacts', 'vendors'],
            [
                'uuid'         => $customerUuid,
                'company_uuid' => session('company'),
            ],
            [
                'with_table' => true,
            ]
        );

        if (is_array($customer)) {
            $input['customer_uuid'] = Utils::get($customer, 'uuid');
            $input['customer_type'] = Utils::getModelClassName(Utils::get($customer, 'table'));
        }
    }

    /**
     *  Route which enables editing of an order route.
     *
     * @param string $id - The order ID
     *
     * @return Response
     */
    #[SkipAuthorizationCheck]
    public function editOrderRoute(string $id, Request $request)
    {
        $pickup            = $request->input('pickup');
        $dropoff           = $request->input('dropoff');
        $return            = $request->input('return');
        $waypoints         = $request->inputArray('waypoints', []);
        $hasPickupInput    = $request->exists('pickup');
        $hasDropoffInput   = $request->exists('dropoff');
        $hasReturnInput    = $request->exists('return');
        $hasWaypointsInput = $request->exists('waypoints');

        // Get the order
        $order = $this->findOrderRouteForEdit($id);
        if (!$order) {
            return $this->errorResponse('Unable to find order to update route for.');
        }

        // Refuse a route edit the order's status locks (completed, canceled, expired)
        $edit = $this->beginOrderEdit($order);
        try {
            $edit->guard($edit->requestedChanges(array_filter([
                'pickup'    => $hasPickupInput ? true : null,
                'dropoff'   => $hasDropoffInput ? true : null,
                'return'    => $hasReturnInput ? true : null,
                'waypoints' => ($hasWaypointsInput || $hasPickupInput || $hasDropoffInput || $hasReturnInput) ? true : null,
            ])));
        } catch (OrderEditLockedException $exception) {
            return $this->errorResponse($exception->getMessage(), 422, $exception->toResponseData());
        }

        if ($hasWaypointsInput && ($refusal = $order->payload->doneStopsRefusal($waypoints))) {
            return $this->errorResponse($refusal, 422);
        }
        $places = [$order->payload->pickup_uuid, $order->payload->dropoff_uuid];

        if ($hasPickupInput) {
            if ($pickup) {
                $order->payload->setPickup($pickup, ['save' => true]);
            } else {
                $order->payload->removePlace('pickup', ['save' => true]);
            }
        }

        if ($hasDropoffInput) {
            if ($dropoff) {
                $order->payload->setDropoff($dropoff, ['save' => true]);
            } else {
                $order->payload->removePlace('dropoff', ['save' => true]);
            }
        }

        if ($hasReturnInput) {
            if ($return) {
                $order->payload->setReturn($return, ['save' => true]);
            } else {
                $order->payload->removePlace('return', ['save' => true]);
            }
        }

        if ($hasWaypointsInput) {
            if (!empty($waypoints)) {
                $order->payload->updateWaypoints($waypoints);
            } else {
                $order->payload->removeWaypoints();
            }
        } elseif ($hasPickupInput || $hasDropoffInput || $hasReturnInput) {
            $order->payload->removeWaypoints();
        }

        // An address given another place takes its items with it (a stop's follow in updateWaypoints).
        $order->payload->moveEntities($places[0], $order->payload->pickup_uuid);
        $order->payload->moveEntities($places[1], $order->payload->dropoff_uuid);

        // Only a changed route moves the current waypoint, and an order under way keeps
        // the driver's stop; distance, time, tracking and `order.changed` follow the change
        $this->commitOrderEdit($edit);

        $order->load(['payload.pickup', 'payload.dropoff', 'payload.return', 'payload.waypoints']);

        return $this->orderResponse($order);
    }

    /**
     * The best order for the stops of a route that is being edited: nothing is saved. The stops
     * are given as they are on the screen, those already done left out.
     *
     * `keep_windows` puts being on time before the driving; `from` is where the driver is, and
     * `starts_at` when they leave it.
     */
    public function bestRoute(string $id, Request $request)
    {
        $order = $this->findOrderRouteForEdit($id);
        if (!$order) {
            return $this->errorResponse('Unable to find the order.', 404);
        }

        $validator = Validator::make($request->all(), [
            'stops'             => 'required|array|min:2|max:60',
            'stops.*.id'        => 'required|string',
            'stops.*.latitude'  => 'required|numeric|between:-90,90',
            'stops.*.longitude' => 'required|numeric|between:-180,180',
            'from.latitude'     => 'nullable|numeric|between:-90,90',
            'from.longitude'    => 'nullable|numeric|between:-180,180',
            'starts_at'         => 'nullable|date',
        ]);
        if ($validator->fails()) {
            return $this->errorResponse($validator->errors()->first(), 422);
        }

        $stops  = array_values($request->input('stops'));
        $start  = Carbon::parse($request->input('starts_at', 'now'));
        $point  = fn (array $at) => new Point((float) $at['latitude'], (float) $at['longitude']);
        $from   = $request->filled('from.latitude') && $request->filled('from.longitude') ? $point($request->input('from')) : null;
        $matrix = MatrixProvider::matrix([$from ?? $point($stops[0]), ...array_map($point, $stops)], $order->company_uuid);
        if (!$from) {
            // Wherever it starts, there is nothing to drive first.
            $matrix['durations'][0] = array_fill(0, count($stops) + 1, 0.0);
        }

        $seconds = fn ($value) => $value ? (int) $start->diffInSeconds(Carbon::parse($value), false) : null;
        $best    = (new StopOrder(array_map(fn (array $stop) => [
            'pickup'  => ($stop['type'] ?? null) === 'pickup',
            'hold'    => $stop['hold'] ?? null,
            'opens'   => $seconds($stop['time_window_start'] ?? null),
            'closes'  => $seconds($stop['time_window_end'] ?? null),
            'service' => max(0, (int) ($stop['service_time'] ?? 0)),
        ], $stops), $matrix['durations'], $request->boolean('keep_windows', true)))->best();

        return response()->json(['order' => array_map(fn (int $index) => $stops[$index]['id'], $best), 'engine' => $matrix['engine']]);
    }

    /**
     * Process import files (excel,csv) into Fleetbase order data.
     *
     * @return \Illuminate\Http\Response
     */
    #[SkipAuthorizationCheck]
    public function importFromFiles(Request $request)
    {
        $info    = Utils::lookupIp();
        $disk    = $request->input('disk', config('filesystems.default'));
        $files   = $request->input('files');
        /** @var \Illuminate\Database\Eloquent\Collection<int, File> $files */
        $files   = $this->scopedToCompany(File::whereIn('uuid', $files))->get();
        $country = $request->input('country', Utils::or($info, ['country_name', 'region'], 'Singapore'));

        $validFileTypes = ['csv', 'tsv', 'xls', 'xlsx'];
        $imports        = collect();

        foreach ($files as $file) {
            // validate file type
            if (!Str::endsWith($file->path, $validFileTypes)) {
                return response()->error('Invalid file uploaded, must be one of the following: ' . implode(', ', $validFileTypes));
            }

            try {
                $data = Excel::toArray(new OrdersImport(), $file->path, $disk);
            } catch (\Exception $e) {
                return response()->error('Invalid file, unable to proccess.');
            }

            $imports = $imports->concat($data);
        }

        $places   = collect();
        $entities = collect();

        foreach ($imports as $rows) {
            foreach ($rows as $row) {
                if (empty($row) || empty(array_values($row))) {
                    continue;
                }

                $importId = (string) Str::uuid();
                $place    = Place::createFromImportRow($row, $importId, $country);

                if (!$place) {
                    continue;
                }

                $places[] = $place;

                $items          = Utils::or($row, ['items', 'entities', 'packages', 'passengers', 'products', 'services']);
                $itemsDelimiter = Utils::findDelimiterFromString($items, '|');
                $items          = is_string($items) ? explode($itemsDelimiter, $items) : [];

                foreach ($items as $itemName) {
                    $entity = new Entity(['name' => $itemName]);
                    $entity->setAttribute('destination_uuid', $place->uuid);
                    $entity->setAttribute('_import_id', $importId);
                    $entity->setMeta($place->getMeta());
                    $entities[] = $entity;
                }
            }
        }

        return response()->json(
            [
                'entities' => $entities,
                'places'   => $places,
            ]
        );
    }

    /**
     * Updates a order to canceled and updates order activity.
     *
     * @return \Illuminate\Http\Response
     */
    #[SkipAuthorizationCheck]
    public function bulkCancel(Request $request)
    {
        $request->validate([
            'ids' => ['required', 'array'],
        ]);

        /** @var \Illuminate\Database\Eloquent\Collection $orders */
        $orders = $this->ordersByUuid($request->input('ids'));

        $count      = $orders->count();
        $failed     = [];
        $successful = [];

        foreach ($orders as $order) {
            if ($order->status === 'canceled') {
                $failed[] = $order->uuid;
                continue;
            }

            $trackingStatusExists = $this->trackingStatusExists($order->tracking_number_uuid, 'CANCELED');
            if ($trackingStatusExists) {
                $failed[] = $order->uuid;
                continue;
            }

            $order->cancel();
            $successful[] = $order->uuid;
        }

        return $this->jsonResponse(
            [
                'status'     => 'OK',
                'message'    => 'Canceled ' . $count . ' orders',
                'count'      => $count,
                'failed'     => $failed,
                'successful' => $successful,
            ]
        );
    }

    /**
     * Dispatches orders in bulk.
     *
     * @return \Illuminate\Http\Response
     */
    #[SkipAuthorizationCheck]
    public function bulkDispatch(BulkDispatchRequest $request)
    {
        /** @var Order */
        $orders = $this->ordersByUuid($request->input('ids'));

        $count      = $orders->count();
        $failed     = [];
        $successful = [];

        foreach ($orders as $order) {
            if ($order->status !== 'created' || $order->config()?->allowsDispatch() === false) {
                $failed[] = $order->uuid;
                continue;
            }

            $trackingStatusExists = $this->trackingStatusExists($order->tracking_number_uuid, 'CANCELED');
            if ($trackingStatusExists) {
                $failed[] = $order->uuid;
                continue;
            }

            $order->dispatch();
            $successful[] = $order->uuid;
        }

        return $this->jsonResponse(
            [
                'status'     => 'OK',
                'message'    => 'Dispatched ' . $count . ' orders',
                'count'      => $count,
                'failed'     => $failed,
                'successful' => $successful,
            ]
        );
    }

    /**
     * Assigns a driver to many orders and queues individual driver‑notification tasks.
     *
     * The queued closure keeps payloads lean (just two UUID strings) and
     * prevents the HTTP request from blocking on network‑bound notification work.
     *
     * @param Request $request Validated request with:
     *                         - ids    : string[] list of order UUIDs
     *                         - driver : string   driver UUID
     *
     * @return \Illuminate\Http\Response
     */
    #[SkipAuthorizationCheck]
    public function bulkAssignDriver(Request $request)
    {
        // Validate Inputs
        $data = $this->validateBulkAssignDriverRequest($request);

        // Resolve Driver
        /** @var Driver|null $driver */
        $driver = $this->findDriverByUuid($data['driver']);
        if (!$driver) {
            return $this->errorResponse('Invalid driver selected to assign orders to.');
        }

        // Prepare Order UUID Collection
        //
        // Resolved through the company-scoped lookup so ids naming another
        // organization's orders are dropped here rather than being assigned,
        // counted in the response and queued for notification.
        $orderUuids = $this->ordersByUuid(collect($data['ids'])->unique()->values()->all())
            ->pluck('uuid')
            ->values();

        // Bulk Update Inside A Transaction
        $this->runTransaction(function () use ($orderUuids, $driver): void {
            $this->assignDriverToOrders($orderUuids, $driver);
        });

        // Queue Per‑Order Notifications
        if (!$request->boolean('silent')) {
            $this->dispatchBulkAssignedDriverNotification($orderUuids->all(), $driver);
        }

        return $this->jsonResponse([
            'status'  => 'OK',
            'message' => sprintf(
                'Queued assignment of driver (%s) to %d orders',
                $this->driverDisplayName($driver),
                $orderUuids->count()
            ),
            'count'   => $orderUuids->count(),
        ]);
    }

    /**
     * Updates a order to canceled and updates order activity.
     *
     * @param \Fleetbase\Http\Requests\CancelOrderRequest $request
     *
     * @return \Illuminate\Http\Response
     */
    public function cancel(CancelOrderRequest $request)
    {
        /** @var Order|null */
        $order = $this->findOrderByUuid($request->input('order'));
        if (!$order) {
            // `exists:orders,uuid` on the form request is a global existence
            // check, so a known uuid belonging to another organization reaches
            // here and must be rejected rather than dereferenced.
            return $this->errorResponse('No order found to cancel.');
        }

        $reason = $request->input('reason');
        if (is_string($reason) && trim($reason) !== '') {
            $order->cancelWithReason($reason);
        } else {
            $order->cancel();
        }

        return $this->jsonResponse(
            [
                'status'  => 'OK',
                'message' => 'Order was canceled',
                'order'   => $order->uuid,
            ]
        );
    }

    /**
     * Dispatches an order.
     *
     * @return \Illuminate\Http\Response
     */
    #[SkipAuthorizationCheck]
    public function dispatchOrder(Request $request)
    {
        /**
         * @var Order
         */
        $order = $this->findOrderById($request->input('order'), ['orderConfig', 'driverAssigned']);
        if (!$order) {
            return $this->errorResponse('No order found to dispatch.');
        }

        // Ensure the order is normalized onto a real order config before
        // dispatching activities.
        if (!$order->ensureOrderConfig()) {
            return $this->errorResponse('No order config found for dispatch.');
        }

        if (!$order->config()->allowsDispatch()) {
            return $this->errorResponse('Orders of this type are not dispatched.');
        }

        if (!$order->hasDriverAssigned && !$order->adhoc) {
            return $this->errorResponse('No driver assigned to dispatch!');
        }

        if ($order->dispatched) {
            return $this->errorResponse('Order has already been dispatched!');
        }

        $order->dispatchWithActivity();

        return $this->jsonResponse(
            [
                'status'  => 'OK',
                'message' => 'Order was dispatched',
                'order'   => $order->uuid,
            ]
        );
    }

    /**
     * Constrain a tenant-owned lookup to the company the caller is acting for.
     *
     * The order-lifecycle actions on this controller receive their target as a
     * caller-supplied identifier in the request body or query string rather than
     * as a bound route parameter, so nothing upstream narrows these queries to
     * the caller's tenant: `fleetbase.protected` only checks that the caller
     * holds the named RBAC capability, never which company the record belongs to.
     *
     * A missing company session fails the query closed instead of letting it run
     * unbounded across every tenant.
     */
    protected function scopedToCompany(Builder $query): Builder
    {
        $companyUuid = $this->sessionCompany();
        if (!$companyUuid) {
            $query->whereRaw('1 = 0');

            return $query;
        }

        return $query->where($query->getModel()->qualifyColumn('company_uuid'), $companyUuid);
    }

    /**
     * @return \Illuminate\Database\Eloquent\Collection<int, Order>
     */
    protected function ordersByUuid(array $ids)
    {
        /** @var \Illuminate\Database\Eloquent\Collection<int, Order> $orders */
        $orders = $this->scopedToCompany(Order::whereIn('uuid', $ids))->get();

        return $orders;
    }

    protected function trackingStatusExists(?string $trackingNumberUuid, string $code): bool
    {
        return TrackingStatus::where(['tracking_number_uuid' => $trackingNumberUuid, 'code' => $code])->exists();
    }

    /**
     * Refuse saving an order with a driver or vehicle from another organization.
     *
     * `driver_assigned_uuid` and `vehicle_assigned_uuid` are fillable, and the generic create
     * and update take them from the request as sent. Without this an order could be assigned
     * another organization's driver, who would then be notified with the order's details.
     */
    public function onBeforeUpdate(Request $request, Order $order, array &$input): void
    {
        $this->refuseOtherCompanysAssignments($input);
    }

    protected function refuseOtherCompanysAssignments(array $input): void
    {
        $assignments = [
            'driver_assigned_uuid'  => [Driver::class, 'The selected driver isn\'t in your organization. Choose one of your own drivers.'],
            'vehicle_assigned_uuid' => [Vehicle::class, 'The selected vehicle isn\'t in your organization. Choose one of your own vehicles.'],
        ];

        $errors = [];
        foreach ($assignments as $key => [$model, $message]) {
            if (!array_key_exists($key, $input) || $input[$key] === null || $input[$key] === '') {
                continue;
            }

            $uuid = $input[$key];
            if (!is_string($uuid) || !$this->scopedToCompany($model::where('uuid', $uuid))->exists()) {
                $errors[$key] = $message;
            }
        }

        if ($errors) {
            throw new FleetbaseRequestValidationException($errors);
        }
    }

    protected function findDriverByUuid(string $uuid): ?Driver
    {
        /** @var Driver|null $driver */
        $driver = $this->scopedToCompany(Driver::whereUuid($uuid))->first();

        return $driver;
    }

    protected function driverDisplayName(Driver $driver): string
    {
        return (string) $driver->name;
    }

    protected function validateBulkAssignDriverRequest(Request $request): array
    {
        return $request->validate([
            'ids'    => 'required|array',
            'ids.*'  => 'uuid',
            'driver' => 'required|uuid',
        ]);
    }

    protected function findOrderByUuid(string $uuid): ?Order
    {
        /** @var Order|null $order */
        $order = $this->scopedToCompany(Order::where('uuid', $uuid))->first();

        return $order;
    }

    /**
     * Resolve an order by uuid or public_id, constrained to the caller's company.
     *
     * The identifier match is grouped so the company constraint applies to both
     * arms — ungrouped it would read as `uuid = ? OR (public_id = ? AND
     * company_uuid = ?)` and still resolve another organization's orders.
     *
     * The identifier is whatever the caller put in the request, so anything
     * that is not a non-empty string resolves to no order rather than raising.
     *
     * @param array<int, string> $with
     */
    protected function findOrderById(mixed $id, array $with = []): ?Order
    {
        if (!is_string($id) || $id === '') {
            return null;
        }

        /** @var Order|null $order */
        $order = $this->scopedToCompany(Order::query())
            ->where(function (Builder $query) use ($id) {
                $query->where('uuid', $id)->orWhere('public_id', $id);
            })
            ->with($with)
            ->first();

        return $order;
    }

    protected function findOrderRouteForEdit(string $uuid): ?Order
    {
        /** @var Order|null $order */
        $order = $this->scopedToCompany(Order::where('uuid', $uuid))->with(['payload'])->first();

        return $order;
    }

    protected function orderResponse(Order $order): array
    {
        return ['order' => new $this->resource($order)];
    }

    /**
     * Each order moves through the reassignment service, so it also moves to
     * the driver's route for its day and its old route closes up. Drivers
     * being replaced hear through the order observer; the new driver's
     * per-order notices are queued by the caller, so the assignment is silent.
     */
    protected function assignDriverToOrders($orderUuids, Driver $driver): void
    {
        $reassignment = $this->routeReassignment();
        foreach ($this->scopedToCompany(Order::whereIn('uuid', $orderUuids))->get() as $order) {
            if ($order->driver_assigned_uuid === $driver->uuid) {
                continue;
            }

            $reassignment->reassign($order, $driver, ['silent' => true]);
        }

        Order::invalidateApiCacheManually(session('company'));
    }

    protected function routeReassignment(): RouteReassignment
    {
        return app(RouteReassignment::class);
    }

    protected function dispatchBulkAssignedDriverNotification(array $orderUuids, Driver $driver): void
    {
        NotifyBulkAssignedDriver::dispatch($orderUuids, $driver->uuid)->afterCommit();
    }

    protected function runTransaction(callable $callback): mixed
    {
        return DB::transaction($callback);
    }

    protected function jsonResponse(array $payload)
    {
        return response()->json($payload);
    }

    protected function errorResponse(string $message, int $status = 400, array $data = [])
    {
        return response()->error($message, $status, $data);
    }

    protected function beginOrderEdit(Order $order): OrderEdit
    {
        return OrderEdit::begin($order);
    }

    protected function commitOrderEdit(OrderEdit $edit): array
    {
        return $edit->commit();
    }

    /**
     * Internal request for driver to start order.
     *
     * @return \Illuminate\Http\Response
     */
    public function start(Request $request)
    {
        /**
         * @var Order
         */
        $order = $this->findOrderForStart($request->input('order'));

        if (!$order) {
            return response()->error('Unable to find order to start.');
        }

        if ($order->started) {
            return response()->error('Order has already been started.');
        }

        /**
         * @var Driver
         */
        $driver = $this->findDriverForStart($order->driver_assigned_uuid);

        /**
         * @var Payload
         */
        $payload = $this->findPayloadForStart($order->payload_uuid);

        if (!$driver) {
            return response()->error('No driver assigned to order.');
        }

        // set order to started
        $order->started    = true;
        $order->started_at = now();
        $order->save();

        // trigger start event
        $this->dispatchDomainEvent($this->orderStartedEvent($order));

        // set order as drivers current order
        $driver->current_job_uuid = $order->uuid;
        $driver->save();

        // get the next order activity
        $flow = $activity = $order->config()->nextFirstActivity();

        // if multi-stop route set first service stop destination
        if ($this->payloadUsesServiceStopActivity($payload)) {
            $this->ensurePayloadCurrentServiceStop($payload);
        }

        // update order activity
        $updateActivityRequest = new Request(['activity' => $flow]);

        // update activity
        return $this->updateActivity($order->uuid, $updateActivityRequest);
    }

    protected function findOrderForStart(?string $uuid): ?Order
    {
        /** @var Order|null $order */
        $order = $this->scopedToCompany(Order::where('uuid', $uuid)->withoutGlobalScopes())->first();

        return $order;
    }

    protected function findDriverForStart(?string $uuid): ?Driver
    {
        /** @var Driver|null $driver */
        $driver = $this->scopedToCompany(Driver::where('uuid', $uuid)->withoutGlobalScopes())->first();

        return $driver;
    }

    protected function findPayloadForStart(?string $uuid): ?Payload
    {
        /** @var Payload|null $payload */
        $payload = $this->scopedToCompany(Payload::where('uuid', $uuid)->withoutGlobalScopes())
            ->with(['waypoints', 'waypointMarkers', 'entities'])
            ->first();

        return $payload;
    }

    protected function dispatchDomainEvent(object $event): object
    {
        event($event);

        return $event;
    }

    protected function orderStartedEvent(Order $order): object
    {
        return new OrderStarted($order);
    }

    /**
     * Update an order activity.
     *
     * @return \Illuminate\Http\Response
     */
    public function updateActivity(string $id, Request $request)
    {
        $order = $this->findOrderById($id, [
            'driverAssigned',
            'payload.entities',
            'payload.pickup',
            'payload.dropoff',
            'payload.return',
            'payload.currentWaypoint',
            'payload.waypoints',
            'payload.waypointMarkers.place',
            'payload.waypointMarkers.trackingNumber.status',
        ]);
        if (!$order) {
            return response()->error('No order found.');
        }

        // The console may say which stop it is for, when it happened, and what the team should know.
        $chosenStop = $request->filled('waypoint') ? ActivitySteps::for($order)->stop($request->input('waypoint')) : null;
        if ($request->filled('waypoint') && !$chosenStop) {
            return response()->error('That stop cannot be updated now.', 422);
        }
        try {
            $happenedAt = ActivitySteps::for($order)->timeFrom($request->input('occurred_at'), $chosenStop);
        } catch (\InvalidArgumentException $exception) {
            return response()->error($exception->getMessage(), 422);
        }

        return TrackingStatus::happenedAt($happenedAt, function () use ($order, $request, $chosenStop) {
            $response = $this->applyActivity($order, $request, $chosenStop);
            if ($request->filled('note') && $response instanceof OrderResource) {
                ActivitySteps::note($order, $request->input('note'));
            }

            return $response;
        });
    }

    /** The activity of `updateActivity`, for the stop chosen, else the one the driver is at. */
    protected function applyActivity(Order $order, Request $request, ?array $chosenStop = null)
    {
        $proof       = $request->input('proof');
        $bypassProof = $request->boolean('bypass_proof');
        // The console cannot file an inspection for the driver; an operator either sends the one
        // the driver filed or bypasses it, as with proof.
        $inspection       = $request->input('inspection');
        $bypassInspection = $request->boolean('bypass_inspection');
        $activity         = $request->inputArray('activity');
        $activity         = new Activity($activity, $order->getConfigFlow());

        // The order's config decides whether the update is allowed. Operators may still correct a
        // finished order, so a terminal status alone doesn't refuse it here.
        $orderConfig = $order->config();
        if ($orderConfig) {
            // An operator is not held by a step's work order: the console raises and closes work orders itself.
            [$activity, $refusal] = $orderConfig->authorizeTransition($order, $activity, $proof, $bypassProof, true, $inspection, $bypassInspection, $request->boolean('bypass_work_order', true));
            if ($refusal) {
                return response()->error($refusal, 422);
            }
        }

        // Handle pickup/dropoff order activity update as normal
        if (Utils::isActivity($activity) && $activity->is('dispatched')) {
            // make sure driver is assigned if not trigger failed dispatch
            if (!$order->hasDriverAssigned && !$order->adhoc) {
                event(new OrderDispatchFailed($order, 'No driver assigned for order to dispatch to.'));

                return response()->error('No driver assigned for order to dispatch to.');
            }

            $order->dispatchWithActivity();

            return response()->json(['status' => 'dispatched']);
        }

        /**
         * @var Point
         */
        $location                = $order->getLastLocation();
        $usesServiceStopActivity = $this->payloadUsesServiceStopActivity($order->payload);
        $isLifecycleActivity     = Utils::isActivity($activity) && in_array($activity->code, ['created', 'dispatched', 'started'], true);

        if (!$usesServiceStopActivity || $isLifecycleActivity) {
            $order->updateActivity($activity, $proof);

            if (!$usesServiceStopActivity) {
                foreach ($order->payload->entities as $entity) {
                    $entity->insertActivity($activity, $location, $proof);
                }
            }

            if ($usesServiceStopActivity && $activity->is('started')) {
                $this->ensurePayloadCurrentServiceStop($order->payload);
            }

            // Handle order completed
            if (Utils::isActivity($activity) && $activity->completesOrder() && $order->driverAssigned) {
                // unset from driver current job
                $order->driverAssigned->unassignCurrentOrder();
                $order->complete($this->resolveProof($proof));
            }

            return new OrderResource($order->refresh());
        }

        if (!$order->started && in_array($order->status, ['created', 'dispatched'])) {
            return response()->error('Order must be started before waypoint activity can be updated.', 422);
        }

        $stopBefore = $this->payloadCurrentServiceStop($order->payload);
        if ($chosenStop) {
            $this->setPayloadCurrentServiceStop($order->payload, $chosenStop);
        }
        $currentStop               = $this->ensurePayloadCurrentServiceStop($order->payload);
        $isCompletingCurrentStop   = Utils::isActivity($activity) && $activity->complete();

        $this->updateCurrentServiceStopActivity($order, $activity, $location, $proof);

        // Another stop than the driver's was updated: the driver stays on the way to theirs.
        $isElsewhere = $chosenStop && $stopBefore && $stopBefore['sequence'] !== $chosenStop['sequence'] && !$this->serviceStopIsComplete($order, $order->payload, $stopBefore);
        if ($isElsewhere) {
            $this->setPayloadCurrentServiceStop($order->payload, $stopBefore);
        }

        if (Utils::isActivity($activity) && $activity->is('canceled')) {
            if ($order->driverAssigned) {
                $order->driverAssigned->unassignCurrentOrder();
            }

            $order->cancel();

            return new OrderResource($order->refresh());
        }

        if (Utils::isActivity($activity) && $activity->completesOrder()) {
            if ($isElsewhere) {
                $nextStop = $stopBefore;
            } elseif ($chosenStop) {
                // Any stop still open keeps the order open, also one before it.
                $nextStop = ActivitySteps::for($order)->openStopAfter($chosenStop);
                if ($nextStop) {
                    $this->setPayloadCurrentServiceStop($order->payload, $nextStop);
                }
            } else {
                $nextStop = $isCompletingCurrentStop ? $this->advanceCurrentServiceStopDestination($order, $order->payload) : null;
            }

            if (!$nextStop || !$currentStop) {
                if ($order->driverAssigned) {
                    $order->driverAssigned->unassignCurrentOrder();
                }

                $order->complete($this->resolveProof($proof));
            }
        }

        return new OrderResource($order->refresh());
    }

    /**
     * What an operator may say happened to an order, or to one of its stops (`waypoint`): the line
     * of steps and where it stands, the next steps with what each does and who is told, how early
     * it can have happened, and what a finished order can be put back to.
     */
    public function activitySteps(string $id, Request $request)
    {
        $order = $this->findOrderById($id, ['driverAssigned', 'payload.entities', 'payload.waypointMarkers.place', 'payload.waypointMarkers.trackingNumber.status']);
        if (!$order) {
            return response()->error('No order found.', 404);
        }
        $config = $order->ensureOrderConfig();
        if (!$config) {
            return response()->error('No order config found for order.');
        }

        $steps      = ActivitySteps::for($order);
        $stop       = $steps->stop($request->input('waypoint'));
        $isFinished = $steps->isFinished();
        $next       = $isFinished ? collect() : $this->describedNextActivities($order, $config, $stop);

        return response()->json([
            'line'        => $steps->line($config, $stop),
            'by_stop'     => $stop !== null,
            'is_finished' => $isFinished,
            'steps'       => $next->map(fn (Activity $activity) => [...$activity->toArray(), 'effects' => $steps->effects($activity, $stop)])->values(),
            'attempt'     => [
                'reasons' => DeliveryAttempts::REASONS,
                'effects' => $steps->attemptEffects(),
                'allowed' => !$isFinished && $steps->isUnderWay() && !in_array($order->status, DeliveryAttempts::SYSTEM_STATUSES, true) && data_get($stop, 'type') !== 'pickup',
            ],
            'own_allowed' => !$config->hasStrictTransitions() && ($stop || !$this->payloadUsesServiceStopActivity($order->payload)),
            'corrections' => $steps->corrections($config),
            'not_before'  => $steps->notBefore($stop)?->toISOString(),
        ]);
    }

    /**
     * Puts a finished order back to an earlier step, or cancels it, with the reason why.
     */
    public function correctActivity(string $id, Request $request)
    {
        $order  = $this->findOrderById($id, ['driverAssigned', 'payload.waypointMarkers.place', 'payload.waypointMarkers.trackingNumber.status']);
        $config = $order?->ensureOrderConfig();
        if (!$config) {
            return response()->error('No order found.', 404);
        }
        $reason = trim((string) $request->input('reason'));
        if ($reason === '') {
            return response()->error('Say why the order is corrected.', 422);
        }
        $steps = ActivitySteps::for($order);
        if (!in_array($request->input('code'), array_column($steps->corrections($config), 'code'), true)) {
            return response()->error('The order cannot be put back to that step.', 422);
        }

        return new OrderResource($this->runTransaction(fn () => $steps->correct($config, $request->input('code'), $reason)));
    }

    /**
     * Finds and responds with the orders next activity update based on the orders configuration.
     *
     * @return \Illuminate\Http\Response
     */
    public function nextActivity(string $id, Request $request)
    {
        $order = $this->findOrderById($id);
        if (!$order) {
            return response()->error('No order found.');
        }

        $order->loadMissing([
            'payload.pickup',
            'payload.dropoff',
            'payload.waypoints',
            'payload.waypointMarkers.place',
            'payload.waypointMarkers.trackingNumber.status',
        ]);

        $canUpdateWaypointActivity = $this->payloadUsesServiceStopActivity($order->payload)
            && ($order->started || $order->started_at || !in_array($order->status, ['created', 'dispatched']));
        $stop                      = null;
        if ($canUpdateWaypointActivity) {
            $stop = $request->filled('waypoint')
                ? $this->resolveServiceStopFromKey($order->payload, $request->input('waypoint'))
                : $this->payloadCurrentServiceStop($order->payload);
        }
        $orderConfig = $order->ensureOrderConfig();
        if (!$orderConfig) {
            return response()->error('No order config found for order.');
        }

        return response()->json($this->describedNextActivities($order, $orderConfig, $stop));
    }

    /** The steps that may come next, each with the proof or inspection it needs and its words filled in. */
    protected function describedNextActivities(Order $order, OrderConfig $orderConfig, ?array $stop): Collection
    {
        $activities = $stop ? $this->nextActivitiesForServiceStop($order, $order->payload, $stop) : $orderConfig->nextActivity();

        // If activity is to complete order add proof of delivery properties if required
        // This is a temporary fix until activity is updated to handle POD on it's own
        return $activities->map(function ($activity) use ($order, $orderConfig) {
            if ($activity->completesOrder() && $order->pod_required) {
                $activity->set('require_pod', true);
                $activity->set('pod_method', $order->pod_method);
            }

            // A step that needs an inspection says so, and names the form, so the console can
            // ask an operator to wait for the driver's inspection or bypass it.
            $inspectionActivity = $orderConfig->inspectionActivityFor($activity);
            if ($inspectionActivity) {
                $activity->set('require_inspection', true);
                $activity->set('inspection_form', $inspectionActivity->inspectionFormId());
                $activity->withInspectionForm($order->company_uuid);
            }

            // resolved status and details
            $activity->set('_resolved_status', TemplateString::resolve($activity->get('status', ''), $order));
            $activity->set('_resolved_details', TemplateString::resolve($activity->get('details', ''), $order));

            return $activity;
        });
    }

    /**
     * Mark a waypoint as the current destination for a multi-waypoint order.
     *
     * @return \Fleetbase\Http\Resources\v1\Order
     */
    public function setDestination(string $id, string $placeId)
    {
        $order = $this->findOrderById($id, [
            'payload.pickup',
            'payload.dropoff',
            'payload.return',
            'payload.waypoints',
            'payload.waypointMarkers.place',
            'payload.waypointMarkers.trackingNumber.status',
            'driverAssigned',
            'vehicleAssigned',
            'customer',
            'facilitator',
        ]);
        if (!$order) {
            return response()->error('No order found.');
        }

        if (!$this->payloadUsesServiceStopActivity($order->payload)) {
            return response()->error('Destination can only be changed for multi-waypoint orders.', 422);
        }

        $stop = $this->resolveServiceStopFromKey($order->payload, $placeId);
        if (!$stop) {
            return response()->error('Place resource is not a valid route destination.', 422);
        }

        $this->setPayloadCurrentServiceStop($order->payload, $stop);

        return new OrderResource($order->refresh());
    }

    /**
     * Capture one or more photos for order/waypoint proof of delivery.
     *
     * @return ProofResource|\Illuminate\Http\Response
     */
    public function capturePhoto(Request $request, string $id, ?string $subjectId = null)
    {
        $incoming  = $this->collectProofPhotoInputs($request);
        $metadata  = $request->input('data', []);
        $metadata  = is_array($metadata) ? $metadata : [];
        $validator = Validator::make([
            'photos'  => $incoming,
            'remarks' => $request->input('remarks'),
            'data'    => $metadata,
        ], [
            'photos'   => 'required|array|min:1',
            'photos.*' => [
                function ($attribute, $value, $fail) {
                    if ($value instanceof UploadedFile) {
                        $extension = strtolower($value->getClientOriginalExtension() ?: $value->extension());
                        if (
                            !$value->isValid()
                            || !in_array($extension, ['jpg', 'jpeg', 'png', 'gif', 'webp'])
                            || $value->getSize() > 10 * 1024 * 1024
                        ) {
                            $fail("{$attribute} must be a valid image file <= 10 MB.");
                        }

                        return;
                    }

                    if ($this->isValidBase64ProofPhoto($value)) {
                        return;
                    }

                    $fail("{$attribute} must be an image file or a valid Base64 string.");
                },
            ],
            'remarks'  => 'sometimes|string|max:255',
            'data'     => 'sometimes|array',
        ]);

        if ($validator->fails()) {
            $errorMessage = collect($validator->errors()->all())->first();

            return response()->error($errorMessage, 422);
        }

        $order = $this->findOrderById($id, ['payload.pickup', 'payload.dropoff', 'payload.return', 'payload.waypoints', 'payload.waypointMarkers.place']);
        if (!$order) {
            return response()->error('No order found.');
        }

        $subject = $this->resolveProofSubject($order, $subjectId);
        if (!$subject) {
            return response()->error('Unable to capture photo as proof.', 422);
        }

        $disk    = $request->input('disk', config('filesystems.default'));
        $bucket  = $request->input("filesystems.disks.{$disk}.bucket", config('filesystems.disks.s3.bucket'));
        $remarks = $request->input('remarks', 'Verified by Photo');
        $data    = [...$metadata, ...$this->proofAuthor($order, $subject)];

        // Unreachable: the validate() above already requires `photos` to be a
        // non-empty array, so an empty payload is rejected before this point.
        // Kept as defence in depth against the rules being loosened.
        // @codeCoverageIgnoreStart
        if (empty($incoming)) {
            return response()->error('No photo data to capture.', 422);
        }
        // @codeCoverageIgnoreEnd

        foreach ($incoming as $item) {
            $proof = Proof::create([
                'company_uuid' => session('company'),
                'order_uuid'   => $order->uuid,
                'subject_uuid' => $subject->uuid,
                'subject_type' => Utils::getModelClassName($subject),
                'remarks'      => $remarks,
                'raw_data'     => $item instanceof UploadedFile ? null : $item,
                'data'         => $data,
            ]);

            $file = $this->storeProofPhoto($proof, $item, $disk, $bucket);
            $proof->update(['file_uuid' => $file->uuid]);
        }

        return new ProofResource($proof);
    }

    /**
     * Who added the proof, and whether that was after the stop or the order was finished.
     */
    protected function proofAuthor(Order $order, mixed $subject): array
    {
        $isLate = in_array($order->status, ['completed', 'canceled'], true) || ($subject instanceof Waypoint && $subject->complete);

        return ['added_by' => session('user') ? User::where('uuid', session('user'))->value('name') : null, 'added_late' => (bool) $isLate];
    }

    /**
     * Normalize console proof upload payloads into one photo list before validation.
     */
    protected function collectProofPhotoInputs(Request $request): array
    {
        $incoming = [];
        foreach (['photos', 'photo', 'files', 'file'] as $key) {
            $this->appendProofPhotoInputs($incoming, $request->file($key));
            $this->appendProofPhotoInputs($incoming, $request->input($key));
        }

        $incoming = array_values(array_filter($incoming, function ($value) {
            return $value instanceof UploadedFile || is_string($value);
        }));

        return $this->dedupeProofPhotoInputs($incoming);
    }

    /**
     * Append a nested file/input value to the proof input list.
     */
    protected function appendProofPhotoInputs(array &$incoming, mixed $value): void
    {
        if ($value === null) {
            return;
        }

        if (is_array($value)) {
            foreach ($value as $nested) {
                $this->appendProofPhotoInputs($incoming, $nested);
            }

            return;
        }

        $incoming[] = $value;
    }

    /**
     * Remove duplicate photo inputs exposed under multiple multipart aliases.
     */
    protected function dedupeProofPhotoInputs(array $incoming): array
    {
        $seen = [];

        return array_values(array_filter($incoming, function ($value) use (&$seen) {
            $fingerprint = $this->proofPhotoInputFingerprint($value);
            if ($fingerprint === null || isset($seen[$fingerprint])) {
                return false;
            }

            $seen[$fingerprint] = true;

            return true;
        }));
    }

    /**
     * Build a stable fingerprint for an uploaded file or Base64 proof payload.
     */
    protected function proofPhotoInputFingerprint(mixed $value): ?string
    {
        if ($value instanceof UploadedFile) {
            return hash('sha256', implode('|', [
                $value->getRealPath(),
                $value->getSize(),
                $value->getClientOriginalName(),
                $value->getClientMimeType(),
            ]));
        }

        if (is_string($value)) {
            $payload = Str::contains($value, 'base64,') ? Str::after($value, 'base64,') : $value;

            return hash('sha256', $payload);
        }

        return null;
    }

    /**
     * Determine whether a proof input is a usable Base64 image payload.
     */
    protected function isValidBase64ProofPhoto(mixed $value): bool
    {
        if (!is_string($value)) {
            return false;
        }

        $payload = Str::contains($value, 'base64,') ? Str::after($value, 'base64,') : $value;

        return base64_decode($payload, true) !== false;
    }

    /**
     * Store a proof photo and create its file record.
     */
    protected function storeProofPhoto(Proof $proof, UploadedFile|string $photo, string $disk, string $bucket): File
    {
        $isFile      = $photo instanceof UploadedFile;
        $contents    = $isFile ? file_get_contents($photo->getRealPath()) : base64_decode(Str::contains($photo, 'base64,') ? Str::after($photo, 'base64,') : $photo);
        $extension   = $isFile ? $photo->getClientOriginalExtension() : 'png';
        $contentType = $isFile ? $photo->getClientMimeType() : 'image/png';
        $company     = session('company');
        $path        = "uploads/{$company}/photos/{$proof->public_id}.{$extension}";

        Storage::disk($disk)->put($path, $contents);

        return File::create([
            'company_uuid'      => $company,
            'uploader_uuid'     => session('user'),
            'name'              => basename($path),
            'original_filename' => basename($path),
            'extension'         => $extension,
            'content_type'      => $contentType,
            'path'              => $path,
            'bucket'            => $bucket,
            'type'              => 'photo',
            'size'              => strlen($contents),
        ])->setKey($proof);
    }

    /**
     * Resolve the subject that proof belongs to.
     */
    protected function resolveProofSubject(Order $order, ?string $subjectId = null): Order|Waypoint|Place|null
    {
        if (!$subjectId) {
            return $order;
        }

        $stop = $this->resolveServiceStopFromKey($order->payload, $subjectId);
        if ($stop) {
            return ($stop['waypoint'] ?? null) instanceof Waypoint ? $stop['waypoint'] : ($stop['place'] ?? $order);
        }

        return Waypoint::withoutGlobalScopes()
            ->where('payload_uuid', $order->payload_uuid)
            ->where(function ($query) use ($subjectId) {
                $query
                    ->where('public_id', $subjectId)
                    ->orWhere('uuid', $subjectId)
                    ->orWhereHas('place', function ($query) use ($subjectId) {
                        $query->where('public_id', $subjectId)->orWhere('uuid', $subjectId);
                    });
            })
            ->first();
    }

    /**
     * Resolve proof to the model expected by order completion.
     */
    protected function resolveProof($proof): ?Proof
    {
        if ($proof instanceof Proof) {
            return $proof;
        }

        if (is_string($proof)) {
            /** @var Proof|null $resolved */
            $resolved = $this->scopedToCompany(Proof::query())
                ->where(function (Builder $query) use ($proof) {
                    $query->where('public_id', $proof)->orWhere('uuid', $proof);
                })
                ->first();

            return $resolved;
        }

        return null;
    }

    /**
     * Determine whether the payload should use waypoint-scoped activity.
     */
    protected function payloadHasWaypoints(?Payload $payload): bool
    {
        if (!$payload) {
            return false;
        }

        $payload->loadMissing('waypoints');

        return $payload->waypoints->isNotEmpty();
    }

    /**
     * Insert an activity on the payload's current waypoint and its destination entities.
     */
    protected function updateCurrentWaypointActivity(?Payload $payload, Activity $activity, $location = null, $proof = null): ?Waypoint
    {
        if (!$payload || !Utils::isActivity($activity) || !$location) {
            return null;
        }

        $payload->loadMissing(['order', 'waypointMarkers', 'entities']);
        $currentWaypoint = $payload->waypointMarkers->firstWhere('place_uuid', $payload->current_waypoint_uuid);
        if (!$currentWaypoint) {
            return null;
        }

        $currentWaypoint->insertActivity($activity, $location, $proof);
        $activity->fireEvents($payload->order, $currentWaypoint);

        $entities = $payload->entities->where('destination_uuid', $payload->current_waypoint_uuid);
        foreach ($entities as $entity) {
            $entity->insertActivity($activity, $location, $proof);
            if ($activity->complete()) {
                event(new EntityCompleted($entity, $activity));
            } else {
                event(new EntityActivityChanged($entity, $activity));
            }
        }

        if ($activity->complete()) {
            event(new WaypointCompleted($currentWaypoint, $activity));
        } else {
            event(new WaypointActivityChanged($currentWaypoint, $activity));
        }

        return $currentWaypoint;
    }

    /**
     * Reload waypoint marker status and decide whether every stop is complete.
     */
    protected function allWaypointMarkersComplete(?Payload $payload): bool
    {
        if (!$payload) {
            return false;
        }

        $waypointMarkers = $this->freshWaypointMarkers($payload);

        return $waypointMarkers->isNotEmpty() && $waypointMarkers->every(fn (Waypoint $waypoint) => $this->waypointMarkerIsComplete($waypoint));
    }

    /**
     * Move the current destination to the next incomplete waypoint.
     */
    protected function advanceCurrentWaypointDestination(?Payload $payload): ?Waypoint
    {
        if (!$payload) {
            return null;
        }

        $nextWaypoint = $this->freshWaypointMarkers($payload)
            ->sortBy('order')
            ->first(function (Waypoint $waypoint) use ($payload) {
                return !$this->waypointMarkerIsComplete($waypoint) && $waypoint->place_uuid !== $payload->current_waypoint_uuid;
            });

        if (!$nextWaypoint) {
            return null;
        }

        $payload->setCurrentWaypoint($nextWaypoint);
        $payload->setRelation('currentWaypoint', $nextWaypoint->getPlace());
        $payload->setRelation('currentWaypointMarker', $nextWaypoint);

        return $nextWaypoint;
    }

    /**
     * Reload waypoint markers with current tracking status.
     */
    protected function freshWaypointMarkers(Payload $payload)
    {
        $payload->unsetRelation('waypointMarkers');
        $payload->load(['waypointMarkers.trackingNumber.status']);

        return $payload->waypointMarkers;
    }

    /**
     * Determine whether a waypoint marker's latest status is complete.
     */
    protected function waypointMarkerIsComplete(Waypoint $waypoint): bool
    {
        if (!$waypoint->tracking_number_uuid) {
            return false;
        }

        return (bool) data_get($this->trackingNumberStatus($waypoint->tracking_number_uuid), 'complete', false);
    }

    /**
     * Determine whether the payload's current waypoint already has an activity row.
     */
    protected function payloadHasCurrentWaypointActivity(?Payload $payload, Activity $activity): bool
    {
        if (!$payload || !$payload->current_waypoint_uuid) {
            return false;
        }

        $payload->loadMissing('waypointMarkers');
        $currentWaypoint = $payload->waypointMarkers->firstWhere('place_uuid', $payload->current_waypoint_uuid);
        if (!$currentWaypoint || !$currentWaypoint->tracking_number_uuid) {
            return false;
        }

        return TrackingStatus::where('tracking_number_uuid', $currentWaypoint->tracking_number_uuid)
            ->where('code', TrackingStatus::prepareCode($activity->code))
            ->exists();
    }

    /**
     * The drivers that could take an order still being written, nearest to its first stop first.
     */
    public function draftCandidates(Request $request)
    {
        $point      = ManifestSequencer::pointOf($request->only(['latitude', 'longitude']));
        $candidates = AssignCandidates::forDraft(session('company'), $point, [
            'weight_kg'     => (float) $request->input('weight_kg'),
            'vehicle_types' => $request->string('vehicle_types')->value(),
            'skills'        => array_filter(explode(',', $request->string('skills')->value())),
            'window_start'  => $request->input('window_start'),
            'window_end'    => $request->input('window_end'),
        ]);

        return response()->json([
            'needs'      => $candidates->needs(),
            'candidates' => $candidates->drivers(null, $request->input('include'), max(1, $request->integer('limit') ?: 10)),
        ]);
    }

    /**
     * The drivers, or the vehicles, that could take an order, with what there is to weigh up; or
     * the drivers an offer would reach (`for`: drivers, vehicles or offer).
     */
    public function candidates(string $id, Request $request)
    {
        $order = $this->findOrderById($id);
        if (!$order) {
            return $this->errorResponse('Order not found.', 404);
        }

        $candidates = AssignCandidates::for($order);
        $search     = $request->string('query')->trim()->value() ?: null;

        return response()->json([
            'needs'      => $candidates->needs(),
            'candidates' => match ($request->input('for')) {
                'vehicles' => $candidates->vehicles($search),
                'offer'    => $candidates->nearby(max(1, $request->integer('distance') ?: $order->getAdhocPingDistance())),
                default    => $candidates->drivers($search),
            },
        ]);
    }

    /**
     * Finds and responds with the orders next activity update based on the orders configuration.
     *
     * @return \Illuminate\Http\Response
     */
    public function trackerInfo(Request $request, string $id)
    {
        $order = $this->findOrderById($id);
        if (!$order) {
            return $this->errorResponse('No order found.');
        }

        return $this->jsonResponse($order->tracker()->toArray($request->only(['provider', 'fallbacks', 'traffic_enabled'])));
    }

    public function waypointEtas(Request $request, string $id)
    {
        $order = $this->findOrderById($id);
        if (!$order) {
            return $this->errorResponse('No order found.');
        }

        return $this->jsonResponse($order->tracker()->eta($request->only(['provider', 'fallbacks', 'traffic_enabled'])));
    }

    /**
     * Ping the assigned driver to refresh/order attention in the driver app.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function pingDriver(string $id)
    {
        if (!$this->canPingDriver()) {
            return response()->error('Unauthorized.', 403);
        }

        try {
            $order = $this->findOrderForDriverPing($id);
        } catch (ModelNotFoundException $e) {
            return response()->error('Order resource not found.', 404);
        }

        if (!$order->driverAssigned) {
            return response()->error('Order does not have an assigned driver.', 422);
        }

        try {
            $this->sendDriverPing($order->driverAssigned, $order);

            return response()->json([
                'status'  => 'ok',
                'message' => 'Driver app ping sent.',
            ]);
        } catch (\Throwable $e) {
            return response()->error('Unable to ping driver app.', 500);
        }
    }

    protected function canPingDriver(): bool
    {
        return Auth::can('fleet-ops update order');
    }

    protected function findOrderForDriverPing(string $id): Order
    {
        $order = $this->findOrderById($id, ['driverAssigned']);
        if (!$order) {
            throw new ModelNotFoundException();
        }

        return $order;
    }

    protected function sendDriverPing(Driver $driver, Order $order): void
    {
        $driver->notify(new OrderPing($order));
    }

    /**
     * Offer an adhoc order to nearby drivers again, after nobody took it (every driver declined
     * or let the offer run out, leaving it "no driver found"). The earlier round is set aside and
     * the order's own strategy and ping radius offer it afresh.
     *
     * Responds with `offered`, how many drivers now hold an open offer.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function offerAgain(string $id)
    {
        if (!Auth::can('fleet-ops dispatch order')) {
            return response()->error('Unauthorized.', 403);
        }

        $order = $this->findOrderById($id, ['company', 'payload']);
        if (!$order) {
            return response()->error('Order resource not found.', 404);
        }

        if (!$order->adhoc) {
            return response()->error('Only an order offered to nearby drivers can be offered again.', 422);
        }

        if ($order->driver_assigned_uuid) {
            return response()->error('This order already has a driver.', 422);
        }

        if (!$order->dispatched) {
            return response()->error('Dispatch the order first to offer it to drivers.', 422);
        }

        if (!AdhocDispatch::canReoffer($order)) {
            return response()->error('This order has already started or ended.', 422);
        }

        try {
            $offered = $this->reofferOrder($order);
        } catch (\Throwable $e) {
            return response()->error('Unable to offer the order again.', 500);
        }

        return response()->json([
            'status'   => 'ok',
            'offered'  => $offered,
            'strategy' => AdhocDispatch::nameFor($order),
            'message'  => $offered ? 'Order offered to ' . $offered . ' ' . Str::plural('driver', $offered) . '.' : 'No available driver is online within range of the pickup.',
        ]);
    }

    protected function reofferOrder(Order $order): int
    {
        return AdhocDispatch::reoffer($order);
    }

    /**
     * Return distinct order statuses (and optionally activity codes) for a company,
     * filtered by order_config_uuid or order_config_key if provided.
     */
    public function statuses(Request $request)
    {
        $companyUuid       = $request->user()->company_uuid ?? session('company');
        $includeActivities = $request->boolean('include_order_config_activities', true);

        // Use input() + trim to get plain strings (Request::string() returns Stringable in newer Laravel)
        $orderConfigKey = trim((string) $request->input('order_config_key', ''));
        $orderConfigId  = trim((string) $request->input('order_config_uuid', ''));

        // ---------------------------
        // Build base orders query
        // ---------------------------
        $ordersQuery = DB::table('orders')
            ->where('company_uuid', $companyUuid)
            ->whereNotNull('status')
            ->whereNull('deleted_at');

        // Prefer filtering by UUID (most precise), else by key
        if ($orderConfigId !== '') {
            $ordersQuery->where('order_config_uuid', $orderConfigId);
        } elseif ($orderConfigKey !== '') {
            $ordersQuery->whereExists(function ($q) use ($companyUuid, $orderConfigKey) {
                $q->select(DB::raw(1))
                  ->from('order_configs as oc')
                  ->whereColumn('oc.uuid', 'orders.order_config_uuid')
                  ->where('oc.company_uuid', $companyUuid)
                  ->where('oc.key', $orderConfigKey);
            });
        }

        // Distinct order statuses
        $orderStatuses = $ordersQuery->distinct()->pluck('status')->filter();

        // ---------------------------------------
        // Optionally include activity codes
        // (must use the SAME target config set)
        // ---------------------------------------
        $activityCodes = collect();

        if ($includeActivities) {
            // Determine target config UUIDs once, honoring UUID > key > all-on-company
            if ($orderConfigId !== '') {
                $targetConfigUuids = collect([$orderConfigId]);
            } elseif ($orderConfigKey !== '') {
                $targetConfigUuids = DB::table('order_configs')
                    ->where('company_uuid', $companyUuid)
                    ->where('key', $orderConfigKey)
                    ->pluck('uuid');
            } else {
                // No filter given; derive from orders in this company
                $targetConfigUuids = DB::table('orders')
                    ->where('company_uuid', $companyUuid)
                    ->whereNotNull('order_config_uuid')
                    ->distinct()
                    ->pluck('order_config_uuid');
            }

            if ($targetConfigUuids->isNotEmpty()) {
                $orderConfigs = OrderConfig::where('company_uuid', $companyUuid)
                    ->whereIn('uuid', $targetConfigUuids)
                    ->get();

                foreach ($orderConfigs as $config) {
                    $activities = $config->activities();

                    // Handle Collection/array gracefully
                    $codes = collect($activities)
                        ->map(function ($activity) {
                            return data_get($activity, 'code');
                        })
                        ->filter()
                        ->values();

                    $activityCodes = $activityCodes->merge($codes);
                }
            }
        }

        // ---------------------------------------
        // Merge & return
        // ---------------------------------------
        // A failed delivery's statuses are in every flow (OrderConfig::SYSTEM_ACTIVITY_CODES).
        if ($includeActivities) {
            $activityCodes = $activityCodes->merge(OrderConfig::SYSTEM_ACTIVITY_CODES);
        }

        $result = $orderStatuses
            ->merge($activityCodes)
            ->unique()
            ->values();

        return response()->json($result);
    }

    /**
     * Get all order type options.
     *
     * @return \Illuminate\Http\Response
     */
    public function types()
    {
        $defaultTypes = collect($this->defaultOrderTypeConfig())->map(
            function ($attributes) {
                return new Type($attributes);
            }
        );
        $customTypes = $this->customOrderTypes();

        $results = collect([...$customTypes, ...$defaultTypes])
            ->unique('key')
            ->values();

        return response()->json($results);
    }

    protected function defaultOrderTypeConfig(): array
    {
        return config('api.types.order', []);
    }

    protected function customOrderTypes()
    {
        return Type::where('for', 'order')->get();
    }

    /**
     * Sends back the PDF stream for an order label file.
     *
     * @return void
     */
    public function label(string $publicId, Request $request)
    {
        $format  = $request->input('format', 'stream');
        $type    = $request->input('type', strtok($publicId, '_'));
        $subject = null;

        if ($request->filled('every')) {
            return $this->everyLabel($publicId, (string) $request->input('every'));
        }

        switch ($type) {
            case 'order':
                $subject = $this->findOrderLabelSubject($publicId);
                break;

            case 'waypoint':
                $subject = $this->findWaypointLabelSubject($publicId);
                break;

            case 'entity':
                $subject = $this->findEntityLabelSubject($publicId);
                break;
        }

        if (!$subject) {
            return response()->error('Unable to render label.');
        }

        switch ($format) {
            case 'pdf':
            case 'stream':
            default:
                $stream = $subject->pdfLabelStream();

                return $stream;

            case 'text':
                $text = $subject->pdfLabel()->output();

                return $this->makeTextResponse($text);

            case 'base64':
                $base64 = base64_encode($subject->pdfLabel()->output());

                return response()->json(['data' => mb_convert_encoding($base64, 'UTF-8', 'UTF-8')]);
        }

        return response()->error('Unable to render label.');
    }

    protected function makeTextResponse(string $text)
    {
        return response()->make($text);
    }

    /** Labels in one file, at most. */
    protected const MOST_LABELS = 200;

    /**
     * The labels of an order's stops or items as one file, a label a page, in the order of the stops.
     */
    protected function everyLabel(string $publicId, string $every)
    {
        $order = $this->findOrderLabelSubject($publicId);
        if (!$order || !in_array($every, ['stops', 'items'], true)) {
            return response()->error('Unable to render labels.', 422);
        }

        $order->loadMissing(['payload.waypointMarkers.place', 'payload.entities']);
        $markers = $order->payload?->waypointMarkers->sortBy('order')->values() ?? collect();
        $places  = $markers->pluck('place_uuid')->flip();
        $labels  = $every === 'stops'
            ? $markers
            : ($order->payload?->entities->sortBy(fn (Entity $entity) => $places->get($entity->destination_uuid, PHP_INT_MAX))->values() ?? collect());

        if ($labels->isEmpty()) {
            return response()->error($every === 'stops' ? 'The stops of this order have no labels of their own.' : 'There are no items on this order.', 422);
        }
        if ($labels->count() > static::MOST_LABELS) {
            return response()->error('That is more than ' . static::MOST_LABELS . ' labels. Print them a stop at a time.', 422);
        }

        $pdf = LabelPdf::fromLabels($labels->map(fn ($label) => (string) $label->label())->all());

        return response()->json(['data' => base64_encode($pdf->output()), 'count' => $labels->count()]);
    }

    protected function findOrderLabelSubject(string $id): ?Order
    {
        return $this->findLabelSubjectFor(Order::class, $id);
    }

    protected function findWaypointLabelSubject(string $id): ?Waypoint
    {
        return $this->findLabelSubjectFor(Waypoint::class, $id);
    }

    protected function findEntityLabelSubject(string $id): ?Entity
    {
        return $this->findLabelSubjectFor(Entity::class, $id);
    }

    /**
     * Resolves a label subject by public id or uuid, constrained to the current company.
     *
     * The identifier match is grouped so the company constraint applies to both arms —
     * without the closure it would read as `public_id = ? OR (uuid = ? AND company_uuid = ?)`
     * and leak labels across organizations.
     */
    protected function findLabelSubjectFor(string $model, string $id): mixed
    {
        $companyUuid = $this->sessionCompany();
        if (!$companyUuid) {
            return null;
        }

        return $model::where(function ($query) use ($id) {
            $query->where('public_id', $id)->orWhere('uuid', $id);
        })->where('company_uuid', $companyUuid)->withoutGlobalScopes()->first();
    }

    protected function sessionCompany(): ?string
    {
        return session('company');
    }

    /**
     * Retrieve proof of delivery resources associated with a given order and optional subject.
     *
     * This method supports retrieving proofs related to the order itself or a subject within the order,
     * such as a waypoint, place, or entity. If a subject ID is provided, it will determine the subject type
     * based on its prefix and resolve the appropriate model. If no subject ID is provided, the order itself is used
     * as the subject.
     *
     * @param Request     $request   the incoming HTTP request instance
     * @param string      $id        the public ID of the order
     * @param string|null $subjectId Optional subject ID (e.g., waypoint, place, or entity).
     *
     * @return \Illuminate\Http\JsonResponse|\Illuminate\Http\Resources\Json\AnonymousResourceCollection
     */
    public function proofs(Request $request, string $id, ?string $subjectId = null)
    {
        try {
            $order = $this->findOrderForProofs($id);
        } catch (ModelNotFoundException $e) {
            return response()->error('Order resource not found.', 404);
        }

        $subject = $order;

        if ($subjectId) {
            $type = strtok($subjectId, '_');

            $subject = match ($type) {
                'place', 'waypoint' => $this->findWaypointProofSubject($order, $subjectId),
                'entity'            => $this->findEntityProofSubject($subjectId),

                default => $order,
            };
        }

        if (!$subject) {
            return response()->error('Unable to retrieve proof of delivery for subject.');
        }

        $proofs = $this->proofsForSubject($order, $subject);

        return ProofResource::collection($proofs);
    }

    protected function findOrderForProofs(string $id): ?Order
    {
        /** @var Order|null $order */
        $order = $this->scopedToCompany(Order::where('uuid', $id))->first();

        return $order;
    }

    protected function findWaypointProofSubject(Order $order, string $subjectId): ?Waypoint
    {
        return Waypoint::where('payload_uuid', $order->payload_uuid)
            ->where(function ($query) use ($subjectId) {
                $query->whereHas('place', fn ($q) => $q->where('uuid', $subjectId))
                      ->orWhere('uuid', $subjectId);
            })
            ->withoutGlobalScopes()
            ->first();
    }

    protected function findEntityProofSubject(string $subjectId): ?Entity
    {
        /** @var Entity|null $entity */
        $entity = $this->scopedToCompany(Entity::where('uuid', $subjectId)->withoutGlobalScopes())->first();

        return $entity;
    }

    protected function proofsForSubject(Order $order, Order|Waypoint|Entity $subject)
    {
        $proofsQuery = Proof::where([
            'company_uuid' => session('company'),
            'order_uuid'   => $order->uuid,
        ]);

        if ($order->uuid !== $subject->uuid) {
            $proofsQuery->where('subject_uuid', $subject->uuid);
        }

        return $proofsQuery->get();
    }

    /**
     * Export the issue to excel or csv.
     *
     * @return \Illuminate\Http\Response
     */
    public function export(ExportRequest $request)
    {
        $format       = $request->input('format', 'xlsx');
        $selections   = $request->inputArray('selections');
        $fileName     = trim(Str::slug('order-' . date('Y-m-d-H:i')) . '.' . $format);

        return $this->downloadOrderExport($selections, $fileName);
    }

    protected function downloadOrderExport(array $selections, string $fileName)
    {
        return Excel::download(new OrderExport($selections), $fileName);
    }

    public function getDefaultOrderConfig()
    {
        return response()->json(OrderConfig::default());
    }

    /**
     * Look up an order for the public Track Order page.
     *
     * Answers with `PublicOrderTracking`, never the full order resource: the
     * tracking number is the only credential here. A missing, malformed or
     * unknown tracking number all get the same error, so a caller cannot tell
     * which one they hit.
     */
    public function lookup(Request $request)
    {
        $trackingNumber = $this->normalizeTrackingLookup($request->input('tracking'));
        $order          = $trackingNumber ? $this->findOrderByTrackingNumber($trackingNumber) : null;

        if (!$order) {
            return response()->error(static::TRACKING_LOOKUP_ERROR);
        }

        $order->loadMissing(['trackingNumber', 'trackingStatuses', 'payload.pickup', 'payload.dropoff', 'payload.waypoints', 'payload.entities']);
        $order->tracker_data = $order->tracker()->toArray();

        return new PublicOrderTracking($order);
    }

    /**
     * The tracking number to look up, or null when the input cannot be one:
     * not a string, blank, too long, or outside the characters tracking
     * numbers use.
     */
    protected function normalizeTrackingLookup($input): ?string
    {
        if (!is_string($input)) {
            return null;
        }

        $input = trim($input);

        return preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9._\-]| (?=[A-Za-z0-9._\-])){0,99}$/', $input) === 1 ? $input : null;
    }

    /**
     * Find the order a tracking number belongs to, for the public Track Order page.
     *
     * Deliberately NOT company-scoped, unlike the lifecycle lookups above. The
     * `fleet-ops/lookup` route is public: the tracking page is used by recipients who
     * have no session, and the tracking number itself is what grants access. Scoping
     * it to the session company made every lookup from that page fail, because there
     * is no company to scope to.
     */
    protected function findOrderByTrackingNumber(string $trackingNumber): ?Order
    {
        /** @var Order|null $order */
        $order = Order::whereHas(
            'trackingNumber',
            function ($query) use ($trackingNumber) {
                $query->where('tracking_number', $trackingNumber);
            }
        )->first();

        return $order;
    }

    /**
     * Schedule an order: set scheduled_at and optionally assign a driver.
     * This endpoint intentionally does NOT trigger dispatch or change the
     * order status, so it is safe to call from the scheduler UI.
     *
     * A new driver, or a new day for an order that is on a route, goes
     * through the reassignment service: the order moves to that driver's
     * route for the day, its old route closes up, and both drivers are told.
     * A time change within the same day stays a quiet save.
     *
     * @return \Illuminate\Http\Response
     */
    #[SkipAuthorizationCheck]
    public function scheduleOrder(Request $request)
    {
        $orderId     = $request->input('order');
        $scheduledAt = $request->input('scheduled_at');
        $driverId    = $request->input('driver_id');

        $order = $this->findOrderForSchedule($orderId);
        if (!$order) {
            return response()->error('No order found to schedule.');
        }

        $previousDay = $order->scheduled_at?->toDateString();
        if ($scheduledAt) {
            $order->scheduled_at = \Carbon\Carbon::parse($scheduledAt);
        }
        $day = $order->scheduled_at?->toDateString();

        // Resolve by uuid or public_id
        $driver = $driverId ? $this->findDriverForSchedule($driverId) : null;

        $newDriver = $driver && $driver->uuid !== $order->driver_assigned_uuid;
        $newDay    = $order->manifest_uuid && $day !== $previousDay;
        if ($newDriver || $newDay) {
            $driver ??= $order->driver_assigned_uuid ? $this->findDriverForSchedule($order->driver_assigned_uuid) : null;
            $this->routeReassignment()->reassign($order, $driver, ['date' => $day]);
        } else {
            $order->saveQuietly();
        }
        $order->invalidateApiCache();

        return response()->json([
            'status'       => 'OK',
            'message'      => 'Order scheduled',
            'order'        => $order->uuid,
            'scheduled_at' => $order->scheduled_at,
        ]);
    }

    protected function findOrderForSchedule(?string $id): ?Order
    {
        return $this->findOrderById($id);
    }

    /**
     * Resolve a driver by uuid or public_id, constrained to the caller's company.
     *
     * The identifier match is grouped so the company constraint applies to both
     * arms — ungrouped it would read as `uuid = ? OR (public_id = ? AND
     * company_uuid = ?)` and still resolve another organization's drivers.
     */
    protected function findDriverForSchedule(string $id): ?Driver
    {
        /** @var Driver|null $driver */
        $driver = $this->scopedToCompany(Driver::query())
            ->where(function (Builder $query) use ($id) {
                $query->where('uuid', $id)->orWhere('public_id', $id);
            })
            ->first();

        return $driver;
    }
}
