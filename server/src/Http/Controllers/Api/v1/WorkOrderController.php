<?php

namespace Fleetbase\FleetOps\Http\Controllers\Api\v1;

use Fleetbase\FleetOps\Http\Controllers\Api\v1\Concerns\ResolvesFleetOpsApiResources;
use Fleetbase\FleetOps\Http\Requests\CreateWorkOrderRequest;
use Fleetbase\FleetOps\Http\Requests\UpdateWorkOrderRequest;
use Fleetbase\FleetOps\Http\Resources\v1\DeletedResource;
use Fleetbase\FleetOps\Http\Resources\v1\WorkOrder as WorkOrderResource;
use Fleetbase\FleetOps\Mail\WorkOrderDispatched;
use Fleetbase\FleetOps\Models\WorkOrder;
use Fleetbase\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;

class WorkOrderController extends Controller
{
    use ResolvesFleetOpsApiResources;

    public function create(CreateWorkOrderRequest $request)
    {
        $this->rejectUuidIdentifiers($request);

        $input                 = $this->input($request);
        $input['company_uuid'] = session('company');
        if ($request->exists('issue')) {
            $input['meta'] = $this->withIssue((array) ($input['meta'] ?? []), $request->input('issue'));
        }

        $workOrder = $this->createWorkOrder($input)->load(['target', 'assignee']);

        return $this->workOrderResource($workOrder);
    }

    public function update(string $id, UpdateWorkOrderRequest $request)
    {
        $this->rejectUuidIdentifiers($request);

        try {
            $workOrder = $this->resolveModel(WorkOrder::class, $id);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $exception) {
            return response()->json(['error' => 'WorkOrder resource not found.'], 404);
        }

        $input = $this->input($request);
        if ($request->exists('issue')) {
            $input['meta'] = $this->withIssue((array) ($input['meta'] ?? $workOrder->meta ?? []), $request->input('issue'));
        }
        $workOrder->update($input);

        return $this->workOrderResource($workOrder->refresh()->load(['target', 'assignee']));
    }

    public function query(Request $request)
    {
        $this->rejectUuidIdentifiers($request);

        $results = $this->queryWorkOrdersWithRequest($request, function (&$query) {
            $query->with(['target', 'assignee']);
        });

        return $this->workOrderResourceCollection($results);
    }

    public function find(string $id)
    {
        try {
            $workOrder = $this->resolveModel(WorkOrder::class, $id)->load(['target', 'assignee']);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $exception) {
            return response()->json(['error' => 'WorkOrder resource not found.'], 404);
        }

        return $this->workOrderResource($workOrder);
    }

    public function delete(string $id)
    {
        try {
            $workOrder = $this->resolveModel(WorkOrder::class, $id);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $exception) {
            return response()->json(['error' => 'WorkOrder resource not found.'], 404);
        }

        $workOrder->delete();

        return $this->deletedWorkOrderResource($workOrder);
    }

    public function send(string $id): JsonResponse
    {
        try {
            $workOrder = $this->resolveModel(WorkOrder::class, $id)->load(['target', 'assignee']);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $exception) {
            return response()->json(['error' => 'WorkOrder resource not found.'], 404);
        }

        $assignee = $workOrder->assignee;
        if (!$assignee) {
            return response()->json(['error' => 'This work order has no assigned vendor.'], 422);
        }

        $email = $assignee->email ?? null;
        if (!$email) {
            return response()->json(['error' => 'The assigned vendor has no email address on file.'], 422);
        }

        $this->sendWorkOrderDispatchedMail($email, $workOrder);

        $this->recordWorkOrderSentActivity($workOrder, $email);

        return response()->json([
            'status'  => 'ok',
            'message' => 'Work order successfully sent to ' . $email,
        ]);
    }

    protected function input(Request $request): array
    {
        $input = $request->only([
            'code',
            'subject',
            'category',
            'status',
            'priority',
            'opened_at',
            'due_at',
            'closed_at',
            'instructions',
            'checklist',
            'estimated_cost',
            'approved_budget',
            'actual_cost',
            'currency',
            'cost_breakdown',
            'cost_center',
            'budget_code',
            'meta',
        ]);

        if ($request->exists('target')) {
            if (blank($request->input('target'))) {
                $input['target_type'] = null;
                $input['target_uuid'] = null;
            } else {
                [$type, $uuid]        = $this->resolveMorph($request->input('target_type'), $request->input('target'));
                $input['target_type'] = $type;
                $input['target_uuid'] = $uuid;
            }
        }

        if ($request->exists('assignee')) {
            if (blank($request->input('assignee'))) {
                $input['assignee_type'] = null;
                $input['assignee_uuid'] = null;
            } else {
                [$type, $uuid]          = $this->resolveMorph($request->input('assignee_type'), $request->input('assignee'));
                $input['assignee_type'] = $type;
                $input['assignee_uuid'] = $uuid;
            }
        }

        return $input;
    }

    /**
     * Records the issue the work order is for (its public id) where an
     * inspection's work order keeps it, so the resource links back to it.
     */
    protected function withIssue(array $meta, $issueId): array
    {
        if (blank($issueId)) {
            $meta['issue_uuid'] = null;

            return $meta;
        }

        $issue = \Fleetbase\FleetOps\Models\Issue::where('company_uuid', session('company'))->where('public_id', $issueId)->first();
        if (!$issue) {
            throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json(['error' => 'Issue resource not found.'], 404));
        }
        $meta['issue_uuid'] = $issue->uuid;

        return $meta;
    }

    protected function createWorkOrder(array $input): WorkOrder
    {
        return WorkOrder::create($input);
    }

    protected function queryWorkOrdersWithRequest(Request $request, callable $callback)
    {
        return WorkOrder::queryWithRequest($request, $callback);
    }

    protected function workOrderResource(WorkOrder $workOrder)
    {
        return new WorkOrderResource($workOrder);
    }

    protected function workOrderResourceCollection($workOrders)
    {
        return WorkOrderResource::collection($workOrders);
    }

    protected function deletedWorkOrderResource(WorkOrder $workOrder)
    {
        return new DeletedResource($workOrder);
    }

    protected function sendWorkOrderDispatchedMail(string $email, WorkOrder $workOrder): void
    {
        Mail::to($email)->send(new WorkOrderDispatched($workOrder));
    }

    protected function recordWorkOrderSentActivity(WorkOrder $workOrder, string $email): void
    {
        activity('work_order_sent')
            ->performedOn($workOrder)
            ->withProperties(['sent_to' => $email])
            ->log('Work order emailed to vendor');
    }
}
