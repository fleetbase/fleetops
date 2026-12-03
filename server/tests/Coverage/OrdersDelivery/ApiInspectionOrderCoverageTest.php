<?php

require_once __DIR__ . '/covOrdersHarness.php';

use Fleetbase\FleetOps\Http\Controllers\Api\v1\InspectionController;
use Fleetbase\FleetOps\Models\InspectionSubmission;
use Fleetbase\FleetOps\Notifications\UnsafeInspection;
use Fleetbase\Models\Setting;
use Fleetbase\Models\User;
use Fleetbase\Support\NotificationRegistry;
use Illuminate\Http\Request;

if (!function_exists('covOrders_aiWorld')) {
    /** A driver with a published pre-trip form, an order a step of which needs it, and dispatch to tell. */
    function covOrders_aiWorld(): void
    {
        // The form's field groups are categories of it.
        covOrders_db(['categories' => ['for', 'owner_uuid', 'owner_type', 'order', 'name']]);
        covOrders_insert('companies', ['uuid' => 'company-1', 'public_id' => 'company_one', 'name' => 'Purbeck Couriers']);
        covOrders_insert('users', ['uuid' => 'user-1', 'public_id' => 'user_one', 'company_uuid' => 'company-1', 'name' => 'Dana Admin', 'type' => 'admin']);
        covOrders_insert('users', ['uuid' => 'user-driver', 'public_id' => 'user_driver', 'company_uuid' => 'company-1', 'name' => 'Jamie Driver', 'type' => 'driver']);
        covOrders_insert('vehicles', ['uuid' => 'vehicle-1', 'public_id' => 'vehicle_one', 'company_uuid' => 'company-1', 'name' => 'Van 1']);
        covOrders_insert('drivers', ['uuid' => 'driver-1', 'public_id' => 'driver_one', 'company_uuid' => 'company-1', 'user_uuid' => 'user-driver', 'vehicle_uuid' => 'vehicle-1']);
        covOrders_insert('inspection_forms', ['uuid' => 'form-1', 'public_id' => 'form_pretrip', 'company_uuid' => 'company-1', 'name' => 'Pre-trip', 'status' => 'published', 'published_at' => '2026-11-01 00:00:00']);
        covOrders_insert('orders', ['uuid' => 'order-1', 'public_id' => 'order_one', 'company_uuid' => 'company-1', 'status' => 'started']);
        covOrders_insert('orders', ['uuid' => 'order-theirs', 'public_id' => 'order_theirs', 'company_uuid' => 'company-2']);

        if (!NotificationRegistry::findNotificationRegistrationByDefinition(UnsafeInspection::class)) {
            NotificationRegistry::register(UnsafeInspection::class);
        }
        if (!NotificationRegistry::isRegisteredNotifiable(User::class)) {
            NotificationRegistry::registerNotifiable(User::class);
        }
        $key = Illuminate\Support\Str::camel(str_replace('\\', '', UnsafeInspection::class)) . '__' . Illuminate\Support\Str::camel(UnsafeInspection::$name);
        Setting::withoutEvents(fn () => Setting::configure('company.company-1.notification_settings', [$key => ['notifiables' => [['definition' => User::class, 'primaryKey' => 'uuid', 'key' => 'user-1']]]]));
    }
}

if (!function_exists('covOrders_aiSubmit')) {
    function covOrders_aiSubmit(array $input)
    {
        $request = Request::create('/v1/inspections', 'POST', array_merge(['inspection_form' => 'form_pretrip', 'driver' => 'driver_one'], $input));
        app()->instance('request', $request);

        return (new InspectionController())->submit($request);
    }
}

if (!function_exists('covOrders_aiUnsafeSent')) {
    function covOrders_aiUnsafeSent(): array
    {
        return array_values(array_filter(covOrders_Recorder::$notifications, fn ($n) => $n['notification'] instanceof UnsafeInspection));
    }
}

test('an inspection filed for an order of another organisation, or none, is refused', function () {
    covOrders_aiWorld();

    foreach (['order_missing', 'order_theirs'] as $order) {
        $response = covOrders_aiSubmit(['order' => $order, 'item_results' => [['item_key' => 'tyres', 'passed' => true]]]);
        expect($response->getStatusCode())->toBe(404)
            ->and(covOrders_apiBody($response)['error'] ?? json_encode(covOrders_apiBody($response)))->toContain('Order resource not found.');
    }
    expect(InspectionSubmission::query()->count())->toBe(0);
});

test('an inspection filed for an order\'s step records them, and an unsafe one tells dispatch at once', function () {
    covOrders_aiWorld();

    $resource   = covOrders_aiSubmit(['order' => 'order_one', 'activity' => 'pre_trip', 'item_results' => [['item_key' => 'tyres', 'label' => 'Tyres', 'passed' => false]]]);
    $submission = $resource->resource;
    expect($submission)->toBeInstanceOf(InspectionSubmission::class)
        ->and($submission->vehicle_uuid)->toBe('vehicle-1')
        ->and($submission->result)->toBe('failed')
        ->and($submission->meta['order_uuid'])->toBe('order-1')
        ->and($submission->meta['order_id'])->toBe('order_one')
        ->and($submission->meta['activity'])->toBe('pre_trip')
        ->and($submission->meta['dispatch_notified_at'])->toStartWith(now()->format('Y-m-d'));

    $sent = covOrders_aiUnsafeSent();
    expect($sent)->toHaveCount(1)
        ->and($sent[0]['notification']->order->uuid)->toBe('order-1')
        ->and($sent[0]['notification']->context['activity'])->toBe('pre_trip')
        ->and($sent[0]['notification']->context['vehicle_name'])->toBe('Van 1');

    // A safe one for the order tells nobody; one for no order keeps no activity.
    $safe = covOrders_aiSubmit(['order' => 'order-1', 'item_results' => [['item_key' => 'tyres', 'passed' => true]]])->resource;
    $none = covOrders_aiSubmit(['activity' => 'pre_trip', 'item_results' => [['item_key' => 'tyres', 'passed' => false]]])->resource;
    expect($safe->result)->toBe('passed')
        ->and(covOrders_aiUnsafeSent())->toHaveCount(1)
        ->and($none->meta ?? [])->not->toHaveKey('activity')
        ->and($none->meta ?? [])->not->toHaveKey('order_uuid');
});

test('the inspections filed for an order, and for one step of it', function () {
    covOrders_aiWorld();
    $sub = fn (string $id, array $meta) => covOrders_insert('inspection_submissions', ['uuid' => 'sub-' . $id, 'public_id' => 'inspection_' . $id, 'company_uuid' => 'company-1', 'vehicle_uuid' => 'vehicle-1', 'status' => 'submitted', 'meta' => json_encode($meta)]);
    $sub('a', ['order_uuid' => 'order-1', 'activity' => 'pre_trip']);
    $sub('b', ['order_uuid' => 'order-1', 'activity' => 'drop_check']);
    $sub('c', ['order_uuid' => 'order-9', 'activity' => 'pre_trip']);
    $sub('d', []);

    $found = function (array $input, ?string $vehicle = null) {
        $controller = new InspectionController();
        $request    = Request::create('/v1/inspections', 'GET', $input);
        $result     = $vehicle ? $controller->forVehicle($request, $vehicle) : $controller->query($request);

        return $result->collection->map(fn ($resource) => $resource->resource->public_id)->sort()->values()->all();
    };

    expect($found(['order' => 'order_one']))->toBe(['inspection_a', 'inspection_b'])
        ->and($found(['order' => 'order-1', 'activity' => 'pre_trip']))->toBe(['inspection_a'])
        ->and($found(['activity' => 'pre_trip'], 'vehicle_one'))->toBe(['inspection_a', 'inspection_c'])
        // Another organisation's order, or none, has no inspections.
        ->and($found(['order' => 'order_theirs']))->toBe([])
        ->and($found(['order' => 'order_missing'], 'vehicle-1'))->toBe([]);
});
