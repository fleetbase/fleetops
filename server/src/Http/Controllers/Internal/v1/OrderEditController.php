<?php

namespace Fleetbase\FleetOps\Http\Controllers\Internal\v1;

use Fleetbase\Exceptions\FleetbaseRequestValidationException;
use Fleetbase\FleetOps\Exceptions\OrderEditLockedException;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Support\OrderEditor;
use Fleetbase\FleetOps\Traits\AuthorizesMethods;
use Fleetbase\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * An order being edited: what may be changed at its status, and all of its changes in one save.
 *
 * fleet-ops/int/v1/orders/{id}/edit
 */
class OrderEditController extends Controller
{
    use AuthorizesMethods;

    public function __construct()
    {
        $this->authorizeMethods(['show' => 'view order', 'save' => 'update order']);
    }

    public function show(string $id): JsonResponse
    {
        return response()->json(OrderEditor::for($this->findOrder($id))->rules());
    }

    /** See OrderEditor for the input. */
    public function save(string $id, Request $request): JsonResponse
    {
        $order = $this->findOrder($id);

        try {
            $changes = OrderEditor::for($order)->save($request->only(['order', 'route', 'entities', 'custom_field_values', 'service_quote_uuid']));
        } catch (OrderEditLockedException $exception) {
            return response()->json(['error' => $exception->getMessage(), ...$exception->toResponseData()], 422);
        } catch (FleetbaseRequestValidationException $exception) {
            return response()->json(['error' => implode(' ', $exception->getErrors())], 422);
        }

        return response()->json(['status' => 'ok', 'changes' => $changes]);
    }

    protected function findOrder(string $id): Order
    {
        return Order::where('company_uuid', session('company'))->where(fn ($query) => $query->where('uuid', $id)->orWhere('public_id', $id))->with(['payload'])->firstOrFail();
    }
}
