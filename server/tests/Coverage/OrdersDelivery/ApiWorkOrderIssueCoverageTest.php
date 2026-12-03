<?php

require_once __DIR__ . '/covOrdersHarness.php';

use Fleetbase\FleetOps\Http\Controllers\Api\v1\WorkOrderController;
use Fleetbase\FleetOps\Http\Requests\CreateWorkOrderRequest;
use Fleetbase\FleetOps\Http\Requests\UpdateWorkOrderRequest;
use Fleetbase\FleetOps\Models\WorkOrder;
use Illuminate\Http\Exceptions\HttpResponseException;

if (!function_exists('covOrders_awWorld')) {
    function covOrders_awWorld(): void
    {
        covOrders_db();
        covOrders_insert('issues', ['uuid' => 'issue-1', 'public_id' => 'issue_one', 'company_uuid' => 'company-1']);
        covOrders_insert('issues', ['uuid' => 'issue-theirs', 'public_id' => 'issue_theirs', 'company_uuid' => 'company-2']);
        covOrders_insert('work_orders', ['uuid' => 'wo-1', 'public_id' => 'work_order_one', 'company_uuid' => 'company-1', 'subject' => 'Brakes', 'meta' => json_encode(['issue_uuid' => 'issue-1', 'order_uuid' => 'order-1'])]);
    }
}

if (!function_exists('covOrders_awRefused')) {
    function covOrders_awRefused(callable $call): ?array
    {
        try {
            $call();
        } catch (HttpResponseException $e) {
            return [$e->getResponse()->getStatusCode(), json_decode($e->getResponse()->getContent(), true)];
        }

        return null;
    }
}

test('a work order is raised for one of the organisation\'s issues, by its public id', function () {
    covOrders_awWorld();
    $controller = new WorkOrderController();

    $created = $controller->create(CreateWorkOrderRequest::create('/v1/work-orders', 'POST', ['subject' => 'Lights', 'issue' => 'issue_one', 'meta' => ['from' => 'app']]))->resource;
    expect($created->subject)->toBe('Lights')
        ->and($created->company_uuid)->toBe('company-1')
        ->and($created->meta)->toBe(['from' => 'app', 'issue_uuid' => 'issue-1']);

    expect(covOrders_awRefused(fn () => $controller->create(CreateWorkOrderRequest::create('/v1/work-orders', 'POST', ['subject' => 'Lights', 'issue' => 'issue_theirs']))))->toBe([404, ['error' => 'Issue resource not found.']])
        ->and(WorkOrder::query()->count())->toBe(2);
});

test('a work order\'s issue is changed or cleared, the rest of its meta kept', function () {
    covOrders_awWorld();
    covOrders_insert('issues', ['uuid' => 'issue-2', 'public_id' => 'issue_two', 'company_uuid' => 'company-1']);
    $controller = new WorkOrderController();

    $moved = $controller->update('work_order_one', UpdateWorkOrderRequest::create('/v1/work-orders/work_order_one', 'PUT', ['issue' => 'issue_two']))->resource;
    expect($moved->meta)->toBe(['issue_uuid' => 'issue-2', 'order_uuid' => 'order-1']);

    $cleared = $controller->update('work_order_one', UpdateWorkOrderRequest::create('/v1/work-orders/work_order_one', 'PUT', ['issue' => '', 'meta' => ['note' => 'new']]))->resource;
    expect($cleared->meta)->toBe(['note' => 'new', 'issue_uuid' => null]);

    expect(covOrders_awRefused(fn () => $controller->update('work_order_one', UpdateWorkOrderRequest::create('/', 'PUT', ['issue' => 'issue_missing']))))->toBe([404, ['error' => 'Issue resource not found.']])
        ->and(WorkOrder::where('uuid', 'wo-1')->first()->meta)->toBe(['note' => 'new', 'issue_uuid' => null]);
});
