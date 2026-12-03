<?php

namespace Fleetbase\FleetOps\Http\Controllers\Api\v1;

use Fleetbase\FleetOps\Events\OrderDispatchFailed;
use Fleetbase\FleetOps\Events\OrderStarted;
use Fleetbase\FleetOps\Exceptions\CustomerUserConflictException;
use Fleetbase\FleetOps\Exceptions\OrderEditLockedException;
use Fleetbase\FleetOps\Exceptions\UserAlreadyExistsException;
use Fleetbase\FleetOps\Flow\Activity;
use Fleetbase\FleetOps\Http\Requests\CreateOrderRequest;
use Fleetbase\FleetOps\Http\Requests\ScheduleOrderRequest;
use Fleetbase\FleetOps\Http\Requests\UpdateOrderRequest;
use Fleetbase\FleetOps\Http\Resources\v1\DeletedResource;
use Fleetbase\FleetOps\Http\Resources\v1\Order as OrderResource;
use Fleetbase\FleetOps\Http\Resources\v1\Proof as ProofResource;
use Fleetbase\FleetOps\Jobs\FinalizeApiOrderCreation;
use Fleetbase\FleetOps\Models\Contact;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Entity;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\OrderConfig;
use Fleetbase\FleetOps\Models\Payload;
use Fleetbase\FleetOps\Models\Place;
use Fleetbase\FleetOps\Models\Proof;
use Fleetbase\FleetOps\Models\ServiceQuote;
use Fleetbase\FleetOps\Models\Waypoint;
use Fleetbase\FleetOps\Support\AdhocDispatch\AdhocDispatch;
use Fleetbase\FleetOps\Support\AdhocDispatch\AdhocOfferListing;
use Fleetbase\FleetOps\Support\DriverOrders;
use Fleetbase\FleetOps\Support\DriverToken;
use Fleetbase\FleetOps\Support\NavigatorSettings;
use Fleetbase\FleetOps\Support\OrderChat;
use Fleetbase\FleetOps\Support\OrderCustomFields;
use Fleetbase\FleetOps\Support\OrderEdit;
use Fleetbase\FleetOps\Support\OrderOffers;
use Fleetbase\FleetOps\Support\ResolvesOrderServiceStops;
use Fleetbase\FleetOps\Support\TrackingCode;
use Fleetbase\FleetOps\Support\Utils;
use Fleetbase\Http\Controllers\Controller;
use Fleetbase\Http\Resources\ChatChannel as ChatChannelResource;
use Fleetbase\Http\Resources\Comment as CommentResource;
use Fleetbase\Models\ChatChannel;
use Fleetbase\Models\Company;
use Fleetbase\Models\File;
use Fleetbase\Models\Setting;
use Fleetbase\Models\User;
use Fleetbase\Support\Auth;
use Fleetbase\Support\TemplateString;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class OrderController extends Controller
{
    use ResolvesOrderServiceStops;

    /**
     * Creates a new Fleetbase Order resource.
     *
     * @param Request|CreateOrderRequest $request
     *
     * @return \Fleetbase\Http\Resources\Order
     */
    public function create(CreateOrderRequest $request)
    {
        $idempotencyKey = $this->idempotencyKeyFromRequest($request);
        if ($idempotencyKey === null) {
            return $this->createOrderFromRequest($request);
        }

        // An `Idempotency-Key` makes retries safe: the first request creates the order, and any
        // repeat with the same key (same company and credential) within a day returns that order
        // instead of creating another. A concurrent duplicate is refused while the first runs.
        $cacheKey = $this->orderIdempotencyCacheKey($idempotencyKey);
        if ($replayed = $this->replayIdempotentOrder($cacheKey, $request)) {
            return $replayed;
        }

        $lock = Cache::lock($cacheKey . ':lock', 180);
        if (!$lock->get()) {
            return response()->json(['errors' => ['A request with this Idempotency-Key is already being processed.']], 409);
        }

        try {
            if ($replayed = $this->replayIdempotentOrder($cacheKey, $request)) {
                return $replayed;
            }

            $response = $this->createOrderFromRequest($request);
            if ($response instanceof OrderResource && $response->resource instanceof Order && $response->resource->public_id) {
                Cache::put($cacheKey, $response->resource->public_id, now()->addDay());
            }

            return $response;
        } finally {
            $lock->release();
        }
    }

    protected function idempotencyKeyFromRequest(Request $request): ?string
    {
        $key = trim((string) $request->header('Idempotency-Key', ''));

        return $key !== '' && strlen($key) <= 255 ? $key : null;
    }

    protected function orderIdempotencyCacheKey(string $idempotencyKey): string
    {
        // The person as well: a driver's own token shares the organisation's credential in the session.
        return 'fleetops:order-create:' . sha1(implode('|', [(string) $this->sessionCompany(), (string) session('api_credential'), (string) session('user'), $idempotencyKey]));
    }

    protected function replayIdempotentOrder(string $cacheKey, Request $request)
    {
        $publicId = Cache::get($cacheKey);
        if (!is_string($publicId) || $publicId === '') {
            return null;
        }

        $order = Order::where('public_id', $publicId)->where('company_uuid', $this->sessionCompany())->first();
        if (!$order) {
            return null;
        }

        return $this->orderResource($order)->response($request)->header('Idempotent-Replayed', 'true');
    }

    /**
     * Creates a Fleetbase Order resource from the request (the body of create()).
     *
     * @return \Fleetbase\Http\Resources\v1\Order
     */
    protected function createOrderFromRequest(CreateOrderRequest $request)
    {
        set_time_limit(180);

        // A driver creating an order of their own from the Navigator app (allowDriverCreateOrders;
        // RestrictDriverToken has already checked the option, the type, its fields and the cash).
        $creator = DriverToken::driver($request);
        if ($creator) {
            if ($refusal = DriverOrders::prepare($request, $creator)) {
                return $refusal;
            }
            if (!$request->boolean('confirm_duplicate') && ($duplicate = DriverOrders::duplicateOf($request, $creator))) {
                return response()->apiError('This customer or place already has an order of yours today.', 409, ['code' => DriverOrders::CODE_DUPLICATE, 'duplicate' => DriverOrders::duplicatePayload($duplicate)]);
            }
        }

        // get request input
        $input = $this->orderCreateInputFromRequest($request);

        // Get order config
        $orderConfig = $this->resolveOrderConfig($request->only(['type', 'order_config']));
        if (!$orderConfig) {
            return $this->apiError('Invalid order `type` or `order_config` provided.');
        }

        // Set order config to input
        $input['order_config_uuid'] = $orderConfig->uuid;
        $input['type']              = $orderConfig->key ?? 'transport';

        // make sure company is set
        $input['company_uuid'] = $this->sessionCompany();

        // resolve service quote if applicable
        $serviceQuote          = $this->resolveServiceQuote($request);
        $integratedVendorOrder = null;

        // if service quote is applied, resolve it
        if ($serviceQuote instanceof ServiceQuote && $serviceQuote->fromIntegratedVendor()) {
            // create order with integrated vendor, then resume fleetbase order creation
            try {
                $integratedVendorOrder = $serviceQuote->integratedVendor->api()->createOrderFromServiceQuote($serviceQuote, $request);
            } catch (\Exception $e) {
                return response()->apiError($e->getMessage());
            }
        }

        // create payload
        if ($request->has('payload') && $request->isArray('payload')) {
            $payload                = $this->newPayload();
            [
                'entities'  => $entities,
                'waypoints' => $waypoints,
                'pickup'    => $pickup,
                'dropoff'   => $dropoff,
                'return'    => $return,
            ] = $this->payloadShapeFromArray($request->input('payload'));

            if ($pickup) {
                $payload->setPickup($pickup, [
                    'callback' => function ($pickup, $payload) {
                        $payload->setCurrentWaypoint($pickup);
                    },
                ]);
            }

            if ($dropoff) {
                $payload->setDropoff($dropoff);
            }

            if ($return) {
                $payload->setReturn($return);
            }

            $payload->save();

            // set waypoints and entities after payload is saved
            $payload->setWaypoints($waypoints);
            $payload->setEntities($entities);

            // set the first / current waypoint
            $firstWaypoint = $payload->getPickupOrFirstWaypoint();
            if ($firstWaypoint instanceof Place) {
                $payload->setCurrentWaypoint($firstWaypoint);
            }

            $input['payload_uuid'] = $payload->uuid;
        } elseif ($request->isString('payload')) {
            $input['payload_uuid'] = $this->getUuid('payloads', [
                'public_id'    => $request->input('payload'),
                'company_uuid' => $this->sessionCompany(),
            ]);
            unset($input['payload']);
        }

        // create a payload if missing payload[] but has pickup/dropoff/etc
        if ($request->missing('payload')) {
            $payload      = $this->newPayload();
            [
                'entities'  => $entities,
                'waypoints' => $waypoints,
                'pickup'    => $pickup,
                'dropoff'   => $dropoff,
                'return'    => $return,
            ] = $this->payloadShapeFromRequest($request);

            if ($pickup) {
                $payload->setPickup($pickup, [
                    'callback' => function ($pickup, $payload) {
                        $payload->setCurrentWaypoint($pickup);
                    },
                ]);
            }

            if ($dropoff) {
                $payload->setDropoff($dropoff);
            }

            if ($return) {
                $payload->setReturn($return);
            }

            $payload->save();

            // set waypoints and entities after payload is saved
            $payload->setWaypoints($waypoints);
            $payload->setEntities($entities);

            $input['payload_uuid'] = $payload->uuid;

            // set the first / current waypoint
            $firstWaypoint = $payload->getPickupOrFirstWaypoint();
            if ($firstWaypoint instanceof Place) {
                $payload->setCurrentWaypoint($firstWaypoint);
            }
        }

        // driver assignment
        if ($request->has('driver') && $integratedVendorOrder === null) {
            $driver = $this->findDriverByPublicId($request->input('driver'));
            if ($driver) {
                $input['driver_assigned_uuid'] = $driver->uuid;
                // set vehicle assignmend from driver
                if ($driver->vehicle_uuid) {
                    $input['vehicle_assigned_uuid'] = $driver->vehicle_uuid;
                }
            }
        }

        // driver assignment
        if ($request->has('vehicle') && $integratedVendorOrder === null) {
            $input['vehicle_assigned_uuid'] = $this->getUuid('vehicles', [
                'public_id'    => $request->input('vehicle'),
                'company_uuid' => $this->sessionCompany(),
            ]);
        }

        // facilitator assignment
        if ($request->has('facilitator') && $integratedVendorOrder === null) {
            $facilitator = $this->getUuid(
                ['contacts', 'vendors', 'integrated_vendors'],
                [
                    'public_id'    => $request->input('facilitator'),
                    'company_uuid' => $this->sessionCompany(),
                ],
                [
                    'with_table' => true,
                ]
            );

            if (is_array($facilitator)) {
                $input['facilitator_uuid'] = Utils::get($facilitator, 'uuid');
                $input['facilitator_type'] = $this->getModelClassName(Utils::get($facilitator, 'table'));
            }
        } elseif ($integratedVendorOrder) {
            $input['facilitator_uuid'] = $serviceQuote->integratedVendor->uuid;
            $input['facilitator_type'] = $this->getModelClassName('integrated_vendors');
        }

        // customer assignment
        if ($request->has('customer')) {
            $customer = $request->input('customer');

            if (is_string($customer)) {
                $customer = $this->getUuid(
                    ['contacts', 'vendors'],
                    [
                        'public_id'    => $customer,
                        'company_uuid' => $this->sessionCompany(),
                    ],
                    [
                        'with_table' => true,
                    ]
                );

                if (is_array($customer)) {
                    $input['customer_uuid'] = Utils::get($customer, 'uuid');
                    $input['customer_type'] = $this->getModelClassName(Utils::get($customer, 'table'));
                }
            } elseif (is_array($customer)) {
                // create customer from input
                $customer = Arr::only($customer, ['internal_id', 'name', 'title', 'email', 'phone', 'meta']);

                try {
                    $customerCandidate = $this->newCustomerContact([
                        ...$customer,
                        'company_uuid' => $this->sessionCompany(),
                        'type'         => 'customer',
                    ]);
                    $customerCandidate->assertCustomerIdentityIsAvailable();

                    $customer = $this->firstOrCreateCustomerContact(
                        [
                            'company_uuid' => $this->sessionCompany(),
                            'email'        => $customer['email'],
                            'type'         => 'customer',
                        ],
                        [
                            ...$customer,
                            'company_uuid' => $this->sessionCompany(),
                            'type'         => 'customer',
                        ]
                    );
                } catch (CustomerUserConflictException $e) {
                    return response()->apiError($e->getMessage());
                } catch (UserAlreadyExistsException $e) {
                    return response()->apiError($e->getMessage());
                } catch (\Exception $e) {
                    return response()->apiError('Failed to find or create customer for order.');
                }

                if ($customer instanceof Contact) {
                    $input['customer_uuid'] = $customer->uuid;
                    $input['customer_type'] = $this->getModelClassName($customer);
                }
            }
        }

        // if no status is set it starts at the config's initial activity, `created` by default
        if (!isset($input['status'])) {
            $input['status'] = $orderConfig->getInitialStatusCode();
        }

        $customFieldErrors = OrderCustomFields::validate($orderConfig, (array) $request->input('custom_fields', []));
        if ($customFieldErrors) {
            return response()->apiError($customFieldErrors, 422);
        }

        // if adhoc set convert to sql ready boolean value 1 or 0
        if (isset($input['adhoc']) && $integratedVendorOrder === null) {
            $input['adhoc'] = Utils::isTrue($input['adhoc']) ? 1 : 0;
        }

        // Ensure orchestrator_priority is never null — the column is NOT NULL
        // and the DB default is bypassed when Eloquent receives an explicit null.
        if (!isset($input['orchestrator_priority']) || !is_numeric($input['orchestrator_priority'])) {
            $input['orchestrator_priority'] = 50;
        }

        if (!isset($input['payload_uuid'])) {
            return response()->apiError('Attempted to attach invalid payload to order.');
        }

        // create the order
        $order = $this->createOrder($input);
        OrderCustomFields::apply($order, (array) $request->input('custom_fields', []));

        // if it's integrated vendor order apply to meta
        if ($integratedVendorOrder) {
            $order->updateMeta([
                'integrated_vendor'       => $serviceQuote->integratedVendor->public_id,
                'integrated_vendor_order' => $integratedVendorOrder,
            ]);
        }

        // load required relations
        $order->load(['trackingNumber', 'trackingStatuses', 'driverAssigned', 'vehicleAssigned', 'purchaseRate.serviceQuote.items', 'customer', 'facilitator']);

        // Determine if order should be dispatched on creation, unless its config turns dispatch off
        $shouldDispatch = ($creator ? DriverOrders::dispatchesOnCreate($creator->company_uuid) : $request->boolean('dispatch')) && $integratedVendorOrder === null && $orderConfig->allowsDispatch();

        $this->dispatchFinalizeApiOrderCreation(
            $order->uuid,
            $serviceQuote instanceof ServiceQuote ? $serviceQuote->uuid : null,
            $shouldDispatch
        );

        // A driver's own order: its cash, where it joins their route, and the customer's text.
        if ($creator) {
            return $this->orderResource($order)->additional(['driver_order' => DriverOrders::afterCreate($order, $creator, $request)]);
        }

        // response the driver resource
        return $this->orderResource($order);
    }

    /**
     * Updates a Fleetbase Order resource.
     *
     * @param string $id
     *
     * @return \Fleetbase\Http\Resources\Order
     */
    public function update($id, UpdateOrderRequest $request)
    {
        set_time_limit(180);

        // find for the order
        try {
            $order = $this->findOrder($id, ['trackingNumber', 'driverAssigned', 'purchaseRate.serviceQuote.items', 'customer', 'facilitator']);
        } catch (ModelNotFoundException $exception) {
            return response()->json(
                [
                    'error' => 'Order resource not found.',
                ],
                404
            );
        }

        // A driver's own token does not dispatch an order unless the organization lets drivers do so.
        if ($request->boolean('dispatch') && $this->driverMayNotDispatch($order->company_uuid)) {
            return response()->apiError(static::DRIVER_DISPATCH_REFUSAL, 403);
        }

        // get request input
        $input = $this->orderUpdateInputFromRequest($request);

        // `entities_mode=replace` makes the entities sent the payload's full list
        // (update by id, create new, delete missing); by default they are appended
        $entitiesMode = OrderEdit::entitiesMode($request->input('entities_mode', $request->input('payload.entities_mode')));
        $codAmount    = $this->codAmountFromRequest($request);

        // refuse changes the order's status locks before anything is written
        $edit = $this->beginOrderEdit($order);
        try {
            $edit->guard($edit->requestedChanges($this->orderEditInputFromRequest($request, $codAmount), $entitiesMode));
        } catch (OrderEditLockedException $exception) {
            return $this->lockedEditResponse($exception);
        }

        // update payload if new input or change payload by id
        if ($request->isArray('payload')) {
            $payload = data_get($order, 'payload', $this->newPayload());
            [
                'entities'                  => $entities,
                'waypoints'                 => $waypoints,
                'pickup'                    => $pickup,
                'dropoff'                   => $dropoff,
                'return'                    => $return,
                'has_waypoints_field'       => $hasWaypointsField,
                'has_route_endpoint_fields' => $hasRouteEndpointFields,
            ] = $this->payloadShapeFromArray($request->input('payload'));

            // if no pickup and dropoff extract from waypoints
            if (empty($pickup) && empty($dropoff) && count($waypoints)) {
                $pickup  = array_shift($waypoints);
                $dropoff = array_pop($waypoints);
            }

            if ($pickup) {
                $payload->setPickup($pickup);
            }

            if ($dropoff) {
                $payload->setDropoff($dropoff);
            }

            if ($return) {
                $payload->setReturn($return);
            }

            if ($codAmount !== null) {
                $payload->cod_amount = $codAmount;
            }

            $payload->save();

            // set waypoints and entities after payload is saved
            if ($hasWaypointsField && is_array($waypoints) && count($waypoints)) {
                $payload->setWaypoints($waypoints);
            } elseif ($hasWaypointsField || $hasRouteEndpointFields) {
                $payload->removeWaypoints();
            }

            $this->applyPayloadEntities($payload, $entities, $entitiesMode);

            // the current waypoint is reconciled once the edit is committed: it is only
            // moved when the route changed, and an order under way keeps its stop

            $input['payload_uuid'] = $payload->uuid;
        } elseif ($request->has('payload')) {
            $input['payload_uuid'] = $this->getUuid('payloads', [
                'public_id'    => $request->input('payload'),
                'company_uuid' => $this->sessionCompany(),
            ]);
            unset($input['payload']);

            if ($codAmount !== null && is_string($input['payload_uuid']) && ($switchedPayload = $this->findPayloadByUuid($input['payload_uuid']))) {
                $switchedPayload->cod_amount = $codAmount;
                $switchedPayload->save();
            }
        }

        // create a payload if missing payload[] but has pickup/dropoff/etc
        if ($request->missing('payload')) {
            $payload = data_get($order, 'payload', $this->newPayload());
            [
                'entities'                  => $entities,
                'waypoints'                 => $waypoints,
                'pickup'                    => $pickup,
                'dropoff'                   => $dropoff,
                'return'                    => $return,
                'has_waypoints_field'       => $hasWaypointsField,
                'has_route_endpoint_fields' => $hasRouteEndpointFields,
            ] = $this->payloadShapeFromRequest($request);

            // if no pickup and dropoff extract from waypoints
            if (empty($pickup) && empty($dropoff) && count($waypoints)) {
                $pickup  = array_shift($waypoints);
                $dropoff = array_pop($waypoints);
            }

            if ($pickup) {
                $payload->setPickup($pickup);
            }

            if ($dropoff) {
                $payload->setDropoff($dropoff);
            }

            if ($return) {
                $payload->setReturn($return);
            }

            if ($codAmount !== null) {
                $payload->cod_amount = $codAmount;
            }

            $payload->save();

            // set waypoints and entities after payload is saved
            if ($hasWaypointsField && is_array($waypoints) && count($waypoints)) {
                $payload->setWaypoints($waypoints);
            } elseif ($hasWaypointsField || $hasRouteEndpointFields) {
                $payload->removeWaypoints();
            }

            $this->applyPayloadEntities($payload, $entities, $entitiesMode);

            // the current waypoint is reconciled once the edit is committed: it is only
            // moved when the route changed, and an order under way keeps its stop

            $input['payload_uuid'] = $payload->uuid;
        }

        // driver assignment
        if ($request->has('driver')) {
            $input['driver_assigned_uuid'] = $this->getUuid('drivers', [
                'public_id'    => $request->input('driver'),
                'company_uuid' => $this->sessionCompany(),
            ]);
        }

        // vehicle assignment
        if ($request->has('vehicle')) {
            $input['vehicle_assigned_uuid'] = $this->getUuid('vehicles', [
                'public_id'    => $request->input('vehicle'),
                'company_uuid' => $this->sessionCompany(),
            ]);
        }

        // facilitator assignment
        if ($request->has('facilitator')) {
            $facilitator = $this->getUuid(
                ['contacts', 'vendors'],
                [
                    'public_id'    => $request->input('facilitator'),
                    'company_uuid' => $this->sessionCompany(),
                ],
                [
                    'with_table' => true,
                ]
            );

            if (is_array($facilitator)) {
                $input['facilitator_uuid'] = Utils::get($facilitator, 'uuid');
                $input['facilitator_type'] = $this->getModelClassName(Utils::get($facilitator, 'table'));
            }
        }

        // customer assignment
        if ($request->has('customer')) {
            $customer = $this->getUuid(
                ['contacts', 'vendors'],
                [
                    'public_id'    => $request->input('customer'),
                    'company_uuid' => $this->sessionCompany(),
                ],
                [
                    'with_table' => true,
                ]
            );

            if (is_array($customer)) {
                $input['customer_uuid'] = Utils::get($customer, 'uuid');
                $input['customer_type'] = $this->getModelClassName(Utils::get($customer, 'table'));
            }
        }

        // If adding a service quote for a purchase
        $serviceQuote = $this->resolveServiceQuote($request);
        if ($serviceQuote) {
            $order->purchaseServiceQuote($serviceQuote);
        }

        // dispatch if flagged true
        if ($request->boolean('dispatch')) {
            $order->dispatch();
        }

        // Ensure orchestrator_priority is never null on update either —
        // only apply the default when the key was explicitly sent as null/empty.
        if (array_key_exists('orchestrator_priority', $input) && !is_numeric($input['orchestrator_priority'])) {
            $input['orchestrator_priority'] = 50;
        }

        // update the order
        $order->update($input);
        $order->flushAttributesCache();

        // reroute, recompute distance and time, republish tracking and announce
        // `order.changed` for whatever this update changed
        $this->commitOrderEdit($edit);

        // load required relations
        $order->load(['trackingNumber', 'trackingStatuses', 'driverAssigned', 'vehicleAssigned', 'purchaseRate.serviceQuote.items', 'customer', 'facilitator']);

        // response the order resource
        return $this->orderResource($order);
    }

    /**
     * The cash to collect sent with an order update, as `payload.cod_amount` or a
     * top-level `cod_amount`. Zero is a valid amount; anything not numeric is ignored.
     */
    protected function codAmountFromRequest(Request $request): int|float|string|null
    {
        $value = null;
        if ($request->isArray('payload') && Arr::has((array) $request->input('payload'), 'cod_amount')) {
            $value = data_get($request->input('payload'), 'cod_amount');
        } elseif ($request->has('cod_amount')) {
            $value = $request->input('cod_amount');
        }

        return is_numeric($value) ? $value : null;
    }

    /**
     * The parts of an order update the edit policy looks at.
     */
    protected function orderEditInputFromRequest(Request $request, mixed $codAmount = null): array
    {
        $routeKeys = ['pickup', 'dropoff', 'return', 'waypoints', 'entities'];

        if ($request->isArray('payload')) {
            $edit = Arr::only((array) $request->input('payload'), $routeKeys);
        } elseif ($request->has('payload')) {
            // switching to another payload replaces the whole route
            $edit = ['pickup' => true, 'dropoff' => true, 'waypoints' => true];
        } else {
            $edit = $request->only($routeKeys);
        }

        foreach (['scheduled_at', 'notes', 'customer'] as $key) {
            if ($request->has($key)) {
                $edit[$key] = $request->input($key);
            }
        }

        if ($codAmount !== null) {
            $edit['cod_amount'] = $codAmount;
        }

        return $edit;
    }

    protected function applyPayloadEntities(Payload $payload, mixed $entities, string $mode): void
    {
        if ($mode === OrderEdit::ENTITIES_REPLACE && is_array($entities)) {
            $payload->syncEntities($entities);

            return;
        }

        if ($entities) {
            $payload->setEntities($entities);
        }
    }

    protected function beginOrderEdit(Order $order): OrderEdit
    {
        return OrderEdit::begin($order);
    }

    protected function commitOrderEdit(OrderEdit $edit): array
    {
        return $edit->commit();
    }

    protected function lockedEditResponse(OrderEditLockedException $exception)
    {
        return response()->apiError($exception->getMessage(), 422, $exception->toResponseData());
    }

    protected function orderCreateInputFromRequest(Request $request): array
    {
        return $request->only([
            'internal_id', 'payload', 'service_quote', 'purchase_rate',
            'adhoc', 'adhoc_distance', 'adhoc_strategy', 'required_vehicle_type', 'pod_method', 'pod_required',
            'scheduled_at', 'status', 'meta', 'notes',
            // Orchestrator constraints
            'time_window_start', 'time_window_end',
            'required_skills', 'orchestrator_priority',
        ]);
    }

    protected function orderUpdateInputFromRequest(Request $request): array
    {
        return $request->only([
            'internal_id', 'payload', 'adhoc', 'adhoc_distance', 'adhoc_strategy', 'required_vehicle_type',
            'pod_method', 'pod_required', 'scheduled_at', 'meta', 'type', 'status', 'notes',
            // Orchestrator constraints
            'time_window_start', 'time_window_end',
            'required_skills', 'orchestrator_priority',
        ]);
    }

    protected function payloadShapeFromRequest(Request $request): array
    {
        return $this->payloadShapeFromArray($request->only(['pickup', 'dropoff', 'return', 'waypoints', 'entities']));
    }

    protected function payloadShapeFromArray(array $payloadInput): array
    {
        $hasPickupField    = array_key_exists('pickup', $payloadInput);
        $hasDropoffField   = array_key_exists('dropoff', $payloadInput);
        $hasReturnField    = array_key_exists('return', $payloadInput);
        $hasWaypointsField = array_key_exists('waypoints', $payloadInput);

        return [
            'entities'                  => data_get($payloadInput, 'entities', []),
            'waypoints'                 => data_get($payloadInput, 'waypoints', []),
            'pickup'                    => data_get($payloadInput, 'pickup'),
            'dropoff'                   => data_get($payloadInput, 'dropoff'),
            'return'                    => data_get($payloadInput, 'return'),
            'has_pickup_field'          => $hasPickupField,
            'has_dropoff_field'         => $hasDropoffField,
            'has_return_field'          => $hasReturnField,
            'has_waypoints_field'       => $hasWaypointsField,
            'has_route_endpoint_fields' => $hasPickupField || $hasDropoffField || $hasReturnField,
        ];
    }

    /**
     * Query for Fleetbase Order resources.
     *
     * @return \Fleetbase\Http\Resources\OrderCollection
     */
    public function query(Request $request)
    {
        set_time_limit(180);

        // A driver listing orders near them sees only the adhoc orders they could take. That
        // depends on live offers, so the list isn't cached.
        $offerDriver = $this->nearbyDriverUuid($request);

        $results = Order::queryWithRequest($request, function (&$query, $request) use ($offerDriver) {
            if ($offerDriver) {
                AdhocOfferListing::apply($query, $offerDriver, Company::currentSession());

                // A driver's own token asking what is near them sees the offers and nothing
                // else: not orders waiting for dispatch, not other drivers' orders.
                if (DriverToken::isDriver()) {
                    $query->where($query->getModel()->qualifyColumn('adhoc'), 1)->whereNull($query->getModel()->qualifyColumn('driver_assigned_uuid'));
                }
            }

            $query->with(['trackingStatuses', 'driverAssigned', 'vehicleAssigned', 'customer', 'facilitator', 'deliveryAttempts.proofs.file', 'deliveryAttempts.place', 'deliveryAttempts.driver']);
            $query->where('company_uuid', session('company'));
            $query->whereNotNull('payload_uuid');

            if ($request->has('payload')) {
                $query->whereHas('payload', function ($q) use ($request) {
                    $q->where('public_id', $request->input('payload'));
                });
            }

            if ($request->has('pickup')) {
                $query->whereHas('payload.pickup', function ($q) use ($request) {
                    $q->where('public_id', $request->input('pickup'));
                });
            }

            if ($request->has('dropoff')) {
                $query->whereHas('payload.dropoff', function ($q) use ($request) {
                    $q->where('public_id', $request->input('dropoff'));
                });
            }

            if ($request->has('return')) {
                $query->whereHas('payload.return', function ($q) use ($request) {
                    $q->where('public_id', $request->input('return'));
                });
            }

            if ($request->has('entity')) {
                $query->whereHas('payload.entities', function ($q) use ($request) {
                    $q->where(function ($q) use ($request) {
                        $q->where('public_id', $request->input('entity'));
                        $q->orWhere('internal_id', $request->input('entity'));
                    });
                });
            }

            if ($request->has('entity_status')) {
                $query->whereHas('payload.entities.trackingNumber.status', function ($q) use ($request) {
                    if ($request->isArray('entity_status')) {
                        $q->whereIn('code', $request->input('entity_status'));
                    } else {
                        $q->where('code', $request->input('entity_status'));
                    }
                });
            }

            if ($request->filled('on')) {
                $on = Carbon::parse($request->input('on'));

                $query->where(function ($q) use ($on) {
                    $q->whereDate('created_at', $on);
                    $q->orWhereDate('scheduled_at', $on);
                });
            }

            if ($request->boolean('pod_required')) {
                $query->where('pod_required', 1);
            }

            if ($request->boolean('dispatched')) {
                $query->where('dispatched', 1);
            }

            if ($request->has('nearby')) {
                $nearby           = $request->input('nearby');
                $distance         = 6000; // default in meters
                $company          = Company::currentSession();
                $addedNearbyQuery = false;

                if ($company) {
                    $distance = $company->getOption('fleetops.adhoc_distance', 6000);
                }

                // if wants to find nearby place or coordinates
                if (Utils::isCoordinates($nearby)) {
                    $location = Utils::getPointFromMixed($nearby);

                    $query->whereHas('payload', function ($q) use ($location, $distance) {
                        $q->whereHas('pickup', function ($q) use ($location, $distance) {
                            $q->whereNotNull('location')->whereRaw('
                                ST_Y(location) BETWEEN -90 AND 90
                                AND ST_X(location) BETWEEN -180 AND 180
                                AND NOT (ST_X(location) = 0 AND ST_Y(location) = 0)
                            ');
                            $q->distanceSphere('location', $location, $distance);
                            $q->distanceSphereValue('location', $location);
                        })->orWhereHas('waypoints', function ($q) use ($location, $distance) {
                            $q->whereNotNull('location')->whereRaw('
                                ST_Y(location) BETWEEN -90 AND 90
                                AND ST_X(location) BETWEEN -180 AND 180
                                AND NOT (ST_X(location) = 0 AND ST_Y(location) = 0)
                            ');
                            $q->distanceSphere('location', $location, $distance);
                            $q->distanceSphereValue('location', $location);
                        });
                    });

                    // Update so additional nearby queries are not added
                    $addedNearbyQuery = true;
                }

                // request wants to find orders nearby a driver ?
                //
                // Unreachable in full: `Utils::isCoordinates()` resolves a
                // `driver_*` public id to that driver's location, so the
                // coordinates branch above consumes every driver that has one.
                // What reaches here is a driver with no stored location, and the
                // distance query below then raises on the null point rather than
                // completing — see the "without a stored location" case in
                // OrderControllerNearbyFiltersTest.
                // @codeCoverageIgnoreStart
                if ($addedNearbyQuery === false && is_string($nearby) && Str::startsWith($nearby, 'driver_')) {
                    $driver = Driver::where('public_id', $nearby)->first();

                    if ($driver) {
                        $query->whereHas('payload', function ($q) use ($driver, $distance) {
                            $q->whereHas('pickup', function ($q) use ($driver, $distance) {
                                $q->whereNotNull('location')->whereRaw('
                                    ST_Y(location) BETWEEN -90 AND 90
                                    AND ST_X(location) BETWEEN -180 AND 180
                                    AND NOT (ST_X(location) = 0 AND ST_Y(location) = 0)
                                ');
                                $q->distanceSphere('location', $driver->location, $distance);
                                $q->distanceSphereValue('location', $driver->location);
                            })->orWhereHas('waypoints', function ($q) use ($driver, $distance) {
                                $q->whereNotNull('location')->whereRaw('
                                    ST_Y(location) BETWEEN -90 AND 90
                                    AND ST_X(location) BETWEEN -180 AND 180
                                    AND NOT (ST_X(location) = 0 AND ST_Y(location) = 0)
                                ');
                                $q->distanceSphere('location', $driver->location, $distance);
                                $q->distanceSphereValue('location', $driver->location);
                            });
                        });

                        // Update so additional nearby queries are not added
                        $addedNearbyQuery = true;
                    }
                }
                // @codeCoverageIgnoreEnd

                // if is a string like address string
                if ($addedNearbyQuery === false && is_string($nearby)) {
                    $nearby = Place::createFromMixed($nearby, [], false);

                    if ($nearby instanceof Place) {
                        $query->whereHas('payload', function ($q) use ($nearby, $distance) {
                            $q->whereHas('pickup', function ($q) use ($nearby, $distance) {
                                $q->whereNotNull('location')->whereRaw('
                ST_Y(location) BETWEEN -90 AND 90
                AND ST_X(location) BETWEEN -180 AND 180
                AND NOT (ST_X(location) = 0 AND ST_Y(location) = 0)
            ');
                                $q->distanceSphere('location', $nearby->location, $distance);
                                $q->distanceSphereValue('location', $nearby->location);
                            })->orWhereHas('waypoints', function ($q) use ($nearby, $distance) {
                                $q->whereNotNull('location')->whereRaw('
                ST_Y(location) BETWEEN -90 AND 90
                AND ST_X(location) BETWEEN -180 AND 180
                AND NOT (ST_X(location) = 0 AND ST_Y(location) = 0)
            ');
                                $q->distanceSphere('location', $nearby->location, $distance);
                                $q->distanceSphereValue('location', $nearby->location);
                            });
                        });

                        // Update so additional nearby queries are not added
                        $addedNearbyQuery = true;
                    }
                }
            }
        }, (bool) $offerDriver);

        if ($offerDriver) {
            AdhocOfferListing::attach($results, $offerDriver);
        }

        return OrderResource::collection($results);
    }

    /**
     * Finds a single Fleetbase Order resources.
     *
     * @return \Fleetbase\Http\Resources\OrderCollection
     */
    public function find($id, Request $request)
    {
        // find for the order
        try {
            $order = $this->findOrder($id, ['trackingNumber', 'trackingStatuses', 'driverAssigned', 'vehicleAssigned', 'purchaseRate.serviceQuote.items', 'customer', 'facilitator']);
        } catch (ModelNotFoundException $exception) {
            return $this->jsonResponse(
                [
                    'error' => 'Order resource not found.',
                ],
                404
            );
        }

        // response the order resource
        return $this->orderResource($order);
    }

    /**
     * Deletes a Fleetbase Order resources.
     *
     * @return \Fleetbase\Http\Resources\OrderCollection
     */
    public function delete($id, Request $request)
    {
        // find for the driver
        try {
            $order = $this->findOrder($id);
        } catch (ModelNotFoundException $exception) {
            return $this->jsonResponse(
                [
                    'error' => 'Order resource not found.',
                ],
                404
            );
        }

        // delete the order
        $order->delete();

        // response the order resource
        return $this->deletedOrderResource($order);
    }

    /**
     * Returns current distance and time matrix for an order.
     *
     * @return \Illuminate\Http\Response $response
     */
    public function getDistanceMatrix(string $id)
    {
        // find the order
        try {
            $order = $this->findOrder($id);
        } catch (ModelNotFoundException $exception) {
            return $this->jsonResponse(
                [
                    'error' => 'Order resource not found.',
                ],
                404
            );
        }

        $order->load(['payload', 'payload.waypoints', 'payload.pickup', 'payload.dropoff']);

        $origin      = $order->payload->pickup ?? $order->payload->waypoints->first();
        $destination = $order->payload->dropoff ?? $order->payload->waypoints->firstWhere('current_waypoint_uuid', $order->current_waypoint_uuid);

        $matrix = $this->drivingDistanceAndTime($origin, $destination);

        $order->update(['distance' => $matrix->distance, 'time' => $matrix->time]);

        // response distance and time matrix
        return $this->jsonResponse($matrix);
    }

    /**
     * Dispatches an order.
     *
     * @return \Fleetbase\Http\Resources\v1\Order
     */
    public function dispatchOrder(string $id)
    {
        try {
            $order = $this->findOrder($id, ['trackingNumber', 'trackingStatuses', 'driverAssigned', 'vehicleAssigned', 'purchaseRate.serviceQuote.items', 'customer', 'facilitator']);
        } catch (ModelNotFoundException $exception) {
            return $this->jsonResponse(
                [
                    'error' => 'Order resource not found.',
                ],
                404
            );
        }

        // Dispatch is the console's to do, unless the organization lets its drivers dispatch from the app.
        if ($this->driverMayNotDispatch($order->company_uuid)) {
            return response()->apiError(static::DRIVER_DISPATCH_REFUSAL, 403);
        }

        if (!$order->hasDriverAssigned && !$order->adhoc) {
            return $this->apiError('No driver assigned to dispatch!');
        }

        if ($order->dispatched) {
            return $this->apiError('Order has already been dispatched!');
        }

        if ($order->currentConfig()?->allowsDispatch() === false) {
            return $this->apiError('Orders of this type are not dispatched.');
        }

        $order->dispatch();
        $order->insertDispatchActivity();

        return $this->orderResource($order);
    }

    /**
     * Schedules an order using date and time.
     *
     * @param ScheduleOrderRequest
     *
     * @return \Fleetbase\Http\Resources\v1\Order
     */
    public function scheduleOrder(string $id, ScheduleOrderRequest $request)
    {
        $dateInput = $request->input('date');
        $timeInput = $request->input('time');

        // get the default tz
        $defaultTz     = $this->defaultCompanyTimezone();
        $timezoneInput = $request->input('timezone', $defaultTz);

        try {
            $order = $this->findOrder($id);
        } catch (ModelNotFoundException $exception) {
            return $this->jsonResponse(
                [
                    'error' => 'Order resource not found.',
                ],
                404
            );
        }

        // Parse date and time
        $date = Carbon::parse($dateInput);
        if ($timeInput) {
            $time = Carbon::parse($timeInput);
            // Combine date and time
            $date->setTime($time->hour, $time->minute, $time->second);
        }

        // Set the timezone
        $date->shiftTimezone($timezoneInput);

        // Update order with new date and time
        $order->scheduled_at = $date;
        $order->save();

        return $this->orderResource($order);
    }

    /**
     * Request to start order, this assumes order is dispatched.
     * Unless there is a param to skip dispatch throw a order not dispatched error.
     *
     * @return \Fleetbase\Http\Resources\v1\Order
     */
    public function startOrder(string $id, Request $request)
    {
        try {
            $order = $this->findOrder($id);
        } catch (ModelNotFoundException $exception) {
            return $this->jsonResponse(['error' => 'Order resource not found.'], 404);
        }

        if (!$order->adhoc) {
            return $this->startResolvedOrder($order->loadMissing(['payload.waypoints', 'driverAssigned']), $request);
        }

        try {
            return $order->getConnection()->transaction(function () use ($order, $request) {
                // Reload under the lock before invoking the strategy. A claim and the
                // ensuing start must see the same order state and either both commit or both roll back.
                $lockedOrder = $order->newQuery()->whereKey($order->getKey())
                    ->where('company_uuid', $order->company_uuid)
                    ->with(['payload.waypoints', 'driverAssigned'])
                    ->lockForUpdate()->first();
                if (!$lockedOrder) {
                    return $this->jsonResponse(['error' => 'Order resource not found.'], 404);
                }

                $response = $this->startResolvedOrder($lockedOrder, $request);
                if ($response instanceof Response && !$response->isSuccessful()) {
                    throw new HttpResponseException($response);
                }

                return $response;
            });
        } catch (HttpResponseException $exception) {
            return $exception->getResponse();
        }
    }

    protected function startResolvedOrder(Order $order, Request $request)
    {
        $skipDispatch      = $request->or(['skip_dispatch', 'skipDispatch'], false);
        $assignAdhocDriver = $request->input('assign');

        if ($order->started) {
            return response()->apiError('Order has already started.');
        }

        if ($order->status === 'canceled') {
            return response()->apiError('This order was canceled.', 409);
        }

        // Starting an order that was never dispatched, by skipping dispatch, is dispatching it in all
        // but name: a driver's own token may only do it where the organization lets drivers dispatch.
        // An order type that is never dispatched is started as before.
        if ($skipDispatch && $order->isNotDispatched && $this->driverMayNotDispatch($order->company_uuid) && $order->config()?->allowsDispatch() !== false) {
            return response()->apiError(static::DRIVER_DISPATCH_REFUSAL, 403);
        }

        // An adhoc order goes to the first driver who claims it; everyone after is refused.
        if ($order->adhoc && $assignAdhocDriver && Str::startsWith($assignAdhocDriver, 'driver_')) {
            $refusal = $this->claimAdhocOrder($order, $assignAdhocDriver);
            if ($refusal) {
                return $refusal;
            }
        }

        /** @var \Fleetbase\Models\Driver */
        $driver = $this->findDriverByUuid($order->driver_assigned_uuid);

        /** @var \Fleetbase\Models\Payload */
        $payload = $this->findPayloadByUuid($order->payload_uuid);

        if ($order->adhoc && !$driver) {
            return response()->apiError('You must send driver to accept adhoc order.');
        }

        if (!$driver) {
            return response()->apiError('No driver assigned to order.');
        }

        // Get the order config
        $orderConfig = $order->config();

        // Get the order started activity
        $activity = $orderConfig->getStartedActivity();

        // Order is not dispatched if next activity code is dispatch or order is not flagged as dispatched
        $isNotDispatched = $order->isNotDispatched;

        // If order is not dispatched yet $activity->is('dispatched') || $order->dispatched === true
        // and not skipping throw order not dispatched error
        if ($isNotDispatched && !$skipDispatch) {
            return response()->apiError('Order has not been dispatched yet and cannot be started.');
        }

        // set order to started
        $order->started    = true;
        $order->started_at = now();
        $order->save();

        // trigger start event
        try {
            event(new OrderStarted($order));
        } catch (\Exception $e) {
            Log::debug('Unable to complete order started event', ['error' => $e->getMessage(), 'order' => $order]);
        }

        // set order as drivers current order
        $driver->current_job_uuid = $order->uuid;
        $driver->save();

        // set first service stop destination for multi-stop routes
        if ($this->payloadUsesServiceStopActivity($payload)) {
            $this->ensurePayloadCurrentServiceStop($payload);
        }
        $order->setRelation('payload', $payload);

        // update order activity
        $updateActivityRequest = new Request(['activity' => $activity->serialize()]);

        // update activity
        return $this->updateActivity($order, $updateActivityRequest);
    }

    /**
     * Claim an adhoc order for a driver of its company who is online. The claim is one
     * conditional update, so of two drivers accepting at once only one gets the order. Returns
     * the refusal, or null once the driver holds the order.
     */
    protected function claimAdhocOrder(Order $order, string $driverId): mixed
    {
        $driver = $this->findAdhocDriver($driverId);
        if (!$driver || !$this->driverServesCompany($driver, $order->company_uuid)) {
            return response()->apiError('Driver not found.', 404);
        }

        // A driver signed in to the app may only accept for themselves.
        $signedIn = $this->signedInDriver($order->company_uuid);
        if ($signedIn && $signedIn->uuid !== $driver->uuid) {
            return response()->apiError('You can only accept orders for yourself.', 403);
        }

        if ($order->driver_assigned_uuid === $driver->uuid) {
            return null;
        }

        if ($order->driver_assigned_uuid !== null) {
            return response()->apiError('This order was taken by another driver.', 409);
        }

        if (!$driver->online) {
            return response()->apiError('Go online to accept orders.', 422);
        }

        // The order's dispatch strategy decides who may accept it, for example only the driver
        // with the open offer.
        if (!AdhocDispatch::for($order)->accept($order, $driver)) {
            return response()->apiError('This order is no longer offered to you.', 409);
        }

        $claimed = $order->newQueryWithoutScopes()
            ->where('uuid', $order->uuid)
            ->whereNull('driver_assigned_uuid')
            ->where('status', '!=', 'canceled')
            ->where(fn ($query) => $query->whereNull('started')->orWhere('started', 0))
            ->update(['driver_assigned_uuid' => $driver->uuid]);

        if (!$claimed) {
            return response()->apiError('This order was taken by another driver.', 409);
        }

        // The claim saved the driver directly; assigning again runs the order observer for it.
        $order->driver_assigned_uuid = null;
        $order->assignDriver($driver, true);

        // Everyone else's offer is withdrawn.
        OrderOffers::claimed($order, $driver);

        return null;
    }

    /**
     * Turn down an adhoc order. It isn't offered to the driver again, and with one-at-a-time
     * offers it goes to the next driver.
     */
    public function declineOrder(string $id, Request $request)
    {
        try {
            $order = $this->findOrder($id);
        } catch (ModelNotFoundException $exception) {
            return response()->apiError('Order resource not found.', 404);
        }

        $driver = $this->signedInDriver($order->company_uuid);
        $named  = $request->input('driver');
        if (!$driver && is_string($named) && Str::startsWith($named, 'driver_')) {
            $driver = $this->findAdhocDriver($named);
            $driver = $driver && $this->driverServesCompany($driver, $order->company_uuid) ? $driver : null;
        }
        if (!$driver) {
            return response()->apiError('Driver not found.', 404);
        }

        if (!$order->adhoc || $order->driver_assigned_uuid || !AdhocDispatch::for($order)->decline($order, $driver)) {
            return response()->apiError('This order is not offered to you.', 409);
        }

        return response()->json(['status' => 'declined', 'order' => $order->public_id]);
    }

    /**
     * The driver whose surroundings are asked for with `nearby=driver_…`, if they belong to this company.
     */
    protected function nearbyDriverUuid(Request $request): ?string
    {
        $nearby = $request->input('nearby');
        if (!is_string($nearby) || !Str::startsWith($nearby, 'driver_')) {
            return null;
        }

        return Driver::withoutGlobalScopes()->where('public_id', $nearby)->where('company_uuid', session('company'))->whereNull('deleted_at')->value('uuid');
    }

    protected function findAdhocDriver(string $publicId): ?Driver
    {
        return Driver::withoutGlobalScopes()->where('public_id', $publicId)->whereNull('deleted_at')->first();
    }

    /**
     * Whether the driver works for the company, directly or through their user.
     */
    protected function driverServesCompany(Driver $driver, ?string $companyUuid): bool
    {
        if ($driver->company_uuid === $companyUuid) {
            return true;
        }

        return $driver->user_uuid && User::where('uuid', $driver->user_uuid)->value('company_uuid') === $companyUuid;
    }

    /**
     * The driver profile of the user whose token signed this request, if they drive for the company.
     */
    protected function signedInDriver(?string $companyUuid): ?Driver
    {
        // An organization's API key acts as the user who created it, who is no driver signing in.
        $userUuid = DriverToken::isPersonToken() ? session('user') : null;
        if (!$userUuid) {
            return null;
        }

        return Driver::withoutGlobalScopes()->where('user_uuid', $userUuid)->where('company_uuid', $companyUuid)->whereNull('deleted_at')->first();
    }

    /**
     * What a driver is told when they try to dispatch an order and their organization keeps
     * dispatch in the console.
     */
    public const DRIVER_DISPATCH_REFUSAL = 'This order has not been dispatched yet. Orders are dispatched from the console.';

    /**
     * Whether this request may not dispatch an order: it is signed with a driver's own token
     * (the Navigator app) and the organization has not turned on "drivers can dispatch"
     * (FleetOps → Settings → Navigator App). API keys and the console are never refused here.
     */
    protected function driverMayNotDispatch(?string $companyUuid = null): bool
    {
        if (!DriverToken::isPersonToken()) {
            return false;
        }

        return !NavigatorSettings::allowsDriverDispatch($companyUuid ?: session('company'));
    }

    /**
     * Update an order activity.
     *
     * @return \Fleetbase\Http\Resources\v1\Order
     */
    public function updateActivity($id, Request $request)
    {
        $skipDispatch = $request->or(['skip_dispatch', 'skipDispatch'], false);
        $proof        = $request->input('proof', null);
        // The inspection the driver filed for a step that needs one: a submission id.
        $inspection   = $request->input('inspection', null);
        $order        = null;

        // if instance of order is passed directly to this method
        if ($id instanceof Order) {
            /** @var Order $order */
            $order = $id;
        }

        // if string $id
        if (!$order) {
            try {
                $order = $this->findOrder($id, [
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
            } catch (ModelNotFoundException $exception) {
                return response()->apiError('Order resource not found.', 404);
            }
        }

        // if no order found
        //
        // Unreachable: findOrder() above is typed `: Order`, so it either returns
        // an order or throws — it never yields null. This is independent of the
        // upstream findByIdOrFail defect and stays unreachable after that is
        // fixed; the catch above is what becomes live then, not this guard.
        // @codeCoverageIgnoreStart
        if (!$order) {
            return response()->apiError('Order resource not found.', 404);
        }
        // @codeCoverageIgnoreEnd

        // Read before the order is flagged as started below: whether a driver, who may not dispatch,
        // is moving on an order that still waits for dispatch.
        $driverMayNotDispatch    = $this->driverMayNotDispatch($order->company_uuid);
        $driverAwaitingDispatch  = $driverMayNotDispatch && $order->isAwaitingDispatch();

        // if order is still status of `created` trigger started flag
        if ($order->status === 'created') {
            $order->started    = true;
            $order->started_at = now();
        }

        // if order is already completed
        if ($order->status === 'completed') {
            return response()->apiError('Order is already completed.');
        }

        // Get the order config
        $orderConfig = $order->config();
        $activity    = $request->inputArray('activity');
        if (!Utils::isActivity($activity)) {
            $activity = new Activity($activity, $order->getConfigFlow());
        }

        // A failed delivery's parcel handed in at the depot, as the step after `returning`: the same
        // as POST orders/{id}/returned, so the attempt is closed with the order.
        if ($order->status === 'returning' && $activity->is('returned')) {
            $attempt = \Illuminate\Support\Facades\DB::transaction(fn () => \Fleetbase\FleetOps\Support\DeliveryAttempts::make()->returned($order, $request->only(['latitude', 'longitude'])));
            if ($attempt) {
                return $this->orderResource($order->refresh());
            }
        }

        // A driver's own token neither dispatches an order nor steps past dispatch on one that
        // still waits for it, unless the organization lets drivers dispatch. An order type that is
        // never dispatched moves on as before.
        if ($driverMayNotDispatch && ($activity->is('dispatched') || ($driverAwaitingDispatch && $orderConfig?->allowsDispatch() !== false))) {
            return response()->apiError(static::DRIVER_DISPATCH_REFUSAL, 403, ['code' => 'order_not_dispatched']);
        }

        // The order's config decides whether the update is allowed: a finished order, a step the
        // config's strict transitions don't permit, dispatch on a config that turns it off, or a
        // step that needs an inspection or proof of delivery without it. With strict transitions the
        // server's activity definition replaces the one sent.
        if ($orderConfig && !($activity->is('dispatched') && $skipDispatch)) {
            [$activity, $refusal] = $orderConfig->authorizeTransition($order, $activity, $proof, inspection: $inspection);
            if ($refusal) {
                return response()->apiError($refusal, 422);
            }
        }

        // if we're going to skip the dispatch get the next activity status and flow and continue
        if (Utils::isActivity($activity) && $activity->is('dispatched') && $skipDispatch) {
            $activity = $orderConfig->getStartedActivity();
        }

        // handle pickup/dropoff order activity update as normal
        if (Utils::isActivity($activity) && $activity->is('dispatched')) {
            // make sure driver is assigned if not trigger failed dispatch
            if (!$order->hasDriverAssigned && !$order->adhoc) {
                event(new OrderDispatchFailed($order, 'No driver assigned for order to dispatch to.'));

                return response()->apiError('No driver assigned for order to dispatch to.');
            }

            $order->dispatch();

            return $this->orderResource($order);
        }

        /** @var \Fleetbase\LaravelMysqlSpatial\Types\Point */
        $location = $order->getLastLocation();

        $usesServiceStopActivity = $this->payloadUsesServiceStopActivity($order->payload);
        $isLifecycleActivity     = Utils::isActivity($activity) && in_array($activity->code, ['created', 'dispatched', 'started'], true);

        // Classic pickup/dropoff orders and static lifecycle statuses update the order.
        if (!$usesServiceStopActivity || $isLifecycleActivity) {
            // Update order activity
            $order->updateActivity($activity, $proof);

            if (!$usesServiceStopActivity) {
                foreach ($order->payload->entities as $entity) {
                    $entity->insertActivity($activity, $location, $proof);
                }
            }

            if ($usesServiceStopActivity && $activity->is('started')) {
                $this->ensurePayloadCurrentServiceStop($order->payload);
            }

            // Handle order completion
            if (Utils::isActivity($activity) && $activity->completesOrder()) {
                $order->driverAssigned?->unassignCurrentJob();
                $order->complete($this->resolveProof($proof));
            }

            return $this->orderResource($order->refresh());
        }

        if (!$order->started && in_array($order->status, ['created', 'dispatched'], true)) {
            return response()->apiError('Order must be started before waypoint activity can be updated.', 422);
        }

        $currentStop               = $this->ensurePayloadCurrentServiceStop($order->payload);
        $isCompletingCurrentStop   = Utils::isActivity($activity) && $activity->complete();

        $this->updateCurrentServiceStopActivity($order, $activity, $location, $proof);

        if (Utils::isActivity($activity) && $activity->is('canceled')) {
            $order->driverAssigned?->unassignCurrentJob();
            $order->cancel();

            return $this->orderResource($order->refresh());
        }

        if (Utils::isActivity($activity) && $activity->completesOrder()) {
            $nextStop = $isCompletingCurrentStop ? $this->advanceCurrentServiceStopDestination($order, $order->payload) : null;

            if (!$nextStop || !$currentStop) {
                $order->driverAssigned?->unassignCurrentJob();
                $order->complete($this->resolveProof($proof));
            }
        }

        return $this->orderResource($order->refresh());
    }

    /**
     * Retrieve the next activity for the order flow.
     *
     * @return \Illuminate\Http\Response
     */
    public function getNextActivity(string $id, Request $request)
    {
        $waypointId = $request->input('waypoint');

        try {
            $order = $this->findOrder($id, [
                'payload.pickup',
                'payload.dropoff',
                'payload.return',
                'payload.waypoints',
                'payload.waypointMarkers.place',
                'payload.waypointMarkers.trackingNumber.status',
            ]);
        } catch (ModelNotFoundException $exception) {
            return response()->json(
                [
                    'error' => 'Order resource not found.',
                ],
                404
            );
        }

        $canUpdateServiceStopActivity = $this->payloadUsesServiceStopActivity($order->payload)
            && ($order->started || $order->started_at || !in_array($order->status, ['created', 'dispatched'], true));
        $stop = null;
        if ($canUpdateServiceStopActivity) {
            $stop = $waypointId
                ? $this->resolveServiceStopFromKey($order->payload, $waypointId)
                : $this->payloadCurrentServiceStop($order->payload);
        }

        $orderConfig = $order->ensureOrderConfig();
        if (!$orderConfig) {
            return response()->apiError('No order config found for order.');
        }
        $activities = $stop ? $this->nextActivitiesForServiceStop($order, $order->payload, $stop) : $orderConfig->nextActivity();
        // The stop these steps are for, on an order with several: the app names it and shows its own status.
        $stopSummary = $stop ? $this->serviceStopSummary($order->payload, $stop) : null;

        // Dispatch is not a driver's step unless the organization lets drivers dispatch: it is not
        // offered, and an order still waiting for dispatch has no step for the driver at all.
        if ($this->driverMayNotDispatch($order->company_uuid)) {
            $activities = $order->isAwaitingDispatch() && $orderConfig->allowsDispatch()
                ? collect()
                : $activities->reject(fn ($activity) => $activity->is('dispatched'))->values();
        }

        // If activity is to complete order add proof of delivery properties if required
        // This is a temporary fix until activity is updated to handle POD on it's own
        $activities = $activities->map(function ($activity) use ($order, $orderConfig, $stopSummary) {
            if ($stopSummary) {
                $activity->set('_stop', $stopSummary);
            }
            if ($activity->completesOrder() && $order->pod_required) {
                $activity->set('require_pod', true);
                $activity->set('pod_method', $order->pod_method);
            }

            // A step that needs an inspection says which form, by public id and name, so the app
            // can open it. The config's own definition is what the update will be checked against.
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

        return response()->json($activities);
    }

    /**
     * Confirms and completes an order.
     *
     * @return \Fleetbase\Http\Resources\v1\Order
     */
    public function completeOrder(string $id)
    {
        try {
            $order = $this->findOrder($id);
        } catch (ModelNotFoundException $exception) {
            return $this->jsonResponse(
                [
                    'error' => 'Order resource not found.',
                ],
                404
            );
        }

        // An order still waiting for dispatch is not completed from the app (its waypoints cannot be either).
        if ($order->isAwaitingDispatch() && $order->config()?->allowsDispatch() !== false) {
            return response()->apiError('This order has not been dispatched yet.', 409, ['code' => 'order_not_dispatched']);
        }

        // confirm every waypoint is completed
        $isCompleted = $order->payload->waypointMarkers->every(function ($waypoint) {
            return $waypoint->status_code === 'COMPLETED';
        });

        // if not completed respond with error
        if (!$isCompleted) {
            return response()->apiError('Not all waypoints completed for order.');
        }

        $activity = $order->config()->getCompletedActivity();
        if ($order->driverAssigned) {
            // unset from driver current job
            $order->driverAssigned->unassignCurrentOrder();
        }

        /** @var \Fleetbase\LaravelMysqlSpatial\Types\Point */
        $location = $order->getLastLocation();
        $order->setStatus($activity->code);
        $order->insertActivity($activity, $location);
        $order->notifyCompleted();

        return $this->orderResource($order);
    }

    /**
     * Updates a order to canceled and updates order activity.
     *
     * @return \Fleetbase\Http\Resources\v1\Order
     */
    public function cancelOrder(string $id, ?Request $request = null)
    {
        // Laravel does not inject a class-typed parameter that has a default, so the
        // current request is read here; the default keeps cancelOrder($id) callable.
        $request = $request ?? request();

        try {
            $order = $this->findOrder($id);
        } catch (ModelNotFoundException $exception) {
            return $this->jsonResponse(
                [
                    'error' => 'Order resource not found.',
                ],
                404
            );
        }

        // the reason becomes the canceled status details and is sent with the canceled notifications
        $reason = $this->reasonFromRequest($request);
        if ($reason !== null) {
            $order->cancelWithReason($reason);
        } else {
            $order->cancel();
        }

        return $this->orderResource($order);
    }

    /**
     * The free-text `reason` sent with a cancel, trimmed to 1000 characters.
     */
    protected function reasonFromRequest(Request $request): ?string
    {
        $reason = $request->input('reason');
        if (!is_string($reason) || trim($reason) === '') {
            return null;
        }

        return Str::limit(trim($reason), 1000, '');
    }

    /**
     * Mark a specific place (waypoint, pickup, or drop-off) as the current
     * destination for an order payload.
     *
     * @return \Fleetbase\Http\Resources\v1\Order
     */
    public function setDestination(string $id, string $placeId)
    {
        try {
            $order = $this->findOrder($id, [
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
        } catch (ModelNotFoundException $exception) {
            return response()->apiError('Order resource not found.', 404);
        }

        // Get the order payload
        $payload = $order->payload;

        $stop = $this->resolveServiceStopFromKey($payload, $placeId);
        if (!$stop) {
            return response()->apiError('Place resource is not a valid destination.', 422);
        }

        // Persist destination choice
        $this->setPayloadCurrentServiceStop($payload, $stop);

        return $this->orderResource($order->refresh());
    }

    /**
     * Sends request for route optimization and re-sorts waypoints.
     *
     * @return \Fleetbase\Http\Resources\v1\Order
     */
    public function optimize(string $id)
    {
        try {
            $order = $this->findOrder($id);
        } catch (ModelNotFoundException $e) {
            return $this->apiError('Order resource not found.', 404);
        }

        // do this code

        return $this->orderResource($order);
    }

    /**
     * Get important tracking data about the order.
     *
     * @return \Illuminate\Http\Response
     */
    public function trackerData(Request $request, string $id)
    {
        set_time_limit(280);

        try {
            $order = $this->findOrder($id);
            $data  = $order->tracker()->toArray($request->only(['provider', 'fallbacks', 'traffic_enabled']));

            return $this->jsonResponse($data);
        } catch (ModelNotFoundException $e) {
            return $this->apiError('Order resource not found.', 404);
        } catch (\Throwable $e) {
            return $this->apiError('An error occured trying to track order.', 404);
        }

        return $this->apiError('An error occured trying to track order.', 404);
    }

    /**
     * Get important ETA data about the order.
     *
     * @return \Illuminate\Http\Response
     */
    public function etaData(Request $request, string $id)
    {
        try {
            $order = $this->findOrder($id);
            $data  = $order->tracker()->eta($request->only(['provider', 'fallbacks', 'traffic_enabled']));

            return $this->jsonResponse($data);
        } catch (ModelNotFoundException $e) {
            return $this->apiError('Order resource not found.', 404);
        } catch (\Throwable $e) {
            return $this->apiError('An error occured trying to track order.', 404);
        }

        return $this->apiError('An error occured trying to track order.', 404);
    }

    /**
     * Verify & Capture QR Code Scan.
     *
     * @return void
     */
    public function captureQrScan(Request $request, string $id, ?string $subjectId = null)
    {
        $code    = $request->input('code');
        $data    = $request->input('data', []);
        $rawData = $request->input('raw_data');
        $type    = $subjectId ? strtok($subjectId, '_') : null;

        if (!$code) {
            return $this->apiError('No QR code data to capture.');
        }

        // Load Order
        try {
            $order = $this->findOrder($id, ['payload.pickup', 'payload.dropoff', 'payload.return', 'payload.waypoints', 'payload.waypointMarkers.place']);
        } catch (ModelNotFoundException $e) {
            return $this->apiError('Order resource not found.', 404);
        }

        // Resolve subject
        $subject = $this->resolveSubject($order, $type, $subjectId);
        if (!$subject) {
            return $this->apiError('Unable to capture QR code data.');
        }

        // An item named as the subject must be one of this order's items: a label from
        // another order proves nothing about this one.
        if ($subject instanceof Entity && (empty($order->payload_uuid) || $subject->payload_uuid !== $order->payload_uuid)) {
            return $this->apiError('Unable to capture QR code data.');
        }

        // A scan sent for the order as a whole is usually the label of one of its items: a
        // driver scans what is on the parcel, and a barcode names no owner the app could put
        // in the url. When the code is not the order's own, the proof belongs to the item
        // (or waypoint) of this order the code names. A code that names nothing on the order
        // is still refused below.
        if (!$subjectId && !TrackingCode::matches($code, $subject)) {
            $subject = $this->scannedSubjectOnOrder($order, $code) ?? $subject;
        }

        // validate: the scan must name this subject, in any code format still in circulation
        if (TrackingCode::matches($code, $subject)) {
            // create verification proof
            $proof = $this->createProof([
                'company_uuid' => session('company'),
                'order_uuid'   => $order->uuid,
                'subject_uuid' => $subject->uuid,
                'subject_type' => Utils::getModelClassName($subject),
                'remarks'      => 'Verified by QR Code Scan',
                'raw_data'     => $rawData,
                'data'         => $data,
            ]);

            return $this->proofResource($proof);
        }

        return $this->apiError('Unable to validate QR code data.');
    }

    /**
     * Validate a QR code.
     *
     * @return void
     */
    public function captureSignature(Request $request, string $id, ?string $subjectId = null)
    {
        $disk         = $request->input('disk', config('filesystems.default'));
        $bucket       = $request->input('bucket', config('filesystems.disks.' . $disk . '.bucket', config('filesystems.disks.s3.bucket')));
        $signature    = $request->input('signature');
        $data         = $request->input('data', []);
        $remarks      = $request->input('remarks', 'Verified by Signature');
        $type         = $subjectId ? strtok($subjectId, '_') : null;

        if (!$signature) {
            return $this->apiError('No signature data to capture.');
        }

        // Load Order
        try {
            $order = $this->findOrder($id);
        } catch (ModelNotFoundException $e) {
            return $this->apiError('Order resource not found.', 404);
        }

        // Resolve subject
        $subject = $this->resolveSubject($order, $type, $subjectId);
        if (!$subject) {
            return $this->apiError('Unable to capture signature data.');
        }

        // create proof instance
        $proof = $this->createProof([
            'company_uuid' => session('company'),
            'order_uuid'   => $order->uuid,
            'subject_uuid' => $subject->uuid,
            'subject_type' => Utils::getModelClassName($subject),
            'remarks'      => $remarks,
            'raw_data'     => $signature,
            'data'         => $data,
        ]);

        // set the signature storage path
        $path = 'uploads/' . session('company') . '/signatures/' . $proof->public_id . '.png';

        // upload signature
        $this->putStorage($disk, $path, base64_decode(str_replace('data:image/png;base64,', '', $signature)));

        // create file record for upload
        $file = $this->createFile([
            'company_uuid'      => session('company'),
            'uploader_uuid'     => session('user'),
            'name'              => basename($path),
            'original_filename' => basename($path),
            'extension'         => 'png',
            'content_type'      => 'image/png',
            'path'              => $path,
            'bucket'            => $bucket,
            'type'              => 'signature',
            'size'              => Utils::getBase64ImageSize($signature),
        ])->setKey($proof);

        // set file to proof
        $proof->file_uuid = $file->uuid;
        $proof->save();

        return $this->proofResource($proof);
    }

    /**
     * Capture one or more photos for an order (as proof) and persist them.
     *
     * This endpoint supports **both**:
     *  - `multipart/form-data` uploads (key: `photos[]`)
     *  - JSON payload with Base64-encoded images (key: `photos`: [string…])
     *
     * It will:
     *  1. Validate that `photos` is a non-empty array of files or strings.
     *  2. Resolve the target Order and optional subject (waypoint/place/entity).
     *  3. Loop through each upload or blob, create a Proof record, decode/store the image,
     *     then create a File record and link it to the Proof.
     *
     * @param string      $id        UUID or primary key of the Order
     * @param string|null $subjectId Optional “subject” identifier (e.g. waypoint_publicId)
     *
     * @return \Fleetbase\FleetOps\Http\Resources\ProofResource
     *
     * @throws ValidationException
     * @throws ModelNotFoundException
     */
    public function capturePhoto(Request $request, string $id, ?string $subjectId = null)
    {
        // Validate incoming payload
        try {
            $request->validate([
                'photos'   => 'required|array|min:1',
                'photos.*' => [
                    function ($attribute, $value, $fail) {
                        // 1) If it’s a file, ensure it’s an image ≤ 10 MB
                        if ($value instanceof UploadedFile) {
                            if (!$value->isValid()
                                || !in_array($value->extension(), ['jpg', 'jpeg', 'png', 'gif'])
                                || $value->getSize() > 10 * 1024 * 1024
                            ) {
                                $fail("{$attribute} must be a valid image file ≤ 10 MB.");
                            }

                            return;
                        }

                        // 2) Otherwise it must be a valid Base64 string
                        if (is_string($value)) {
                            // strict decode check
                            if (base64_decode($value, true) === false) {
                                $fail("{$attribute} is not a valid Base64 string.");
                            }

                            return;
                        }

                        // 3) Anything else is invalid
                        $fail("{$attribute} must be an image file or a Base64 string.");
                    },
                ],
                'remarks'  => 'sometimes|string|max:255',
                'data'     => 'sometimes|array',
            ]);
        } catch (ValidationException $e) {
            $errorMessage = collect($e->errors())->flatten()->first();

            return $this->apiError($errorMessage, 422);
        }

        // Determine storage disk & bucket
        $disk        = $request->input('disk', config('filesystems.default'));
        $bucket      = $request->input(
            "filesystems.disks.{$disk}.bucket",
            config('filesystems.disks.s3.bucket')
        );

        // Collect uploads & Base64 strings
        /** @var UploadedFile[] $rawInputs */
        $rawInputs   = $request->file('photos', []);
        /** @var string[] $base64Inputs */
        $base64Inputs = array_filter(
            $request->input('photos', []),
            function ($value) {
                // must be a string AND strictly decodable as Base64
                return is_string($value) && base64_decode($value, true) !== false;
            }
        );

        $remarks     = $request->input('remarks', 'Verified by Photo');
        $data        = $request->input('data', []);
        $type        = $subjectId ? strtok($subjectId, '_') : null;

        // Normalize into one array
        $incoming = array_merge($rawInputs, $base64Inputs);

        // Defensive only: the validate() above already requires `photos` to be a
        // non-empty array whose every element is an upload or a decodable base64
        // string, and each of those survives the filter, so this cannot be empty.
        // Kept in case those rules are relaxed.
        // @codeCoverageIgnoreStart
        if (empty($incoming)) {
            return $this->apiError('No photo data to capture.');
        }
        // @codeCoverageIgnoreEnd

        // Load Order
        try {
            $order = $this->findOrder($id, ['payload.pickup', 'payload.dropoff', 'payload.return', 'payload.waypoints', 'payload.waypointMarkers.place']);
        } catch (ModelNotFoundException $e) {
            return $this->apiError('Order resource not found.', 404);
        }

        // Resolve subject
        $subject = $this->resolveSubject($order, $type, $subjectId);
        if (!$subject) {
            return $this->apiError('Unable to capture photo as proof.');
        }

        // 5) Loop through each item, create Proof + File
        foreach ($incoming as $item) {
            $proof = $this->createProof([
                'company_uuid' => session('company'),
                'order_uuid'   => $order->uuid,
                'subject_uuid' => $subject->uuid,
                'subject_type' => Utils::getModelClassName($subject),
                'remarks'      => $remarks,
                'raw_data'     => $item instanceof UploadedFile ? null : $item,
                'data'         => $data,
            ]);

            $file = $this->storeProofPhoto(
                proof: $proof,
                photo: $item,
                disk: $disk,
                bucket: $bucket
            );

            $proof->update(['file_uuid' => $file->uuid]);
        }

        // Return the last Proof resource created
        return $this->proofResource($proof);
    }

    /**
     * Decode and store a single proof image, then create its File record.
     *
     * @param UploadedFile|string $photo  UploadedFile instance or Base64 string
     * @param string              $disk   Filesystem disk name
     * @param string              $bucket Storage bucket/key prefix
     *
     * @return \Feetbase\Models\File
     */
    protected function storeProofPhoto(Proof $proof, UploadedFile|string $photo, string $disk, string $bucket): File
    {
        $isFile      = $photo instanceof UploadedFile;
        $contents    = $isFile
            ? file_get_contents($photo->getRealPath())
            : base64_decode($photo);
        $extension   = $isFile
            ? $photo->getClientOriginalExtension()
            : 'png';
        $contentType = $isFile
            ? $photo->getClientMimeType()
            : 'image/png';

        $company = session('company');
        $path    = "uploads/{$company}/photos/{$proof->public_id}.{$extension}";

        $this->putStorage($disk, $path, $contents);

        return $this->createFile([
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
     * Resolve the “subject” model based on type and public ID.
     *
     * Supported types:
     *  - null        → the Order itself
     *  - 'place', 'waypoint' → a Waypoint matching payload_uuid & public_id
     *  - 'entity'    → an Entity by public_id
     *  - 'order' or any other → the Order
     *
     * @param string|null $type      Type prefix extracted from subjectId
     * @param string|null $subjectId Full public_id of the subject
     *
     * @return Order|Waypoint|Entity|null
     */
    protected function resolveSubject(Order $order, ?string $type, ?string $subjectId)
    {
        if (!$type) {
            return $order;
        }

        if (in_array($type, ['place', 'waypoint'], true)) {
            $stop = $this->resolveServiceStopFromKey($order->payload, $subjectId);
            if ($stop) {
                return ($stop['waypoint'] ?? null) instanceof Waypoint ? $stop['waypoint'] : ($stop['place'] ?? $order);
            }
        }

        return match ($type) {
            'place', 'waypoint' => Waypoint::withoutGlobalScopes()
                ->where('payload_uuid', $order->payload_uuid)
                ->where(fn ($q) => $q
                    ->whereHas('place', fn ($q) => $q->where('public_id', $subjectId))
                    ->orWhere('public_id', $subjectId)
                )
                ->first(),

            'entity' => Entity::withoutGlobalScopes()
                ->where('public_id', $subjectId)
                ->first(),

            default => $order,
        };
    }

    /**
     * The item or waypoint of this order that a scanned code names, if any. Only the
     * order's own payload is searched, so a label from another order matches nothing.
     */
    protected function scannedSubjectOnOrder(Order $order, $code): Entity|Waypoint|null
    {
        if (!is_string($code) || empty($order->payload_uuid)) {
            return null;
        }

        $entities = Entity::withoutGlobalScopes()->where('payload_uuid', $order->payload_uuid)->whereNull('deleted_at')->with('trackingNumber')->get();
        foreach ($entities as $entity) {
            if (TrackingCode::matches($code, $entity)) {
                return $entity;
            }
        }

        $waypoints = Waypoint::withoutGlobalScopes()->where('payload_uuid', $order->payload_uuid)->whereNull('deleted_at')->with('trackingNumber')->get();
        foreach ($waypoints as $waypoint) {
            if (TrackingCode::matches($code, $waypoint)) {
                return $waypoint;
            }
        }

        return null;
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
            $order = $this->findOrder($id);
        } catch (ModelNotFoundException $e) {
            return $this->apiError('Order resource not found.', 404);
        }

        $subject = $order;
        if ($subjectId) {
            $type    = strtok($subjectId, '_');
            $subject = $this->resolveSubject($order, $type, $subjectId);
        }

        if (!$subject) {
            return $this->apiError('Unable to retrieve proof of delivery for subject.');
        }

        $proofs = $this->proofsForSubject($order, $subject);

        return $this->proofResourceCollection($proofs);
    }

    /**
     * POST /v1/orders/{id}/cash-collected — the driver says they took the cash.
     *
     * Records the amount, when, and who, on the order (`meta.cash_collected`).
     * Without it the only sign that cash on delivery changed hands was that the
     * order was completed, so an end-of-day hand-in could not be checked against
     * anything. `amount` defaults to what the order asks for; a different amount
     * is kept as given, because that is what is in the driver's hand.
     * `collected: false` withdraws a record made by mistake. `tendered` (minor
     * units) is what the customer handed over; the change is worked out from it.
     */
    public function cashCollected(string $id, Request $request)
    {
        try {
            $order = $this->findOrder($id);
        } catch (ModelNotFoundException $e) {
            return $this->apiError('Order resource not found.', 404);
        }

        $order->loadMissing('payload');
        $due = (int) data_get($order, 'payload.cod_amount', 0);
        if ($due <= 0) {
            return $this->apiError('This order has no cash to collect.', 422);
        }

        // A driver signed in with their own token records cash only on their own order.
        $driver = DriverToken::driver();
        if (DriverToken::isPersonToken() && (!$driver || $order->driver_assigned_uuid !== $driver->uuid)) {
            return $this->apiError('This order is not assigned to you.', 403);
        }

        $meta = (array) $order->meta;
        if ($request->has('collected') && !Utils::castBoolean($request->input('collected'))) {
            unset($meta['cash_collected']);
        } else {
            $amount = $request->filled('amount') ? (int) Utils::numbersOnly($request->input('amount')) : $due;
            if ($amount < 0) {
                return $this->apiError('The amount collected cannot be negative.', 422);
            }

            $meta['cash_collected'] = [
                'amount'     => $amount,
                'due'        => $due,
                'currency'   => data_get($order, 'payload.cod_currency'),
                'at'         => now()->toISOString(),
                'by'         => $driver?->public_id,
                'by_name'    => $driver?->name,
            ];
            // What the customer handed over and the change given back, from the app's change calculator.
            if ($request->filled('tendered') && is_numeric($request->input('tendered'))) {
                $meta['cash_collected']['tendered'] = max(0, (int) $request->input('tendered'));
                $meta['cash_collected']['change']   = max(0, (int) $request->input('tendered') - $amount);
            }
        }

        $order->meta = $meta;
        $order->saveQuietly();
        if (method_exists($order, 'invalidateApiCache')) {
            $order->invalidateApiCache();
        }

        // For extensions that keep the books on cash on delivery (Ledger); nothing listens otherwise.
        try {
            event(new \Fleetbase\FleetOps\Events\CashCollected($order, $meta['cash_collected'] ?? null, $driver));
        } catch (\Throwable $e) {
            report($e);
        }

        return $this->jsonResponse(['id' => $order->public_id, 'cash_collected' => $meta['cash_collected'] ?? null]);
    }

    /**
     * POST /v1/orders/{id}/chat-channel — the order's chat between its driver and dispatch.
     *
     * Returns the channel, starting it when the order has none yet, so asking twice gives the
     * same one. It is an ordinary core chat channel (read and written through
     * `/v1/chat-channels`), named for the order's tracking number and tied to the order by its
     * meta (`order_public_id`, `kind: driver`). The assigned driver is in it, with the
     * organisation's side as `OrderChat::dispatchStaff()` names it.
     *
     * A driver signed in with their own token only gets the channel of an order assigned to them.
     */
    public function chatChannel(string $id, Request $request)
    {
        try {
            $order = $this->findOrder($id, ['driverAssigned', 'trackingNumber']);
        } catch (ModelNotFoundException $e) {
            return $this->apiError('Order resource not found.', 404);
        }

        $driver = DriverToken::driver();
        if (DriverToken::isPersonToken() && (!$driver || $order->driver_assigned_uuid !== $driver->uuid)) {
            return $this->apiError('This order is not assigned to you.', 403);
        }

        $driverUser = $driver?->user_uuid ?? data_get($order, 'driverAssigned.user_uuid');
        if (!$driverUser) {
            return $this->apiError('This order has no driver to chat with yet.', 409);
        }

        $channel = OrderChat::openDispatch($order, $driverUser);
        // As in the channel list: the latest entries only; the conversation asks for the rest.
        $channel->limitFeed(ChatChannel::LIST_FEED_LIMIT);

        return new ChatChannelResource($channel);
    }

    /**
     * Retrieves editable fields for a specific order entity based on its configuration.
     *
     * This function looks up an order by its ID and retrieves configurable editable fields
     * associated with it, as defined in the settings. If the order is not found, it returns
     * a 404 response with an error message. Otherwise, it returns the editable fields for
     * the order entity.
     *
     * @param string  $id      the unique identifier of the order
     * @param Request $request the incoming request instance
     *
     * @return \Illuminate\Http\JsonResponse returns a JSON response containing either an error message
     *                                       or the editable fields for the order entity
     *
     * @throws ModelNotFoundException thrown if the order with the given ID cannot be found
     */
    public function getEditableEntityFields(string $id, Request $request)
    {
        try {
            $order = $this->findOrder($id);
        } catch (ModelNotFoundException $e) {
            return $this->apiError('Order resource not found.', 404);
        }

        /*
         * The console saves `{ is_editable, editable_entity_fields }` keyed by the
         * order config's public id or uuid; this used to look up the uuid only and
         * hand the raw entry back, so the app (which reads `fields`) saw nothing
         * editable. One reader decides for this endpoint and for the driver gate.
         */
        $settings = $this->entityEditingSettings();
        $fields   = \Fleetbase\FleetOps\Http\Middleware\RestrictDriverToken::editableEntityFields($order, is_array($settings) ? $settings : []);

        return $this->jsonResponse([
            'is_editable'            => count($fields) > 0,
            'fields'                 => $fields,
            'editable_entity_fields' => $fields,
            'config_name'            => $this->orderConfigName($order),
        ]);
    }

    /** The name of the order's type, for the app to show beside its editable fields. */
    protected function orderConfigName(Order $order): ?string
    {
        return $order->order_config_uuid ? OrderConfig::where('uuid', $order->order_config_uuid)->value('name') : null;
    }

    /**
     * Get all order comments.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function orderComments(string $id)
    {
        try {
            $order = $this->findOrder($id);
            $order->loadMissing('comments');

            return $this->commentResourceCollection($order->comments);
        } catch (ModelNotFoundException $e) {
            return $this->apiError('Order resource not found.', 404);
        } catch (\Throwable $e) {
            return $this->apiError('An error occured trying to get order comments.', 404);
        }

        return $this->apiError('An error occured trying to get order comments.', 404);
    }

    protected function findOrder(string $id, array $with = [], array $withCount = []): Order
    {
        return Order::findRecordOrFail($id, $with, $withCount);
    }

    protected function resolveOrderConfig(array $input): ?OrderConfig
    {
        return OrderConfig::resolveFromIdentifier($input);
    }

    protected function resolveServiceQuote(Request $request): ?ServiceQuote
    {
        return ServiceQuote::resolveFromRequest($request);
    }

    protected function newPayload(): Payload
    {
        return new Payload();
    }

    protected function findDriverByPublicId(?string $publicId): ?Driver
    {
        return Driver::where(['public_id' => $publicId, 'company_uuid' => session('company')])->first();
    }

    protected function findDriverByUuid(?string $uuid): ?Driver
    {
        return Driver::where('uuid', $uuid)->withoutGlobalScopes()->first();
    }

    protected function findPayloadByUuid(?string $uuid): ?Payload
    {
        return Payload::where('uuid', $uuid)->withoutGlobalScopes()->with(['waypoints', 'waypointMarkers', 'entities'])->first();
    }

    protected function sessionCompany(): ?string
    {
        return session('company');
    }

    protected function getUuid(array|string $table, array $where, array $options = []): mixed
    {
        return Utils::getUuid($table, $where, $options);
    }

    protected function getModelClassName(mixed $tableOrModel): ?string
    {
        return Utils::getModelClassName($tableOrModel);
    }

    protected function newCustomerContact(array $attributes): Contact
    {
        return new Contact($attributes);
    }

    protected function firstOrCreateCustomerContact(array $attributes, array $values): Contact
    {
        return Contact::firstOrCreate($attributes, $values);
    }

    protected function defaultCompanyTimezone(): string
    {
        return data_get(Auth::getCompany(), 'timezone', config('app.timezone'));
    }

    protected function createOrder(array $input): Order
    {
        return Order::create($input);
    }

    protected function dispatchFinalizeApiOrderCreation(string $orderUuid, ?string $serviceQuoteUuid, bool $shouldDispatch): void
    {
        FinalizeApiOrderCreation::dispatch($orderUuid, $serviceQuoteUuid, $shouldDispatch)->afterCommit();
    }

    protected function drivingDistanceAndTime(mixed $origin, mixed $destination): mixed
    {
        return Utils::getDrivingDistanceAndTime($origin, $destination);
    }

    protected function createProof(array $input): Proof
    {
        return Proof::create($input);
    }

    protected function createFile(array $input): File
    {
        return File::create($input);
    }

    protected function putStorage(string $disk, string $path, string $contents): void
    {
        Storage::disk($disk)->put($path, $contents);
    }

    protected function proofsForSubject(Order $order, mixed $subject)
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

    protected function entityEditingSettings(): mixed
    {
        return Setting::where('key', 'fleet-ops.entity-editing-settings')->value('value');
    }

    protected function orderResource(Order $order)
    {
        return new OrderResource($order);
    }

    protected function deletedOrderResource(Order $order)
    {
        return new DeletedResource($order);
    }

    protected function proofResource(Proof $proof)
    {
        return new ProofResource($proof);
    }

    protected function proofResourceCollection($proofs)
    {
        return ProofResource::collection($proofs);
    }

    protected function commentResourceCollection($comments)
    {
        return CommentResource::collection($comments);
    }

    protected function jsonResponse(mixed $payload, int $status = 200)
    {
        return response()->json($payload, $status);
    }

    protected function apiError(string $message, int $status = 400)
    {
        return response()->apiError($message, $status);
    }
}
