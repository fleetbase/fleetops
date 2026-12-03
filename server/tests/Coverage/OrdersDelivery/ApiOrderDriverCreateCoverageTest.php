<?php

require_once __DIR__ . '/covOrdersHarness.php';

use Fleetbase\FleetOps\Http\Controllers\Api\v1\OrderController;
use Fleetbase\FleetOps\Http\Requests\CreateOrderRequest;
use Fleetbase\FleetOps\Models\Contact;
use Fleetbase\FleetOps\Models\Driver;
use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Support\DriverOrders;
use Fleetbase\FleetOps\Support\NavigatorSettings;
use Fleetbase\LaravelMysqlSpatial\Types\Point;
use Fleetbase\Models\Setting;
use Illuminate\Http\Request;

// Core's request expansions, which its service provider would add.
if (!Request::hasMacro('or')) {
    Request::macro('or', (new Fleetbase\Expansions\Request())->or());
}
if (!Request::hasMacro('isArray')) {
    Request::macro('isArray', fn (string $key) => is_array($this->input($key)));
}
if (!Request::hasMacro('isString')) {
    Request::macro('isString', fn (string $key) => is_string($this->input($key)));
}

if (!function_exists('covOrders_dcWorld')) {
    /** A driver who may create orders, and an order of theirs today for a customer. */
    function covOrders_dcWorld(?Point $at = null): Driver
    {
        covOrders_db();
        Setting::withoutEvents(fn () => NavigatorSettings::save('company-1', ['allowDriverCreateOrders' => true]));
        covOrders_insert('companies', ['uuid' => 'company-1', 'public_id' => 'company_one', 'name' => 'Purbeck Couriers', 'currency' => 'GBP']);
        covOrders_insert('users', ['uuid' => 'user-driver', 'public_id' => 'user_driver', 'company_uuid' => 'company-1', 'name' => 'Jamie Driver', 'type' => 'driver']);
        covOrders_insert('drivers', ['uuid' => 'driver-1', 'public_id' => 'driver_one', 'company_uuid' => 'company-1', 'user_uuid' => 'user-driver']);
        covOrders_insert('contacts', ['uuid' => 'contact-1', 'public_id' => 'contact_one', 'company_uuid' => 'company-1', 'name' => 'Sam Customer', 'type' => 'customer']);
        covOrders_place(['uuid' => 'drop-1', 'public_id' => 'place_drop1234', 'name' => 'Sam\'s house', 'location' => new Point(51.5, -0.12)]);
        covOrders_insert('payloads', ['uuid' => 'payload-1', 'company_uuid' => 'company-1', 'dropoff_uuid' => 'drop-1']);
        covOrders_insert('orders', ['uuid' => 'order-1', 'public_id' => 'order_one', 'company_uuid' => 'company-1', 'driver_assigned_uuid' => 'driver-1', 'payload_uuid' => 'payload-1', 'status' => 'started', 'customer_uuid' => 'contact-1', 'customer_type' => Contact::class]);

        $driver = Driver::where('uuid', 'driver-1')->first();
        if ($at) {
            $driver->setAttribute('location', $at);
        }

        return $driver;
    }
}

if (!function_exists('covOrders_dcCreate')) {
    function covOrders_dcCreate(array $input, Driver $driver): array
    {
        $request = CreateOrderRequest::create('/v1/orders', 'POST', $input);
        $request->attributes->set('fleetops.person_token', true);
        $request->attributes->set('fleetops.token_driver', $driver);
        app()->instance('request', $request);
        $response = (new OrderController())->create($request);

        return [$response->getStatusCode(), covOrders_apiBody($response)];
    }
}

test('a driver\'s own order with nowhere to start from is refused before anything is made', function () {
    $driver = covOrders_dcWorld();

    [$status, $body] = covOrders_dcCreate(['dropoff' => ['name' => 'There']], $driver);
    expect($status)->toBe(422)
        ->and($body['code'])->toBe(DriverOrders::CODE_NO_PICKUP)
        ->and(Order::query()->count())->toBe(1);
});

test('a driver\'s second order for the same customer today asks first', function () {
    $driver = covOrders_dcWorld(new Point(51.51, -0.13));

    [$status, $body] = covOrders_dcCreate(['customer' => 'contact_one', 'dropoff' => ['name' => 'There', 'latitude' => 51.52, 'longitude' => -0.14]], $driver);
    expect($status)->toBe(409)
        ->and($body['error'] ?? $body['errors'][0] ?? null)->toBe('This customer or place already has an order of yours today.')
        ->and(Order::query()->count())->toBe(1);
    if (covOrders_apiKeepsData()) {
        expect($body['code'])->toBe(DriverOrders::CODE_DUPLICATE)
            ->and($body['duplicate']['id'])->toBe('order_one')
            ->and($body['duplicate']['customer_name'])->toBe('Sam Customer');
    }
});

test('a driver\'s own order is made theirs, and says what became of its cash and route', function () {
    $driver = covOrders_dcWorld(new Point(51.51, -0.13));
    covOrders_insert('order_configs', ['uuid' => 'config-1', 'public_id' => 'order_config_transport', 'company_uuid' => 'company-1', 'name' => 'Transport', 'key' => 'transport', 'namespace' => 'system:order-config:transport', 'core_service' => '1', 'status' => 'active', 'flow' => json_encode([])]);
    covOrders_insert('payloads', ['uuid' => 'payload-new', 'public_id' => 'payload_new', 'company_uuid' => 'company-1']);
    $barcodes = new class {
        public function __call($method, $arguments)
        {
            return 'barcode';
        }
    };
    app()->instance('DNS2D', $barcodes);
    app()->instance('DNS1D', $barcodes);

    $request = CreateOrderRequest::create('/v1/orders', 'POST', ['type' => 'transport', 'payload' => 'payload_new', 'notify_customer' => false]);
    $request->attributes->set('fleetops.person_token', true);
    $request->attributes->set('fleetops.token_driver', $driver);
    app()->instance('request', $request);
    $response = (new OrderController())->create($request);

    expect($response)->toBeInstanceOf(Fleetbase\FleetOps\Http\Resources\v1\Order::class)
        ->and($response->resource->driver_assigned_uuid)->toBe('driver-1')
        ->and($response->resource->payload_uuid)->toBe('payload-new')
        ->and($response->additional['driver_order'])->toHaveKeys(['review', 'tracking_text_sent'])
        ->and($response->additional['driver_order']['tracking_text_sent'])->toBeFalse();
});
