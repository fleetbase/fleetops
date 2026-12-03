<?php

require_once __DIR__ . '/covOrdersHarness.php';

use Fleetbase\FleetOps\Http\Filter\WorkOrderFilter;
use Fleetbase\FleetOps\Models\Vehicle;
use Fleetbase\FleetOps\Models\WorkOrder;
use Illuminate\Http\Request;

if (!function_exists('covOrders_wfFind')) {
    /** The codes of the organisation's work orders one filter leaves, a-z. */
    function covOrders_wfFind(string $method, mixed $value): array
    {
        $request = Request::create('/');
        $session = new Illuminate\Session\Store('covorders', new Illuminate\Session\ArraySessionHandler(10));
        $session->put('company', 'company-1');
        $request->setLaravelSession($session);
        $filter  = new WorkOrderFilter($request);
        $builder = WorkOrder::query();
        (new ReflectionProperty(WorkOrderFilter::class, 'builder'))->setValue($filter, $builder);
        $filter->{$method}($value);

        return $builder->orderBy('code')->pluck('code')->all();
    }
}

if (!function_exists('covOrders_wfWorld')) {
    function covOrders_wfWorld(): void
    {
        covOrders_db(['work_orders' => ['target_type', 'target_uuid', 'status', 'code']]);
        covOrders_insert('vehicles', ['uuid' => 'vehicle-1', 'public_id' => 'vehicle_one', 'company_uuid' => 'company-1', 'name' => 'Van 1']);
        covOrders_insert('vehicles', ['uuid' => 'vehicle-theirs', 'public_id' => 'vehicle_theirs', 'company_uuid' => 'company-2', 'name' => 'Their van']);
        covOrders_insert('orders', ['uuid' => 'order-1', 'public_id' => 'order_one', 'company_uuid' => 'company-1']);
        covOrders_insert('orders', ['uuid' => 'order-theirs', 'public_id' => 'order_theirs', 'company_uuid' => 'company-2']);
        covOrders_insert('issues', ['uuid' => 'issue-1', 'public_id' => 'issue_one', 'company_uuid' => 'company-1']);
        $wo = fn (string $code, array $more) => covOrders_insert('work_orders', array_merge(['uuid' => 'wo-' . $code, 'public_id' => 'work_order_' . $code, 'company_uuid' => 'company-1', 'code' => $code, 'status' => 'open'], $more));
        $wo('A', ['target_type' => Vehicle::class, 'target_uuid' => 'vehicle-1', 'meta' => json_encode(['order_uuid' => 'order-1'])]);
        $wo('B', ['target_type' => Vehicle::class, 'target_uuid' => 'vehicle-1', 'status' => 'in_progress', 'meta' => json_encode(['issue_uuid' => 'issue-1'])]);
        $wo('C', ['target_type' => 'Fleetbase\\FleetOps\\Models\\Equipment', 'target_uuid' => 'vehicle-1', 'status' => 'closed']);
        $wo('D', ['target_type' => Vehicle::class, 'target_uuid' => 'vehicle-theirs', 'meta' => json_encode(['order_uuid' => 'order-theirs'])]);
    }
}

test('work orders on one of the organisation\'s vehicles, by public id or uuid', function () {
    covOrders_wfWorld();

    expect(covOrders_wfFind('vehicle', 'vehicle_one'))->toBe(['A', 'B'])
        ->and(covOrders_wfFind('vehicleUuid', 'vehicle-1'))->toBe(['A', 'B'])
        // Another organisation's vehicle, or none, matches nothing.
        ->and(covOrders_wfFind('vehicle', 'vehicle_theirs'))->toBe([])
        ->and(covOrders_wfFind('vehicle', null))->toBe([]);
});

test('work orders in one status or several', function () {
    covOrders_wfWorld();

    expect(covOrders_wfFind('status', 'open'))->toBe(['A', 'D'])
        ->and(covOrders_wfFind('status', ' open , closed ,'))->toBe(['A', 'C', 'D'])
        ->and(covOrders_wfFind('status', ['in_progress', '']))->toBe(['B']);
});

test('work orders raised at an order\'s steps, or for an issue, of the organisation', function () {
    covOrders_wfWorld();

    expect(covOrders_wfFind('order', 'order_one'))->toBe(['A'])
        ->and(covOrders_wfFind('order', 'order-1'))->toBe(['A'])
        ->and(covOrders_wfFind('order', 'order_theirs'))->toBe([])
        ->and(covOrders_wfFind('issue', 'issue_one'))->toBe(['B'])
        ->and(covOrders_wfFind('issue', 'issue_missing'))->toBe([]);
});
