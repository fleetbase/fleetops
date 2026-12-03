<?php

namespace Fleetbase\FleetOps\Http\Controllers\Api\v1;

use Fleetbase\FleetOps\Http\Controllers\Api\v1\Concerns\ResolvesFleetOpsApiResources;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Support\DriverToken;
use Fleetbase\FleetOps\Support\WorkOrderSteps;
use Fleetbase\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;

/**
 * The work orders raised at an order's steps (Navigator, design section AQ).
 *
 *   POST /v1/orders/{id}/work-orders   answer a step that raises a work order: raise it (and
 *                                      carry on, or stop here), skip it with a reason, or say it
 *                                      was fixed on site
 *   GET  /v1/orders/{id}/work-orders   the order's answered steps, each with its work order, the
 *                                      work order's track and whether the step may complete
 *
 * A driver's own token reaches only their own orders (RestrictDriverToken); the step must be one
 * the order's config says raises a work order. See WorkOrderSteps for the rules.
 */
class OrderWorkOrderController extends Controller
{
    use ResolvesFleetOpsApiResources;

    public function create(string $id, Request $request)
    {
        $order = $this->findOrder($id);
        if (!$order) {
            return response()->apiError('Order resource not found.', 404);
        }

        $request->validate([
            'activity'     => 'required|string',
            'outcome'      => 'nullable|string|in:' . implode(',', WorkOrderSteps::OUTCOMES),
            'reason'       => 'nullable|string|in:' . implode(',', WorkOrderSteps::SKIP_REASONS),
            'note'         => 'nullable|string|max:1000',
            'subject'      => 'nullable|string|max:250',
            'instructions' => 'nullable|string|max:5000',
            'priority'     => 'nullable|string|in:' . implode(',', WorkOrderSteps::PRIORITIES),
            'due_at'       => 'nullable|date',
            'target'       => 'nullable|string',
            'target_type'  => 'nullable|string|in:' . implode(',', WorkOrderSteps::TARGETS),
            'inspection'   => 'nullable|string',
            'photos'       => 'nullable|array|max:5',
            'photos.*'     => 'string',
        ]);

        $driver = DriverToken::driver($request);
        $actor  = session('user');
        $step   = WorkOrderSteps::answer($order, $driver, $request->only(['activity', 'outcome', 'reason', 'note', 'subject', 'instructions', 'priority', 'due_at', 'target', 'target_type', 'inspection', 'photos']), is_string($actor) ? $actor : null);

        return response()->json(['step' => $step], 201);
    }

    public function index(string $id)
    {
        $order = $this->findOrder($id);
        if (!$order) {
            return response()->apiError('Order resource not found.', 404);
        }

        return response()->json(['steps' => WorkOrderSteps::presentAll($order)]);
    }

    protected function findOrder(string $id): ?Order
    {
        try {
            $order = $this->resolveModel(Order::class, $id);
        } catch (ModelNotFoundException $exception) {
            return null;
        }

        return $order instanceof Order ? $order : null;
    }
}
